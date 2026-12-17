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
        // Lista JSON de Microsoft Forms, con cualquier separador configurado.
        $this->assertSame(['Desarrollo', 'Computo'], ImportService::splitSelections('["Desarrollo","Computo"]', ','));
        $this->assertSame(['Desarrollo'], ImportService::splitSelections('Desarrollo', ','));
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

    public function test_contact_refusals_are_not_errors_and_linkedin_without_scheme_is_accepted(): void
    {
        $normalizer = new Normalizer;
        $linkedin = ['id' => 'T34', 'type' => 'contact'];
        $answer = $normalizer->field($linkedin, 'linkedin.com/in/ana-perez');
        $this->assertSame(['respondida', 'https://linkedin.com/in/ana-perez'], [$answer['state'], $answer['value']]);
        $this->assertContains('url_scheme_added', $answer['provenance']['rule_codes']);
        $this->assertSame('https://bo.linkedin.com/in/ana', $normalizer->field($linkedin, 'bo.linkedin.com/in/ana')['value']);
        foreach (['No tengo', 'N/a', ' N/A', '.', '-', 'Prefiero no responder ', 'No uso', 'ninguno'] as $text) {
            $this->assertSame('sin_respuesta', $normalizer->field($linkedin, $text)['state'], $text);
            $this->assertSame('sin_respuesta', $normalizer->field(['id' => 'T33', 'type' => 'contact'], $text)['state'], $text);
        }
        // Un nombre en lugar del enlace sigue siendo un dato mal escrito; un teléfono no se descarta.
        $this->assertSame('invalida', $normalizer->field($linkedin, 'Ana Pérez')['state']);
        $this->assertSame('respondida', $normalizer->field(['id' => 'T33', 'type' => 'contact'], '71234567')['state']);
    }

    public function test_clipped_pdf_answers_are_completed_only_when_a_single_option_fits(): void
    {
        $normalizer = new Normalizer;
        $size = ['id' => 'E03', 'type' => 'category', 'options' => [['code' => 'mediana', 'label' => 'Mediana (entre 31 a 99 funcionarios)'], ['code' => 'pequena', 'label' => 'Pequeña (entre 11 a 30 funcionarios)']]];
        $level = ['id' => 'E07', 'type' => 'category', 'options' => [['code' => 'licenciatura', 'label' => 'Licenciatura'], ['code' => 'diplomado', 'label' => 'Diplomado'], ['code' => 'maestria', 'label' => 'Maestría']]];
        $scale = ['id' => 'P01', 'type' => 'scale', 'options' => [['code' => 'total', 'label' => 'Totalmente de acuerdo'], ['code' => 'parcial', 'label' => 'Parcialmente de acuerdo']]];
        // Texto cortado al final: es el comienzo de una sola opción.
        $this->assertSame('mediana', $normalizer->recoverClipped($size, 'Mediana (entre 31 a 99 funcionarios'));
        // Letras mezcladas con la celda vecina: una sola opción conserva sus letras en orden.
        $this->assertSame('licenciatura', $normalizer->recoverClipped($level, 'sL dicee lnac oiartguarnaización'));
        // Dos opciones posibles o texto muy corto: no se completa.
        $this->assertNull($normalizer->recoverClipped($scale, 'mente de acuerdo'));
        $this->assertNull($normalizer->recoverClipped($size, 'Med'));
        // En selección múltiple el recorte puede esconder opciones enteras.
        $this->assertNull($normalizer->recoverClipped(['id' => 'E09', 'type' => 'multiselect', 'options' => $size['options']], ['Mediana (entre 31']));
    }

    public function test_free_text_is_trimmed_and_google_forms_email_column_is_recognized(): void
    {
        $this->assertSame('Comteco', (new Normalizer)->field(['id' => 'E01', 'type' => 'text'], 'Comteco ')['value']);
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Google'])->assertCreated()->json('data.id');
        $import = $this->postJson('/api/v1/imports', ['dataset_id' => $dataset, 'file' => UploadedFile::fake()->createWithContent('g.csv', "Marca temporal,Dirección de correo electrónico\n10/1/2026 18:18:11,a@b.co\n"), 'csv_delimiter' => ','])->assertCreated()->json('data');
        $columns = $this->getJson("/api/v1/imports/{$import['id']}/sheets/{$import['sheets'][0]['id']}/assessment?survey_type=empleadores&header_row=1")->assertOk()->json('data.columns');
        $this->assertSame([[], ['E00']], array_column($columns, 'field_candidates'));
    }
}
