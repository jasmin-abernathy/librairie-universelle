<?php
declare(strict_types=1);

// Devis Dropcom du 9 novembre 2026 : montants HT en centimes pour le tirage.
final class DropcomPricing
{
    public const GRID = [
        120 => [1 => 3344, 10 => 8681, 50 => 31304, 100 => 59856],
        200 => [1 => 3553, 10 => 10775, 50 => 41046, 100 => 79329],
        300 => [1 => 3813, 10 => 13393, 50 => 53215, 100 => 103677],
    ];
}
