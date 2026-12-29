<?php
declare(strict_types=1);
require __DIR__.'/../src/OnlineBookOrders.php';
require __DIR__.'/../src/StripeOnlineEventQueue.php';
require __DIR__.'/../src/views/online-order-ui.php';
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);}
function refuses(callable $fn):void{try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException('Invalid action accepted');}
final class FakeStripe implements StripeOnlineTransport {
 public array $sessions=[];public array $requests=[];public bool $paid=false;public bool $refund=false;public bool $active=true;public bool $disputed=false;
 public function request(string $method,string $route,array $params=[],?string $account=null,?string $idempotency=null):array{
  $this->requests[]=[$method,$route,$params,$account,$idempotency];
  if($route==='/v2/core/accounts/acct_Test'||$route==='/v2/core/accounts')return ['id'=>'acct_Test','object'=>'v2.core.account','livemode'=>false,'dashboard'=>'full','applied_configurations'=>['customer','merchant'],'defaults'=>['responsibilities'=>['fees_collector'=>'stripe','losses_collector'=>'stripe']],'configuration'=>['merchant'=>['capabilities'=>['card_payments'=>['status'=>$this->active?'active':'pending']]]]];
  if($route==='/v2/core/account_links')return ['livemode'=>false,'url'=>'https://accounts.stripe.com/r/fixture'];
  if($route==='/v1/checkout/sessions'){
   $sid='cs_test_'.(count($this->sessions)+1);$this->sessions[$sid]=$params;
   return ['id'=>$sid,'livemode'=>false,'client_reference_id'=>$params['client_reference_id'],'status'=>'open','url'=>'https://checkout.stripe.com/c/pay/'.$sid];
  }
  if(str_starts_with($route,'/v1/checkout/sessions/')){
   $sid=basename($route);$p=$this->sessions[$sid];$ref=$p['client_reference_id'];
   $amount=$p['line_items'][0]['price_data']['unit_amount']+($p['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount']??0);
   $out=['id'=>$sid,'client_reference_id'=>$ref,'livemode'=>false,'status'=>$this->paid?'complete':'open','payment_status'=>$this->paid?'paid':'unpaid','url'=>'https://checkout.stripe.com/c/pay/'.$sid];
   if($this->paid)$out['customer_details']=['email'=>'buyer@example.invalid'];
   if($this->paid)$out['payment_intent']=['id'=>'pi_'.substr($ref,0,15),'status'=>'succeeded','currency'=>'eur','amount_received'=>$amount,'application_fee_amount'=>$p['payment_intent_data']['application_fee_amount']??0,'metadata'=>['order_ref'=>$ref],'latest_charge'=>['id'=>'ch_'.substr($ref,0,15),'paid'=>true,'amount_refunded'=>$this->refund?$amount:0,'disputed'=>$this->disputed]];
   if(isset($p['shipping_address_collection']))$out['collected_information']=['shipping_details'=>['name'=>'Test','address'=>['country'=>'FR','line1'=>'Test','postal_code'=>'57000','city'=>'Metz']]];
   return $out;
  }
  if($route==='/v1/refunds'){$this->refund=true;return ['status'=>'succeeded'];}
  throw new RuntimeException('Unexpected Stripe call');
 }
}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec(file_get_contents(__DIR__.'/../database/schema.sql'));
$key='professional:12345678900012';
$pdo->prepare("INSERT INTO author_book_listings(status,title,author_name,description,book_format,price_cents,seller_type,siret,registered_company_name,siret_verified_at,private_email,seller_key,seller_legal_name,seller_postal_address,public_email,rights_confirmed,public_contact_confirmed,seller_responsibility_confirmed) VALUES('published','Livre test','Auteur test','Test isolé','paper',1500,'professional','12345678900012','Test',CURRENT_TIMESTAMP,'fixture@example.invalid',?,'Test','Adresse fictive','contact@example.invalid',1,1,1)")->execute([$key]);
$id=(int)$pdo->lastInsertId();$pdo->prepare("INSERT INTO seller_agreements(seller_key,signed_at,signature_reference) VALUES(?,'2020-01-01 00:00:00','FIXTURE')")->execute([$key]);
$stripe=new FakeStripe();$s=new OnlineBookOrders($pdo,$stripe,false,'https://sandbox.example.org');
ok($s->onboarding($key,true)==='https://accounts.stripe.com/r/fixture','hosted onboarding');
$create=$stripe->requests[0];
ok($create[1]==='/v2/core/accounts'&&$create[2]['dashboard']==='full'&&$create[2]['defaults']['responsibilities']===['fees_collector'=>'stripe','losses_collector'=>'stripe']&&array_keys($create[2]['configuration'])===['merchant','customer']&&$create[4]!==null,'locked v2 account');
$link=$stripe->requests[1];
ok($link[1]==='/v2/core/account_links'&&$link[2]['use_case']['type']==='account_onboarding'&&$link[4]!==null,'v2 link and idempotency');
ok(array_keys($link[2]['use_case']['account_onboarding'])===['return_url','refresh_url'],'2026-12-16 account link fields; account configurations verified on account itself');
$stripe->active=false;ok((int)$s->refreshAccount($key)['ready']===0,'inactive capability');
$stripe->active=true;ok((int)$s->refreshAccount($key)['ready']===1,'active capability');
ok(LetterTrackedPricing::cents(250,30,1500,new DateTimeImmutable('2026-12-26'))===574,'2026');
ok(LetterTrackedPricing::cents(250,30,1500,new DateTimeImmutable('2027-01-01'))===626,'2027');
refuses(fn()=>LetterTrackedPricing::cents(2001,30,1500));
refuses(fn()=>LetterTrackedPricing::cents(100,31,1500));
$s->setOffer($key,$id,250,20,7,true);
refuses(fn()=>$s->createOrder($id,true,'pickup',1500));
$s->setOffer($key,$id,250,20,7,true,true,'Metz');
$offer=$s->offer($id);$postPrice=1500+(int)$offer['shipping_cents'];
refuses(fn()=>$s->createOrder($id,true,'pickup',$postPrice));
$o=$s->createOrder($id,true,'pickup',1500);$r=$o['ref'];$code=$o['code'];
ok($s->buyer($r,'bad')===null,'buyer isolation');
ok((int)$s->order($r)['shipping_cents']===0&&(int)$s->order($r)['commission_cents']===45,'pickup total or fee');
ok($s->buyerPickupCode($r,$code)===null,'unpaid code');
$stripe->active=false;refuses(fn()=>$s->checkout($r,$code));$stripe->active=true;
$s->checkout($r,$code);$p=$stripe->sessions['cs_test_1'];
ok(!isset($p['shipping_options'])&&!isset($p['shipping_address_collection'])&&$p['payment_intent_data']['application_fee_amount']===45,'Stripe pickup');
$stripe->paid=true;$s->reconcile($r);$handover=$s->buyerPickupCode($r,$code);
ok(is_string($handover)&&strlen($handover)===12&&$handover!==$code,'code separate');
ok($s->buyerPickupCode($r,'bad')===null,'wrong buyer');
refuses(fn()=>$s->confirmPickup('other',$r,$handover));
refuses(fn()=>$s->ship($key,$r,'La Poste','TEST123'));
refuses(fn()=>$s->receive($r,$code));
for($i=0;$i<5;$i++)refuses(fn()=>$s->confirmPickup($key,$r,'000000000000'));
refuses(fn()=>$s->confirmPickup($key,$r,$handover));
$pdo->exec('UPDATE online_book_orders SET pickup_retry_after=0');
$s->pickupMessage($r,'buyer',$code,'Rendez-vous bibliothèque');
ok(count($s->pickupMessages($r))===1&&$s->messages($r)===[],'Pickup messages separate');
ob_start();order_tracking_summary($s->order($r),$code);order_tracking_pickup($s,$s->order($r),'csrf-test',true,$code);$trackingUi=ob_get_clean();
ok(str_contains($trackingUi,'tracking-badge--good')&&str_contains($trackingUi,'tracking-access')&&str_contains($trackingUi,'tracking-handover-code'),'buyer overview, private access disclosure, pickup code');
ok(str_contains($trackingUi,implode('-',str_split($handover,4)))&&str_contains($trackingUi,'Rendez-vous bibliothèque'),'buyer handover and conversation visible');
ok(strpos($trackingUi,'tracking-handover-code')<strpos($trackingUi,'tracking-conversation'),'handover guidance before message composer');

