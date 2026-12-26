<?php
declare(strict_types=1);

/** Stripe HTTP boundary. Keys are read from a private file, never logged or returned. */
interface StripeOnlineTransport
{
    public function request(string $method,string $route,array $params=[],?string $account=null,?string $idempotency=null): array;
}

final class StripeOnlineGateway implements StripeOnlineTransport
{
    private string $key;
    public function __construct(string $keyPath, public readonly bool $live)
    {
        $key=self::privateSecret($keyPath);
        if(!preg_match('/\A(?:sk|rk)_'.($live?'live':'test').'_[A-Za-z0-9_]{16,480}\z/D',$key))
            throw new RuntimeException('Configuration Stripe indisponible.');
        $this->key=$key;
    }
    public static function privateSecret(string $path):string
    {
        $p=realpath($path);$root=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
        if(!$p||!is_file($p)||!is_readable($p)||($root&&($p===$root||str_starts_with($p,$root.'/')))||((fileperms($p)&0077)!==0))
            throw new RuntimeException('Fichier secret indisponible ou permissions non privées.');
        $secret=trim((string)file_get_contents($p));
        if($secret==='')throw new RuntimeException('Fichier secret vide.');
        return $secret;
    }
    public function request(string $method,string $route,array $params=[],?string $account=null,?string $idempotency=null): array
    {
        if(!in_array($method,['GET','POST'],true)||!preg_match('~\A/v1/(?:accounts(?:/acct_[A-Za-z0-9]+)?|account_links|checkout/sessions(?:/cs_(?:test|live)_[A-Za-z0-9]+)?|refunds|webhook_endpoints)\z~D',$route)
          ||($account!==null&&!preg_match('/\Aacct_[A-Za-z0-9]+\z/D',$account)))
            throw new InvalidArgumentException('Requête Stripe invalide.');
        $url='https://api.stripe.com'.$route;
        $body=http_build_query($params,'','&',PHP_QUERY_RFC3986);
        if($method==='GET'&&$body!=='')$url.='?'.$body;
        $headers=['Authorization: Bearer '.$this->key];
        if($account!==null)$headers[]='Stripe-Account: '.$account;
        if($idempotency!==null)$headers[]='Idempotency-Key: '.$idempotency;
        $c=curl_init($url);
        curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_HTTPHEADER=>$headers]);
        if($method==='POST')curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body]);
        $raw=curl_exec($c);$status=(int)curl_getinfo($c,CURLINFO_HTTP_CODE);unset($c);
        $result=is_string($raw)?json_decode($raw,true):null;
        if($status<200||$status>=300||!is_array($result))
            throw new RuntimeException('Stripe n’a pas confirmé cette opération (HTTP '.$status.').');
        return $result;
    }
    public static function validWebhook(string $body,string $header,string $secret,?int $now=null):bool
    {
        if(strlen($body)>1048576||!str_starts_with($secret,'whsec_'))return false;
        $parts=[];foreach(explode(',',$header) as $p){$v=explode('=',$p,2);if(count($v)===2)$parts[$v[0]][]=$v[1];}
        $stamp=$parts['t'][0]??'';
        if(!ctype_digit($stamp)||abs(($now??time())-(int)$stamp)>300)return false;
        $expected=hash_hmac('sha256',$stamp.'.'.$body,$secret);
        foreach($parts['v1']??[] as $sig)if(hash_equals($expected,$sig))return true;
        return false;
    }
}
