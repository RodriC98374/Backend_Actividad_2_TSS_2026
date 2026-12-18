<?php

namespace App\Domain\Surveys;

use App\Models\ContactDetail;
use App\Models\RawRow;
use App\Models\ResponseAnswer;
use App\Models\SurveyResponse;

class ResponseWriter
{
    public const CONTACT_FIELDS = ['T32' => 'email', 'T33' => 'phone', 'T34' => 'linkedin', 'E00' => 'email'];

    /** T31: «¿Le interesaría formar parte de la red de contactos?». Un «No» se respeta: sus contactos no se muestran. */
    public const NETWORK_CONSENT = 'T31';

    public static function declinedNetwork(string $responseId): bool
    {
        $answer = ResponseAnswer::where('response_id', $responseId)->where('field_id', self::NETWORK_CONSENT)->first();

        return $answer?->state === 'respondida' && $answer->value === false;
    }

    /** Lo mismo para una fila preparada (antes de incorporarla). */
    public static function declinedNetworkInFields(array $fields): bool
    {
        foreach ($fields as $field) {
            if (($field['field_id'] ?? null) === self::NETWORK_CONSENT) {
                return ($field['state'] ?? null) === 'respondida' && ($field['value'] ?? null) === false;
            }
        }

        return false;
    }

    /** Caller owns the publication transaction and dataset lock. */
    public function create(array $attributes, array $answers): SurveyResponse
    {
        $response = SurveyResponse::create($attributes + ['normalization_version' => Normalizer::VERSION, 'response_revision' => 1]);
        $contacts = [];
        $records = [];
        foreach ($answers as $answer) {
            if (isset(self::CONTACT_FIELDS[$answer['field_id']])) {
                $contacts[self::CONTACT_FIELDS[$answer['field_id']]] = $answer['value'];
                $answer['value'] = null;
            }
            $records[] = ['response_id' => $response->id, 'field_id' => $answer['field_id'], 'state' => $answer['state'], 'value' => $answer['value'] === null ? null : json_encode($answer['value'], JSON_THROW_ON_ERROR), 'provenance' => json_encode($answer['provenance'], JSON_THROW_ON_ERROR)];
        }
        foreach (array_chunk($records, 100) as $chunk) {
            ResponseAnswer::insert($chunk);
        }
        if ($contacts) {
            ContactDetail::create(['response_id' => $response->id] + $contacts);
        }

        return $response;
    }

    public function serialize(SurveyResponse $response): array
    {
        $data = $response->toArray();
        $data['answers'] = ResponseAnswer::where('response_id', $response->id)->orderBy('field_id')->get(['field_id', 'state', 'value', 'provenance'])->toArray();
        // Para ubicar la respuesta en el archivo original (fila y nombre), no solo por su identificador.
        $source = $response->raw_row_id ? RawRow::join('import_sheets', 'import_sheets.id', '=', 'raw_rows.import_sheet_id')->join('imports', 'imports.id', '=', 'import_sheets.import_id')
            ->where('raw_rows.id', $response->raw_row_id)->first(['raw_rows.row_number', 'imports.original_name']) : null;
        $data['source_row_number'] = $source?->row_number;
        $data['source_name'] = $source?->original_name;

        return $data;
    }
}
