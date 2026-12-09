<?php

namespace App\Services\Vehicle;

/** Numéro de châssis (VIN) : 17 caractères, sans I, O ni Q. */
class Vin
{
    /** VIN propre, ou null si le texte n'en est pas un. Les lettres interdites lues par erreur sont corrigées (O→0, I→1, Q→0). */
    public static function normalize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $text));
        $c = strtr($c, ['O' => '0', 'Q' => '0', 'I' => '1']);

        return preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $c) ? $c : null;
    }

    /** Le texte ressemble-t-il à un VIN (et pas à une plaque) ? */
    public static function looksLike(?string $text): bool
    {
        return self::normalize($text) !== null;
    }

    /** Clé de contrôle (9e caractère) correcte ? Indication seulement : elle n'est pas obligatoire en Europe. */
    public static function checkDigitOk(string $vin): bool
    {
        $values = ['A' => 1, 'B' => 2, 'C' => 3, 'D' => 4, 'E' => 5, 'F' => 6, 'G' => 7, 'H' => 8, 'J' => 1, 'K' => 2, 'L' => 3, 'M' => 4, 'N' => 5, 'P' => 7, 'R' => 9, 'S' => 2, 'T' => 3, 'U' => 4, 'V' => 5, 'W' => 6, 'X' => 7, 'Y' => 8, 'Z' => 9];
        $weights = [8, 7, 6, 5, 4, 3, 2, 10, 0, 9, 8, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        foreach (str_split($vin) as $i => $ch) {
            $sum += (ctype_digit($ch) ? (int) $ch : ($values[$ch] ?? 0)) * $weights[$i];
        }
        $r = $sum % 11;

        return $vin[8] === ($r === 10 ? 'X' : (string) $r);
    }

    /** Les 6 derniers caractères (numéro de série), pour la recherche. */
    public static function tail(string $vin, int $n = 6): string
    {
        return substr($vin, -$n);
    }
}
