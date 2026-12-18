<?php

namespace Tests\Feature;

use App\Models\QualityIssue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Tiempo sin empleo (T13): se guarda en meses; la unidad de los números sueltos se elige al importar. */
class UnemploymentMonthsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('umss_testing', DB::connection()->getDatabaseName());
        Storage::fake('local');
        Sanctum::actingAs(User::factory()->create(['is_admin' => true, 'can_view_contacts' => true]), ['admin']);
    }

    private function import(string $dataset, ?string $unit): array
    {
        $csv = "T13\n6 meses\n1 año\n2\n0\nDos años\nGjvu\n";
        $file = UploadedFile::fake()->createWithContent('t13.csv', $csv);
        $import = $this->postJson('/api/v1/imports', ['dataset_id' => $dataset, 'file' => $file, 'csv_delimiter' => ','])->assertCreated()->json('data');
        $body = ['expected_configuration_revision' => 1, 'selected' => true, 'survey_type' => 'titulados', 'dictionary_version' => config('surveys.dictionary_version'), 'header_row' => 1, 'data_region' => ['first_data_row' => 2, 'last_data_row' => null, 'first_column_index' => 0, 'last_column_index' => 0], 'columns' => [['column_index' => 0, 'role' => 'field', 'field_id' => 'T13']], 'multiselect_rules' => []];
        if ($unit) {
            $body['unit_rules'] = ['T13' => $unit];
        }
        $this->putJson('/api/v1/imports/'.$import['id'].'/sheets/'.$import['sheets'][0]['id'], $body)->assertOk();
        $run = $this->postJson('/api/v1/imports/'.$import['id'].'/validate', ['expected_configuration_revision' => 2])->assertOk()->json('data.id');

        return [$import['id'], $run];
    }

    public function test_without_a_unit_only_answers_that_say_it_count(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Sin unidad'])->assertCreated()->json('data.id');
        [$id, $run] = $this->import($dataset, null);
        $this->assertSame(1, QualityIssue::where('import_id', $id)->where('code', 'unknown_unit')->count());
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/imports/$id/commit", ['configuration_revision' => 2, 'validation_run_id' => $run, 'policy' => ['mode' => 'append']])->assertOk();
        $result = $this->getJson("/api/v1/datasets/$dataset/analytics/distribution?survey_type=titulados&field_id=T13")->assertOk()->json('data');
        // 6 meses, 12 meses, 0 y 24 meses cuentan; «2» sin unidad queda indeterminada y «Gjvu» inválida.
        $this->assertSame(4, $result['denominator']);
        $counts = array_column($result['items'], 'count', 'code');
        $this->assertSame(['sin_periodo' => 1, '1_3_meses' => 0, '4_6_meses' => 1, '7_12_meses' => 1, '13_24_meses' => 1, 'mas_de_24_meses' => 0], $counts);
        // Las filas con solo «2» o «Gjvu» no tienen otra respuesta interpretable: quedan fuera de estadísticas.
    }

    public function test_the_unit_chosen_on_import_applies_to_bare_numbers(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'En años'])->assertCreated()->json('data.id');
        [$id, $run] = $this->import($dataset, 'anios');
        $this->assertSame(0, QualityIssue::where('import_id', $id)->where('code', 'unknown_unit')->count());
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/imports/$id/commit", ['configuration_revision' => 2, 'validation_run_id' => $run, 'policy' => ['mode' => 'append']])->assertOk();
        $result = $this->getJson("/api/v1/datasets/$dataset/analytics/distribution?survey_type=titulados&field_id=T13")->assertOk()->json('data');
        $this->assertSame(5, $result['denominator']);
        $this->assertSame(2, array_column($result['items'], 'count', 'code')['13_24_meses']);
        $summary = $this->getJson("/api/v1/datasets/$dataset/analytics/numeric-summary?survey_type=titulados&field_id=T13")->assertOk()->json('data');
        $this->assertEquals(24, $summary['max']);
    }
}
