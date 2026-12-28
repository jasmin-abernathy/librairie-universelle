<?php
declare(strict_types=1);

/** Identity only: no payment secrets or payment actions. Never keep raw recovery codes in SQLite. */
final class SiteAccounts
{
    private static ?self $instance=null;
    public function __construct(private PDO $pdo,private array $config,private ?Closure $mailer=null){}
    public static function boot(PDO $pdo,array $config):void{self::$instance=new self($pdo,$config);}
    public static function get():self{if(!self::$instance)throw new RuntimeException('Authentification indisponible.');return self::$instance;}
    private function one(string $sql,array $args=[]):?array{$s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetch(PDO::FETCH_ASSOC)?:null;}
    private function run(string $sql,array $args=[]):int{$s=$this->pdo->prepare($sql);$s->execute($args);return $s->rowCount();}
    private function atomic(Closure $f):mixed{$this->pdo->exec('BEGIN IMMEDIATE');try{$r=$f();$this->pdo->exec('COMMIT');return $r;}catch(Throwable $e){$this->pdo->exec('ROLLBACK');throw $e;}}
    private static function email(string $s):string{return strtolower(trim($s));}
    private static function user(string $s):string{return strtolower(trim($s));}
    private static function validateEmail(string $s):void{if(strlen($s)>254||!filter_var($s,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Adresse e-mail invalide.');}
    private static function validateUser(string $s):void{if(!preg_match('/\A[a-z0-9][a-z0-9_.-]{2,39}\z/D',$s))throw new InvalidArgumentException('Choisissez un pseudo de 3 à 40 caractères (lettres, chiffres, point, tiret ou soulignement).');}
    public static function password(string $s):string{if(strlen($s)<12||strlen($s)>72)throw new InvalidArgumentException('Le mot de passe doit comporter de 12 à 72 octets.');return password_hash($s,PASSWORD_DEFAULT);}
    private function account(int $id):?array{return $this->one('SELECT * FROM site_accounts WHERE id=?',[$id]);}
    private function lookup(string $role,string $login):?array{
        $email=self::email($login);
        if($role==='seller')$email=filter_var($email,FILTER_VALIDATE_EMAIL)?SellerRegistrationCrypto::load($this->config)->emailTag($email):'!';
        return $this->one('SELECT * FROM site_accounts WHERE role=? AND (email=? OR username=?)',[$role,$email,self::user($login)]);
    }
    public function subjectAccount(string $role,string $subject):?array{return $this->one('SELECT * FROM site_accounts WHERE role=? AND subject=?',[$role,$subject]);}
    private function eligibleSeller(string $key):?array{
        return $this->one("SELECT r.seller_key,r.identity_cipher FROM seller_registrations r JOIN seller_commission_access a ON a.seller_key=r.seller_key JOIN seller_agreements g ON g.seller_key=r.seller_key LEFT JOIN seller_commission_profiles p ON p.seller_key=r.seller_key WHERE r.seller_key=? AND r.status='approved' AND r.checked_at IS NOT NULL AND COALESCE(p.own_sales,0)=0",[$key]);
    }
    private function eligible(array $a):bool{
        return match($a['role']){
            'seller'=>!!$this->eligibleSeller((string)$a['subject']),
            'admin'=>!!$this->one('SELECT id FROM admin_accounts WHERE id=?',[(int)$a['subject']]),
            'buyer'=>true,default=>false
        };
    }
    /** DB-backed independent per-IP, per-identity and global fixed-window limits. */
    public function permit(string $scope,string $identity='',int $max=6):bool{
        return $this->atomic(function()use($scope,$identity,$max){
            $window=intdiv(time(),900);
            $this->run('DELETE FROM site_account_limits WHERE window<?',[$window-4]);
            $this->run('DELETE FROM site_account_tokens WHERE expires<=?',[time()]);
            $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
            foreach([[$scope.':ip:'.$ip,12],[$scope.':global',200],[$scope.':id:'.$identity,$max]] as [$key,$limit]){
                if(!$this->run('INSERT INTO site_account_limits(tag,window,count) VALUES(?,?,1) ON CONFLICT(tag,window) DO UPDATE SET count=count+1 WHERE count<?',[hash('sha256',$key),$window,$limit]))return false;
            }
            return true;
        });
    }
    private function deliver(string $email,string $message):bool{
        if($this->mailer)return ($this->mailer)($email,$message);
        if(($this->config['env']??'')==='testing')return false;
        return @mail($email,'Librairie universelle - votre compte',$message,"Content-Type: text/plain; charset=UTF-8\r\nFrom: contact@lepotager.org");
    }
    public function request(string $role,string $purpose,string $email):void{
        $email=self::email($email);
        if(!in_array($role,['buyer','seller','admin'],true)||!in_array($purpose,['signup','seller','reset'],true)||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254)return;
        if(!$this->permit('mail:'.$purpose,$role.':'.$email,3))return;
        $account=$this->lookup($role,$email);$subject=null;
        if($purpose==='reset'){
            if(!$account&&$role==='admin'){
                $legacy=$this->one('SELECT id,email FROM admin_accounts WHERE email=?',[$email]);
                if(!$legacy||$this->subjectAccount('admin',(string)$legacy['id']))return;
                $subject=(string)$legacy['id'];$email=$legacy['email'];
            }elseif(!$account||!$this->eligible($account))return;
            else if($role==='seller'){
                $seller=$this->eligibleSeller((string)$account['subject']);if(!$seller)return;
                $identity=SellerRegistrationCrypto::load($this->config)->decrypt($seller['seller_key'],$seller['identity_cipher']);
                $email=self::email((string)($identity['private_email']??''));self::validateEmail($email);
            }else $email=$account['email'];
        }
        elseif($purpose==='signup'){if($role!=='buyer'||$account)return;}
        else{
            if($role!=='seller'||$account)return;
            $crypto=SellerRegistrationCrypto::load($this->config);
            $q=$this->pdo->prepare("SELECT seller_key FROM seller_registrations WHERE email_tag=? AND status='approved' LIMIT 2");$q->execute([$crypto->emailTag($email)]);$rows=$q->fetchAll(PDO::FETCH_COLUMN);
            if(count($rows)!==1||!($seller=$this->eligibleSeller((string)$rows[0]))||$this->subjectAccount('seller',$seller['seller_key']))return;
            $identity=$crypto->decrypt($seller['seller_key'],$seller['identity_cipher']);
            if(!hash_equals($email,self::email((string)($identity['private_email']??''))))return;
            $subject=$seller['seller_key'];
        }
        $storedEmail=$role==='seller'?SellerRegistrationCrypto::load($this->config)->emailTag($email):$email;
        $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
        $this->run('INSERT INTO site_account_tokens(token_hash,purpose,role,email,subject,account_id,version,expires) VALUES(?,?,?,?,?,?,?,?)',[$hash,$purpose,$role,$storedEmail,$subject,$account['id']??null,$account['version']??null,time()+900]);
        $message="Voici votre code temporaire à saisir sur le formulaire de la Librairie universelle :\n\n".$token."\n\nValable 15 minutes et utilisable une fois. Si vous n’avez pas demandé ce code, ignorez ce message.";
        try{if(!$this->deliver($email,$message))$this->run('DELETE FROM site_account_tokens WHERE token_hash=?',[$hash]);}
        catch(Throwable){$this->run('DELETE FROM site_account_tokens WHERE token_hash=?',[$hash]);}
    }
    private function token(string $role,string $purpose,string $code):?array{
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$code))return null;
        return $this->one('SELECT * FROM site_account_tokens WHERE token_hash=? AND role=? AND purpose=? AND expires>?',[hash('sha256',$code),$role,$purpose,time()]);
    }
    public function confirmEmail(string $role,string $purpose,string $code):?array{
        if(!$this->permit('mail-code',$role,40))return null;
        return $this->token($role,$purpose,strtolower(trim($code)));
    }
    private function insert(string $role,?string $subject,string $email,string $username,string $hash):int{
        if($role==='seller'){if(!preg_match('/\A[a-f0-9]{64}\z/D',$email))throw new InvalidArgumentException('Dossier indisponible.');}else self::validateEmail($email);
        self::validateUser($username);
        if($this->one('SELECT id FROM site_accounts WHERE role=? AND email=?',[$role,$email])||$this->lookup($role,$username)||($subject!==null&&$this->subjectAccount($role,$subject)))throw new InvalidArgumentException('Adresse ou pseudo indisponible. Connectez-vous ou choisissez un autre pseudo.');
        $this->run('INSERT INTO site_accounts(role,subject,email,username,password_hash) VALUES(?,?,?,?,?)',[$role,$subject,$email,$username,$hash]);
        return (int)$this->pdo->lastInsertId();
    }
    public function register(string $role,string $code,string $username,string $password):int{
        if(!in_array($role,['seller','buyer'],true)||!$this->permit('register',$role,40))throw new InvalidArgumentException('Réessayez plus tard.');
        $hash=self::password($password);$purpose=$role==='seller'?'seller':'signup';
        return $this->atomic(function()use($role,$code,$username,$hash,$purpose){
            $t=$this->token($role,$purpose,strtolower(trim($code)));
            if(!$t||($role==='seller'&&!$this->eligibleSeller((string)$t['subject'])))throw new InvalidArgumentException('Code invalide ou expiré.');
            $id=$this->insert($role,$t['subject'],$t['email'],self::user($username),$hash);
            $this->run('DELETE FROM site_account_tokens WHERE role=? AND email=?',[$role,$t['email']]);
            return $id;
        });
    }
    /** Only after the existing private administrator password or one-use setup token was verified. */
    public function migrateAdmin(int $adminId,string $password):int{
        return $this->atomic(function()use($adminId,$password){
            $row=$this->one('SELECT email,password_hash FROM admin_accounts WHERE id=?',[$adminId]);
            if(!$row||$this->subjectAccount('admin',(string)$adminId)||!password_verify($password,$row['password_hash']))throw new InvalidArgumentException('Connexion indisponible.');
            $name='admin-'.bin2hex(random_bytes(5));
            return $this->insert('admin',(string)$adminId,self::email($row['email']),$name,$row['password_hash']);
        });
    }
    public function login(string $role,string $login,string $password):?int{
        $login=trim($login);if(strlen($login)>254||strlen($password)>256||!$this->permit('password',$role.':'.strtolower($login)))return null;
        $a=$this->lookup($role,$login);
        // Constant-cost dummy password verification for unknown identifiers.
        $valid=password_verify($password,$a['password_hash']??'$2y$10$uW70wL1B4uPaTj1AX0fx6.DmM4Y4aNoW6jLaiv94yn25RYkILrYde');
        if(!$a||!$valid||!$this->eligible($a))return null;
        if(password_needs_rehash($a['password_hash'],PASSWORD_DEFAULT))$this->run('UPDATE site_accounts SET password_hash=? WHERE id=? AND password_hash=?',[password_hash($password,PASSWORD_DEFAULT),$a['id'],$a['password_hash']]);
        return (int)$a['id'];
    }
    public function reset(string $role,string $code,string $password):bool{
        if(!$this->permit('reset',$role,40))return false;
        $hash=self::password($password);
        return $this->atomic(function()use($role,$code,$hash){
            $t=$this->token($role,'reset',strtolower(trim($code)));if(!$t)return false;
            if($role==='admin'&&$t['account_id']===null&&$t['subject']!==null){
                $legacy=$this->one('SELECT id,email FROM admin_accounts WHERE id=? AND email=?',[(int)$t['subject'],$t['email']]);
                if(!$legacy||$this->subjectAccount('admin',$t['subject']))return false;
                $this->insert('admin',$t['subject'],$t['email'],'admin-'.bin2hex(random_bytes(5)),$hash);
                $this->run('UPDATE admin_accounts SET password_hash=? WHERE id=?',[$hash,$legacy['id']]);
                $this->run('DELETE FROM site_account_tokens WHERE role=? AND email=?',[$role,$t['email']]);return true;
            }
            if(!($a=$this->account((int)$t['account_id']))||!$this->eligible($a)||(int)$t['version']!==(int)$a['version'])return false;
            $this->run('UPDATE site_accounts SET password_hash=?,version=version+1 WHERE id=?',[$hash,$a['id']]);
            if($role==='admin')$this->run('UPDATE admin_accounts SET password_hash=? WHERE id=?',[$hash,(int)$a['subject']]);
            $this->run('DELETE FROM site_account_tokens WHERE role=? AND email=?',[$role,$a['email']]);
            return true; // MFA stays enabled; no automatic sign-in.
        });
    }
    public static function newSecret():string{
        $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$bytes=random_bytes(20);$v=0;$bits=0;$out='';
        foreach(unpack('C*',$bytes) as $b){$v=($v<<8)|$b;$bits+=8;while($bits>=5){$bits-=5;$out.=$alphabet[($v>>$bits)&31];}$v&=(1<<$bits)-1;}
        return $out;
    }
    public static function totp(string $secret,int $step):string{
        if(!preg_match('/\A[A-Z2-7]{32}\z/D',$secret)||$step<0)throw new InvalidArgumentException('Clé TOTP invalide.');
        $v=0;$bits=0;$raw='';$alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        foreach(str_split($secret) as $ch){$v=($v<<5)|strpos($alphabet,$ch);$bits+=5;if($bits>=8){$bits-=8;$raw.=chr(($v>>$bits)&255);$v&=(1<<$bits)-1;}}
        $mac=hash_hmac('sha1',pack('N2',intdiv($step,4294967296),$step%4294967296),$raw,true);
        $off=ord($mac[19])&15;$num=unpack('N',substr($mac,$off,4))[1]&0x7fffffff;
        return str_pad((string)($num%1000000),6,'0',STR_PAD_LEFT);
    }
    private function counter(string $secret,string $code,int $last=-1):?int{
        if(!preg_match('/\A[0-9]{6}\z/D',$code))return null;$now=intdiv(time(),30);
        foreach([$now,$now-1,$now+1] as $step)if($step>$last&&hash_equals(self::totp($secret,$step),$code))return $step;
        return null;
    }
    /** Private key outside DocumentRoot. Atomic first creation, never stored in git or DB. */
    private function key():string{
        $dir=realpath(dirname((string)$this->config['database_path']));$public=realpath(dirname(__DIR__).'/public');$doc=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false;
        if(!$dir||!$public||$dir===$public||str_starts_with($dir,$public.'/')||($doc&&($dir===$doc||str_starts_with($dir,$doc.'/'))))throw new RuntimeException('Coffre indisponible.');
        $path=$dir.'/site-mfa.key';
        if(is_link($path))throw new RuntimeException('Coffre indisponible.');
        if(!is_file($path)){
            if($this->one('SELECT id FROM site_accounts WHERE totp_cipher IS NOT NULL LIMIT 1')||$this->one('SELECT account_id FROM site_buyer_orders LIMIT 1'))throw new RuntimeException('Coffre indisponible.');
            $mask=umask(0077);try{$f=@fopen($path,'xb');if($f){try{if(!chmod($path,0600)||fwrite($f,random_bytes(32))!==32)throw new RuntimeException('Coffre indisponible.');fflush($f);}finally{fclose($f);}}}finally{umask($mask);}
        }
        clearstatcache(true,$path);if(is_link($path)||!is_file($path)||(fileperms($path)&0077)!==0||filesize($path)!==32)throw new RuntimeException('Coffre indisponible.');
        $key=file_get_contents($path);if(!is_string($key)||strlen($key)!==32)throw new RuntimeException('Coffre indisponible.');return $key;
    }
    private function crypt(int $id,string $secret):string{$n=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);return base64_encode($n.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret,'site-mfa:'.$id,$n,$this->key()));}
    private function decrypt(array $a):string{$raw=base64_decode((string)$a['totp_cipher'],true);$n=SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;if(!$raw||strlen($raw)<$n+16)throw new RuntimeException('Coffre indisponible.');$s=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,$n),'site-mfa:'.$a['id'],substr($raw,0,$n),$this->key());if(!is_string($s))throw new RuntimeException('Coffre indisponible.');return $s;}
    public function begin(int $id):void{
        $a=$this->account($id);if(!$a||!$this->eligible($a))throw new InvalidArgumentException('Accès indisponible.');
        Csrf::token();session_regenerate_id(true);
        $_SESSION['site_pending']=['id'=>$id,'version'=>(int)$a['version'],'until'=>time()+600];
        unset($_SESSION['site_mfa_seed'],$_SESSION['site_backup_display']);
        $this->clear($a['role']);
    }
    public function pending(string $role):?array{
        $p=$_SESSION['site_pending']??null;if(!is_array($p)||($p['until']??0)<time())return null;
        $a=$this->account((int)$p['id']);return $a&&$a['role']===$role&&(int)$p['version']===(int)$a['version']&&$this->eligible($a)?$a:null;
    }
    public function enrollmentSecret(string $role):string{
        $a=$this->pending($role);if(!$a||$a['totp_cipher'])throw new InvalidArgumentException('Configuration indisponible.');
        return $_SESSION['site_mfa_seed']??=self::newSecret();
    }
    public function enroll(string $role,string $code,?string $username=null):?array{
        $a=$this->pending($role);if(!$a||$a['totp_cipher']||!$this->permit('mfa',(string)$a['id']))return null;
        $seed=$_SESSION['site_mfa_seed']??'';if(!$seed||($counter=$this->counter($seed,$code))===null)return null;
        if($username!==null){$username=self::user($username);self::validateUser($username);}
        $codes=$this->atomic(function()use($a,$seed,$counter,$username){
            if($username!==null&&($other=$this->lookup($a['role'],$username))&&(int)$other['id']!==(int)$a['id'])throw new InvalidArgumentException('Ce pseudo est indisponible.');
            $count=$this->run('UPDATE site_accounts SET totp_cipher=?,totp_last=?,username=COALESCE(?,username),version=version+1 WHERE id=? AND version=? AND totp_cipher IS NULL',[$this->crypt((int)$a['id'],$seed),$counter,$username,$a['id'],$a['version']]);
            if(!$count)return null;
            $codes=[];for($i=0;$i<10;$i++){$raw=bin2hex(random_bytes(10));$codes[]=implode('-',str_split($raw,5));$this->run('INSERT INTO site_account_recovery(account_id,code_hash) VALUES(?,?)',[$a['id'],hash('sha256',$raw)]);}
            return $codes;
        });
        if(!$codes)return null;
        $this->complete((int)$a['id'],(int)$a['version']+1);$_SESSION['site_backup_display']=['role'=>$role,'codes'=>$codes,'until'=>time()+300];return $codes;
    }
    private static function normalizeBackup(string $s):string{return strtolower(str_replace(['-',' '],'',trim($s)));}
    public function verifySecond(string $role,string $code):bool{
        $a=$this->pending($role);if(!$a||!$a['totp_cipher']||!$this->permit('mfa',(string)$a['id']))return false;
        $code=trim($code);
        $ok=$this->atomic(function()use($a,$code){
            $fresh=$this->account((int)$a['id']);if(!$fresh||(int)$fresh['version']!==(int)$a['version'])return false;
            if(preg_match('/\A[0-9]{6}\z/D',$code)){
                $step=$this->counter($this->decrypt($fresh),$code,(int)$fresh['totp_last']);
                return $step!==null&&$this->run('UPDATE site_accounts SET totp_last=? WHERE id=? AND totp_last<?',[$step,$a['id'],$step])===1;
            }
            $raw=self::normalizeBackup($code);
            return preg_match('/\A[a-f0-9]{20}\z/D',$raw)&&$this->run('DELETE FROM site_account_recovery WHERE account_id=? AND code_hash=?',[$a['id'],hash('sha256',$raw)])===1;
        });
        if(!$ok)return false;$this->complete((int)$a['id'],(int)$a['version']);return true;
    }
    public function skipBuyer():bool{$a=$this->pending('buyer');if(!$a||$a['totp_cipher'])return false;$this->complete((int)$a['id'],(int)$a['version']);return true;}
    private function complete(int $id,int $expectedVersion):void{
        $a=$this->account($id);if(!$a||(int)$a['version']!==$expectedVersion||!$this->eligible($a)||($a['role']!=='buyer'&&!$a['totp_cipher']))throw new RuntimeException('Accès indisponible.');
        session_regenerate_id(true);$now=time();
        $_SESSION['site_accounts'][$a['role']]=['id'=>$id,'version'=>(int)$a['version'],'issued'=>$now,'seen'=>$now];
        $_SESSION['csrf_token']=bin2hex(random_bytes(32));
        unset($_SESSION['site_pending'],$_SESSION['site_mfa_seed'],$_SESSION['seller_commission_code'],$_SESSION['librairie_admin_id'],$_SESSION['librairie_admin_seen_at'],$_SESSION['librairie_admin_issued_at']);
    }
    public function current(string $role):?array{
        Csrf::token();$s=$_SESSION['site_accounts'][$role]??null;$now=time();
        if(!is_array($s)||$now-(int)$s['seen']>3600||$now-(int)$s['issued']>43200){$this->clear($role);return null;}
        $a=$this->account((int)$s['id']);
        if(!$a||$a['role']!==$role||(int)$s['version']!==(int)$a['version']||!$this->eligible($a)||($role!=='buyer'&&!$a['totp_cipher'])){$this->clear($role);return null;}
        $_SESSION['site_accounts'][$role]['seen']=$now;return $a;
    }
    public function clear(string $role):void{unset($_SESSION['site_accounts'][$role]);if($role==='seller')unset($_SESSION['seller_commission_code']);if($role==='admin')unset($_SESSION['librairie_admin_id'],$_SESSION['librairie_admin_seen_at'],$_SESSION['librairie_admin_issued_at']);}
    public function seller():?string{$a=$this->current('seller');return $a?(string)$a['subject']:null;}
    public function startBuyerMfa(string $password):bool{$a=$this->current('buyer');if(!$a||$a['totp_cipher']||!$this->permit('mfa-enable',(string)$a['id'])||!password_verify($password,$a['password_hash']))return false;$this->begin((int)$a['id']);return true;}
    /** Link only a proven order. The private code stays encrypted, never in the account URL. */
    public function linkBuyerOrder(string $ref,string $code,object $orders):bool{
        $a=$this->current('buyer');if(!$a||!$orders->buyer($ref,$code))return false;
        $nonce=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher=base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($code,'site-order:'.$a['id'].':'.$ref,$nonce,$this->key()));
        $this->run('INSERT INTO site_buyer_orders(account_id,ref,code_cipher) VALUES(?,?,?) ON CONFLICT(account_id,ref) DO UPDATE SET code_cipher=excluded.code_cipher',[$a['id'],$ref,$cipher]);return true;
    }
    public function linkedBuyerCode(string $ref):?string{
        $a=$this->current('buyer');if(!$a)return null;
        $row=$this->one('SELECT code_cipher FROM site_buyer_orders WHERE account_id=? AND ref=?',[$a['id'],$ref]);if(!$row)return null;
        $raw=base64_decode($row['code_cipher'],true);$n=SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if(!$raw||strlen($raw)<$n+16)return null;
        $code=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,$n),'site-order:'.$a['id'].':'.$ref,substr($raw,0,$n),$this->key());
        return is_string($code)?$code:null;
    }
    public function buyerRefs():array{
        $a=$this->current('buyer');if(!$a)return [];
        $q=$this->pdo->prepare('SELECT ref FROM site_buyer_orders WHERE account_id=? ORDER BY rowid DESC');$q->execute([$a['id']]);return $q->fetchAll(PDO::FETCH_COLUMN);
    }
    public function changeUsername(string $role,string $username,string $password):bool{
        $a=$this->current($role);if(!$a||!$this->permit('profile',(string)$a['id'])||!password_verify($password,$a['password_hash']))return false;
        $username=self::user($username);self::validateUser($username);
        return $this->atomic(function()use($a,$username){$other=$this->lookup($a['role'],$username);if($other&&(int)$other['id']!==(int)$a['id'])return false;return $this->run('UPDATE site_accounts SET username=? WHERE id=?',[$username,$a['id']])===1;});
    }
}
