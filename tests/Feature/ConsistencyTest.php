<?php

namespace Tests\Feature;

use App\Domain\Catalog\Catalog;
use App\Models\QualityIssue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Límites de valores posibles (T12) y saltos del cuestionario (T08 → T09, T14 → T15-T21),
 * observados por el Grupo 19 en la Actividad 4 (MEJ-05, indicador I4.7).
 */
class ConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('umss_testing', DB::connection()->getDatabaseName());
        Storage::fake('local');
        Sanctum::actingAs(User::factory()->create(['is_admin' => true, 'can_view_contacts' => true]), ['admin']);
    }

    public function test_import_flags_impossible_values_answers_that_should_have_been_skipped_and_missing_t21(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Saltos'])->assertCreated()->json('data.id');
        $csv = "T12,T08,T09,T14,T15,T20,T21\n"
            ."80,No,IA,organizacion,,Sí,\n"           // fila 2: T12 imposible, T09 sin salto, T21 falta
            ."5,Sí,IA,sin_trabajo,idea_propia,Sí,\n"  // fila 3: T15 y T20 no corresponden; T21 no es obligatoria
            ."12,,IA,emprendimiento_tiempo_completo,,Sí,\n"; // fila 4: sin T08 no se sabe: no se marca
        $file = UploadedFile::fake()->createWithContent('saltos.csv', $csv);
        $import = $this->postJson('/api/v1/imports', ['dataset_id' => $dataset, 'file' => $file, 'csv_delimiter' => ','])->assertCreated()->json('data');
        $columns = array_map(fn ($id, $i) => ['column_index' => $i, 'role' => 'field', 'field_id' => $id], ['T12', 'T08', 'T09', 'T14', 'T15', 'T20', 'T21'], range(0, 6));
        $this->putJson('/api/v1/imports/'.$import['id'].'/sheets/'.$import['sheets'][0]['id'], ['expected_configuration_revision' => 1, 'selected' => true, 'survey_type' => 'titulados', 'dictionary_version' => config('surveys.dictionary_version'), 'header_row' => 1, 'data_region' => ['first_data_row' => 2, 'last_data_row' => null, 'first_column_index' => 0, 'last_column_index' => 6], 'columns' => $columns, 'multiselect_rules' => []])->assertOk();
        $this->postJson('/api/v1/imports/'.$import['id'].'/validate', ['expected_configuration_revision' => 2])->assertOk();

        $found = QualityIssue::where('import_id', $import['id'])->join('raw_rows', 'raw_rows.id', '=', 'quality_issues.raw_row_id')
            ->whereIn('code', ['out_of_range', 'skip_violation', 'required_missing'])
            ->orderBy('raw_rows.row_number')->orderBy('field_id')->get()
            ->map(fn ($i) => $i->row_number.':'.$i->field_id.':'.$i->code)->all();

        $this->assertSame(['2:T09:skip_violation', '2:T12:out_of_range', '2:T21:required_missing', '3:T15:skip_violation', '3:T20:skip_violation'], $found);
        $this->assertSame('Valor imposible: se admite de 0 a 50.', QualityIssue::where('import_id', $import['id'])->where('code', 'out_of_range')->value('message'));
    }

    public function test_capture_rejects_impossible_t12_skipped_answers_and_missing_t21_for_workers(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Formulario'])->assertCreated()->json('data.id');
        $inv = $this->postJson("/api/v1/datasets/$dataset/invitations", [])->assertCreated()->json('data');
        $fields = collect(app(Catalog::class)->fields('titulados'))->keyBy('id');
        // Sin X03: la situación laboral se pregunta una sola vez (T14).
        $base = ['X01' => 2020, 'X05' => 'maestria', 'X06' => $fields['X06']['options'][0]['code'], 'X07' => ['recursos_propios']];
        $this->withHeader('Authorization', 'Bearer '.$inv['token']);

        $errors = $this->postJson('/api/v1/capture/submissions', ['consent' => true, 'answers' => $base + ['T12' => 80, 'T08' => false, 'T09' => $fields['T09']['options'][0]['code'], 'T14' => 'organizacion', 'T49' => true]])
            ->assertUnprocessable()->json('errors');
        $this->assertSame(['Valor imposible: se admite de 0 a 50.'], $errors['answers.T12']);
        $this->assertSame(['Respondida aunque, según T08, debía saltarse.'], $errors['answers.T09']);
        $this->assertSame(['Sin respuesta, aunque es obligatoria para quien trabaja en una organización (T14).'], $errors['answers.T21']);
        // T49 («¿trabajó antes?») es solo para quien no trabaja; X03 y X04 ya no se piden.
        $this->assertSame(['Respondida aunque, según T14, debía saltarse.'], $errors['answers.T49']);
        $this->assertArrayNotHasKey('answers.X03', $errors);
        $this->assertArrayNotHasKey('answers.X04', $errors);
        $this->assertDatabaseCount('survey_responses', 0);

        $this->postJson('/api/v1/capture/submissions', ['consent' => true, 'answers' => $base + ['T12' => 50, 'T08' => false, 'T14' => 'organizacion', 'T21' => 'menos_de_1_mes', 'T36' => 'banca', 'T40' => ['desarrollo', 'computo']]])->assertCreated();
    }

    public function test_capture_without_postgraduate_interest_does_not_require_future_postgraduate_answers(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Sin posgrado'])->assertCreated()->json('data.id');
        $inv = $this->postJson("/api/v1/datasets/$dataset/invitations", [])->assertCreated()->json('data');
        $this->withHeader('Authorization', 'Bearer '.$inv['token']);
        // Perfil «sin posgrado»: T08 = No; nivel, área y financiamiento futuros (X05-X07) quedan vacíos.
        $this->postJson('/api/v1/capture/submissions', ['consent' => true, 'answers' => ['X01' => 2019, 'T03' => false, 'T08' => false, 'T14' => 'sin_trabajo']])->assertCreated();
    }

    public function test_capture_rejects_first_job_with_several_jobs_since_graduation(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Primer empleo'])->assertCreated()->json('data.id');
        $inv = $this->postJson("/api/v1/datasets/$dataset/invitations", [])->assertCreated()->json('data');
        $this->withHeader('Authorization', 'Bearer '.$inv['token']);
        $answers = ['X01' => 2019, 'T14' => 'organizacion', 'T21' => 'menos_de_1_mes', 'T20' => true, 'T22' => '2'];
        $errors = $this->postJson('/api/v1/capture/submissions', ['consent' => true, 'answers' => $answers])->assertUnprocessable()->json('errors');
        $this->assertStringStartsWith('Contradice T20', $errors['answers.T22'][0]);
        $this->postJson('/api/v1/capture/submissions', ['consent' => true, 'answers' => ['T22' => '1'] + $answers])->assertCreated();
    }
}
