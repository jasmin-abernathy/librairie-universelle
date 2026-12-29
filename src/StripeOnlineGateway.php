<?php
declare(strict_types=1);

interface StripeOnlineTransport
{
    public function request(string $method,string $route,array $params=[],?string $account=null,?string $idempotency=null): array;
}

/** One SDK instance, pinned API version, mode-specific. */
final class StripeOnlineGateway implements StripeOnlineTransport
{
    public const API_VERSION='2026-12-16.endive';
    private \Stripe\StripeClient $client;
    public function __construct(string $key,private bool $live=false)
    {
        if(!self::validKey($key,$live))throw new RuntimeException('Clé Stripe du mode configuré requise.');
        require_once dirname(__DIR__).'/vendor/autoload.php';
        $this->client=new \Stripe\StripeClient(['api_key'=>$key,'stripe_version'=>self::API_VERSION,'max_network_retries'=>2]);
    }
    public static function testKey(string $key):bool
    {return preg_match('/\A(?:sk|rk)_test_[A-Za-z0-9_]{16,480}\z/D',$key)===1;}
    public static function validKey(string $key,bool $live):bool
    {return $live?preg_match('/\Ark_live_[A-Za-z0-9_]{16,480}\z/D',$key)===1:self::testKey($key);}
    public function request(string $method,string $route,array $params=[],?string $account=null,?string $idempotency=null):array
    {
        if($account!==null&&!preg_match('/\Aacct_[A-Za-z0-9]+\z/D',$account))throw new InvalidArgumentException('Compte Stripe invalide.');
        if($method==='POST'&&(!$idempotency||strlen($idempotency)>255))throw new InvalidArgumentException('Clé d’idempotence requise.');
        $opts=[];
        if($account!==null)$opts['stripe_account']=$account;
        if($idempotency!==null)$opts['idempotency_key']=$idempotency;
        try{
            if($method==='POST'&&$route==='/v2/core/accounts'&&$account===null)
                $r=$this->client->v2->core->accounts->create($params,$opts);
            elseif($method==='GET'&&preg_match('~\A/v2/core/accounts/(acct_[A-Za-z0-9]+)\z~D',$route,$m)&&$account===null)
                $r=$this->client->v2->core->accounts->retrieve($m[1],$params,$opts);
            elseif($method==='POST'&&$route==='/v2/core/account_links'&&$account===null)
                $r=$this->client->v2->core->accountLinks->create($params,$opts);
            elseif($method==='POST'&&$route==='/v1/checkout/sessions'&&$account!==null)
                $r=$this->client->checkout->sessions->create($params,$opts);
            elseif($method==='GET'&&preg_match('~\A/v1/checkout/sessions/(cs_'.($this->live?'live':'test').'_[A-Za-z0-9]+)\z~D',$route,$m)&&$account!==null)
                $r=$this->client->checkout->sessions->retrieve($m[1],$params,$opts);
            elseif($method==='POST'&&$route==='/v1/refunds'&&$account!==null)
                $r=$this->client->refunds->create($params,$opts);
            else throw new InvalidArgumentException('Requête Stripe non autorisée.');
            return $r->toArray();
        }catch(\Stripe\Exception\CardException $e){
            throw new InvalidArgumentException('Le paiement a été refusé. Vérifiez votre moyen de paiement ou réessayez.');
        }catch(\Stripe\Exception\InvalidRequestException $e){
            error_log('Stripe Connect invalid request: '.($e->getStripeCode()??'unknown'));
            throw new RuntimeException('Configuration du paiement à vérifier.');
        }catch(\Stripe\Exception\ApiErrorException $e){
            error_log('Stripe Connect API failure: '.get_class($e));
            throw new RuntimeException('Stripe n’a pas confirmé cette opération. Réessayez.');
        }
    }
    public static function validWebhook(string $body,string $header,string $secret,?int $now=null):bool
    {
        if(strlen($body)>1048576||!str_starts_with($secret,'whsec_')||strlen($secret)<10)return false;
        $parts=[];foreach(explode(',',$header) as $p){$v=explode('=',$p,2);if(count($v)===2)$parts[$v[0]][]=$v[1];}
        $stamp=$parts['t'][0]??'';
        if(!ctype_digit($stamp)||abs(($now??time())-(int)$stamp)>300)return false;
        $expected=hash_hmac('sha256',$stamp.'.'.$body,$secret);
        foreach($parts['v1']??[] as $sig)if(hash_equals($expected,$sig))return true;
        return false;
    }
}
