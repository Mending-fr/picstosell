<?php

namespace App\Services\Inventory;

use App\Models\Vehicle;
use App\Services\Vehicle\Vin;
use Illuminate\Validation\ValidationException;

/**
 * Lit un export de stock (format « Déversement stock » d'Eris Motors, ou tout CSV avec des en-têtes proches).
 * Ne garde que les colonnes utiles à l'inventaire : les prix, cotes, primes et données clients ne sont pas lus.
 */
class StockFileReader
{
    /** En-têtes reconnus (comparés sans accents, sans casse ni ponctuation) → champ. */
    private const COLUMNS = [
        'chassis' => 'vin', 'vin' => 'vin', 'numerodeserie' => 'vin', 'nserie' => 'vin', 'numerodechassis' => 'vin', 'nchassis' => 'vin',
        'immatriculation' => 'plate', 'immat' => 'plate', 'plaque' => 'plate',
        'marque' => 'make',
        'libellemodele' => 'model', 'modele' => 'model',
        'couleur' => 'color',
        'kms' => 'mileage', 'km' => 'mileage', 'kilometrage' => 'mileage',
        'vpvu' => 'body',
        'datemiseencirculation' => 'first_registration', 'datemisecirculation' => 'first_registration', 'dmec' => 'first_registration',
        'lieu' => 'location',
        'dossier' => 'dossier', 'ndossier' => 'dossier', 'numerodossier' => 'dossier',
        'puissance' => 'power',
        'datereception' => 'received_on',
        'stockau' => 'stock_on',
        'vnvo' => 'vn_vo',
        'groupeveh' => 'vehicle_group', 'groupevehicule' => 'vehicle_group',
        'type' => 'type',
    ];

    /**
     * @return array{type: ?string, stock_date: ?string, rows: list<array>, errors: list<array>, columns: list<string>, ignored_columns: list<string>}
     */
    public function read(string $bytes, ?string $forcedType = null): array
    {
        $text = $this->toUtf8($bytes);
        $lines = preg_split('/\r\n|\n|\r/', $text);
        $lines = array_values(array_filter($lines, fn ($l) => $l !== null));
        if (! $lines || trim($lines[0]) === '') {
            throw ValidationException::withMessages(['file' => 'Le fichier est vide.']);
        }
        $sep = substr_count($lines[0], ';') >= substr_count($lines[0], ',') ? ';' : ',';
        $headers = str_getcsv(array_shift($lines), $sep, '"', '');
        $map = [];
        $ignored = [];
        foreach ($headers as $i => $h) {
            $key = self::key($h);
            if (isset(self::COLUMNS[$key])) {
                $map[$i] = self::COLUMNS[$key];
            } elseif (trim($h) !== '') {
                $ignored[] = trim($h);
            }
        }
        if (! in_array('vin', $map, true) && ! in_array('plate', $map, true)) {
            throw ValidationException::withMessages(['file' => 'Colonnes « Chassis » (VIN) et « Immatriculation » introuvables : ce fichier n\'est pas un export de stock.']);
        }

        $type = $forcedType;
        $stockDate = null;
        $rows = [];
        $errors = [];
        foreach ($lines as $n => $line) {
            $cells = str_getcsv($line, $sep, '"', '');
            $joined = trim(implode('', $cells));
            if ($joined === '') {
                continue;
            }
            // Ligne de pied : « Déversement stock VO Tous lieux Toutes marques au 09/12/2026 ».
            if (preg_match('/^d[ée]versement\s+stock\b/iu', $joined)) {
                if (preg_match('/stock\s+(VN|VO|VR|VD)\b/iu', $joined, $m)) {
                    $type ??= strtoupper($m[1]);
                }
                if (preg_match('/(\d{2}\/\d{2}\/\d{4})\s*$/', $joined, $m)) {
                    $stockDate = self::date($m[1]);
                }

                continue;
            }
            $r = [];
            foreach ($map as $i => $field) {
                $r[$field] = isset($cells[$i]) ? trim($cells[$i]) : '';
            }
            $lineNo = $n + 2;
            // Une ligne sans aucune donnée utile (trame vide, seule la marque remplie…) est ignorée sans erreur.
            if (($r['vin'] ?? '') === '' && ($r['plate'] ?? '') === '') {
                if (array_filter($r, fn ($v) => $v !== '' && $v !== null) && count(array_filter($r)) > 1) {
                    $errors[] = ['line' => $lineNo, 'message' => 'Ni VIN ni immatriculation.'];
                }

                continue;
            }
            $rows[] = $this->clean($r) + ['line' => $lineNo];
        }

        foreach ($rows as &$row) {
            $row['type'] = self::rowType($row) ?? $type;
            if ($row['vin_raw'] && ! $row['vin']) {
                $errors[] = ['line' => $row['line'], 'message' => "VIN « {$row['vin_raw']} » invalide (17 caractères attendus) : rapprochement par la plaque."];
            }
            if (! $row['type']) {
                $errors[] = ['line' => $row['line'], 'message' => 'Type de véhicule (VN, VO, VR, VD) inconnu.'];
            }
        }
        unset($row);

        // Doublons dans le fichier.
        $seen = [];
        foreach ($rows as $row) {
            $k = $row['vin'] ?: $row['plate'];
            if (isset($seen[$k])) {
                $errors[] = ['line' => $row['line'], 'message' => "Même véhicule qu'à la ligne {$seen[$k]} ({$k})."];
            } else {
                $seen[$k] = $row['line'];
            }
        }

        return ['type' => $type, 'stock_date' => $stockDate, 'rows' => $rows, 'errors' => $errors, 'columns' => array_values(array_unique($map)), 'ignored_columns' => $ignored];
    }

