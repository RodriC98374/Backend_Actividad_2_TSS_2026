<?php

namespace Tests\Feature;

use App\Domain\Surveys\TextCategories;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Respuestas escritas de empleadores (E10-E12) y «otro rubro» (T37) clasificadas en categorías revisables. */
class TextCategoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_keywords_classify_answers_into_one_or_more_categories(): void
    {
        $this->assertSame(['ia', 'ciberseguridad'], TextCategories::classify('E10', 'IA, CIBERSEGURIDAD'));
        $this->assertSame(['ia', 'datos', 'nube'], TextCategories::classify('E10', 'Ciencia de datos, inteligencia artificial y computación en la nube'));
        $this->assertSame(['sin_clasificar'], TextCategories::classify('E10', 'll'));
        // «ia» solo como palabra: no aparece dentro de «experiencia».
        $this->assertSame(['sin_clasificar'], TextCategories::classify('E10', 'experiencia'));
        $this->assertSame(['equipo', 'comunicacion'], TextCategories::classify('E12', 'Buena comunicación, trabajo en equipo'));
        $this->assertSame(['publico'], TextCategories::classify('T37', 'GOBIERNO MUNICIPAL'));
    }

    public function test_classified_answers_are_charted_and_listed_for_review(): void
    {
        $this->assertSame('umss_testing', DB::connection()->getDatabaseName());
        Storage::fake('local');
        Sanctum::actingAs(User::factory()->create(['is_admin' => true, 'can_import_files' => true]), ['admin']);
        $dataset = $this->postJson('/api/v1/datasets', ['name' => 'Textos'])->assertCreated()->json('data.id');
        $csv = "Contrataron,Areas\nSí,\"IA, ciberseguridad\"\nNo,Inteligencia artificial\nSí,ll\n";
        $file = UploadedFile::fake()->createWithContent('textos.csv', $csv);
        $import = $this->postJson('/api/v1/imports', ['dataset_id' => $dataset, 'file' => $file, 'csv_delimiter' => ','])->assertCreated()->json('data');
        $columns = [['column_index' => 0, 'role' => 'field', 'field_id' => 'E05'], ['column_index' => 1, 'role' => 'field', 'field_id' => 'E10']];
        $this->putJson('/api/v1/imports/'.$import['id'].'/sheets/'.$import['sheets'][0]['id'], ['expected_configuration_revision' => 1, 'selected' => true, 'survey_type' => 'empleadores', 'dictionary_version' => config('surveys.dictionary_version'), 'header_row' => 1, 'data_region' => ['first_data_row' => 2, 'last_data_row' => null, 'first_column_index' => 0, 'last_column_index' => 1], 'columns' => $columns, 'multiselect_rules' => []])->assertOk();
        $run = $this->postJson('/api/v1/imports/'.$import['id'].'/validate', ['expected_configuration_revision' => 2])->assertOk()->json('data.id');
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/imports/'.$import['id'].'/commit', ['configuration_revision' => 2, 'validation_run_id' => $run, 'policy' => ['mode' => 'append']])->assertOk();

        $result = $this->getJson("/api/v1/datasets/$dataset/analytics/distribution?survey_type=empleadores&field_id=E10")->assertOk()->json('data');
        $counts = array_column($result['items'], 'count', 'code');
        $this->assertSame([3, 2, 1, 1, true], [$result['denominator'], $counts['ia'], $counts['ciberseguridad'], $counts['sin_clasificar'], $result['multiple_selection']]);
        $overview = $this->getJson("/api/v1/datasets/$dataset/analytics/overview?survey_type=empleadores")->assertOk()->json('data.results');
        $this->assertContains('E10', array_map(fn ($r) => $r['field']['id'], $overview));

        $list = $this->getJson("/api/v1/datasets/$dataset/text-answers?survey_type=empleadores&field_id=E10")->assertOk()->json('data.answers');
        $this->assertCount(3, $list);
        $this->assertContains(['sin_clasificar'], array_column($list, 'categories'));
        $this->getJson("/api/v1/datasets/$dataset/text-answers?survey_type=empleadores&field_id=E05")->assertUnprocessable();
    }
}
