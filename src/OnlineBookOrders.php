<?php
declare(strict_types=1);
require_once __DIR__.'/StripeOnlineGateway.php';
require_once __DIR__.'/SellerCommissions.php';
require_once __DIR__.'/LetterTrackedPricing.php';

/** Online-only paper orders. Direct charges on the seller's connected account; no escrow or platform payout. */
final class OnlineBookOrders
{
    public const ORIGIN='https://librairie.lepotager.org';
    public const TERMS='2026-12-26-online-v2';
    public function __construct(private PDO $pdo,private ?StripeOnlineTransport $stripe=null,private bool $live=false){}
    public static function modeConfig(array $config,string $mode):array
    {
        if(!in_array($mode,['test','live'],true))throw new InvalidArgumentException('Mode Stripe invalide.');
        $dir=rtrim((string)($config['stripe_online_private_dir']??''),'/');
        $selected=($config['stripe_online_mode']??'test')===$mode;
        return [
            'key'=>$selected&&!empty($config['stripe_online_key_path'])?(string)$config['stripe_online_key_path']:$dir.'/stripe-'.$mode.'.key',
            'webhook'=>$selected&&!empty($config['stripe_online_webhook_path'])?(string)$config['stripe_online_webhook_path']:$dir.'/stripe-'.$mode.'.webhook',
        ];
    }
    public static function configured(array $config):bool
    {
        if(empty($config['online_orders_enabled']))return false;
        try{
            $mode=(string)($config['stripe_online_mode']??'test');$paths=self::modeConfig($config,$mode);
            $key=StripeOnlineGateway::privateSecret($paths['key']);
            $secret=StripeOnlineGateway::privateSecret($paths['webhook']);
            return preg_match('/\A(?:sk|rk)_'.$mode.'_[A-Za-z0-9_]{16,480}\z/D',$key)===1&&str_starts_with($secret,'whsec_');
        }catch(Throwable){return false;}
    }
    public static function fromConfig(PDO $pdo,array $config):self
    {
        $mode=(string)($config['stripe_online_mode']??'test');$paths=self::modeConfig($config,$mode);
        return new self($pdo,self::configured($config)?new StripeOnlineGateway($paths['key'],$mode==='live'):null,$mode==='live');
    }
    /** Webhook processing remains available even when new orders are disabled. */
    public static function fromWebhookConfig(PDO $pdo,array $config,string $mode):self
    {
        $paths=self::modeConfig($config,$mode);
        return new self($pdo,new StripeOnlineGateway($paths['key'],$mode==='live'),$mode==='live');
    }
    private function api():StripeOnlineTransport
    {if(!$this->stripe)throw new RuntimeException('Le paiement en ligne n’est pas disponible.');return $this->stripe;}
    private function one(string $sql,array $args):?array
    {$s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetch(PDO::FETCH_ASSOC)?:null;}
    private function run(string $sql,array $args):void
    {$s=$this->pdo->prepare($sql);$s->execute($args);}
    public function account(string $seller):?array
    {return $this->one('SELECT * FROM online_payment_accounts WHERE seller_key=? AND mode=?',[$seller,$this->live?'live':'test']);}
    public function createAccount(string $seller,bool $accepted):array
    {
        $p=(new SellerCommissions($this->pdo))->profile($seller);
        if(!$accepted||$p['own']||!$p['agreement']||$p['current_bps']===null)throw new InvalidArgumentException('Convention signée et accord de paiement en ligne requis.');
        if($a=$this->account($seller))return $a;
        $mode=$this->live?'live':'test';
        $data=$this->api()->request('POST','/v1/accounts',[
            'country'=>'FR','controller'=>['fees'=>['payer'=>'account'],'losses'=>['payments'=>'stripe'],'stripe_dashboard'=>['type'=>'full'],'requirement_collection'=>'stripe'],
            'capabilities'=>['card_payments'=>['requested'=>'true'],'transfers'=>['requested'=>'true']]
        ],null,'librairie-account-'.$mode.'-'.hash('sha256',$seller));
        $id=(string)($data['id']??'');
        if(!preg_match('/\Aacct_[A-Za-z0-9]+\z/D',$id))throw new RuntimeException('Compte Stripe non confirmé.');
        $this->run('INSERT INTO online_payment_accounts(seller_key,mode,account_id,terms_version) VALUES(?,?,?,?) ON CONFLICT(seller_key,mode) DO NOTHING',[$seller,$mode,$id,self::TERMS]);
        $a=$this->account($seller);
        if(!$a||$a['account_id']!==$id)throw new RuntimeException('Compte Stripe à rapprocher.');
        return $a;
    }
    public function onboarding(string $seller,bool $accepted):string
    {
        $a=$this->createAccount($seller,$accepted);
        $r=$this->api()->request('POST','/v1/account_links',['account'=>$a['account_id'],'type'=>'account_onboarding','return_url'=>self::ORIGIN.'/ventes-en-ligne.php','refresh_url'=>self::ORIGIN.'/ventes-en-ligne.php']);
        $url=(string)($r['url']??'');
        if(!self::stripeUrl($url,['connect.stripe.com']))throw new RuntimeException('Lien Stripe indisponible.');
        return $url;
    }
    public function refreshAccount(string $seller):?array
    {
        $a=$this->account($seller);if(!$a)return null;
        $r=$this->api()->request('GET','/v1/accounts/'.$a['account_id']);
        if(($r['id']??null)!==$a['account_id'])throw new RuntimeException('Compte Stripe non confirmé.');
        $ready=!empty($r['charges_enabled'])&&!empty($r['payouts_enabled'])&&($r['capabilities']['card_payments']??null)==='active';
        $this->run('UPDATE online_payment_accounts SET ready=?,updated_at=CURRENT_TIMESTAMP WHERE seller_key=? AND mode=?',[$ready?1:0,$seller,$a['mode']]);
        return $this->account($seller);
    }
    public static function stripeUrl(string $url,array $hosts):bool
    {
        $p=parse_url($url);return is_array($p)&&($p['scheme']??'')==='https'&&in_array($p['host']??'',$hosts,true)&&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['port']);
    }
    public function sellerBooks(string $seller):array
    {
        $s=$this->pdo->prepare("SELECT b.id,b.title,b.price_cents,b.status,o.weight_grams,o.thickness_mm,o.delivery_days,o.enabled,o.pickup_enabled,o.pickup_city FROM author_book_listings b LEFT JOIN online_book_offers o ON o.listing_id=b.id WHERE b.seller_key=? AND b.book_format IN ('paper','both') AND b.status='published' ORDER BY b.title");$s->execute([$seller]);return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public function setOffer(string $seller,int $id,int $grams,int $thickness,int $days,bool $enabled,bool $pickup=false,string $city=''):void
    {
        if($grams<1||$grams>2000||$thickness<1||$thickness>30||$days<1||$days>30||!$this->one("SELECT id FROM author_book_listings WHERE id=? AND seller_key=? AND status='published' AND book_format IN ('paper','both')",[$id,$seller]))
            throw new InvalidArgumentException('Offre ou frais de livraison invalides.');
        $city=trim($city);
        if($pickup&&(mb_strlen($city)<2||mb_strlen($city)>100))throw new InvalidArgumentException('Indiquez la commune de remise en mains propres.');
        $this->run('INSERT INTO online_book_offers(listing_id,weight_grams,thickness_mm,delivery_days,enabled,pickup_enabled,pickup_city) VALUES(?,?,?,?,?,?,?) ON CONFLICT(listing_id) DO UPDATE SET weight_grams=excluded.weight_grams,thickness_mm=excluded.thickness_mm,delivery_days=excluded.delivery_days,enabled=excluded.enabled,pickup_enabled=excluded.pickup_enabled,pickup_city=excluded.pickup_city',[$id,$grams,$thickness,$days,$enabled?1:0,$pickup?1:0,$pickup?$city:'']);
    }
    public function offer(int $id):?array
    {
        $b=$this->one("SELECT b.id,b.title,b.author_name,b.seller_key,b.seller_type,b.seller_legal_name,b.price_cents,o.weight_grams,o.thickness_mm,o.delivery_days,o.pickup_enabled,o.pickup_city,a.account_id FROM author_book_listings b JOIN online_book_offers o ON o.listing_id=b.id AND o.enabled=1 JOIN online_payment_accounts a ON a.seller_key=b.seller_key AND a.ready=1 AND a.mode=? AND a.terms_version=? WHERE b.id=? AND b.status='published' AND b.book_format IN ('paper','both') AND b.price_cents>0",[$this->live?'live':'test',self::TERMS,$id]);
        if(!$b)return null;
        $rate=(new SellerCommissions($this->pdo))->rateForQuarter($b['seller_key'],SellerCommissions::quarter());
        if($rate===null)return null;
        $b['rate_bps']=$rate;$b['shipping_cents']=LetterTrackedPricing::cents((int)$b['weight_grams'],(int)$b['thickness_mm'],(int)$b['price_cents']);return $b;
    }
    /** Server determines price, shipping, commission and seller. No values from browser other than listing ID. */
    public function createOrder(int $id,bool $accepted,string $method='post',?int $expectedTotal=null):array
    {
        if(!$accepted||!($b=$this->offer($id)))throw new InvalidArgumentException('Cette offre n’est pas disponible.');
        $a=$this->refreshAccount($b['seller_key']);if(!$a||!$a['ready'])throw new InvalidArgumentException('Le paiement de cette offre est indisponible.');
        $ref=bin2hex(random_bytes(16));$code=bin2hex(random_bytes(24));
        $price=(int)$b['price_cents'];
        if(!in_array($method,['post','pickup'],true)||($method==='pickup'&&!$b['pickup_enabled']))throw new InvalidArgumentException('Mode de remise indisponible.');
        $shipping=$method==='pickup'?0:(int)$b['shipping_cents'];
        if($expectedTotal!==null&&$expectedTotal!==$price+$shipping)throw new InvalidArgumentException('Le prix a changé. Vérifiez le nouveau montant.');
        $fee=SellerCommissions::commission($price,(int)$b['rate_bps']);
        $this->run('INSERT INTO online_book_orders(ref,buyer_hash,listing_id,seller_key,account_id,mode,title,book_cents,shipping_cents,commission_cents,rate_bps,delivery_days,terms_version,delivery_method,pickup_city,pickup_code_hash) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$ref,hash('sha256',$code),$id,$b['seller_key'],$b['account_id'],$this->live?'live':'test',$b['title'],$price,$shipping,$fee,$b['rate_bps'],$b['delivery_days'],self::TERMS,$method,$method==='pickup'?$b['pickup_city']:'',$method==='pickup'?hash('sha256',self::handoverCode($ref,$code)):null]);
        return ['ref'=>$ref,'code'=>$code];
    }
    public function order(string $ref):?array
    {return preg_match('/\A[a-f0-9]{32}\z/D',$ref)?$this->one('SELECT * FROM online_book_orders WHERE ref=? AND mode=?',[$ref,$this->live?'live':'test']):null;}
    public function buyer(string $ref,string $code):?array
    {$o=$this->order($ref);return $o&&hash_equals($o['buyer_hash'],hash('sha256',$code))?$o:null;}
    public function checkout(string $ref,string $code):string
    {
        $o=$this->buyer($ref,$code);if(!$o||$o['payment_state']!=='pending')throw new InvalidArgumentException('Commande non disponible.');
        if($o['session_id']){
            $r=$this->api()->request('GET','/v1/checkout/sessions/'.$o['session_id'],[],$o['account_id']);
        }else{
            // The one session per order is created idempotently; direct card charges credit the seller.
            $items=[['price_data'=>['currency'=>'eur','product_data'=>['name'=>$o['title']],'unit_amount'=>(int)$o['book_cents']],'quantity'=>1]];
            $params=['mode'=>'payment','payment_method_types'=>['card'],'line_items'=>$items,
                'client_reference_id'=>$ref,'metadata'=>['order_ref'=>$ref],
                'payment_intent_data'=>['application_fee_amount'=>(int)$o['commission_cents'],'metadata'=>['order_ref'=>$ref]],
                'success_url'=>self::ORIGIN.'/suivi-commande.php?ref='.$ref,'cancel_url'=>self::ORIGIN.'/suivi-commande.php?ref='.$ref];
            if((int)$o['commission_cents']===0)unset($params['payment_intent_data']['application_fee_amount']);
            if($o['delivery_method']==='post'){
                $params['shipping_address_collection']=['allowed_countries'=>['FR']];
                $params['shipping_options']=[['shipping_rate_data'=>['type'=>'fixed_amount','fixed_amount'=>['amount'=>(int)$o['shipping_cents'],'currency'=>'eur'],'display_name'=>'Livraison suivie en France']]];
            }
            $r=$this->api()->request('POST','/v1/checkout/sessions',$params,$o['account_id'],'librairie-checkout-'.$ref);
            $sid=(string)($r['id']??'');if(!preg_match('/\Acs_(?:test|live)_[A-Za-z0-9]+\z/D',$sid))throw new RuntimeException('Session Stripe non confirmée.');
            $this->run('UPDATE online_book_orders SET session_id=? WHERE ref=? AND session_id IS NULL',[$sid,$ref]);
        }
        $url=(string)($r['url']??'');if(($r['status']??'')!=='open'||!self::stripeUrl($url,['checkout.stripe.com']))throw new RuntimeException('Session de paiement non disponible.');
        return $url;
    }
    /** Reconcile with Stripe itself, including seller account, fee, amount, reference and mode. Never trust the return URL. */
    public function reconcile(string $ref):?array
    {
        $o=$this->order($ref);if(!$o||!$o['session_id'])return $o;
        $s=$this->api()->request('GET','/v1/checkout/sessions/'.$o['session_id'],['expand'=>['payment_intent.latest_charge']],$o['account_id']);
        if(($s['id']??null)!==$o['session_id']||($s['client_reference_id']??null)!==$ref||($s['livemode']??null)!==$this->live)throw new RuntimeException('Rapprochement Stripe incohérent.');
        if(($s['status']??'')==='expired'&&$o['payment_state']==='pending')$this->run("UPDATE online_book_orders SET payment_state='expired' WHERE ref=? AND payment_state='pending'",[$ref]);
        $pi=$s['payment_intent']??null;
        if(($s['payment_status']??null)!=='paid'||!is_array($pi))return $this->order($ref);
        $total=(int)$o['book_cents']+(int)$o['shipping_cents'];
        if(($pi['status']??null)!=='succeeded'||($pi['currency']??null)!=='eur'||(int)($pi['amount_received']??-1)!==$total
            ||(int)($pi['application_fee_amount']??0)!==(int)$o['commission_cents']||($pi['metadata']['order_ref']??null)!==$ref)
            throw new RuntimeException('Montant ou commission non confirmé.');
        $ch=$pi['latest_charge']??null;if(!is_array($ch)||empty($ch['paid'])||!empty($ch['failure_code']))throw new RuntimeException('Encaissement non confirmé.');
        $paymentId=(string)($pi['id']??'');
        if(!preg_match('/\Api_[A-Za-z0-9]+\z/D',$paymentId))throw new RuntimeException('Identifiant de paiement invalide.');
        $contact=null;
        if($o['delivery_method']==='post'){
        $shipping=$s['collected_information']['shipping_details']??$s['shipping_details']??null;
        if(!is_array($shipping)||!is_array($shipping['address']??null)||($shipping['address']['country']??null)!=='FR')
            throw new RuntimeException('Adresse de livraison non confirmée.');
        $address=$shipping['address'];$contact=['name'=>(string)($shipping['name']??''),'line1'=>(string)($address['line1']??''),'line2'=>(string)($address['line2']??''),'postal_code'=>(string)($address['postal_code']??''),'city'=>(string)($address['city']??''),'country'=>'FR'];
        }
        $refund=(int)($ch['amount_refunded']??0);$dispute=!empty($ch['disputed']);
        $state=$refund===$total?'refunded':($refund>0?'partial_refund':($dispute?'disputed':'paid'));
        // Keep the address only for fulfillment. Never overwrite a historical paid timestamp.
        $this->run("UPDATE online_book_orders SET payment_state=?,payment_intent=?,charge_id=?,refund_cents=?,shipping_json=CASE WHEN shipping_json IS NULL AND delivered_at IS NULL THEN ? ELSE shipping_json END,paid_at=COALESCE(paid_at,CURRENT_TIMESTAMP),updated_at=CURRENT_TIMESTAMP WHERE ref=?",[$state,$paymentId,(string)$ch['id'],$refund,$contact===null?null:json_encode($contact,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$ref]);
        return $this->order($ref);
    }
    public function sellerOrders(string $seller):array
    {$s=$this->pdo->prepare('SELECT * FROM online_book_orders WHERE seller_key=? AND mode=? ORDER BY created_at DESC LIMIT 100');$s->execute([$seller,$this->live?'live':'test']);return $s->fetchAll(PDO::FETCH_ASSOC);}
    public function adminOrders():array
    {$s=$this->pdo->prepare('SELECT * FROM online_book_orders WHERE mode=? ORDER BY CASE WHEN claim_state=\'open\' THEN 0 ELSE 1 END,created_at DESC LIMIT 200');$s->execute([$this->live?'live':'test']);return $s->fetchAll(PDO::FETCH_ASSOC);}
    public function ship(string $seller,string $ref,string $carrier,string $tracking):void
    {
        $o=$this->order($ref);if(!$o||$o['seller_key']!==$seller)throw new InvalidArgumentException('Accès refusé.');
        $o=$this->reconcile($ref);
        if(!$o||$o['seller_key']!==$seller||$o['payment_state']!=='paid'||$o['delivery_method']!=='post'||$o['fulfillment']!=='awaiting'||$o['claim_state']==='open')throw new InvalidArgumentException('Expédition non autorisée.');
        $carrier=trim($carrier);$tracking=trim($tracking);
        if($carrier===''||mb_strlen($carrier)>80||!preg_match('/\A[A-Za-z0-9 ._-]{3,100}\z/D',$tracking))throw new InvalidArgumentException('Transporteur ou numéro de suivi invalide.');
        $this->run("UPDATE online_book_orders SET fulfillment='shipped',carrier=?,tracking=?,shipped_at=CURRENT_TIMESTAMP WHERE ref=? AND fulfillment='awaiting' AND payment_state='paid' AND claim_state!='open'",[$carrier,$tracking,$ref]);
    }
    public function receive(string $ref,string $code):void
    {
        $o=$this->buyer($ref,$code);
        if(!$o||$o['payment_state']!=='paid'||$o['delivery_method']!=='post'||$o['fulfillment']!=='shipped')throw new InvalidArgumentException('Réception non disponible.');
        $this->run("UPDATE online_book_orders SET fulfillment='delivered',shipping_json=NULL,delivered_at=CURRENT_TIMESTAMP WHERE ref=? AND fulfillment='shipped'",[$ref]);
    }
    public function claim(string $ref,string $code,string $reason,string $message):void
    {
        $o=$this->buyer($ref,$code);
        if(!$o||!in_array($o['payment_state'],['paid','partial_refund','disputed'],true)||$o['claim_state']==='open'||!in_array($reason,['non_delivery','defect','withdrawal','other'],true)||mb_strlen(trim($message))<5||mb_strlen($message)>2000)
            throw new InvalidArgumentException('Réclamation invalide ou déjà ouverte.');
        $this->pdo->beginTransaction();try{
            $this->run("UPDATE online_book_orders SET claim_state='open' WHERE ref=?",[$ref]);
            $this->run('INSERT INTO online_order_messages(order_ref,actor,reason,message) VALUES(?,?,?,?)',[$ref,'buyer',$reason,trim($message)]);$this->pdo->commit();
        }catch(Throwable $e){$this->pdo->rollBack();throw $e;}
    }
    public function respond(string $ref,string $actor,string $identity,string $message):void
    {
        $o=$this->order($ref);$message=trim($message);
        if(!$o||$o['claim_state']!=='open'||$message===''||mb_strlen($message)>2000||!in_array($actor,['buyer','seller','admin'],true))throw new InvalidArgumentException('Réclamation inaccessible.');
        if($actor==='buyer'&&!$this->buyer($ref,$identity))throw new InvalidArgumentException('Accès refusé.');
        if($actor==='seller'&&$o['seller_key']!==$identity)throw new InvalidArgumentException('Accès refusé.');
        $this->run('INSERT INTO online_order_messages(order_ref,actor,message) VALUES(?,?,?)',[$ref,$actor,$message]);
    }
    /** Caller must authorize the order before presenting messages. */
    public function messages(string $ref):array
    {$s=$this->pdo->prepare('SELECT actor,reason,message,created_at FROM online_order_messages WHERE order_ref=? AND (reason IS NULL OR reason!=\'pickup\') ORDER BY id');$s->execute([$ref]);return $s->fetchAll(PDO::FETCH_ASSOC);}
    public function closeClaim(string $ref,string $message):void
    {
        $this->respond($ref,'admin','',trim($message));
        $this->run("UPDATE online_book_orders SET claim_state='closed' WHERE ref=? AND claim_state='open'",[$ref]);
    }
    private function pickupAccess(string $ref,string $actor,string $identity):array
    {
        $o=$actor==='buyer'?$this->buyer($ref,$identity):($actor==='seller'?$this->order($ref):null);
        if(!$o||($actor==='seller'&&$o['seller_key']!==$identity)||$o['delivery_method']!=='pickup')
            throw new InvalidArgumentException('Accès à cette remise refusé.');
        return $o;
    }
    public function pickupMessage(string $ref,string $actor,string $identity,string $message):void
    {
        $o=$this->pickupAccess($ref,$actor,$identity);$message=trim($message);
        if($o['payment_state']!=='paid'||$o['fulfillment']!=='awaiting'||$message===''||mb_strlen($message)>1000)
            throw new InvalidArgumentException('Message de remise indisponible.');
        $this->run('INSERT INTO online_order_messages(order_ref,actor,reason,message) VALUES(?,?,?,?)',[$ref,$actor,'pickup',$message]);
    }
    public function pickupMessages(string $ref):array
    {
        $s=$this->pdo->prepare("SELECT actor,message,created_at FROM online_order_messages WHERE order_ref=? AND reason='pickup' ORDER BY id");
        $s->execute([$ref]);return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    /** A separate 48-bit random-looking code derived from the buyer's high-entropy private token.
     * Only the authenticated buyer can display it; the database stores a hash, never plaintext. */
    private static function handoverCode(string $ref,string $buyerCode):string
    {return strtoupper(substr(hash_hmac('sha256','pickup:'.$ref,$buyerCode),0,12));}
    public function buyerPickupCode(string $ref,string $buyerCode):?string
    {
        $o=$this->buyer($ref,$buyerCode);
        return $o&&$o['delivery_method']==='pickup'&&$o['payment_state']==='paid'&&$o['fulfillment']==='awaiting'
            &&$o['claim_state']!=='open'&&$o['pickup_code_hash']!==null?self::handoverCode($ref,$buyerCode):null;
    }
    public function confirmPickup(string $seller,string $ref,string $provided):void
    {
        $this->pickupAccess($ref,'seller',$seller);
        $o=$this->reconcile($ref);
        if(!$o||$o['payment_state']!=='paid'||$o['fulfillment']!=='awaiting'||$o['claim_state']==='open'||!$o['pickup_code_hash'])
            throw new InvalidArgumentException('Confirmation de remise indisponible.');
        $now=time();if((int)$o['pickup_retry_after']>$now)throw new InvalidArgumentException('Trop de tentatives. Réessayez dans quelques minutes.');
        $provided=strtoupper(str_replace([' ','-'],'',trim($provided)));
        if(!preg_match('/\A[A-F0-9]{12}\z/D',$provided)||!hash_equals($o['pickup_code_hash'],hash('sha256',$provided))){
            $this->run("UPDATE online_book_orders SET pickup_failed_attempts=CASE WHEN pickup_failed_attempts>=4 THEN 0 ELSE pickup_failed_attempts+1 END,pickup_retry_after=CASE WHEN pickup_failed_attempts>=4 THEN ? ELSE pickup_retry_after END WHERE ref=? AND fulfillment='awaiting' AND pickup_retry_after<=?",[$now+900,$ref,$now]);
            throw new InvalidArgumentException('Code de remise incorrect.');
        }
        $s=$this->pdo->prepare("UPDATE online_book_orders SET fulfillment='delivered',delivered_at=CURRENT_TIMESTAMP,pickup_code_hash=NULL,pickup_failed_attempts=0,pickup_retry_after=0 WHERE ref=? AND seller_key=? AND payment_state='paid' AND fulfillment='awaiting' AND delivery_method='pickup' AND claim_state!='open' AND pickup_code_hash=? AND pickup_retry_after<=?");
        $s->execute([$ref,$seller,$o['pickup_code_hash'],$now]);
        if($s->rowCount()!==1)throw new InvalidArgumentException('Remise déjà confirmée ou indisponible.');
    }
    public function pickupIncident(string $ref,string $seller,string $message):void
    {
        $o=$this->pickupAccess($ref,'seller',$seller);$message=trim($message);
        if($o['payment_state']!=='paid'||$o['fulfillment']!=='awaiting'||$o['claim_state']==='open'||mb_strlen($message)<5||mb_strlen($message)>2000)
            throw new InvalidArgumentException('Signalement indisponible.');
        $this->pdo->beginTransaction();
        try{
            $st=$this->pdo->prepare("UPDATE online_book_orders SET claim_state='open' WHERE ref=? AND claim_state!='open' AND fulfillment='awaiting' AND payment_state='paid'");
            $st->execute([$ref]);if($st->rowCount()!==1)throw new InvalidArgumentException('Signalement indisponible.');
            $this->run('INSERT INTO online_order_messages(order_ref,actor,reason,message) VALUES(?,?,?,?)',[$ref,'seller','pickup_incident',$message]);
            $this->pdo->commit();
        }catch(Throwable $e){$this->pdo->rollBack();throw $e;}
    }
    /** Admin only, explicit resolution; direct charge refund also returns the platform commission. */
    public function refund(string $ref,bool $confirmed):void
    {
        $o=$this->reconcile($ref);
        if(!$confirmed||!$o||$o['claim_state']!=='open'||$o['payment_state']!=='paid'||empty($o['payment_intent']))
            throw new InvalidArgumentException('Remboursement intégral non autorisé ; vérifiez le dossier Stripe.');
        // Stripe handles available balance, seller debiting, and application-fee refund.
        $this->api()->request('POST','/v1/refunds',['payment_intent'=>$o['payment_intent'],'refund_application_fee'=>'true'],$o['account_id'],'librairie-full-refund-'.$ref);
        $this->reconcile($ref);
    }
    public function webhook(array $event):void
    {
        if(($event['livemode']??null)!==$this->live)return;
        $acc=(string)($event['account']??'');$obj=$event['data']['object']??[];$type=$event['type']??'';
        if($type==='account.updated'){
            $a=$this->one('SELECT seller_key FROM online_payment_accounts WHERE account_id=? AND mode=?',[$acc,$this->live?'live':'test']);
            if($a)$this->refreshAccount($a['seller_key']);return;
        }
        if(!in_array($type,['checkout.session.completed','checkout.session.expired','charge.refunded','charge.dispute.created','charge.dispute.closed','charge.dispute.updated'],true)||!is_array($obj))return;
        $ref=(string)($obj['client_reference_id']??$obj['metadata']['order_ref']??'');
        $o=$this->order($ref);
        if(!$o&&isset($obj['payment_intent'])&&is_string($obj['payment_intent']))$o=$this->one('SELECT * FROM online_book_orders WHERE account_id=? AND payment_intent=? AND mode=?',[$acc,$obj['payment_intent'],$this->live?'live':'test']);
        if(!$o&&isset($obj['charge'])&&is_string($obj['charge']))$o=$this->one('SELECT * FROM online_book_orders WHERE account_id=? AND charge_id=? AND mode=?',[$acc,$obj['charge'],$this->live?'live':'test']);
        if($o&&hash_equals($o['account_id'],$acc))$this->reconcile($o['ref']);
    }
}