$s->confirmPickup($key,$r,implode('-',str_split($handover,4)));
ok($s->order($r)['fulfillment']==='delivered'&&$s->order($r)['pickup_code_hash']===null,'single use');
refuses(fn()=>$s->confirmPickup($key,$r,$handover));
ok($s->buyerPickupCode($r,$code)===null,'no used code');
$s->claim($r,$code,'defect','Livre endommagé');$s->refund($r,true);ok($s->order($r)['payment_state']==='refunded','refund');
$stripe->refund=false;$stripe->paid=false;
$o=$s->createOrder($id,true,'post',$postPrice);$r=$o['ref'];$code=$o['code'];$s->checkout($r,$code);
$p=$stripe->sessions['cs_test_2'];ok($p['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount']===$postPrice-1500&&$p['payment_intent_data']['application_fee_amount']===45,'postal fee');
$stripe->paid=true;$s->reconcile($r);
ob_start();order_tracking_delivery($s->order($r),'csrf-test');$deliveryAwaitingUi=ob_get_clean();
ok(str_contains($deliveryAwaitingUi,'En préparation')&&!str_contains($deliveryAwaitingUi,'name="action" value="receive"'),'delivery preparation view');
$validProof=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jf2sAAAAASUVORK5CYII=',true);
refuses(fn()=>$s->ship($key,$r,'La Poste','TEST123'));
refuses(fn()=>$s->ship($key,$r,'La Poste','TEST123','<html>not a receipt</html>'));
refuses(fn()=>$s->ship($key,$r,'La Poste','TEST123',str_repeat('x',OnlineBookOrders::SHIPPING_PROOF_MAX_BYTES+1)));
refuses(fn()=>$s->ship('other',$r,'La Poste','TEST123',$validProof));
ok($s->order($r)['fulfillment']==='awaiting'&&$s->adminShippingProof($r)===null,'no proof, no shipment');
$s->ship($key,$r,'La Poste','TEST123',$validProof);
$storedProof=$s->adminShippingProof($r);
ok($storedProof['mime_type']==='image/png'&&$storedProof['content']===$validProof,'private shipping proof bytes');
ok(!array_key_exists('content',$s->buyer($r,$code))&&!array_key_exists('content',$s->sellerOrders($key)[0]),'proof not returned with public order or seller list');
$adminMatches=array_values(array_filter($s->adminOrders(),fn($o)=>$o['ref']===$r));
ok(count($adminMatches)===1&&(int)$adminMatches[0]['proof_received']===1,'admin proof indicator');
refuses(fn()=>$s->ship($key,$r,'La Poste','TEST123',$validProof));
ok($s->adminShippingProof($r)['content']===$validProof,'no duplicate or replacement');
refuses(fn()=>OnlineBookOrders::uploadedShippingProof(['error'=>UPLOAD_ERR_OK,'tmp_name'=>__FILE__]));
ob_start();order_tracking_summary($s->order($r),$code);order_tracking_delivery($s->order($r),'csrf-test');$deliveryShippedUi=ob_get_clean();
ok(str_contains($deliveryShippedUi,'TEST123')&&str_contains($deliveryShippedUi,'name="action" value="receive"'),'parcel tracking and receipt action');
$s->receive($r,$code);
ob_start();order_tracking_delivery($s->order($r),'csrf-test');$deliveryReceivedUi=ob_get_clean();
ok(str_contains($deliveryReceivedUi,'Vous avez confirmé la réception')&&!str_contains($deliveryReceivedUi,'name="action" value="receive"'),'delivered state no repeated confirmation');
ok($s->order($r)['fulfillment']==='delivered'&&$s->order($r)['shipping_json']===null,'shipping and privacy');
ok($s->adminShippingProof($r)['content']===$validProof,'proof retained through receipt');
echo "Online orders and private shipping evidence: OK\n";
$body='{"livemode":false}';$now=time();$secret='whsec_fixture';$sig='t='.$now.',v1='.hash_hmac('sha256',$now.'.'.$body,$secret);
ok(StripeOnlineGateway::validWebhook($body,$sig,$secret,$now),'valid webhook');
ok(!StripeOnlineGateway::validWebhook($body.' ',$sig,$secret,$now),'tampered body');
ok(!StripeOnlineGateway::validWebhook($body,$sig,$secret,$now+301),'expired webhook');
ok(!StripeOnlineGateway::validWebhook($body,$sig,'whsec_other',$now),'wrong mode secret');
refuses(fn()=>OnlineBookOrders::modeConfig([],'live'));
ok(!OnlineBookOrders::configured(['env'=>'production','online_orders_enabled'=>true]),'production blocked without explicit readiness');
ok(!OnlineBookOrders::configured(['online_orders_enabled'=>true,'stripe_online_private_dir'=>'/no-such-directory']),'fail closed without secrets');
echo "Webhook signature and mode isolation: OK\n";

