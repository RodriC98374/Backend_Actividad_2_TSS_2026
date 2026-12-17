<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Las recomendaciones y metas por indicador se guardan por estudio y las comparte el equipo. */
class IndicatorReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('umss_testing', DB::connection()->getDatabaseName());
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]), ['admin']);
    }

    public function test_note_and_target_are_saved_per_study_and_updated_separately(): void
    {
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Estudio'])->assertCreated()->json('data.id');
        $other = $this->postJson('/api/v1/datasets', ['name' => 'Otro'])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/datasets/$dataset/indicator-reviews/I3.3", ['note' => 'Ampliar convenios', 'target' => 70])->assertOk()->assertJsonPath('data.target', 70);
        // Cambiar solo la meta conserva la recomendación.
        $this->putJson("/api/v1/datasets/$dataset/indicator-reviews/I3.3", ['target' => 75.5])->assertOk();
        $this->putJson("/api/v1/datasets/$dataset/indicator-reviews/I3.13", ['note' => 'Revisar electivas'])->assertOk();

        $rows = $this->getJson("/api/v1/datasets/$dataset/indicator-reviews")->assertOk()->json('data');
        $this->assertSame([['I3.13', 'Revisar electivas', null], ['I3.3', 'Ampliar convenios', 75.5]], array_map(fn ($r) => [$r['indicator_code'], $r['note'], $r['target']], $rows));
        $this->getJson("/api/v1/datasets/$other/indicator-reviews")->assertOk()->assertJsonCount(0, 'data');

        $this->putJson("/api/v1/datasets/$dataset/indicator-reviews/I3.3", ['target' => 120])->assertUnprocessable();
        $this->putJson("/api/v1/datasets/$dataset/indicator-reviews/cualquiera", ['note' => 'x'])->assertNotFound();
    }
}
