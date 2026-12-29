<?php
declare(strict_types=1);
final class LetterTrackedPricing
{
    /** La Poste, standard Lettre verte suivie, métropole. 2027 rate effective 01 January.
     * https://www.laposte.fr/tarif-lettre-suivie */
    private const TABLES=[2026=>[20=>202,100=>360,250=>574,500=>791,1000=>979,2000=>1164],
                          2027=>[20=>217,100=>384,250=>626,500=>848,1000=>1063,2000=>1276]];
    public static function cents(int $grams,int $thicknessMm,int $bookCents,?DateTimeImmutable $day=null):int
    {
        if($grams<1||$grams>2000||$thicknessMm<1||$thicknessMm>30||$bookCents<1)
            throw new InvalidArgumentException('Le livre emballé doit peser au plus 2 kg et mesurer au plus 3 cm d’épaisseur.');
        $year=(int)($day??new DateTimeImmutable('now',new DateTimeZone('Europe/Paris')))->format('Y');
        if(!isset(self::TABLES[$year]))throw new RuntimeException('Les tarifs postaux de cette année doivent être actualisés.');
        foreach(self::TABLES[$year] as $limit=>$rate)if($grams<=$limit)return max($rate,$bookCents<3500?300:1);
        throw new InvalidArgumentException('Poids hors tarif.');
    }
}