$queue=new StripeOnlineEventQueue($pdo);
$event=['id'=>'evt_test_1','type'=>'v2.core.account[configuration.merchant].capability_status_updated','livemode'=>false,'related_object'=>['id'=>'acct_Test']];
$stripe->active=false;$queue->enqueue($event);$queue->enqueue($event);
ok($queue->drain(fn($e)=>$s->webhook($e))===1,'webhook dedupe');
ok((int)$s->account($key)['ready']===0,'thin event refreshed capability');
$stripe->active=true;$s->refreshAccount($key);
$stripe->disputed=true;$queue->enqueue(['id'=>'evt_test_2','type'=>'charge.dispute.created','livemode'=>false,'account'=>'acct_Test','data'=>['object'=>['payment_intent'=>$s->order($r)['payment_intent']]]]);
ok($queue->drain(fn($e)=>$s->webhook($e))===1&&$s->order($r)['payment_state']==='disputed','dispute');
ob_start();order_tracking_summary($s->order($r),$code);$disputedUi=ob_get_clean();
ok(str_contains($disputedUi,'tracking-badge--danger')&&str_contains($disputedUi,'Paiement contesté')&&!str_contains($disputedUi,'tracking-fulfillment')&&!str_contains($disputedUi,'tracking-handover-code'),'disputed summary suppresses fulfillment actions');

