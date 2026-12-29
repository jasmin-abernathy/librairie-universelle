<?php
declare(strict_types=1);
require_once __DIR__.'/VergerSocialDrm.php';

/** Originals stay in private SQLite storage. No public file URLs. */
final class AuthorBookEpub
{
    public const MAX_BYTES=10485760;
    public static function uploadLimit():int
    {
        $limit=self::MAX_BYTES;
        foreach(['upload_max_filesize','post_max_size'] as $setting){
            $size=ini_parse_quantity((string)ini_get($setting));if($size>0)$limit=min($limit,$size);
        }
        return $limit;
    }
    public static function upload(?array $file):?string
    {
        if(!$file||($file['error']??null)===UPLOAD_ERR_NO_FILE)return null;
        if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new InvalidArgumentException('Le dépôt EPUB a échoué. Vérifiez la taille du fichier.');
        return $file['tmp_name'];
    }
    public static function validate(string $path):array
    {
        $size=filesize($path);
        if($size===false||$size<22||$size>self::MAX_BYTES)throw new InvalidArgumentException('EPUB de 10 Mio maximum.');
        $inspect=VergerEpubWatermark::inspect($path);
        if($inspect['codes']!==[])throw new InvalidArgumentException('Déposez un EPUB original sans marquage Verger.');
        $probe=tempnam(sys_get_temp_dir(),'lib-epub-check-');
        if($probe===false)throw new RuntimeException('Stockage temporaire indisponible.');
        try {VergerEpubWatermark::mark($path,$probe,VergerEpubWatermark::newCode(),!$inspect['fixed_layout']);}
        finally {unlink($probe);}
        $bytes=file_get_contents($path);
        if($bytes===false||!hash_equals($inspect['sha256'],hash('sha256',$bytes)))throw new RuntimeException('Lecture EPUB impossible.');
        return [$bytes,$inspect['sha256']];
    }
    public static function save(PDO $pdo,int $id,array $data):void
    {
        $s=$pdo->prepare('INSERT INTO author_listing_epubs(listing_id,content,sha256) VALUES(?,?,?)');
        $s->bindValue(1,$id,PDO::PARAM_INT);$s->bindValue(2,$data[0],PDO::PARAM_LOB);$s->bindValue(3,$data[1]);$s->execute();
    }
    public static function original(PDO $pdo,int $id):?string
    {
        $s=$pdo->prepare('SELECT content,sha256 FROM author_listing_epubs WHERE listing_id=?');$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
        if(!$r)return null;
        if(!hash_equals($r['sha256'],hash('sha256',$r['content'])))throw new RuntimeException('Fichier EPUB altéré.');
        return $r['content'];
    }
    /** Caller must verify the paid order on Stripe first. */
    public static function personalized(PDO $pdo,int $id,string $ref):string
    {
        $bytes=self::original($pdo,$id);
        if($bytes===null)throw new RuntimeException('Fichier EPUB indisponible.');
        $source=tempnam(sys_get_temp_dir(),'lib-epub-');$output=tempnam(sys_get_temp_dir(),'lib-copy-');
        try {
            if($source===false||$output===false)throw new RuntimeException('Stockage temporaire indisponible.');
            chmod($source,0600);chmod($output,0600);
            if(file_put_contents($source,$bytes)!==strlen($bytes))throw new RuntimeException('Écriture temporaire impossible.');
            $info=VergerEpubWatermark::inspect($source);
            (new VergerSocialDrm($pdo))->issue($source,$output,'ebook:'.$ref,!$info['fixed_layout']);
            $copy=file_get_contents($output);if($copy===false)throw new RuntimeException('Copie EPUB indisponible.');
            return $copy;
        } finally {if(is_string($source))unlink($source);if(is_string($output))unlink($output);}
    }
}
