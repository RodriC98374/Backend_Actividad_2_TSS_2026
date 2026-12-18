<?php

namespace App\Domain\Surveys;

use App\Domain\Catalog\Catalog;

/**
 * Clasifica respuestas escritas en las categorías de config/text-categories.php.
 * Una respuesta puede tener varias categorías; sin coincidencias queda «sin_clasificar».
 */
class TextCategories
{
    public const UNCLASSIFIED = 'sin_clasificar';

    public static function has(string $fieldId): bool
    {
        return isset(config('text-categories')[$fieldId]);
    }

    /** Opciones para graficar: las categorías en su orden y «Sin clasificar» al final. */
    public static function options(string $fieldId): array
    {
        $options = [];
        foreach (config('text-categories')[$fieldId] ?? [] as $code => [$label]) {
            $options[] = ['code' => $code, 'label' => $label];
        }
        $options[] = ['code' => self::UNCLASSIFIED, 'label' => 'Sin clasificar'];

        return $options;
    }

    public static function classify(string $fieldId, string $text): array
    {
        $plain = Catalog::compare($text);
        $codes = [];
        foreach (config('text-categories')[$fieldId] ?? [] as $code => [, $keywords]) {
            foreach ($keywords as $keyword) {
                $found = mb_strlen($keyword) <= 3
                    ? (bool) preg_match('/(?<![a-z0-9])'.preg_quote($keyword, '/').'(?![a-z0-9])/', $plain)
                    : str_contains($plain, $keyword);
                if ($found) {
                    $codes[] = $code;
                    break;
                }
            }
        }

        return $codes ?: [self::UNCLASSIFIED];
    }
}
