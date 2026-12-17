<?php

namespace Tests\Feature;

use App\Domain\Surveys\ResponseWriter;
use App\Models\Dataset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private function respond(string $dataset, string $source, array $answers, bool $included = true): string
    {
        $fields = [];
        foreach ($answers as $id => $value) {
            $fields[] = ['field_id' => $id, 'state' => 'respondida', 'value' => $value, 'provenance' => []];
        }

        return app(ResponseWriter::class)->create(['dataset_id' => $dataset, 'source_kind' => $source, 'survey_type' => 'titulados', 'dictionary_version' => config('surveys.dictionary_version'), 'included' => $included], $fields)->id;
    }

    public function test_same_person_from_file_and_form_is_flagged_without_exposing_contacts_or_excluding(): void
    {
        $this->assertSame('umss_testing', DB::connection()->getDatabaseName());
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]), ['admin']);
        // Esta prueba solo evalúa la agrupación; el origen completo (fila o envío) ya se prueba en otros casos.
        // La restricción se elimina dentro de la transacción de la prueba y vuelve al revertirla.
        DB::statement('ALTER TABLE survey_responses DROP CONSTRAINT response_origin');
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Repetidos'])->assertCreated()->json('data.id');
        $full = ['T01' => 'a', 'T02' => 'b', 'T03' => true, 'T08' => false, 'T12' => 'c', 'T14' => 'organizacion', 'T21' => 'd', 'T23' => 'de_acuerdo'];
        $file = $this->respond($dataset, 'import', ['T32' => ' Ana@Correo.com', 'T03' => true]);
        $form = $this->respond($dataset, 'direct', ['T32' => 'ana@correo.com ', 'T03' => false]);
        $twinA = $this->respond($dataset, 'import', $full);
        $twinB = $this->respond($dataset, 'direct', $full);
        $this->respond($dataset, 'import', ['T03' => true]);
        $this->respond($dataset, 'import', ['T03' => true]);
        $this->respond($dataset, 'direct', ['T32' => 'ana@correo.com'], included: false);

        $groups = $this->getJson("/api/v1/datasets/$dataset/duplicates?survey_type=titulados")->assertOk()->json('data.groups');
        $this->assertCount(2, $groups);
        $byReason = collect($groups)->keyBy(fn ($g) => $g['reasons'][0]);
        $this->assertEqualsCanonicalizing([$file, $form], array_column($byReason['same_email']['responses'], 'id'));
        $this->assertEqualsCanonicalizing([$twinA, $twinB], array_column($byReason['identical_answers']['responses'], 'id'));
        $this->assertStringNotContainsString('correo.com', json_encode($groups));
        $this->assertSame(6, \App\Models\SurveyResponse::where('dataset_id', $dataset)->where('included', true)->count());
        $this->getJson("/api/v1/datasets/$dataset/duplicates")->assertUnprocessable();
    }

    public function test_statistics_can_be_limited_to_file_or_form_answers(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]), ['admin']);
        DB::statement('ALTER TABLE survey_responses DROP CONSTRAINT response_origin');
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Origen'])->assertCreated()->json('data.id');
        $this->respond($dataset, 'import', ['T03' => true]);
        $this->respond($dataset, 'import', ['T03' => false]);
        $this->respond($dataset, 'direct', ['T03' => true]);
        $url = "/api/v1/datasets/$dataset/analytics/distribution?survey_type=titulados&field_id=T03&filters=";
        $this->getJson($url.urlencode('[]'))->assertOk()->assertJsonPath('data.denominator', 3);
        $this->getJson($url.urlencode('[{"field_id":"origen","operator":"eq","value":"import"}]'))->assertOk()->assertJsonPath('data.denominator', 2);
        $this->getJson($url.urlencode('[{"field_id":"origen","operator":"eq","value":"direct"}]'))->assertOk()->assertJsonPath('data.denominator', 1);
        $this->getJson($url.urlencode('[{"field_id":"origen","operator":"eq","value":"otro"}]'))->assertUnprocessable();
    }
}
