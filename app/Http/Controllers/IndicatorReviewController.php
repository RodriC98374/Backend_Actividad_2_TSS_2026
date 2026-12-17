<?php

namespace App\Http\Controllers;

use App\Models\Dataset;
use App\Models\IndicatorReview;
use App\Support\Api;
use Illuminate\Http\Request;

/** Recomendación y meta del equipo para cada indicador de un estudio; las ve todo el equipo y salen en el informe. */
class IndicatorReviewController extends Controller
{
    public function index(Dataset $dataset)
    {
        return Api::data(IndicatorReview::where('dataset_id', $dataset->id)->orderBy('indicator_code')->get(['indicator_code', 'note', 'target', 'updated_by', 'updated_at']));
    }

    public function update(Request $r, Dataset $dataset, string $code)
    {
        abort_unless(preg_match('/^I\d{1,2}\.\d{1,2}$/', $code), 404);
        $v = $r->validate(['note' => 'sometimes|nullable|string|max:3000', 'target' => 'sometimes|nullable|numeric|min:0|max:100']);
        $review = IndicatorReview::firstOrNew(['dataset_id' => $dataset->id, 'indicator_code' => $code]);
        $review->fill($v + ['updated_by' => $r->user()->id])->save();

        return Api::data($review->only(['indicator_code', 'note', 'target', 'updated_by', 'updated_at']));
    }
}