$queue->enqueue(['id'=>'evt_test_3','type'=>'payout.failed','livemode'=>false,'account'=>'acct_Test']);
ok($queue->drain(fn($e)=>$s->webhook($e))===1&&$s->payoutNotice($key)!==null,'payout failed notice');
echo "Stripe Connect v2, durable queue and dispute: OK\n";

$htaccess=file_get_contents(__DIR__.'/../public/.htaccess');
ok(str_contains($htaccess,"form-action 'self' https://connect.stripe.com https://accounts.stripe.com;"),'hosted onboarding CSP');
ok(str_contains($htaccess,"form-action 'self' https://checkout.stripe.com;"),'hosted checkout CSP');
ok(str_contains($htaccess,"form-action 'self'; img-src"),'default CSP stays restricted');
echo "Stripe hosted redirect CSP: OK\\n";

ob_start();order_checkout_choices($offer,'csrf-test','pickup');$choices=ob_get_clean();
ok(substr_count($choices,'name="accept"')===1&&substr_count($choices,'name="method"')===2&&str_contains($choices,'value="pickup"')&&str_contains($choices,'quote_post')&&str_contains($choices,'quote_pickup'),'one consent, two exclusive delivery options');
ok(order_checkout_selection(['method'=>'pickup','quote_pickup'=>'1500','quote_post'=>'2074'])===['pickup',1500],'pickup bound quote');
ok(order_checkout_selection(['method'=>'post','quote_post'=>'2074','quote_pickup'=>'1500'])===['post',2074],'postal bound quote');
refuses(fn()=>order_checkout_selection(['method'=>'unknown','quote_post'=>'2074']));
refuses(fn()=>order_checkout_selection(['method'=>'pickup','quote_post'=>'2074']));
$noPickup=$offer;$noPickup['pickup_enabled']=false;
ob_start();order_checkout_choices($noPickup,'csrf-test');$singleChoice=ob_get_clean();
ok(substr_count($singleChoice,'name="method"')===1&&!str_contains($singleChoice,'value="pickup"'),'hide unavailable pickup');
echo "Checkout delivery selection and tracking UI: OK\n";

