<?php
declare(strict_types=1);
require_once __DIR__.'/SellerRegistrationCrypto.php';
require_once __DIR__.'/OnlineBookOrders.php';

/** Recovery codes are hashed, single-use, short-lived, and bound to the access
 * credential that existed at issuance. No authority is granted by requesting mail. */
final class AccessRecovery
{
    public const TTL=900;
    public function __construct(private PDO $pdo,private ?SellerRegistrationCrypto $crypto,private ?OnlineBookOrders $orders,private Closure $deliver){}
    private function one(string $sql,array $args):?array{
        $s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetch(PDO::FETCH_ASSOC)?:null;
    }
    private function run(string $sql,array $args):int{
        $s=$this->pdo->prepare($sql);$s->execute($args);return $s->rowCount();
    }
    private function transaction(Closure $fn):mixed{
        $this->pdo->exec('BEGIN IMMEDIATE');
        try{$result=$fn();$this->pdo->exec('COMMIT');return $result;}
        catch(Throwable $e){$this->pdo->exec('ROLLBACK');throw $e;}
    }
    private function limit(string $key,int $max,int $now):bool{
        $bucket=intdiv($now,3600);$tag=hash('sha256',$key);
        $this->run('INSERT INTO access_recovery_limits(tag,bucket,attempts) VALUES(?,?,1) ON CONFLICT(tag,bucket) DO UPDATE SET attempts=attempts+1 WHERE attempts<?',[$tag,$bucket,$max]);
        return $this->one('SELECT changes() AS n',[])['n']>0;
    }
    private function throttle(string $key,string $ip,int $now):bool{
        return $this->transaction(function()use($key,$ip,$now){
            $this->run('DELETE FROM access_recovery_limits WHERE bucket<?',[intdiv($now,3600)-2]);
            $this->run('DELETE FROM access_recovery_tokens WHERE expires_at<=?',[$now]);
            if(!$this->limit('ip:'.$ip,8,$now)||!$this->limit('global',80,$now))return false;
            return $this->limit($key,3,$now);
        });
    }
    private static function normalized(string $email):string{return strtolower(trim($email));}
    public function request(string $kind,string $email,string $ref,string $ip):void{
        $email=trim($email);$ref=strtolower(trim($ref));$now=time();
        if(!in_array($kind,['seller','buyer'],true)||strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL)||($kind==='buyer'&&!preg_match('/\A[a-f0-9]{32}\z/D',$ref)))return;
        if($kind==='seller'&&!$this->crypto)return;
        $tag=$kind==='seller'?$this->crypto->emailTag($email):$ref;
        if(!$this->throttle($kind.':'.$tag,$ip,$now))return;
        if($kind==='seller'){
            $s=$this->pdo->prepare("SELECT r.seller_key,r.identity_cipher,a.token_hash FROM seller_registrations r JOIN seller_commission_access a ON a.seller_key=r.seller_key JOIN seller_agreements g ON g.seller_key=r.seller_key LEFT JOIN seller_commission_profiles p ON p.seller_key=r.seller_key WHERE r.email_tag=? AND r.status='approved' AND r.checked_at IS NOT NULL AND COALESCE(p.own_sales,0)=0 LIMIT 2");
            $s->execute([$tag]);$rows=$s->fetchAll(PDO::FETCH_ASSOC);if(count($rows)!==1)return;
            $row=$rows[0];$target=$row['seller_key'];$old=$row['token_hash'];
            $identity=$this->crypto->decrypt($target,$row['identity_cipher']);$destination=(string)($identity['private_email']??'');
        }else{
            $row=$this->orders?->order($ref);if(!$row)return;
            $target=$ref;$old=$row['buyer_hash'];$destination=$this->orders->recoveryEmail($ref)??'';
        }
        if(!filter_var($destination,FILTER_VALIDATE_EMAIL)||!hash_equals(self::normalized($destination),self::normalized($email)))return;
        $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
        $this->run('INSERT INTO access_recovery_tokens(token_hash,kind,target,old_hash,expires_at) VALUES(?,?,?,?,?)',[$hash,$kind,$target,$old,$now+self::TTL]);
        try{if(!($this->deliver)($destination,$token,$kind))$this->run('DELETE FROM access_recovery_tokens WHERE token_hash=?',[$hash]);}
        catch(Throwable){$this->run('DELETE FROM access_recovery_tokens WHERE token_hash=?',[$hash]);}
    }
    public function redeem(string $kind,string $token,string $ip):?array{
        $now=time();$token=strtolower(trim($token));
        if(!in_array($kind,['seller','buyer'],true)||!preg_match('/\A[a-f0-9]{64}\z/D',$token)||!$this->throttle('redeem:'.hash('sha256',$token),$ip,$now))return null;
        return $this->transaction(function()use($kind,$token,$now){
            $row=$this->one('SELECT * FROM access_recovery_tokens WHERE token_hash=? AND kind=? AND expires_at>?',[hash('sha256',$token),$kind,$now]);
            if(!$row)return null;
            $target=$row['target'];$old=$row['old_hash'];
            if($kind==='seller'){
                $code=bin2hex(random_bytes(32));
                $n=$this->run("UPDATE seller_commission_access SET token_hash=?,expires_at=? WHERE seller_key=? AND token_hash=? AND EXISTS(SELECT 1 FROM seller_registrations r WHERE r.seller_key=seller_commission_access.seller_key AND r.status='approved' AND r.checked_at IS NOT NULL) AND NOT EXISTS(SELECT 1 FROM seller_commission_profiles p WHERE p.seller_key=seller_commission_access.seller_key AND p.own_sales=1)",[hash('sha256',$code),$now+365*86400,$target,$old]);
                if($n!==1)return null;
            }else{
                $code=$this->orders?->rotateBuyerCode($target,$old);
                if(!$code)return null;
            }
            $this->run('DELETE FROM access_recovery_tokens WHERE kind=? AND target=?',[$kind,$target]);
            return ['target'=>$target,'code'=>$code];
        });
    }
}
