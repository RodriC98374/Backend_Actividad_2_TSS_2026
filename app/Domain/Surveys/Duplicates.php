<?php

namespace App\Domain\Surveys;

use App\Models\ContactDetail;
use App\Models\ResponseAnswer;
use App\Models\SurveyImport;
use App\Models\SurveyResponse;

/**
 * Posibles respuestas repetidas de una misma persona dentro de un estudio,
 * por ejemplo si respondió el formulario y además figura en un Excel.
 * Solo avisa: nunca excluye respuestas por su cuenta.
 */
class Duplicates
{
    // Con pocas preguntas respondidas, dos personas distintas pueden coincidir por azar.
    public const MIN_IDENTICAL_ANSWERS = 8;

    public function groups(string $datasetId, string $survey): array
    {
        $responses = SurveyResponse::where('survey_responses.dataset_id', $datasetId)->where('survey_responses.survey_type', $survey)->where('survey_responses.included', true)
            ->leftJoin('raw_rows', 'raw_rows.id', '=', 'survey_responses.raw_row_id')
            ->leftJoin('import_sheets', 'import_sheets.id', '=', 'raw_rows.import_sheet_id')
            ->leftJoin('imports', 'imports.id', '=', 'import_sheets.import_id')
            ->select('survey_responses.id', 'survey_responses.source_kind', 'survey_responses.response_revision', 'survey_responses.created_at', 'raw_rows.row_number', 'imports.original_name')
            ->orderBy('survey_responses.created_at')->get()->keyBy('id');
        if ($responses->count() < 2) {
            return [];
        }
        $ids = $responses->keys()->all();
        $keys = [];
        foreach (ContactDetail::whereIn('response_id', $ids)->get() as $contact) {
            $email = mb_strtolower(trim((string) $contact->email));
            if ($email !== '') {
                $keys['email:'.$email][] = $contact->response_id;
            }
            $phone = preg_replace('/\D+/', '', (string) $contact->phone);
            if (strlen($phone) >= 7) {
                $keys['phone:'.substr($phone, -8)][] = $contact->response_id;
            }
        }
        $answers = [];
        foreach (ResponseAnswer::whereIn('response_id', $ids)->where('state', 'respondida')->whereNotIn('field_id', array_keys(ResponseWriter::CONTACT_FIELDS))->orderBy('field_id')->cursor() as $answer) {
            $answers[$answer->response_id][$answer->field_id] = json_encode($answer->value);
        }
        foreach ($answers as $id => $fields) {
            if ($signature = self::signature($fields)) {
                $keys['answers:'.$signature][] = $id;
            }
        }
        $groups = [];
        foreach ($keys as $key => $members) {
            $members = array_values(array_unique($members));
            if (count($members) < 2) {
                continue;
            }
            sort($members);
            $signature = implode(',', $members);
            $reason = ['email' => 'same_email', 'phone' => 'same_phone', 'answers' => 'identical_answers'][strstr($key, ':', true)];
            if (isset($groups[$signature])) {
                $groups[$signature]['reasons'][] = $reason;

                continue;
            }
            $groups[$signature] = ['reasons' => [$reason], 'responses' => array_map(fn ($id) => [
                'id' => $id,
                'source_kind' => $responses[$id]->source_kind,
                'source_name' => $responses[$id]->original_name,
                'source_row_number' => $responses[$id]->row_number,
                'response_revision' => $responses[$id]->response_revision,
                'created_at' => $responses[$id]->created_at?->toJSON(),
            ], $members)];
        }
        foreach ($groups as &$group) {
            $group['reasons'] = array_values(array_unique($group['reasons']));
        }

        return array_values($groups);
    }

    /** Huella de las respuestas (sin contactos); null si hay muy pocas para distinguir personas. */
    public static function signature(array $fields): ?string
    {
        if (count($fields) < self::MIN_IDENTICAL_ANSWERS) {
            return null;
        }
        ksort($fields);

        return hash('sha256', json_encode($fields));
    }

    /**
     * Filas de un archivo por incorporar cuyas respuestas ya están en el estudio.
     * Detecta, por ejemplo, el mismo formulario subido otra vez como CSV.
     *
     * @param  iterable<array>  $rows  prepared_fields de las filas que se incorporarían
     * @return array{rows:int, imports:list<array{id:string, original_name:string, rows:int}>}
     */
    public function overlap(string $datasetId, string $survey, iterable $rows): array
    {
        $sources = SurveyResponse::where('survey_responses.dataset_id', $datasetId)->where('survey_responses.survey_type', $survey)->where('survey_responses.included', true)
            ->join('raw_rows', 'raw_rows.id', '=', 'survey_responses.raw_row_id')
            ->join('import_sheets', 'import_sheets.id', '=', 'raw_rows.import_sheet_id')
            ->join('imports', 'imports.id', '=', 'import_sheets.import_id')
            ->pluck('imports.id as source_import_id', 'survey_responses.id as source_response_id');
        $names = [];
        $known = [];
        if ($sources->isNotEmpty()) {
            $answers = [];
            foreach (ResponseAnswer::whereIn('response_id', $sources->keys())->where('state', 'respondida')->whereNotIn('field_id', array_keys(ResponseWriter::CONTACT_FIELDS))->cursor() as $answer) {
                $answers[$answer->response_id][$answer->field_id] = json_encode($answer->value);
            }
            foreach ($answers as $id => $fields) {
                if ($signature = self::signature($fields)) {
                    $known[$signature] = $sources[$id];
                }
            }
        }
        $matches = [];
        foreach ($rows as $prepared) {
            $fields = [];
            foreach ($prepared as $answer) {
                if (($answer['state'] ?? null) === 'respondida' && ! isset(ResponseWriter::CONTACT_FIELDS[$answer['field_id']])) {
                    $fields[$answer['field_id']] = json_encode($answer['value']);
                }
            }
            $signature = self::signature($fields);
            if ($signature && isset($known[$signature])) {
                $matches[$known[$signature]] = ($matches[$known[$signature]] ?? 0) + 1;
            }
        }
        if ($matches) {
            $names = SurveyImport::whereIn('id', array_keys($matches))->pluck('original_name', 'id');
        }

        return [
            'rows' => array_sum($matches),
            'imports' => array_map(fn ($id) => ['id' => $id, 'original_name' => $names[$id] ?? '', 'rows' => $matches[$id]], array_keys($matches)),
        ];
    }
}