$pdo->prepare("UPDATE author_book_listings SET status='pending' WHERE id=?")->execute([$id]);
ok($s->offer($id)===null,'unapproved book has no checkout offer');
refuses(fn()=>$s->createOrder($id,true,'post',$postPrice));
refuses(fn()=>$s->setOffer($key,$id,250,20,7,true));
$pdo->prepare("UPDATE author_book_listings SET status='published' WHERE id=?")->execute([$id]);
$stripe->active=true;$stripe->paid=false;$stripe->refund=false;$stripe->disputed=false;$s->refreshAccount($key);
$pendingOrder=$s->createOrder($id,true,'post',$postPrice);
$pdo->prepare("UPDATE author_book_listings SET status='hidden' WHERE id=?")->execute([$id]);
refuses(fn()=>$s->checkout($pendingOrder['ref'],$pendingOrder['code']));
ok($s->offer($id)===null,'hidden book unavailable');
echo "Book moderation and checkout gates: OK\n";

require __DIR__.'/fixtures/VergerEpubFixture.php';
$original=tempnam(sys_get_temp_dir(),'ebook-test-');$output=tempnam(sys_get_temp_dir(),'ebook-copy-');
try {
 vergerFixture($original);
 $pdo->prepare("UPDATE author_book_listings SET status='pending',book_format='both',ebook_price_cents=900 WHERE id=?")->execute([$id]);
 AuthorBookEpub::save($pdo,$id,AuthorBookEpub::validate($original));
 ok($s->ebookOffer($id)===null,'unmoderated EPUB cannot sell');
 $pdo->prepare("UPDATE author_book_listings SET status='published' WHERE id=?")->execute([$id]);
 ok((int)$s->ebookOffer($id)['price_cents']===900,'digital price separate');
 $digital=$s->createOrder($id,true,'ebook',900);
 $dr=$digital['ref'];$dc=$digital['code'];
 refuses(fn()=>$s->downloadEbook($dr,$dc));
 $s->checkout($dr,$dc);
 $p=end($stripe->sessions);
 ok(!isset($p['shipping_address_collection'])&&!isset($p['shipping_options'])&&$p['payment_intent_data']['application_fee_amount']===27,'direct EPUB charge without shipping');
 refuses(fn()=>$s->downloadEbook($dr,$dc));
 $stripe->paid=true;
 refuses(fn()=>$s->downloadEbook($dr,'incorrect'));
 $bytes=$s->downloadEbook($dr,$dc);file_put_contents($output,$bytes);
 $verification=(new VergerSocialDrm($pdo))->verify($output);
 ok($verification['status']==='exact'&&$verification['reference']==='ebook:'.$dr,'personalized paid copy');
 ok(hash_file('sha256',$original)!==hash('sha256',$bytes)&&AuthorBookEpub::original($pdo,$id)===file_get_contents($original),'original unchanged');
 $repeat=$s->downloadEbook($dr,$dc);file_put_contents($output,$repeat);
 ok((new VergerSocialDrm($pdo))->verify($output)['codes']===$verification['codes'],'stable copy code');
 ok($s->order($dr)['fulfillment']==='delivered'&&$s->order($dr)['shipping_json']===null,'digital fulfillment, no address');
 $stripe->paid=false;refuses(fn()=>$s->downloadEbook($dr,$dc));$stripe->paid=true;
 $stripe->disputed=true;refuses(fn()=>$s->downloadEbook($dr,$dc));$stripe->disputed=false;
 $stripe->refund=true;refuses(fn()=>$s->downloadEbook($dr,$dc));$stripe->refund=false;
 echo "Private paid EPUB delivery, stable watermark, refund/dispute gates: OK\n";
} finally {unlink($original);unlink($output);}

