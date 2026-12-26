<?php
declare(strict_types=1);

/**
 * Métadonnées uniquement : aucun rendu raster ni extraction de texte.
 * Ghostscript est exécuté en mode SAFER sous timeout, sur un upload temporaire.
 */
final class PdfNativeAnalyzer
{
    private const SIZES = [
        'a5' => [148,210], '130x180' => [130,180], '156x234' => [156,234],
        '170x244' => [170,244], '170x170' => [170,170],
        '190x150' => [190,150], 'a4' => [210,297]
    ];

    public static function parseGhostscript(string $output): array
    {
        if (!preg_match('/^PAGES:\s*(\d+)\s*$/m', $output, $match)) {
            throw new RuntimeException('Nombre de pages du PDF indéterminé.');
        }
        $pages = (int) $match[1];
        if ($pages < 1 || $pages > 5000) {
            throw new RuntimeException('Pagination PDF hors limites (1 à 5 000 pages).');
        }
        $dimensions = [];
        foreach (['FIRST','MIDDLE','LAST'] as $label) {
            if (!preg_match('/^'. $label .':\s*\[([^\]]+)\]/m', $output, $parts)) {
                throw new RuntimeException('Boîtes de page PDF indéterminées.');
            }
            $numbers = preg_split('/\s+/', trim($parts[1]));
            if (!is_array($numbers) || count($numbers) !== 4) {
                throw new RuntimeException('Boîte de page PDF incorrecte.');
            }
            foreach ($numbers as $number) {
                if (!is_numeric($number) || !is_finite((float) $number)) {
                    throw new RuntimeException('Cotes PDF invalides.');
                }
            }
            $width = (float)$numbers[2] - (float)$numbers[0];
            $height = (float)$numbers[3] - (float)$numbers[1];
            if ($width <= 0 || $height <= 0) {
                throw new RuntimeException('Dimensions PDF incorrectes.');
            }
            $dimensions[$label] = [round($width * 25.4 / 72, 1), round($height * 25.4 / 72, 1)];
        }
        [$w,$h] = $dimensions['FIRST'];
        if ($w < 30 || $h < 30 || $w > 1000 || $h > 1000) {
            throw new RuntimeException('Format PDF hors limites.');
        }
        $mixed = false;
        foreach (['MIDDLE','LAST'] as $label) {
            $mixed = $mixed || abs($dimensions[$label][0]-$w)>1.5 ||
                abs($dimensions[$label][1]-$h)>1.5;
        }
        $trim = null;
        if (!$mixed) {
            foreach (self::SIZES as $key => $value) {
                if (abs($value[0]-$w)<=1.5 && abs($value[1]-$h)<=1.5) {
                    $trim = $key;
                    break;
                }
            }
        }
        $warnings = [
            'Dimensions relevées selon TrimBox, puis CropBox ou MediaBox ; les premières, centrales et dernières pages sont comparées.',
            'Contrôlez les autres pages, les rotations, polices, images et fonds perdus ; ce contrôle ne remplace pas le BAT.',
            'Aucune recomposition ni modification du PDF source.'
        ];
        if ($mixed) {
            array_unshift($warnings, 'Le document présente des dimensions différentes sur les pages échantillonnées : aucun format imprimeur n’est présumé compatible.');
        }
        return [
            'pages'=>$pages, 'width_mm'=>$w, 'height_mm'=>$h,
            'trim'=>$trim, 'mixed_sizes'=>$mixed,
            'corep_eligible'=>($trim==='a5' && $pages<=680 && !$mixed),
            'warnings'=>$warnings
        ];
    }

