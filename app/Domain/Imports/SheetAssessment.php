<?php

namespace App\Domain\Imports;

use App\Domain\Catalog\Catalog;
use App\Models\ImportSheet;
use App\Models\RawRow;

class SheetAssessment
{
    public function __construct(private Catalog $catalog) {}

    public function assess(ImportSheet $sheet, string $survey, ?int $headerRow): array
    {
        $fields = $this->catalog->fields($survey, $sheet->dictionary_version);
        $candidates = [];
        $scanned = 0;
        foreach (RawRow::where('import_sheet_id', $sheet->id)->orderBy('row_number')->limit(50)->get() as $row) {
            $scanned++;
            $columns = $this->headers($row->original_cells, $fields);
            $nonempty = array_filter($columns, fn ($c) => $c['header'] !== null && trim($c['header']) !== '');
            if (! $nonempty || $row->row_number >= $sheet->row_count) {
                continue;
            }
            $matches = count(array_filter($columns, fn ($c) => count($c['field_candidates']) === 1));
            $text = count(array_filter($row->original_cells, fn ($c) => $c['type'] === 'string' && trim((string) ($c['value'] ?? '')) !== ''));
            $candidates[] = ['row_number' => $row->row_number, 'matched_columns' => $matches, 'nonempty_columns' => count($nonempty), 'text_columns' => $text];
        }
        usort($candidates, fn ($a, $b) => ($b['matched_columns'] <=> $a['matched_columns']) ?: ($b['text_columns'] <=> $a['text_columns']) ?: ($a['row_number'] <=> $b['row_number']));

        $columns = [];
        $profiled = 0;
        $surveySuggestions = [];
        if ($headerRow !== null) {
            $header = RawRow::where('import_sheet_id', $sheet->id)->where('row_number', $headerRow)->firstOrFail();
            foreach (['titulados', 'empleadores'] as $candidateSurvey) {
                $candidateColumns = $this->headers($header->original_cells, $this->catalog->fields($candidateSurvey, $sheet->dictionary_version));
                $surveySuggestions[] = ['survey_type' => $candidateSurvey, 'matched_columns' => count(array_filter($candidateColumns, fn ($c) => count($c['field_candidates']) === 1))];
            }
            $columns = $this->headers($header->original_cells, $fields);
            // CSV rows may have fewer cells than the widest row. Preserve all positions.
            for ($index = count($columns); $index < $sheet->column_count; $index++) {
                $columns[] = ['column_index' => $index, 'header' => null, 'field_candidates' => [], 'requires_multiselect_rule' => false];
            }
            $seen = [];
            foreach ($columns as $index => &$column) {
                $column += ['nonempty_count' => 0, 'empty_count' => 0, 'types' => [], 'distinct_count' => 0, 'distinct_count_is_lower_bound' => false, 'formula_without_cached_value_count' => 0];
                $seen[$index] = [];
                $column['sample_values'] = [];
            }
            unset($column);
            foreach (RawRow::where('import_sheet_id', $sheet->id)->where('row_number', '>', $headerRow)->orderBy('row_number')->cursor() as $row) {
                $profiled++;
                $cells = array_column($row->original_cells, null, 'column_index');
                foreach ($columns as $index => &$column) {
                    $cell = $cells[$column['column_index']] ?? ['type' => 'empty', 'value' => null];
                    $value = $cell['value'];
                    if ($cell['type'] === 'formula' && $value === null) {
                        $column['formula_without_cached_value_count']++;
                    }
                    if ($value === null || (is_string($value) && trim($value) === '')) {
                        $column['empty_count']++;

                        continue;
                    }
                    $column['nonempty_count']++;
                    if (count($column['sample_values']) < 3 && !in_array($value, $column['sample_values'], true)) {
                        $column['sample_values'][] = is_string($value) ? mb_substr($value, 0, 160) : $value;
                    }
                    $type = $cell['type'];
                    $column['types'][$type] = ($column['types'][$type] ?? 0) + 1;
                    $key = hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
                    if (! isset($seen[$index][$key])) {
                        if (count($seen[$index]) < 100) {
                            $seen[$index][$key] = true;
                        } else {
                            $column['distinct_count_is_lower_bound'] = true;
                        }
                    }
                }
                unset($column);
            }
            foreach ($columns as $index => &$column) {
                $column['distinct_count'] = count($seen[$index]);
                $column['types'] = (object) $column['types'];
            }
            unset($column);
        }

        return ['sheet_id' => $sheet->id, 'survey_type' => $survey, 'survey_suggestions' => $surveySuggestions, 'dictionary_version' => $sheet->dictionary_version, 'requires_confirmation' => true, 'header_rows_scanned' => $scanned, 'header_candidates' => array_slice($candidates, 0, 5), 'selected_header_row' => $headerRow, 'profiled_rows' => $profiled, 'columns' => $columns];
    }

