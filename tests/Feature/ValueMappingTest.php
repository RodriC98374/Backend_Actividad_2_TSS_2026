<?php

namespace Tests\Feature;

use App\Models\ResponseAnswer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ValueMappingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('umss_testing', DB::connection()->getDatabaseName());
        Storage::fake('local');
        Sanctum::actingAs(User::factory()->create(['is_admin' => true, 'can_view_contacts' => true]), ['admin']);
    }

    private function validated(string $dataset, string $name): array
    {
        $file = UploadedFile::fake()->createWithContent($name, "T14,T03\nTrabajo,Sí.\nTrabajo,Sí\nNo trabajo,No\n");
        $import = $this->postJson('/api/v1/imports', ['dataset_id' => $dataset, 'file' => $file, 'csv_delimiter' => ','])->assertCreated()->json('data');
        $this->putJson('/api/v1/imports/'.$import['id'].'/sheets/'.$import['sheets'][0]['id'], ['expected_configuration_revision' => 1, 'selected' => true, 'survey_type' => 'titulados', 'dictionary_version' => config('surveys.dictionary_version'), 'header_row' => 1, 'data_region' => ['first_data_row' => 2, 'last_data_row' => null, 'first_column_index' => 0, 'last_column_index' => 1], 'columns' => [['column_index' => 0, 'role' => 'field', 'field_id' => 'T14'], ['column_index' => 1, 'role' => 'field', 'field_id' => 'T03']], 'multiselect_rules' => []])->assertOk();
        $this->postJson('/api/v1/imports/'.$import['id'].'/validate', ['expected_configuration_revision' => 2])->assertOk();

        return $import;
    }

    public function test_unrecognized_answers_are_listed_assigned_applied_and_suggested_for_the_next_file(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Asignación'])->assertCreated()->json('data.id');
        $import = $this->validated($dataset, 'primero.csv');
        $url = '/api/v1/imports/'.$import['id'];

        $pending = $this->getJson("$url/value-mappings")->assertOk()->assertJsonPath('data.is_current', true)->json('data.pending');
        $this->assertSame([['T03', 'Sí.', 1], ['T14', 'Trabajo', 2], ['T14', 'No trabajo', 1]], array_map(fn ($p) => [$p['field_id'], $p['value'], $p['occurrences']], $pending));
        $this->assertNull($pending[0]['suggested_option_code']);

        $this->putJson("$url/value-mappings", ['expected_configuration_revision' => 2, 'mappings' => [['survey_type' => 'titulados', 'field_id' => 'T14', 'value' => 'Trabajo', 'option_code' => 'otro']]])->assertUnprocessable();
        $codes = array_column($pending[1]['options'], 'code');
        $mappings = [
            ['survey_type' => 'titulados', 'field_id' => 'T14', 'value' => 'trabajo', 'option_code' => $codes[0]],
            ['survey_type' => 'titulados', 'field_id' => 'T03', 'value' => 'Sí.', 'option_code' => 'si'],
        ];
        $this->putJson("$url/value-mappings", ['expected_configuration_revision' => 2, 'mappings' => $mappings])->assertOk()->assertJsonPath('data.assigned', 2)->assertJsonPath('data.configuration_revision', 3);
        $this->getJson("$url/value-mappings")->assertOk()->assertJsonPath('data.is_current', false);
        $run = $this->postJson("$url/validate", ['expected_configuration_revision' => 3])->assertOk()->json('data.id');
        $this->getJson("$url/value-mappings")->assertOk()->assertJsonCount(1, 'data.pending')->assertJsonPath('data.pending.0.value', 'No trabajo')->assertJsonCount(2, 'data.assigned');
        $this->postJson("$url/commit", ['configuration_revision' => 3, 'validation_run_id' => $run, 'policy' => ['mode' => 'append']], ['Idempotency-Key' => '0b6f3a52-6a1c-4f8e-9d2a-3c1e5b7d9f01'])->assertOk();

        $working = ResponseAnswer::where('field_id', 'T14')->where('state', 'respondida')->get();
        $this->assertCount(2, $working);
        $this->assertContains('value_mapping', $working[0]->provenance['rule_codes']);
        $this->assertSame(2, ResponseAnswer::where('field_id', 'T03')->where('state', 'respondida')->whereRaw("value::text = 'true'")->count());

        // El siguiente archivo recibe la asignación como sugerencia; no se aplica sin confirmar.
        $next = $this->validated($dataset, 'segundo.csv');
        $pending = $this->getJson('/api/v1/imports/'.$next['id'].'/value-mappings')->assertOk()->json('data.pending');
        $this->assertSame([$codes[0], 'si'], [collect($pending)->firstWhere('value', 'Trabajo')['suggested_option_code'], collect($pending)->firstWhere('value', 'Sí.')['suggested_option_code']]);
    }
}
