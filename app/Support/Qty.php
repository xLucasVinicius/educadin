<?php

namespace App\Support;

/**
 * Quantidades de ativos: inteiras (ações, FIIs) ou com até 8 casas (cripto, ativos no exterior).
 */
class Qty
{
    /** Diferença abaixo da qual duas quantidades são iguais. */
    public const EPSILON = 1e-9;

    /** Arredonda em 8 casas; se for inteira, devolve int. */
    public static function norm(int|float $value): int|float
    {
        $value = round((float) $value, 8);

        return abs($value - round($value)) < self::EPSILON ? (int) round($value) : $value;
    }

    /** Formato brasileiro sem zeros sobrando: 10, 1.250 ou 0,0035. */
    public static function format(int|float $value): string
    {
        $value = self::norm($value);

        if (is_int($value)) {
            return number_format($value, 0, ',', '.');
        }

        return rtrim(rtrim(number_format($value, 8, ',', '.'), '0'), ',');
    }

    /**
     * Lê a quantidade digitada: "0,0035", "1.250,5" (vírgula decimal, ponto de milhar)
     * ou "0.0035" (só um ponto e nenhuma vírgula: ponto decimal). Nulo se não for um número.
     */
    public static function parse(string $value): ?float
    {
        $value = trim($value);

        if (str_contains($value, ',')) {
            return preg_match('/^(\d{1,3}(\.\d{3})+|\d+),\d{1,8}$/', $value)
                ? (float) str_replace(['.', ','], ['', '.'], $value)
                : null;
        }

        return preg_match('/^\d+(\.\d{1,8})?$/', $value) ? (float) $value : null;
    }
}