require_once __DIR__.'/../src/Database.php';
$oldDb=tempnam(sys_get_temp_dir(),'ebook-migration-');$oldSchema=tempnam(sys_get_temp_dir(),'ebook-schema-');
try {
 $fullSchema=file_get_contents(__DIR__.'/../database/schema.sql');
 file_put_contents($oldSchema,str_replace(["CHECK(delivery_method IN ('post','pickup','ebook'))"," mode TEXT NOT NULL DEFAULT 'test' CHECK(mode IN ('test','live')),\n"],["CHECK(delivery_method IN ('post','pickup'))",'' ],$fullSchema));
 $legacy=Database::connect(['database_path'=>$oldDb,'schema_path'=>__DIR__.'/../database/schema.sql']);
 // Simulate the legacy orders constraint on a clean database.
 $legacy=null;unlink($oldDb);
 $legacy=new PDO('sqlite:'.$oldDb,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $legacy->exec(file_get_contents($oldSchema));
 $legacy=null;
 $migrated=Database::connect(['database_path'=>$oldDb,'schema_path'=>__DIR__.'/../database/schema.sql']);
 ok(str_contains((string)$migrated->query("SELECT sql FROM sqlite_master WHERE name='online_book_orders'")->fetchColumn(),"'ebook'"),'legacy orders constraint migrated');
 ok(in_array('mode',array_column($migrated->query('PRAGMA table_info(online_stripe_events)')->fetchAll(),'name'),true),'legacy event queue mode migrated');
 ok((int)$migrated->query('PRAGMA foreign_keys')->fetchColumn()===1&&!$migrated->query('PRAGMA foreign_key_check')->fetch(),'foreign keys restored');
 echo "Legacy database migration: OK\n";
} finally {if(is_file($oldDb))unlink($oldDb);unlink($oldSchema);}

require_once __DIR__.'/../src/AccessRecovery.php';
$dir=sys_get_temp_dir().'/librairie-recovery-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
 $cfg=['database_path'=>$dir.'/app.sqlite'];SellerRegistrationCrypto::initialize($cfg,$pdo);$crypto=SellerRegistrationCrypto::load($cfg);
 $email='seller@example.invalid';
 $pdo->prepare("INSERT INTO seller_registrations(seller_key,email_tag,identity_cipher,status,checked_at) VALUES(?,?,?,'approved',CURRENT_TIMESTAMP)")
     ->execute([$key,$crypto->emailTag($email),$crypto->encrypt($key,['private_email'=>$email])]);
 $terms=new SellerCommissions($pdo);$old=$terms->invite($key);
 $mail=[];$recovery=new AccessRecovery($pdo,$crypto,$s,function($to,$token,$kind)use(&$mail){$mail[]=[$to,$token,$kind];return true;});
 $recovery->request('seller','wrong@example.invalid','','192.0.2.1');ok($mail===[],'unknown seller receives nothing');
 $recovery->request('seller',$email,'','192.0.2.1');
 ok(count($mail)===1&&$mail[0][0]===$email&&$terms->authenticate($old)===$key,'no rotation before confirmation');
 $token=$mail[0][1];ok($recovery->redeem('buyer',$token,'192.0.2.2')===null,'cross-kind denial');
 ok(!$pdo->query("SELECT 1 FROM access_recovery_tokens WHERE token_hash='".$token."'")->fetch(),'no raw recovery token stored');
 $new=$recovery->redeem('seller',$token,'192.0.2.3');ok($new&&$terms->authenticate($new['code'])===$key&&$terms->authenticate($old)===null,'seller rotates');
 ok($recovery->redeem('seller',$token,'192.0.2.3')===null,'single use');
 $recovery->request('seller',$email,'','192.0.2.4');$token=$mail[1][1];$terms->revoke($key);
 ok($recovery->redeem('seller',$token,'192.0.2.5')===null,'revoked access not restored');
 $terms->invite($key);
 $recovery->request('seller',$email,'','192.0.2.6');$token=$mail[2][1];$pdo->exec('UPDATE access_recovery_tokens SET expires_at=0');
 ok($recovery->redeem('seller',$token,'192.0.2.7')===null,'expiration');
 $recovery->request('seller',$email,'','192.0.2.8');ok(count($mail)===3,'per recipient throttling');

 $stripe->active=true;$stripe->paid=false;$stripe->refund=false;$stripe->disputed=false;$s->refreshAccount($key);
 $pending=$s->createOrder($id,true,'pickup',1500);
 $s->checkout($pending['ref'],$pending['code']);
 $recovery->request('buyer','buyer@example.invalid',$pending['ref'],'192.0.2.9');
 ok(count($mail)===3,'unfinished checkout no recovery');
 $stripe->paid=true;$s->reconcile($pending['ref']);$handover=$s->buyerPickupCode($pending['ref'],$pending['code']);
 $recovery->request('buyer','wrong@example.invalid',$pending['ref'],'192.0.2.10');
 ok(count($mail)===3,'different buyer email denied');
 $recovery->request('buyer','buyer@example.invalid',$pending['ref'],'192.0.2.11');
 ok(count($mail)===4&&$mail[3][0]==='buyer@example.invalid','email from verified checkout');
 $new=$recovery->redeem('buyer',$mail[3][1],'192.0.2.12');ok($new&&$new['target']===$pending['ref']&&$s->buyer($pending['ref'],$pending['code'])===null&&$s->buyer($pending['ref'],$new['code'])!==null,'buyer rotation');
 $nextHandover=$s->buyerPickupCode($pending['ref'],$new['code']);ok($nextHandover!==null&&$nextHandover!==$handover,'pickup code rotates');
 refuses(fn()=>$s->confirmPickup($key,$pending['ref'],$handover));
 $s->confirmPickup($key,$pending['ref'],$nextHandover);
 ok($s->order($pending['ref'])['fulfillment']==='delivered','replacement pickup code works');
 ok($recovery->redeem('buyer',$mail[3][1],'192.0.2.12')===null,'buyer token single use');
 echo "Access recovery: validated email, throttling, expiry, rotation, revocation and pickup isolation OK\n";
}finally{unlink($dir.'/seller-registration.key');rmdir($dir);}

