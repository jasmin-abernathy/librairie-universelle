<?php
declare(strict_types=1);

/**
 * Copie locale explicitement autorisée du devis Corep, utile lorsque le
 * pilote Moselle n'est pas connecté. Échéance de réexamen : pas une garantie.
 */
final class ApprovedPrintPriceSnapshot
{
    public static function grids(?string $today = null): array
    {
        return self::read(false, $today);
    }

    /** Historical reference only; never represented as a current printer quote. */
    public static function historicalReferenceGrids(?string $today = null): array
    {
        return self::read(true, $today);
    }

    private static function read(bool $historical, ?string $today): array
    {
        $path = dirname(__DIR__) . '/data/corep-metz-approved.json';
        $data = json_decode((string) file_get_contents($path), true);
        $today ??= date('Y-m-d');
        if (!is_array($data) || !is_string($data['review_on'] ?? null) || ($historical ? $data['review_on'] >= $today : $data['review_on'] < $today)
            || ($data['currency'] ?? '') !== 'EUR' || ($data['tax_included'] ?? false) !== true) {
            return [];
        }
        $prices = $data['amounts_cents'] ?? null;
        if (!is_array($prices) || count($prices) !== 3
            || array_sum(array_map('count', $prices)) !== 12) return [];
        foreach ($prices as $quantities) {
            foreach ($quantities as $cents) {
                if (!is_int($cents) || $cents < 1) return [];
            }
        }
        return [[
            'printer' => 'Corep Metz',
            'format' => 'a5',
            'binding' => 'paperback',
            'valid_until' => $data['review_on'],
            'review_only' => true,
            'historical' => $historical,
            'recorded_on' => $data['recorded_on'] ?? '',
            'amounts_cents' => $prices,
        ]];
    }
}
