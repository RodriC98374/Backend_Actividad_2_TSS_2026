<?php

namespace Tests\Feature;

use App\Domain\Imports\ImportService;
use App\Domain\Surveys\Normalizer;
use App\Models\QualityIssue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Exportaciones reales de Microsoft Forms (titulados) y Google Forms (empleadores):
 * títulos cortados, encabezados repetidos, separador final y comas dentro de las opciones.
 */
class FormsExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('umss_testing', DB::connection()->getDatabaseName());
        Storage::fake('local');
        Sanctum::actingAs(User::factory()->create(['is_admin' => true, 'can_view_contacts' => true]), ['admin']);
    }

    public function test_selections_are_split_outside_parentheses_and_without_trailing_separator(): void
    {
        $this->assertSame(['Técnico (desarrollo, redes)', 'Analista (sistemas, datos)', 'Otro'], ImportService::splitSelections('Técnico (desarrollo, redes), Analista (sistemas, datos), Otro', ', '));
        $this->assertSame(['Base de Datos', 'Redes', 'T.I.S.'], ImportService::splitSelections('Base de Datos;Redes;T.I.S.;', ';'));
    }

    public function test_years_written_as_text_are_converted_and_traced(): void
    {
        $normalizer = new Normalizer;
        foreach (['2 años' => 2, 'Dos años' => 2, '2 anios' => 2, '1 año' => 1, '15' => 15] as $text => $years) {
            $answer = $normalizer->field(['id' => 'T12', 'type' => 'number'], $text);
            $this->assertSame(['respondida', (float) $years], [$answer['state'], $answer['value']], $text);
        }
        $this->assertContains('years_text_to_number', $normalizer->field(['id' => 'T12', 'type' => 'number'], 'Dos años')['provenance']['rule_codes']);
        foreach (['Más de 10 años', 'n/a', 'Gjvu'] as $text) {
            $this->assertSame('invalida', $normalizer->field(['id' => 'T12', 'type' => 'number'], $text)['state'], $text);
        }
    }

    public function test_microsoft_forms_headers_are_recognized_and_its_multiple_choice_cells_are_valid(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Forms'])->assertCreated()->json('data.id');
        $t03 = 'Posterior a sus estudios de pregrado en Ingeniería en Sistemas, ¿Ha realizado o se encuentra realizando algún programa de formación complementaria? (programas de posgrado, diplomados, doble titulación';
        $t11 = '¿CUAL ES SU OPINIÓN PERSONAL RESPECTO AL POSGRADO DE LA FCyT?.¿Considera que existen programas de formación de posgrado ofertados en la Dirección de Posgrado de la FCyT que son afines a las áreas de e';
        $t27 = 'Indique 5 asignaturas cursadas en la Carrera que considera que le brindaron una ventaja competitiva al momento de buscar trabajo o desenvolverse profesionalmente.';
        $t29 = 'Indique 5 asignaturas cursadas en la Carrera que no le resultaron de mucha utilidad en su vida profesional.';
        $headers = ['Id', $t03, 'Puntos: Género:', $t11, $t27, 'Otra asignatura:', $t29, 'Otra asignatura:1'];
        $csv = implode(',', array_map(fn ($h) => '"'.str_replace('"', '""', $h).'"', $headers))."\n"
            .'1,Sí,,De acuerdo,"Base de Datos;Redes de Computadora;",Ninguna,"Telefonía IP;",-'."\n";
        $import = $this->postJson('/api/v1/imports', ['dataset_id' => $dataset, 'file' => UploadedFile::fake()->createWithContent('forms.csv', $csv), 'csv_delimiter' => ','])->assertCreated()->json('data');
        $sheet = $import['sheets'][0]['id'];
        $columns = $this->getJson("/api/v1/imports/{$import['id']}/sheets/$sheet/assessment?survey_type=titulados&header_row=1")->assertOk()->json('data.columns');

        $this->assertSame([[], ['T03'], [], ['T11'], ['T27'], ['T28'], ['T29'], ['T30']], array_column($columns, 'field_candidates'));

        $mapping = array_map(fn ($c) => $c['field_candidates'] ? ['column_index' => $c['column_index'], 'role' => 'field', 'field_id' => $c['field_candidates'][0]] : ['column_index' => $c['column_index'], 'role' => 'ignore'], $columns);
        $rules = [['field_id' => 'T27', 'representation' => 'delimited_cell', 'column_index' => 4, 'delimiter' => ';'], ['field_id' => 'T29', 'representation' => 'delimited_cell', 'column_index' => 6, 'delimiter' => ';']];
        $this->putJson("/api/v1/imports/{$import['id']}/sheets/$sheet", ['expected_configuration_revision' => 1, 'selected' => true, 'survey_type' => 'titulados', 'dictionary_version' => config('surveys.dictionary_version'), 'header_row' => 1, 'data_region' => ['first_data_row' => 2, 'last_data_row' => null, 'first_column_index' => 0, 'last_column_index' => 7], 'columns' => $mapping, 'multiselect_rules' => $rules])->assertOk();
        $this->postJson("/api/v1/imports/{$import['id']}/validate", ['expected_configuration_revision' => 2])->assertOk();

        // Las celdas «A;B;» son válidas y T11 no depende de T08.
        $this->assertSame(0, QualityIssue::where('import_id', $import['id'])->whereIn('code', ['invalid_value', 'skip_violation'])->count());
    }
}
