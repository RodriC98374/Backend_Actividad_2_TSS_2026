<?php

namespace App\Domain\Surveys;

/** Prueba chi cuadrado de independencia de Pearson, sin corrección de continuidad. */
class ChiSquare
{
    /**
     * Las opciones sin ninguna respuesta no cuentan para los grados de libertad.
     * Devuelve null si no quedan al menos dos filas y dos columnas.
     *
     * @param  array<int|string, array<int|string, int>>  $matrix  Conteos por fila y columna.
     */
    public static function test(array $matrix): ?array
    {
        $rows = [];
        $columns = [];
        foreach ($matrix as $x => $cells) {
            foreach ($cells as $y => $count) {
                if ($count > 0) {
                    $rows[$x] = ($rows[$x] ?? 0) + $count;
                    $columns[$y] = ($columns[$y] ?? 0) + $count;
                }
            }
        }
        if (count($rows) < 2 || count($columns) < 2) {
            return null;
        }
        $n = array_sum($rows);
        $statistic = 0.0;
        $min = INF;
        $small = 0;
        foreach ($rows as $x => $rowTotal) {
            foreach ($columns as $y => $columnTotal) {
                $expected = $rowTotal * $columnTotal / $n;
                $statistic += (($matrix[$x][$y] ?? 0) - $expected) ** 2 / $expected;
                $min = min($min, $expected);
                $small += $expected < 5 ? 1 : 0;
            }
        }
        $df = (count($rows) - 1) * (count($columns) - 1);

        return [
            'statistic' => $statistic,
            'degrees_of_freedom' => $df,
            'p_value' => self::upperTail($statistic, $df),
            'cramers_v' => sqrt($statistic / ($n * (min(count($rows), count($columns)) - 1))),
            'min_expected' => $min,
            // Regla de Cochran: ningún esperado menor que 1 y como máximo 20 % menores que 5.
            'reliable' => $min >= 1 && $small <= 0.2 * count($rows) * count($columns),
        ];
    }

    /** Q(df/2, x/2): gamma incompleta superior regularizada. */
    private static function upperTail(float $x, int $df): float
    {
        if ($x <= 0) {
            return 1.0;
        }
        $a = $df / 2;
        $z = $x / 2;
        // ln Γ(a) para enteros y semienteros.
        $log = $df % 2 ? log(M_PI) / 2 : 0.0;
        for ($k = $df % 2 ? 0.5 : 1.0; $k < $a; $k++) {
            $log += log($k);
        }
        $factor = exp(-$z + $a * log($z) - $log);
        if ($z < $a + 1) {
            $term = $sum = 1 / $a;
            for ($i = 1; $i < 1000 && $term > $sum * 1e-15; $i++) {
                $term *= $z / ($a + $i);
                $sum += $term;
            }

            return max(0.0, 1 - $sum * $factor);
        }
        // Fracción continua (método de Lentz).
        $tiny = 1e-300;
        $b = $z + 1 - $a;
        $c = 1 / $tiny;
        $d = 1 / $b;
        $h = $d;
        for ($i = 1; $i < 1000; $i++) {
            $an = -$i * ($i - $a);
            $b += 2;
            $d = $an * $d + $b;
            $d = 1 / (abs($d) < $tiny ? $tiny : $d);
            $c = $b + $an / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $h *= $d * $c;
            if (abs($d * $c - 1) < 1e-15) {
                break;
            }
        }

        return $factor * $h;
    }
}
