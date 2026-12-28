<?php
declare(strict_types=1);

/** Private cover storage, controlled editorial vocabulary and local QR rendering. */
final class AuthorBookMedia
{
    public const MAX_BYTES=2097152;
    public const GROUPS=[
      'Romans et fiction'=>['literature'=>'Littérature générale','contemporary'=>'Roman contemporain','historical'=>'Roman historique','romance'=>'Romance','crime'=>'Policier / thriller','adventure'=>'Aventure','short-stories'=>'Nouvelles','humour'=>'Humour / satire'],
      'Imaginaire'=>['science-fiction'=>'Science-fiction','fantasy'=>'Fantasy','fantastic'=>'Fantastique','horror'=>'Horreur','dystopia'=>'Dystopie','mythology'=>'Mythes et légendes'],
      'Récits et formes littéraires'=>['biography'=>'Biographie / autobiographie','memoir'=>'Témoignage / mémoires','travel'=>'Récit de voyage','poetry'=>'Poésie','theatre'=>'Théâtre','comics'=>'Bande dessinée / roman graphique','manga'=>'Manga'],
      'Essais et connaissances'=>['essay'=>'Essai','politics'=>'Politique / société','history'=>'Histoire','philosophy'=>'Philosophie','psychology'=>'Psychologie','science'=>'Sciences / techniques','ecology'=>'Écologie / environnement','religion'=>'Religions / spiritualité','arts'=>'Arts / culture','economics'=>'Économie / travail','law'=>'Droit','education'=>'Éducation / pédagogie'],
      'Jeunesse et vie pratique'=>['kids'=>'Jeunesse / albums','young-adult'=>'Young adult','practical'=>'Vie pratique / guides','cooking'=>'Cuisine','health'=>'Santé / bien-être','sport'=>'Sport / loisirs','other'=>'Autre']
    ];
    public static function labels():array {return array_merge(...array_values(self::GROUPS));}
    public static function genres(mixed $raw,bool $required=false):array
    {
        if(!is_array($raw)||count($raw)>count(self::labels()))throw new InvalidArgumentException('Sélection de genres invalide.');
        $labels=self::labels();$out=[];
        foreach($raw as $g){if(!is_string($g)||!isset($labels[$g]))throw new InvalidArgumentException('Genre inconnu.');$out[$g]=true;}
        if($required&&!$out)throw new InvalidArgumentException('Sélectionnez au moins un genre littéraire.');
        return array_keys($out);
    }
    public static function genreLabels(string $keys):array
    {return array_values(array_intersect_key(self::labels(),array_fill_keys(explode(',',$keys),true)));}
    public static function uploadedCover(mixed $file):?string
    {
        if($file===null||(is_array($file)&&($file['error']??null)===UPLOAD_ERR_NO_FILE))return null;
        if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))
            throw new InvalidArgumentException('Impossible de lire la couverture : choisissez une image de 2 Mo maximum.');
        $size=filesize($file['tmp_name']);if($size===false||$size<1||$size>self::MAX_BYTES)
            throw new InvalidArgumentException('La couverture ne doit pas dépasser 2 Mo.');
        $raw=file_get_contents($file['tmp_name'],false,null,0,self::MAX_BYTES+1);
        if(!is_string($raw)||strlen($raw)!==$size)throw new InvalidArgumentException('Couverture illisible.');
        return $raw;
    }
    public static function cleanCover(string $raw):string
    {
        if($raw===''||strlen($raw)>self::MAX_BYTES)throw new InvalidArgumentException('La couverture ne doit pas dépasser 2 Mo.');
        $info=@getimagesizefromstring($raw);
        if(!is_array($info)||!in_array($info['mime']??'',['image/jpeg','image/png','image/webp'],true)||
            $info[0]<1||$info[1]<1||$info[0]>5000||$info[1]>5000||$info[0]*$info[1]>12000000)
            throw new InvalidArgumentException('Choisissez une vraie image JPEG, PNG ou WebP, de 5 000 pixels maximum par côté et 12 mégapixels maximum.');
        if(!extension_loaded('gd'))throw new RuntimeException('Le traitement des couvertures est temporairement indisponible.');
        $image=@imagecreatefromstring($raw);if(!$image)throw new InvalidArgumentException('Image endommagée.');
        $ratio=min(1,1400/max($info[0],$info[1]));$w=max(1,(int)round($info[0]*$ratio));$h=max(1,(int)round($info[1]*$ratio));
        $dst=imagecreatetruecolor($w,$h);
        imagefill($dst,0,0,imagecolorallocate($dst,255,255,255));
        imagealphablending($dst,true);
        imagecopyresampled($dst,$image,0,0,0,0,$w,$h,$info[0],$info[1]);
        ob_start();$ok=imagejpeg($dst,null,86);$result=ob_get_clean();
        if(!$ok||!is_string($result)||strlen($result)>self::MAX_BYTES)throw new RuntimeException('Impossible de préparer la couverture.');
        return $result;
    }
    public static function url(array $config,int $id):string
    {
        if($id<1)throw new InvalidArgumentException('Fiche introuvable.');
        // Fixed trusted origins; never construct a QR payload from the Host header.
        $origin='https://librairie.lepotager.org';
        if(($config['env']??'production')!=='production'&&($config['stripe_connect_origin']??'')==='https://stripe-test-librairie.lepotager.org')$origin=$config['stripe_connect_origin'];
        return $origin.'/livre-auteur.php?id='.$id;
    }
    public static function qr(array $config,int $id,string $format):string
    {
        if(!in_array($format,['png','svg'],true))throw new InvalidArgumentException('Format QR invalide.');
        $autoload=dirname(__DIR__).'/vendor/autoload.php';
        if(is_file($autoload))require_once $autoload;
        if(!class_exists(\Endroid\QrCode\QrCode::class))throw new RuntimeException('Le générateur de QR codes est temporairement indisponible.');
        $qr=new \Endroid\QrCode\QrCode(data:self::url($config,$id),errorCorrectionLevel:\Endroid\QrCode\ErrorCorrectionLevel::Medium,size:720,margin:96);
        $writer=$format==='svg'?new \Endroid\QrCode\Writer\SvgWriter():new \Endroid\QrCode\Writer\PngWriter();
        return $writer->write($qr)->getString();
    }
}