    /** Full-page geometry: effective trim/crop box and actual media box. */
    public static function parseAllPages(string $output): array
    {
        if (!preg_match('/^PAGES:\s*(\d+)\s*$/m', $output, $m)) throw new RuntimeException('Nombre de pages du PDF indéterminé.');
        $count=(int)$m[1];
        if ($count<1 || $count>5000) throw new RuntimeException('Pagination PDF hors limites (1 à 5 000 pages).');
        preg_match_all('/^PAGE:(\d+):\s*\[([^\]]+)\]:\s*\[([^\]]+)\]:([^:\r\n]+):([^\r\n]+)$/m', $output, $rows, PREG_SET_ORDER);
        if(count($rows)!==$count)throw new RuntimeException('Toutes les pages du PDF n’ont pas pu être analysées.');
        $box=static function(string $value,float $unit,int $rotation): array {
            $nums=preg_split('/\s+/',trim($value));
            if(count($nums)!==4 || array_filter($nums,static fn($n)=>!is_numeric($n)||!is_finite((float)$n)))throw new RuntimeException('Boîte PDF invalide.');
            $w=((float)$nums[2]-(float)$nums[0])*$unit*25.4/72;
            $h=((float)$nums[3]-(float)$nums[1])*$unit*25.4/72;
            if($w<30||$h<30||$w>1000||$h>1000)throw new RuntimeException('Dimensions PDF hors limites.');
            return $rotation%180===90?[round($h,1),round($w,1)]:[round($w,1),round($h,1)];
        };
        $near=static fn(array $a,array $b):bool=>abs($a[0]-$b[0])<=1.5&&abs($a[1]-$b[1])<=1.5;
        $first=null;$firstMedia=null;$mixed=false;$mixedMedia=false;$rotated=0;$allA5=true;$allDropcom=true;
        $different=[];$dropcomWrong=[];
        foreach($rows as $i=>$row){
            if((int)$row[1]!==$i+1||!is_numeric(trim($row[4]))||!is_numeric(trim($row[5])))throw new RuntimeException('Métadonnées PDF incomplètes.');
            $unit=(float)trim($row[5]);$r=(int)trim($row[4]);
            if(!is_finite($unit)||$unit<=0||$r%90!==0)throw new RuntimeException('Échelle ou rotation PDF invalide.');
            $rotation=($r%360+360)%360;
            $trim=$box($row[2],$unit,$rotation);$media=$box($row[3],$unit,$rotation);
            if($first===null){$first=$trim;$firstMedia=$media;}
            if(!$near($trim,$first)||!$near($media,$firstMedia)){if(count($different)<20)$different[]=$i+1;}
            $mixed=$mixed||!$near($trim,$first);$mixedMedia=$mixedMedia||!$near($media,$firstMedia);
            if($rotation!==0)$rotated++;
            $allA5=$allA5&&$near($trim,[148,210]);
            // Dropcom demande réellement 154 × 216 mm, avec ou sans TrimBox A5 explicite.
            $compatibleDrop=$near($media,[154,216])&&($near($trim,[148,210])||$near($trim,[154,216]));
            $allDropcom=$allDropcom&&$compatibleDrop;if(!$compatibleDrop&&count($dropcomWrong)<20)$dropcomWrong[]=$i+1;
        }
        $format=null;
        if(!$mixed){foreach(self::SIZES as $key=>$size){if($near($first,$size)){$format=$key;break;}}}
        $homogeneous=!$mixed&&!$mixedMedia;
        return [
          'pages'=>$count,'width_mm'=>$first[0],'height_mm'=>$first[1],'media_width_mm'=>$firstMedia[0],'media_height_mm'=>$firstMedia[1],
          'trim'=>$format,'mixed_sizes'=>!$homogeneous,'checked_pages'=>$count,'rotated_pages'=>$rotated,'different_pages'=>$different,
          'corep_eligible'=>$homogeneous&&$allA5&&$count<=680,
          'dropcom_eligible'=>$homogeneous&&$allDropcom&&$count%2===0,'dropcom_wrong_pages'=>$dropcomWrong,
          'bookelis_eligible'=>$homogeneous&&$format!==null,
          'warnings'=>['Dimensions et rotations contrôlées sur toutes les pages.','Les polices intégrées, la résolution des images, les couleurs, les traits de coupe et la conformité PDF/X ne sont pas certifiés par ce contrôle. Un BAT reste nécessaire.','Aucune recomposition ni modification du PDF source.']
        ];
    }

