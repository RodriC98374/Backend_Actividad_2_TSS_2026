<?php

namespace App\Http\Controllers;

use App\Domain\Catalog\Catalog;
use App\Domain\Surveys\Normalizer;
use App\Domain\Surveys\ResponseWriter;
use App\Models\Dataset;
use App\Models\DirectSubmission;
use App\Models\FormInvitation;
use App\Support\Api;
use App\Support\ApiProblem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CaptureController extends Controller
{
    /** Los de empleadores son provisionales hasta revisar la encuesta oficial. */
    private const REQUIRED_FIELDS = [
        'titulados' => ['X01', 'X03', 'X05', 'X06', 'X07'],
        'empleadores' => ['E01', 'E02', 'E03', 'E04'],
    ];

    public function invite(Request $r, Dataset $dataset)
    {
        $v = $r->validate(['expires_in_hours' => 'sometimes|integer|min:1|max:720', 'survey_type' => 'sometimes|in:titulados,empleadores', 'max_responses' => 'sometimes|integer|min:2|max:1000']);
        $token = bin2hex(random_bytes(32));
        $i = DB::transaction(function () use ($r, $dataset, $v, $token) {
            $d = Dataset::lockForUpdate()->findOrFail($dataset->id);
            if ($d->status !== 'active') {
                throw new ApiProblem('dataset_closed', 'El estudio no está activo.', 409);
            }

            return FormInvitation::create(['dataset_id' => $d->id, 'created_by' => $r->user()->id, 'survey_type' => $v['survey_type'] ?? 'titulados', 'dictionary_version' => config('surveys.dictionary_version'), 'questionnaire_version' => config('surveys.questionnaire_version'), 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours($v['expires_in_hours'] ?? 48), 'max_responses' => $v['max_responses'] ?? null]);
        });

        return Api::data(['invitation' => $i, 'token' => $token], 201);
    }

    /** Enlaces compartidos recientes; el token no se puede recuperar. */
    public function index(Dataset $dataset)
    {
        $invitations = FormInvitation::where('dataset_id', $dataset->id)->whereNotNull('max_responses')->latest()->limit(50)->get();
        $counts = DirectSubmission::whereIn('form_invitation_id', $invitations->pluck('id'))->selectRaw('form_invitation_id, count(*) as total')->groupBy('form_invitation_id')->pluck('total', 'form_invitation_id');

        return Api::data($invitations->map(fn ($i) => $i->toArray() + ['responses_count' => (int) ($counts[$i->id] ?? 0)])->all());
    }

    public function revoke(FormInvitation $invitation)
    {
        DB::transaction(function () use ($invitation) {
            $i = FormInvitation::lockForUpdate()->findOrFail($invitation->id);
            $i->update(['revoked_at' => now()]);
        });

        return response()->noContent();
    }

    public function schema(Request $r, Catalog $catalog)
    {
        $i = $r->attributes->get('invitation');

        $shared = $i->max_responses !== null;
        $full = $shared && DirectSubmission::where('form_invitation_id', $i->id)->count() >= $i->max_responses;

        return Api::data(['shared' => $shared, 'full' => $full, 'survey_type' => $i->survey_type, 'dictionary_version' => $i->dictionary_version, 'questionnaire_version' => $i->questionnaire_version, 'used' => $i->used_at !== null, 'fields' => array_map($catalog->publicField(...), $catalog->fields($i->survey_type, $i->dictionary_version)), 'required_fields' => self::REQUIRED_FIELDS[$i->survey_type], 'provisional' => true]);
    }

    public function submit(Request $r, Catalog $catalog, Normalizer $normalizer, ResponseWriter $writer)
    {
        $v = $r->validate(['consent' => 'required|accepted', 'answers' => 'required|array|min:1|max:100', 'answers.*' => 'nullable']);
        $hash = hash('sha256', Api::canonical($v));
        $invitation = $r->attributes->get('invitation');
        // En un enlace compartido la clave distingue personas con respuestas iguales de un reintento.
        $key = $invitation->max_responses === null ? null : $r->validate(['submission_key' => 'required|uuid'])['submission_key'];

        return Api::data(DB::transaction(function () use ($v, $hash, $key, $invitation, $catalog, $normalizer, $writer) {
            $dataset = Dataset::lockForUpdate()->findOrFail($invitation->dataset_id);
            $i = FormInvitation::lockForUpdate()->findOrFail($invitation->id);
            if ($i->revoked_at || $i->expires_at->isPast()) {
                throw new ApiProblem('invalid_capture_access', 'Acceso vencido o revocado.', 401);
            }
            $prior = DirectSubmission::where('form_invitation_id', $i->id)->where('submission_key', $key)->first();
            if ($prior) {
                if ($prior->request_hash !== $hash) {
                    throw new ApiProblem('invitation_already_used', 'Este acceso ya envió otra respuesta.', 409);
                }

                return $prior->publication_result;
            }
            if ($dataset->status !== 'active') {
                throw new ApiProblem('dataset_closed', 'El estudio no está activo.', 409);
            }
            if ($key !== null && DirectSubmission::where('form_invitation_id', $i->id)->count() >= $i->max_responses) {
                throw new ApiProblem('invitation_full', 'Este enlace ya alcanzó su máximo de respuestas.', 409);
            }
            $fields = $catalog->fields($i->survey_type, $i->dictionary_version);
            $ids = array_column($fields, 'id');
            foreach (array_keys($v['answers']) as $id) {
                if (! in_array($id, $ids, true)) {
                    throw new ApiProblem('unknown_field', 'Pregunta desconocida.', 422, ['answers' => [$id]]);
                }
            }
            $answers = [];
            $errors = [];
            foreach ($fields as $f) {
                $a = $normalizer->field($f, $v['answers'][$f['id']] ?? null);
                $answers[$f['id']] = $a;
                if ($a['state'] === 'invalida') {
                    $errors['answers.'.$f['id']] = [$normalizer->outOfRange($f, $v['answers'][$f['id']] ?? null) ? $normalizer->rangeMessage($f['id']) : 'Valor no admitido.'];
                }
            }
            foreach (self::REQUIRED_FIELDS[$i->survey_type] as $id) {
                if ($answers[$id]['state'] !== 'respondida') {
                    $errors['answers.'.$id] = ['Campo obligatorio.'];
                }
            }
            if ($i->survey_type === 'titulados') {
                if (($answers['X02']['value'] ?? null) !== null && $answers['X02']['value'] < $answers['X01']['value']) {
                    $errors['answers.X02'] = ['La titulación no puede preceder al egreso.'];
                }
                if (in_array($answers['X03']['value'], ['empleado', 'independiente', 'emprendimiento']) && $answers['X04']['state'] !== 'respondida') {
                    $errors['answers.X04'] = ['Indique el sector laboral.'];
                }
                foreach (['T32', 'T33', 'T34'] as $id) {
                    if ($answers[$id]['value'] !== null && $answers['T31']['value'] !== true) {
                        $errors['answers.'.$id] = ['Se requiere consentimiento de contacto en T31.'];
                    }
                }
                foreach ($normalizer->consistency($answers) as [$id, $code, $message]) {
                    $errors['answers.'.$id] ??= [in_array($id, ['T32', 'T33', 'T34'], true) ? 'Se requiere consentimiento de contacto en T31.' : $message];
                }
            }
            if ($errors) {
                throw new ApiProblem('invalid_answers', 'Revise las respuestas.', 422, $errors);
            }
            $submission = DirectSubmission::create(['form_invitation_id' => $i->id, 'submission_key' => $key, 'original_payload' => $v, 'request_hash' => $hash, 'publication_result' => [], 'received_at' => now()]);
            $response = $writer->create(['dataset_id' => $dataset->id, 'source_kind' => 'direct', 'direct_submission_id' => $submission->id, 'survey_type' => $i->survey_type, 'dictionary_version' => $i->dictionary_version, 'included' => true], array_values($normalizer->conditional($answers)));
            $dataset->increment('data_version');
            if ($key === null) {
                $i->update(['used_at' => now()]);
            }
            $result = ['response_id' => $response->id, 'status' => 'published', 'data_version' => $dataset->data_version];
            $submission->update(['publication_result' => $result]);

            return $result;
        }), 201);
    }
}
