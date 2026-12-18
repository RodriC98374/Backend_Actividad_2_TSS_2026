<?php

namespace App\Http\Controllers;

use App\Models\Dataset;
use App\Models\SurveyResponse;
use App\Support\Api;
use App\Support\ApiProblem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DatasetController extends Controller
{
    public function index(Request $request)
    {
        return Api::page(Dataset::orderByDesc('created_at'), $request);
    }

    public function show(Dataset $dataset)
    {
        return Api::data($dataset);
    }

    public function summary(Dataset $dataset)
    {
        return Api::data(DB::transaction(function () use ($dataset) {
            $d = Dataset::sharedLock()->findOrFail($dataset->id);
            $counts = SurveyResponse::where('dataset_id', $d->id)->selectRaw('survey_type, source_kind, included, count(*) as count')->groupBy('survey_type', 'source_kind', 'included')->get();

            return ['dataset_id' => $d->id, 'data_version' => $d->data_version, 'counts' => $counts];
        }));
    }

    public function store(Request $request)
    {
        $v = $request->validate(['name' => 'required|string|max:255', 'description' => 'nullable|string|max:5000', 'reference_period' => 'nullable|string|max:255']);

        return Api::data(Dataset::create($v + ['created_by' => $request->user()->id])->fresh(), 201);
    }

    /**
     * Elimina un estudio que no tiene respuestas (ni importadas ni del formulario): pruebas o estudios creados por error.
     * Con respuestas no se permite: son evidencia. Se borran sus archivos subidos, invitaciones y metas.
     */
    public function destroy(Request $request, Dataset $dataset)
    {
        $v = $request->validate(['confirm_name' => 'required|string']);
        if ($v['confirm_name'] !== $dataset->name) {
            throw new ApiProblem('confirmation_mismatch', 'Escriba el nombre exacto del estudio para eliminarlo.', 422);
        }
        $files = DB::transaction(function () use ($dataset) {
            $d = Dataset::lockForUpdate()->findOrFail($dataset->id);
            $invitations = DB::table('form_invitations')->where('dataset_id', $d->id)->pluck('id');
            if (SurveyResponse::where('dataset_id', $d->id)->exists() || DB::table('direct_submissions')->whereIn('form_invitation_id', $invitations)->exists()) {
                throw new ApiProblem('dataset_has_responses', 'El estudio tiene respuestas: no se puede eliminar porque son evidencia.', 409);
            }
            $imports = DB::table('imports')->where('dataset_id', $d->id)->get(['id', 'storage_disk', 'storage_path']);
            $importIds = $imports->pluck('id');
            $sheets = DB::table('import_sheets')->whereIn('import_id', $importIds)->pluck('id');
            $runs = DB::table('validation_runs')->whereIn('import_id', $importIds)->pluck('id');
            $exports = DB::table('exports')->where('dataset_id', $d->id)->get(['storage_path']);
            DB::table('quality_issues')->whereIn('import_id', $importIds)->delete();
            DB::table('prepared_rows')->whereIn('validation_run_id', $runs)->delete();
            DB::table('row_decisions')->whereIn('import_id', $importIds)->delete();
            DB::table('import_commit_requests')->whereIn('import_id', $importIds)->delete();
            DB::table('validation_runs')->whereIn('id', $runs)->delete();
            DB::table('raw_rows')->whereIn('import_sheet_id', $sheets)->delete();
            DB::table('import_sheets')->whereIn('id', $sheets)->delete();
            DB::table('imports')->whereIn('id', $importIds)->delete();
            DB::table('form_invitations')->whereIn('id', $invitations)->delete();
            DB::table('dataset_schema_bindings')->where('dataset_id', $d->id)->delete();
            DB::table('exports')->where('dataset_id', $d->id)->delete();
            $d->delete();

            return [$imports, $exports];
        });
        [$imports, $exports] = $files;
        foreach ($imports as $import) {
            Storage::disk($import->storage_disk ?: 'local')->delete($import->storage_path);
        }
        foreach ($exports as $export) {
            if ($export->storage_path) {
                Storage::disk('local')->delete($export->storage_path);
            }
        }
        Log::info('Estudio eliminado', ['dataset_id' => $dataset->id, 'name' => $dataset->name, 'by' => $request->user()->id, 'imports' => $imports->count()]);

        return response()->noContent();
    }
}
