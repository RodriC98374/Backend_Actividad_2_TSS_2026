<?php

namespace App\Domain\Surveys;

use App\Domain\Catalog\Catalog;

class Normalizer
{
    public const VERSION = 'normalization-v1';

    // Límites de valores posibles; fuera de ellos la respuesta es inválida (por ejemplo, 80 años de vida profesional).
    public const RANGES = ['T12' => [0, 50], 'T13' => [0, 600]];

    // Pregunta => pregunta de Sí/No que debe ser "Sí" para que corresponda responderla.
    // T11 (opinión sobre el posgrado de la FCyT) la responden todos: no depende de T08.
    public const BOOLEAN_SKIPS = ['T04' => 'T03', 'T05' => 'T03', 'T06' => 'T03', 'T07' => 'T03', 'T09' => 'T08', 'T10' => 'T08', 'T32' => 'T31', 'T33' => 'T31', 'T34' => 'T31'];

    // Preguntas en años que en los formularios de origen se escribieron como texto («2 años», «Dos años»).
    public const YEARS_AS_TEXT = ['T12'];

    private const NUMBER_WORDS = ['cero' => 0, 'un' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11, 'doce' => 12, 'trece' => 13, 'catorce' => 14, 'quince' => 15, 'dieciseis' => 16, 'diecisiete' => 17, 'dieciocho' => 18, 'diecinueve' => 19, 'veinte' => 20];

    // Pregunta => situaciones laborales (T14) en las que corresponde responderla.
    // T35-T47 (trabajo actual) solo para quien trabaja en una organización; T48-T49 para quien no trabaja.
    public const WORK_SKIPS = ['T15' => ['emprendimiento_tiempo_completo'], 'T16' => ['emprendimiento_tiempo_completo'], 'T17' => ['emprendimiento_tiempo_completo'], 'T18' => ['emprendimiento_tiempo_completo'], 'T19' => ['emprendimiento_tiempo_completo'], 'T20' => ['organizacion', 'emprendimiento_tiempo_completo'],
        'T35' => ['organizacion'], 'T36' => ['organizacion'], 'T37' => ['organizacion'], 'T38' => ['organizacion'], 'T39' => ['organizacion'], 'T40' => ['organizacion'], 'T41' => ['organizacion'], 'T42' => ['organizacion'], 'T43' => ['organizacion'], 'T44' => ['organizacion'], 'T45' => ['organizacion'], 'T46' => ['organizacion'], 'T47' => ['organizacion'],
        'T48' => ['sin_trabajo'], 'T49' => ['sin_trabajo']];

    // Tiempo sin empleo (T13): se guarda en meses. Las respuestas que dicen la unidad («6 meses», «1 año») se
    // convierten; un número suelto solo si al importar se eligió para todo el archivo si son meses o años.
    // El cero no necesita unidad. Sin esa elección el número queda «indeterminada» y no cuenta.
    public const MONTHS_FIELDS = ['T13'];

    public const MONTH_BINS = [
        ['code' => 'sin_periodo', 'label' => 'No estuvo sin empleo', 'max' => 0],
        ['code' => '1_3_meses', 'label' => '1 a 3 meses', 'max' => 3],
        ['code' => '4_6_meses', 'label' => '4 a 6 meses', 'max' => 6],
        ['code' => '7_12_meses', 'label' => '7 a 12 meses', 'max' => 12],
        ['code' => '13_24_meses', 'label' => 'Más de 1 hasta 2 años', 'max' => 24],
        ['code' => 'mas_de_24_meses', 'label' => 'Más de 2 años', 'max' => null],
    ];

    /** Unidad elegida al importar para los números sin unidad: ['T13' => 'meses'|'anios']. */
    public array $bareUnits = [];

    public static function monthBin(float $months): string
    {
        foreach (self::MONTH_BINS as $bin) {
            if ($bin['max'] === null || $months <= $bin['max']) {
                return $bin['code'];
            }
        }

        return 'mas_de_24_meses';
    }

