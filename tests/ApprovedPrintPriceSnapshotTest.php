<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/ApprovedPrintPriceSnapshot.php';
$valid = ApprovedPrintPriceSnapshot::grids('2026-10-17');
if (count($valid) !== 1 || ($valid[0]['amounts_cents']['200']['30'] ?? null) !== 29151) {
    throw new RuntimeException('Tarif de référence Corep absent ou invalide.');
}
if (ApprovedPrintPriceSnapshot::grids('2026-11-18') !== []) {
    throw new RuntimeException('Tarifs conservés après la date de réexamen.');
}
if (isset($valid[0]['amounts_cents']['180'])) {
    throw new RuntimeException('Interpolation interdite.');
}
$historical = ApprovedPrintPriceSnapshot::historicalReferenceGrids('2026-12-27');
if (count($historical)!==1 || !$historical[0]['historical'] || $historical[0]['amounts_cents']['300']['30']!==34992) {
    throw new RuntimeException('Référence historique manquante ou non signalée.');
}
if (ApprovedPrintPriceSnapshot::historicalReferenceGrids('2026-10-17')!==[]) throw new RuntimeException('Grille actuelle traitée comme historique.');
echo "Snapshot tarifs autorisés et référence historique : OK\n";