$prod=['env'=>'production','stripe_live_ready'=>true,'stripe_online_mode'=>'live','stripe_connect_origin'=>OnlineBookOrders::ORIGIN,'online_orders_enabled'=>true];
ok(OnlineBookOrders::contextMode($prod)==='live','explicit live context');
ok(!OnlineBookOrders::configured($prod),'live remains closed without secrets');
refuses(fn()=>OnlineBookOrders::contextMode(array_replace($prod,['env'=>'development'])));
refuses(fn()=>OnlineBookOrders::contextMode(array_replace($prod,['stripe_live_ready'=>false])));
ok(OnlineBookOrders::origin($prod)===OnlineBookOrders::ORIGIN,'exact production origin');
$liveQueue=new StripeOnlineEventQueue($pdo,true);
$liveQueue->enqueue(['id'=>'evt_live_fixture','type'=>'payout.failed','livemode'=>true]);
$queue->enqueue(['id'=>'evt_wrong_mode','type'=>'payout.failed','livemode'=>true]);
ok($queue->drain(fn($e)=>throw new RuntimeException('cross-mode event'))===0,'test worker ignores live events');
ok($liveQueue->drain(fn($e)=>ok($e['livemode']===true,'live worker event mode'))===1,'live worker receives own event');
ok((new OnlineBookOrders($pdo,null,true))->account($key)===null,'live accounts isolated');
echo "Production activation guard and queue mode isolation: OK\n";