    /** Meses de un texto con unidad («6 meses», «1 año», «dos años»); null si no dice la unidad. */
    public static function monthsFromText(string $text): ?float
    {
        $t = Catalog::compare($text);
        if (! preg_match('/^(\d+(?:[.,]\d+)?|[a-z]+)\s*(meses|mes|anos|ano|anios|anio)\.?$/', $t, $m)) {
            return null;
        }
        $n = is_numeric(str_replace(',', '.', $m[1])) ? (float) str_replace(',', '.', $m[1]) : (self::NUMBER_WORDS[$m[1]] ?? null);
        if ($n === null) {
            return null;
        }

        return str_starts_with($m[2], 'mes') ? $n : $n * 12;
    }

    // Preguntas obligatorias según la situación laboral (T14).
    public const WORK_REQUIRED = ['T21' => ['organizacion']];

    public function field(array $field, mixed $original, bool $available = true, array $columns = []): array
    {
        $answer = ['field_id' => $field['id'], 'state' => 'respondida', 'value' => null, 'provenance' => ['column_indices' => $columns, 'rule_codes' => [self::VERSION]]];
        if (! $available) {
            $answer['state'] = 'no_disponible';

            return $answer;
        }

        return $this->interpret($field, $original, $answer);
    }

    private function interpret(array $f, mixed $v, array $answer): array
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            $answer['state'] = 'sin_respuesta';