    private function clean(array $r): array
    {
        $vinRaw = strtoupper(preg_replace('/\s+/', '', $r['vin'] ?? ''));

        return [
            'vin' => Vin::normalize($vinRaw),
            'vin_raw' => $vinRaw ?: null,
            'plate' => Vehicle::normalizePlate($r['plate'] ?? null),
            'make' => self::str($r['make'] ?? null),
            'model' => self::str($r['model'] ?? null),
            'color' => self::str($r['color'] ?? null),
            'mileage' => isset($r['mileage']) && preg_match('/\d/', $r['mileage']) ? (int) preg_replace('/\D/', '', $r['mileage']) : null,
            'first_registration' => self::date($r['first_registration'] ?? null),
            'location' => self::str($r['location'] ?? null),
            'dossier' => self::str($r['dossier'] ?? null),
            'power' => self::str($r['power'] ?? null),
            'received_on' => self::date($r['received_on'] ?? null),
            'stock_on' => self::date($r['stock_on'] ?? null),
            'vn_vo' => self::str($r['vn_vo'] ?? null),
            'vehicle_group' => self::str($r['vehicle_group'] ?? null),
            'raw_type' => self::str($r['type'] ?? null),
        ];
    }

    /** Type lu sur la ligne : colonne « Type », puis « Groupe Veh » (VD, VR…), puis « Vn-Vo ». */
    private static function rowType(array $row): ?string
    {
        foreach (['raw_type', 'vehicle_group', 'vn_vo'] as $k) {
            $v = strtoupper((string) ($row[$k] ?? ''));
            if (preg_match('/\b(VN|VO|VR|VD)\b/', $v, $m)) {
                return $m[1];
            }
            if ($v === 'N' || $v === 'NEUF') {
                return 'VN';
            }
            if ($v === 'O' || $v === 'OCCASION') {
                return 'VO';
            }
        }

        return null;
    }

    private function toUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return substr($bytes, 3);
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        // Exports Windows (Eris Motors) : Windows-1252.
        return mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    public static function key(string $h): string
    {
        $h = mb_strtolower(trim($h));
        $h = strtr($h, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'î' => 'i', 'ï' => 'i', 'ç' => 'c', '°' => '', 'º' => '']);

        return preg_replace('/[^a-z0-9]/', '', $h);
    }

    private static function str(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, 120);
    }

    /** Dates au format JJ/MM/AAAA (ou AAAA-MM-JJ) → AAAA-MM-JJ. */
    public static function date(?string $v): ?string
    {
        $v = trim((string) $v);
        if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})/', $v, $m)) {
            $y = strlen($m[3]) === 2 ? '20'.$m[3] : $m[3];

            return checkdate((int) $m[2], (int) $m[1], (int) $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
        }

        return null;
    }
}