    public static function inspect(string $path): array
    {
        if (!is_file($path) || !is_readable($path) || !function_exists('proc_open')) {
            throw new RuntimeException('L’analyse du PDF n’est pas accessible.');
        }
        $gs = null;
        foreach (['/usr/bin/gs','/bin/gs'] as $candidate) {
            if (is_executable($candidate)) { $gs = $candidate; break; }
        }
        if ($gs !== null && is_executable('/usr/bin/timeout')) {
            // Aucun chemin venant du nom de fichier : le chemin système d’upload seul.
            // Boîtes non transformées : TrimBox > CropBox > MediaBox.
            $program = 'PDFname (r) file runpdfbegin /pages pdfpagecount def (PAGES:) print pages == '.
              'pages 1 lt pages 5000 gt or { quit } if '.
              '/pagebox { dup /TrimBox known { /TrimBox get } { dup /CropBox known { /CropBox get } { /MediaBox get } ifelse } ifelse } bind def '.
              '1 1 pages { /i exch def /p i pdfgetpage def (PAGE:) print i =only (:) print p pagebox ==only '.
              '(:) print p /MediaBox get ==only (:) print p /Rotate known { p /Rotate get } { 0 } ifelse =only '.
              '(:) print p /UserUnit known { p /UserUnit get } { 1 } ifelse =only (\\n) print } for quit';
            $command = [
                '/usr/bin/timeout','-k','2s','15s',$gs,
                '-q','-dNODISPLAY','-dBATCH','-dNOPAUSE','-dSAFER',
                '-sPDFname='.$path,'-c',$program
            ];
            $output = self::command($command);
            return self::parseAllPages($output);
        }

        // Repli Poppler uniquement si l’hébergement n’offre pas Ghostscript.
        $pdfinfo = null;
        foreach (['/usr/bin/pdfinfo','/bin/pdfinfo'] as $candidate) {
            if (is_executable($candidate)) { $pdfinfo=$candidate; break; }
        }
        if ($pdfinfo !== null && is_executable('/usr/bin/timeout')) {
            $output = self::command(['/usr/bin/timeout','-k','2s','15s',$pdfinfo,'-box',$path]);
            if (preg_match('/^Pages:\s*(\d+)/mi',$output,$p) &&
                preg_match('/^Page size:\s*([0-9.]+)\s*x\s*([0-9.]+)\s*pts/mi',$output,$b)) {
                $box='[0 0 '.$b[1].' '.$b[2].']';
                $result=self::parseGhostscript("PAGES:".$p[1]."\nFIRST:".$box."\nMIDDLE:".$box."\nLAST:".$box);
                $result['warnings'][0]='Seule la première page est mesurée avec pdfinfo : vérifier les dimensions des autres pages.';
                $result['checked_pages']=1; $result['corep_eligible']=false; $result['dropcom_eligible']=false; $result['bookelis_eligible']=false;
                return $result;
            }
            throw new RuntimeException('Pagination ou format PDF indéterminé.');
        }
        throw new RuntimeException('Analyse PDF indisponible : Ghostscript ou Poppler est nécessaire sur cet hébergement.');
    }

    private static function command(array $args): string
    {
        $proc=@proc_open($args,
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],
            $pipes, null, null, ['bypass_shell'=>true]);
        if (!is_resource($proc)) {
            throw new RuntimeException('Impossible de démarrer le moteur PDF.');
        }
        $output=(string)stream_get_contents($pipes[1],2097152);
        fclose($pipes[1]);
        $errors=(string)stream_get_contents($pipes[2],32768);
        fclose($pipes[2]);
        $status=proc_close($proc);
        if ($status!==0) {
            throw new RuntimeException($status===124
              ? 'Analyse trop longue : le PDF dépasse les ressources disponibles.'
              : 'PDF protégé, endommagé ou non analysable. Vérifiez le document.');
        }
        return $output;
    }
}