            return $answer;
        }
        $valid = true;
        $value = null;
        switch ($f['type']) {
            case 'boolean':
                if (is_bool($v)) {
                    $value = $v;
                } elseif (is_string($v) && in_array(Catalog::compare($v), ['si', 'no'], true)) {
                    $value = Catalog::compare($v) === 'si';
                } else {
                    $valid = false;
                }
                break;
            case 'number':
                if (in_array($f['id'], self::MONTHS_FIELDS, true)) {
                    $text = is_scalar($v) && ! is_bool($v) ? trim((string) $v) : '';
                    $months = $text === '' ? null : self::monthsFromText($text);
                    if ($months === null && preg_match('/^\d+(?:[.,]\d+)?$/D', $text)) {
                        $n = (float) str_replace(',', '.', $text);
                        $unit = $this->bareUnits[$f['id']] ?? null;
                        $months = $n == 0 ? 0.0 : ($unit === 'meses' ? $n : ($unit === 'anios' ? $n * 12 : null));
                        if ($months === null) {
                            $answer['state'] = 'indeterminada';
                            $answer['provenance']['rule_codes'][] = 'unit_unknown';

                            return $answer;
                        }
                    }
                    if ($months !== null) {
                        $v = (string) $months;
                        $answer['provenance']['rule_codes'][] = 'unit_months';
                    }
                }
                if (in_array($f['id'], self::YEARS_AS_TEXT, true) && is_string($v) && ($years = $this->yearsFromText($v)) !== null) {
                    $v = $years;
                    $answer['provenance']['rule_codes'][] = 'years_text_to_number';
                }
                if (is_bool($v) || ! is_scalar($v) || ! preg_match('/^\d+(?:\.\d+)?$/D', trim((string) $v))) {
                    $valid = false;
                } else {
                    $value = (float) $v;
                    $valid = is_finite($value) && $value >= 0;
                }
                if ($valid && isset(self::RANGES[$f['id']])) {
                    [$min, $max] = self::RANGES[$f['id']];
                    $valid = $value >= $min && $value <= $max;
                }
                if (in_array($f['id'], ['X01', 'X02']) && $valid) {
                    $valid = floor($value) === $value && $value >= 1900 && $value <= (int) date('Y');
                }
                break;
            case 'category': case 'range': case 'scale':
                $value = $this->option($f, $v);
                $valid = $value !== null;
                break;
            case 'multiselect':
                if (! is_array($v) || ! array_is_list($v) || count($v) === 0) {
                    $valid = false;
                    break;
                }
                $value = [];
                foreach ($v as $item) {
                    $code = $this->option($f, $item);
                    if ($code === null) {
                        $valid = false;
                        break;
                    } $value[] = $code;
                }
                $value = array_values(array_unique($value));
                if ($f['id'] === 'X07' && in_array('por_definir', $value) && count($value) > 1) {
                    $valid = false;
                }
                break;
            case 'contact':
                if (! is_scalar($v) || is_bool($v)) {
                    $valid = false;
                    break;
                }
                $value = trim((string) $v);
                if (self::declinedContact($value)) {
                    // «No tengo», «N/a», «.»: la persona no dio el dato; no es un contacto mal escrito.
                    $answer['state'] = 'sin_respuesta';
                    $answer['provenance']['rule_codes'][] = 'contact_declined';

                    return $answer;
                }
                if ($f['id'] === 'T34' && preg_match('~^((www|[a-z]{2})\.)?linkedin\.com/\S+$~i', $value)) {
                    $value = 'https://'.$value;
                    $answer['provenance']['rule_codes'][] = 'url_scheme_added';
                }
                $valid = match ($f['id']) {
                    'T32','E00' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                    'T34' => filter_var($value, FILTER_VALIDATE_URL) !== false && in_array(strtolower(parse_url($value, PHP_URL_SCHEME) ?? ''), ['http', 'https']),
                    default => (bool) preg_match('/^\+?[0-9 ()\-]{5,40}$/D', $value),
                };
                break;
            default:
                $valid = is_scalar($v) && ! is_bool($v);
                // Sin espacios sobrantes: el mismo texto debe ser igual en Excel, CSV y PDF.
                $value = $valid ? trim((string) $v) : null;
        }
        $answer['state'] = $valid ? 'respondida' : 'invalida';
        $answer['value'] = $valid ? $value : null;

        return $answer;
    }

    private static function declinedContact(string $value): bool
    {
        $plain = trim(preg_replace('/[^a-z0-9 ]+/', '', Catalog::compare($value)));

        return $plain === ''
            || in_array($plain, ['na', 'n a', 'no', 'ninguno', 'ninguna', 'nada', 'sin', 'sin dato', 'sn', 'prefiero no responder', 'prefiero no decir'], true)
            || (bool) preg_match('/^no (tengo|uso|us|utilizo|cuento)\b/', $plain);
    }

    public function option(array $f, mixed $v): ?string
    {
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
            return null;
        }
        foreach ($f['options'] as $option) {
            if ((string) $v === $option['code'] || Catalog::compare((string) $v) === Catalog::compare($option['label'])) {
                return $option['code'];
            }
        }

        return null;
    }

    public function conditional(array $answers): array
    {
        foreach ($answers as $id => $answer) {
            if ($answer['state'] === 'sin_respuesta' && ! $this->applies($id, $answers)) {
                $answers[$id]['state'] = 'indeterminada';
            }
        }

        return $answers;
    }

    /**
     * Respuesta de un PDF con el texto recortado («Mediana (entre 31 a 99 funcio…») o con letras
     * mezcladas con la celda vecina. Solo se completa si una única opción del cuestionario es
     * compatible: el texto visible es su comienzo o contiene sus letras en orden. Si no, null.
     */
    public function recoverClipped(array $field, mixed $original): ?string
    {
        // En selección múltiple el recorte puede ocultar opciones enteras: completar contaría de menos.
        if ($field['type'] === 'multiselect') {
            return null;
        }

        return is_scalar($original) && ! is_bool($original) ? ($this->option($field, $original) ?? $this->uniqueOption($field, (string) $original)) : null;
    }

    private function uniqueOption(array $field, string $text): ?string
    {
        $seen = preg_replace('/[^a-z0-9]/', '', Catalog::compare($text));
        if (strlen($seen) < 6) {
            return null;
        }
        $prefix = [];
        $ordered = [];
        foreach ($field['options'] as $option) {
            $label = preg_replace('/[^a-z0-9]/', '', Catalog::compare($option['label']));
            if ($label !== '' && str_starts_with($label, $seen)) {
                $prefix[] = $option['code'];
            }
            if ($label !== '' && self::inOrder($label, $seen)) {
                $ordered[] = $option['code'];
            }
        }
        if (count($prefix) === 1) {
            return $prefix[0];
        }

        return $prefix === [] && count($ordered) === 1 ? $ordered[0] : null;
    }

    /** Todas las letras de $needle aparecen en $text en el mismo orden. */
    private static function inOrder(string $needle, string $text): bool
    {
        $position = 0;
        foreach (str_split($needle) as $char) {
            $position = strpos($text, $char, $position);
            if ($position === false) {
                return false;
            }
            $position++;
        }

        return true;
    }

    /** «2 años», «2 anios», «Dos años», «1 año» → número de años; cualquier otra cosa queda como está. */
    private function yearsFromText(string $text): ?string
    {
        $t = Catalog::compare($text);
        if (! preg_match('/^(\d+(?:[.,]\d+)?|[a-z]+)\s*(?:anos?|anios?)$/', $t, $m)) {
            return null;
        }
        if (is_numeric(str_replace(',', '.', $m[1]))) {
            return str_replace(',', '.', $m[1]);
        }

        return isset(self::NUMBER_WORDS[$m[1]]) ? (string) self::NUMBER_WORDS[$m[1]] : null;
    }

    /** Indica si un valor numérico legible queda fuera del rango posible de la pregunta. */
    public function outOfRange(array $f, mixed $v): bool
    {
        if (! isset(self::RANGES[$f['id']]) || is_bool($v) || ! is_scalar($v) || ! preg_match('/^\d+(?:\.\d+)?$/D', trim((string) $v))) {
            return false;
        }
        [$min, $max] = self::RANGES[$f['id']];

        return (float) $v < $min || (float) $v > $max;
    }

    public function rangeMessage(string $id): string
    {
        [$min, $max] = self::RANGES[$id];

        return "Valor imposible: se admite de {$min} a {$max}.";
    }

    /**
     * Respuestas que contradicen los saltos del cuestionario o faltan según la situación laboral.
     * Solo informa; no cambia ni borra respuestas.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public function consistency(array $answers): array
    {
        $issues = [];
        foreach ($answers as $id => $answer) {
            $parent = self::BOOLEAN_SKIPS[$id] ?? (isset(self::WORK_SKIPS[$id]) ? 'T14' : null);
            // Solo se marca si la pregunta que decide el salto fue respondida: sin ella no se sabe.
            if ($parent && $answer['state'] === 'respondida' && ($answers[$parent]['state'] ?? null) === 'respondida' && ! $this->applies($id, $answers)) {
                $issues[] = [$id, 'skip_violation', "Respondida aunque, según {$parent}, debía saltarse."];
            }
        }
        $work = $answers['T14']['value'] ?? null;
        foreach (self::WORK_REQUIRED as $id => $situations) {
            if (isset($answers[$id]) && in_array($work, $situations, true) && $answers[$id]['state'] !== 'respondida') {
                $issues[] = [$id, 'required_missing', 'Sin respuesta, aunque es obligatoria para quien trabaja en una organización (T14).'];
            }
        }
        // Si el trabajo actual es su primer empleo (T20), desde la titulación tuvo un solo empleo (T22).
        if (($answers['T20']['value'] ?? null) === true && in_array($answers['T22']['value'] ?? null, ['2', '3', 'mas_de_3'], true)) {
            $issues[] = ['T22', 'contradiction', 'Contradice T20: dice que su trabajo actual es su primer empleo, pero indica más de un empleo desde que se tituló.'];
        }

        return $issues;
    }

    private function applies(string $id, array $answers): bool
    {
        if (isset(self::BOOLEAN_SKIPS[$id])) {
            return ($answers[self::BOOLEAN_SKIPS[$id]]['value'] ?? null) === true;
        }
        if (isset(self::WORK_SKIPS[$id])) {
            return in_array($answers['T14']['value'] ?? null, self::WORK_SKIPS[$id], true);
        }

        return true;
    }
}