    // Títulos más cortos que esto no se comparan por su comienzo: serían ambiguos.
    private const MIN_PREFIX = 60;

    private function headers(array $cells, array $fields): array
    {
        $position = array_flip(array_column($fields, 'id'));
        $headers = array_map(function ($cell) use ($fields) {
            $header = $cell['value'] === null ? null : (string) $cell['value'];
            // A calculated value is never used to infer a question identifier.
            $normalized = $cell['type'] === 'string' ? $this->normalize($header ?? '') : '';
            $matches = $normalized === '' ? [] : $this->candidates($normalized, $fields);

            return ['column_index' => $cell['column_index'], 'header' => $header, 'field_candidates' => $matches];
        }, $cells);
        // Encabezados repetidos («Otra asignatura:», «Otra asignatura:1»): la pregunta que sigue
        // en el cuestionario a la reconocida en la columna anterior.
        $previous = null;
        foreach ($headers as &$h) {
            if (count($h['field_candidates']) > 1 && $previous !== null) {
                $next = array_values(array_filter($h['field_candidates'], fn ($id) => $position[$id] === $position[$previous] + 1));
                if (count($next) === 1) {
                    $h['field_candidates'] = $next;
                }
            }
            if (count($h['field_candidates']) === 1) {
                $previous = $h['field_candidates'][0];
            }
        }
        unset($h);
        $types = array_column($fields, 'type', 'id');

        return array_map(fn ($h) => $h + ['requires_multiselect_rule' => (bool) array_filter($h['field_candidates'], fn ($id) => $types[$id] === 'multiselect')], $headers);
    }

    /**
     * Preguntas que corresponden a un encabezado: nombre exacto o alias; si no hay, el título
     * cortado por la herramienta de formularios (Microsoft Forms corta los títulos largos) o el
     * título sin la nota entre corchetes ni el número que la herramienta agrega a los repetidos.
     */
    private function candidates(string $normalized, array $fields): array
    {
        $exact = [];
        // Google Forms llama «Dirección de correo electrónico» al correo que recoge el formulario.
        $plain = preg_replace('/^direccion de /', '', $normalized);
        foreach ($fields as $field) {
            $names = array_map($this->normalize(...), [$field['id'], $field['name'], $field['label'], ...($field['aliases'] ?? [])]);
            if (in_array($normalized, $names, true) || ($field['type'] === 'contact' && in_array($plain, $names, true))) {
                $exact[] = $field['id'];
            }
        }
        if ($exact) {
            return $exact;
        }
        $loose = [];
        $withoutSuffix = preg_replace('/ \d+$/', '', $normalized);
        foreach ($fields as $field) {
            $label = $this->normalize($field['label']);
            $truncated = strlen($normalized) >= self::MIN_PREFIX && str_starts_with($label, $normalized);
            $bare = $this->normalize(preg_replace('/\[[^\]]*\]/u', '', $field['label']));
            if ($truncated || ($bare !== $label && $bare === $withoutSuffix)) {
                $loose[] = $field['id'];
            }
        }

        return $loose;
    }

    private function normalize(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Catalog::compare($value)));
    }
}
