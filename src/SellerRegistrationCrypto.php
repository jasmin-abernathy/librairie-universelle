<?php
declare(strict_types=1);

/** Encrypts the entire contractual identity envelope, not only a filename. */
final class SellerRegistrationCrypto
{
    private function __construct(private string $key) {}
    private static function path(array $config): string
    {
        $path=(string)($config['seller_registration_key_path']??dirname((string)$config['database_path']).'/seller-registration.key');
        $dir=realpath(dirname($path));$public=realpath(dirname(__DIR__).'/public');
        $docroot=!empty($_SERVER['DOCUMENT_ROOT'])?realpath((string)$_SERVER['DOCUMENT_ROOT']):false;
        if(!$dir || !$public || $path==='' || !str_starts_with($path,'/') || $dir===$public||str_starts_with($dir,$public.'/')||($docroot&&($dir===$docroot||str_starts_with($dir,$docroot.'/')))||is_link($path))
            throw new RuntimeException('Coffre des inscriptions indisponible.');
        return $path;
    }
    /** Only the server's CLI provisioner may create the private key. */
    public static function initialize(array $config,PDO $pdo): void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Provisionnement réservé au serveur.');
        $path=self::path($config);
        if(is_file($path)){self::load($config);return;}
        if((int)$pdo->query('SELECT COUNT(*) FROM seller_registrations')->fetchColumn()>0)
            throw new RuntimeException('Clé existante introuvable : restaurer la sauvegarde privée, ne pas la remplacer.');
        $mask=umask(0077);
        try{
            $file=@fopen($path,'xb');
            if(!$file)throw new RuntimeException('Impossible de créer la clé privée.');
            try{
                if(!chmod($path,0600)||fwrite($file,random_bytes(32))!==32)throw new RuntimeException('Création de clé impossible.');
                fflush($file);
            }finally{fclose($file);}
        }finally{umask($mask);}
        self::load($config);
    }
    public static function load(array $config): self
    {
        if(!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt'))throw new RuntimeException('Coffre des inscriptions indisponible.');
        $path=self::path($config);
        clearstatcache(true,$path);
        if(!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0||filesize($path)!==32)
            throw new RuntimeException('Coffre des inscriptions indisponible.');
        $key=@file_get_contents($path);
        if(!is_string($key)||strlen($key)!==32)throw new RuntimeException('Coffre des inscriptions indisponible.');
        return new self($key);
    }
    /** Encrypted, server-only legal identity of the contractual operator. */
    public static function operator(array $config): string
    {
        $path=self::path($config).'.operator';
        if(is_link($path)||!is_file($path)||(fileperms($path)&0077)!==0||filesize($path)>8192)
            throw new RuntimeException('Identité de l’exploitant non configurée.');
        $raw=@file_get_contents($path);$data=self::load($config)->decrypt('contract-operator',(string)$raw);
        $identity=(string)($data['identity']??'');
        if(mb_strlen($identity)<40||mb_strlen($identity)>1000)throw new RuntimeException('Identité de l’exploitant invalide.');
        return $identity;
    }
    public static function provisionOperator(array $config,string $identity): void
    {
        if(PHP_SAPI!=='cli'||mb_strlen($identity)<40||mb_strlen($identity)>1000)throw new RuntimeException('Identité de l’exploitant invalide.');
        $path=self::path($config).'.operator';
        if(is_file($path)){self::operator($config);return;}
        if(is_link($path))throw new RuntimeException('Chemin privé invalide.');
        $cipher=self::load($config)->encrypt('contract-operator',['identity'=>$identity]);$mask=umask(0077);
        try{
            $file=@fopen($path,'xb');if(!$file)throw new RuntimeException('Impossible de provisionner l’identité.');
            try{if(!chmod($path,0600)||fwrite($file,$cipher)!==strlen($cipher))throw new RuntimeException('Écriture impossible.');}
            finally{fclose($file);}
        }finally{umask($mask);}
        self::operator($config);
    }
    private static function ad(string $key): string{return 'librairie-seller-registration-v1:'.$key;}
    public function encrypt(string $sellerKey,array $identity): string
    {
        $nonce=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(json_encode($identity,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),self::ad($sellerKey),$nonce,$this->key));
    }
    public function decrypt(string $sellerKey,string $cipher): array
    {
        $b=base64_decode($cipher,true);$n=SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if(!is_string($b)||strlen($b)<$n+16)throw new RuntimeException('Dossier chiffré illisible.');
        $plain=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($b,$n),self::ad($sellerKey),substr($b,0,$n),$this->key);
        if(!is_string($plain))throw new RuntimeException('Dossier chiffré illisible.');
        $result=json_decode($plain,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($result))throw new RuntimeException('Dossier chiffré illisible.');
        return $result;
    }
    public function emailTag(string $email): string{return hash_hmac('sha256','email:'.mb_strtolower(trim($email),'UTF-8'),$this->key);}
}
