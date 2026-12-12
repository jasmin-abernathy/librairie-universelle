<?php
declare(strict_types=1);
require_once __DIR__ . "/SellerCommissions.php";

/**
 * PDF de convention pour usage administratif uniquement.
 * Utilise Ghostscript déjà disponible sur l'hébergement ; aucun contenu
 * nominatif n'est écrit dans le document root ou dans une URL publique.
 */
final class SellerAgreementPdf
{
    public static function generate(array $seller, string $operator): string
    {
        foreach (['seller_legal_name', 'seller_postal_address', 'private_email', 'seller_key'] as $key) {
            if (trim((string)($seller[$key] ?? '')) === '') {
                throw new InvalidArgumentException('Identité du vendeur incomplète pour générer le PDF.');
            }
        }
        if (mb_strlen(trim($operator)) < 40 || mb_strlen($operator) > 1000) throw new RuntimeException('Identité juridique de l’exploitant non configurée.');
        if (!function_exists('proc_open') || !is_executable('/usr/bin/gs')) {
            throw new RuntimeException('Le moteur de génération PDF est indisponible.');
        }

        if (!empty($seller['own_sales'])) throw new InvalidArgumentException('Pas de convention de commission pour une vente propre.');
        $ps = self::postScript($seller,$operator);
        // The contract and PostScript contain private contact data. Stream them
        // through anonymous pipes; do not create plaintext documents on disk.
        $command=['/usr/bin/timeout','15','/usr/bin/gs','-dSAFER','-dBATCH','-dNOPAUSE','-q','-sDEVICE=pdfwrite','-dCompatibilityLevel=1.4','-sOutputFile=%stdout','-'];
        $pipes=[];$proc=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($proc))throw new RuntimeException('Conversion PDF impossible.');
        $pdf='';$errBytes=0;$offset=0;$start=microtime(true);
        try{
            foreach($pipes as $pipe)stream_set_blocking($pipe,false);
            while(isset($pipes[0])||isset($pipes[1])||isset($pipes[2])){
                if(microtime(true)-$start>18)throw new RuntimeException('Délai de génération dépassé.');
                $read=[];foreach([1,2] as $i)if(isset($pipes[$i]))$read[]=$pipes[$i];
                $write=isset($pipes[0])?[$pipes[0]]:[];$except=[];
                if(stream_select($read,$write,$except,1)===false)throw new RuntimeException('Flux PDF indisponible.');
                if($write){
                    $n=fwrite($pipes[0],substr($ps,$offset,8192));
                    if($n===false)throw new RuntimeException('Conversion PDF impossible.');
                    $offset+=$n;
                    if($offset>=strlen($ps)){fclose($pipes[0]);unset($pipes[0]);}
                }
                foreach($read as $pipe){
                    $i=isset($pipes[1])&&$pipe===$pipes[1]?1:2;
                    $chunk=fread($pipe,8192);if($chunk===false)throw new RuntimeException('Conversion PDF impossible.');
                    if($i===1){$pdf.=$chunk;if(strlen($pdf)>8*1024*1024)throw new RuntimeException('Convention trop volumineuse.');}
                    else $errBytes+=strlen($chunk);
                    if(feof($pipe)){fclose($pipe);unset($pipes[$i]);}
                }
            }
            $status=proc_close($proc);$proc=null;
            if($status!==0||!str_starts_with($pdf,'%PDF-'))throw new RuntimeException('La génération du PDF a échoué.');
            return $pdf;
        }finally{
            foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
            if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
        }
    }

    /** PDF texte sélectionnable en A4, avec fontes PDF standard et caractères Latin 1. */
    private static function postScript(array $seller,string $operator): string
    {
        $cmd = [
            '%!PS-Adobe-3.0',
            '<< /PageSize [595 842] >> setpagedevice',
            '/Helvetica findfont dup length dict begin',
            '{1 index /FID ne {def} {pop pop} ifelse} forall',
            '/Encoding ISOLatin1Encoding def currentdict end',
            '/LatinRegular exch definefont pop',
            '/Helvetica-Bold findfont dup length dict begin',
            '{1 index /FID ne {def} {pop pop} ifelse} forall',
            '/Encoding ISOLatin1Encoding def currentdict end',
            '/LatinBold exch definefont pop',
        ];
        $y = 0.0;
        $page = 0;
        $finishPage = static function () use (&$cmd, &$page): void {
            $cmd[] = '0.35 0.42 0.38 setrgbcolor /LatinRegular 8 selectfont';
            $cmd[] = '48 43 moveto (Librairie universelle - convention de referencement) show';
            $cmd[] = '505 43 moveto (' . $page . ') show';
            $cmd[] = '0 setgray showpage';
        };
        $startPage = static function () use (&$cmd, &$y, &$page): void {
            $page++;
            $y = 781.0;
            $cmd[] = '0.17 0.36 0.27 setrgbcolor 0 814 595 28 rectfill 0 setgray';
        };
        $startPage();
        $addLine = static function (string $line, bool $bold = false, float $size = 9.6, float $leading = 14.5)
            use (&$cmd, &$y, $finishPage, $startPage): void {
            if ($y < 76) {
                $finishPage();
                $startPage();
            }
            $encoded = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $line);
            if (!is_string($encoded)) $encoded = preg_replace('/[^\x20-\x7e]/', '?', $line) ?? '?';
            $encoded = preg_replace('/[\x00-\x1f\x7f]/', ' ', $encoded) ?? $encoded;
            $encoded = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded);
            $cmd[] = '0 setgray /' . ($bold ? 'LatinBold' : 'LatinRegular') . ' ' .
                number_format($size, 1, '.', '') . ' selectfont';
            $cmd[] = '48 ' . number_format($y, 1, '.', '') . ' moveto (' . $encoded . ') show';
            $y -= $leading;
        };
        $wrap = static function (string $value, int $max = 93): array {
            $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
            if ($value === '') return [''];
            $result = []; $current = '';
            foreach (preg_split('/\s+/u', $value) ?: [] as $word) {
                if (mb_strlen($word, 'UTF-8') > $max) {
                    if ($current !== '') { $result[] = $current; $current = ''; }
                    while (mb_strlen($word, 'UTF-8') > $max) {
                        $result[] = mb_substr($word, 0, $max, 'UTF-8');
                        $word = mb_substr($word, $max, null, 'UTF-8');
                    }
                }
                $trial = $current === '' ? $word : $current . ' ' . $word;
                if (mb_strlen($trial, 'UTF-8') <= $max) {
                    $current = $trial;
                } else {
                    if ($current !== '') $result[] = $current;
                    $current = $word;
                }
            }
            if ($current !== '') $result[] = $current;
            return $result;
        };
        $paragraph = static function (string $copy) use ($wrap, $addLine, &$y): void {
            foreach ($wrap($copy) as $line) $addLine($line);
            $y -= 7;
        };
        $section = static function (string $heading, string $copy) use ($addLine, $paragraph, &$y): void {
            $y -= 5;
            $addLine($heading, true, 10.4, 19);
            $paragraph($copy);
        };
        $bps = (int)($seller['commission_bps'] ?? SellerCommissions::STANDARD_BPS);
        if ($bps < 0 || $bps > 10000) throw new InvalidArgumentException('Taux de commission invalide.');
        $rate = SellerCommissions::percent($bps);
        $addLine('CONVENTION DE REFERENCEMENT ET DE MISE EN RELATION', true, 14.0, 22);
        $addLine('Livres papier et EPUB autoedites - Commission de '.$rate.' - Accord non exclusif', false, 9.5, 25);
        $addLine('EXPLOITANT', true, 10.4, 17);
        $paragraph($operator);
        $addLine('VENDEUR / SIGNATAIRE - COORDONNEES FOURNIES AU DEPOT', true, 10.4, 18);
        $sellerName = trim((string)$seller['seller_legal_name']);
        $paragraph('Nom legal du signataire : ' . $sellerName . (empty($seller['seller_capacity'])?'.':'; qualite : '.$seller['seller_capacity'].'.'));
        if (($seller['seller_type'] ?? '') === 'professional') {
            $paragraph('Structure : ' . (string)($seller['registered_company_name'] ?? $sellerName) . '; SIRET : ' . (string)($seller['siret'] ?? 'a confirmer') . '.');
        }
        $paragraph('Adresse postale : ' . (string)$seller['seller_postal_address'] . '.');
        $paragraph('Courriel de contact pour signature : ' . (string)$seller['private_email'] . '.');
        if (trim((string)($seller['seller_phone'] ?? '')) !== '') {
            $paragraph('Telephone : ' . (string)$seller['seller_phone'] . '.');
        }
        if (!empty($seller['title'])) $paragraph('Auteur public : ' . (string)($seller['author_name'] ?? '') . '; premier livre propose : ' . (string)$seller['title'] . '.');
        else $paragraph('La convention couvre les livres qui seront proposes par le vendeur et valides pour le catalogue.');
        $section('1. OBJET ET CONDITION PREALABLE',
            'Le Potager du Web reference les livres papier et/ou EPUB autoedites proposes par le vendeur et accepte les mises en relation directes avec les lecteurs. La publication de toute fiche de vente directe est subordonnee a la signature prealable de cette convention par les deux parties. Une seule convention couvre les livres du meme vendeur. Le site n encaisse ni ne livre les ouvrages.');
        $section('2. PRIX ET OBLIGATIONS DU VENDEUR',
            'Le vendeur fixe et tient a jour le prix public TTC de chaque edition et respecte les regles francaises du prix unique du livre et du livre numerique quand elles sont applicables. Il ne majore pas le prix du livre pour financer la commission. Les frais de livraison sont separes et conformes a la reglementation. Le vendeur conserve la responsabilite des droits, ventes, paiements, livraisons, acces numeriques, garanties, retractations et reclamations.');
        $section('3. COMMISSION DE '.$rate,
            'Pour les ventes de livres papier ou numeriques effectivement conclues et encaissees grace a une mise en relation issue de la Librairie, le vendeur doit une commission de '.$rate.' du montant TTC des livres encaisses, hors livraison, annulations et remboursements. Aucun montant n est du pour un simple contact, une vente non payee ou une vente sans lien avec la plateforme. La commission est a la charge du vendeur et ne s ajoute pas au prix du lecteur.');
        if (!empty($seller['rate_change'])) $paragraph('Pour cette convention remplaçant un accord existant, le nouveau taux et le nouveau delai de paiement ne s appliquent qu a partir du premier jour du trimestre civil suivant la signature. Les periodes anterieures restent regies par le taux convenu alors.');
        $section('4. DECLARATION TRIMESTRIELLE DE BONNE FOI',
            'A chaque fin de trimestre civil, le vendeur declare le nombre et le total TTC des ventes papier attribuables a la Librairie, hors livraison et remboursements, ou zero vente papier. Les ventes numeriques realisees via le site sont comptabilisees automatiquement quand le paiement est confirme ; elles sont presentees au vendeur et ajoutees au bilan sans double saisie. Tant que le paiement numerique sur le site n est pas disponible, les autres ventes numeriques eligibles sont communiquees separement au Potager par le vendeur. Aucune identite d acheteur, facture individuelle, preuve de paiement systematique ou surveillance bancaire ne sont exigees. Un compteur anonyme de demandes ne constitue jamais une preuve de vente.');
        $section('5. FACTURATION',
            'Le Potager du Web facture la commission selon son regime de TVA applicable, payable dans les 60 jours suivant son emission, sauf delai legal imperatif plus court. Aucun paiement du lecteur n est intercepte. Le vendeur declare puis regle volontairement la facture ; aucun prelevement automatique. Aucune commission n est due retroactivement sur une vente conclue avant l entree en vigueur de la convention.');
        $paragraph('En cas de retard entre professionnels, penalites au taux annuel egal a trois fois le taux d interet legal applicable et indemnite forfaitaire legale de recouvrement de 40 EUR lorsqu applicable (art. L. 441-10 et D. 441-5 du Code de commerce). Pour un vendeur non professionnel, pas d indemnite forfaitaire ; le cas echeant interet legal a compter de la mise en demeure (art. 1231-6 du Code civil). Aucun debit ni frais de retard automatique ; recherche d une resolution amiable.');
        $section('6. MESSAGES ET CONFIDENTIALITE',
            'Les messages des lecteurs sont destines exclusivement au vendeur : le Potager du Web n en recoit aucune copie, ni visible ni cachee. La plateforme peut conserver des compteurs agreges de mises en relation, sans contenu de message ni liste nominative de lecteurs. Les traitements de donnees suivent les conditions et notices publiees.');
        $section('7. REFERENCEMENT, DUREE ET FIN DE L ACCORD',
            'La Librairie examine les fiches avant publication et peut les refuser ou les suspendre pour motif legitime. La commission ne procure aucun meilleur classement. Cet accord est non exclusif, de duree indeterminee, et peut etre resilie par courriel avec un preavis de quinze jours, sans penalite. Les commissions deja acquises restent dues. Les futures librairies partenaires relevent de conventions differentes.');
        $section('8. DOCUMENTS ET DIFFERENDS',
            'Les conditions generales du site sont consultables sur librairie.lepotager.org/conditions-generales.php. Les clauses particulieres de la presente convention priment pour la commission. Aucune modification future unilaterale ne change le taux signe. Les parties recherchent d abord une issue amiable sans renoncer aux droits imperatifs applicables.');
        $y -= 12;
        $addLine('Pour Le Potager du Web :', true, 10.0, 20);
        $addLine('Date : ____________________    Signature : _______________________________', false, 9.5, 30);
        $addLine('Pour le vendeur / signataire : ' . $sellerName, true, 10.0, 20);
        $addLine('Date : ____________________    Signature : _______________________________', false, 9.5, 20);
        $finishPage();
        $cmd[] = '%%EOF';
        return implode("\n", $cmd) . "\n";
    }
}
