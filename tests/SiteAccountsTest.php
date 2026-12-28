<?php
declare(strict_types=1);
require __DIR__.'/../src/Database.php';
require __DIR__.'/../src/Csrf.php';
require __DIR__.'/../src/SellerRegistrationCrypto.php';
require __DIR__.'/../src/SellerCommissions.php';
require __DIR__.'/../src/SiteAccounts.php';
function ensure(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function denied(Closure $f):void{try{$f();}catch(InvalidArgumentException){return;}throw new RuntimeException('Operation accepted unexpectedly');}
$dir=sys_get_temp_dir().'/site-accounts-'.bin2hex(random_bytes(6));mkdir($dir,0700);
$c=require __DIR__.'/../config/app.php';$c['database_path']=$dir.'/app.sqlite';$c['seed_path']=null;$c['env']='testing';
try{
 $p=Database::connect($c);$mail=[];$a=new SiteAccounts($p,$c,function($to,$msg)use(&$mail){preg_match('/\b[a-f0-9]{64}\b/',$msg,$m);$mail[]=[$to,$m[0]??''];return true;});
 $_SERVER['REMOTE_ADDR']='192.0.2.1';Csrf::token();
 ensure(SiteAccounts::totp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',1)==='287082','RFC 6238 vector');
 $a->request('buyer','signup','reader@example.invalid');$token=$mail[0][1];ensure(strlen($token)===64,'buyer email');
 $id=$a->register('buyer',$token,'reader','a unique example password');
 denied(fn()=>$a->register('buyer',$token,'reader2','a second example password'));
 $a->begin($id);ensure(!$a->current('buyer'),'pending is not login');
 ensure($a->skipBuyer()&&$a->current('buyer')!==null,'optional buyer MFA');$a->clear('buyer');
 ensure($a->login('buyer','reader@example.invalid','a unique example password')===$id,'email login');
 $a->begin($id);$seed=$a->enrollmentSecret('buyer');$backup=$a->enroll('buyer',SiteAccounts::totp($seed,intdiv(time(),30)));
 ensure(count($backup??[])===10&&!str_contains((string)$p->query('SELECT totp_cipher FROM site_accounts')->fetchColumn(),$seed),'encrypted MFA');
 $a->clear('buyer');$a->begin($id);ensure(!$a->skipBuyer(),'cannot disable existing MFA by skipping');
 $wrong='000000';while(in_array($wrong,array_map(fn($i)=>SiteAccounts::totp($seed,intdiv(time(),30)+$i),[-1,0,1]),true))$wrong=str_pad((string)((int)$wrong+1),6,'0',STR_PAD_LEFT);ensure(!$a->verifySecond('buyer',$wrong),'wrong MFA');
 ensure($a->verifySecond('buyer',$backup[0]),'backup works');$a->clear('buyer');$a->begin($id);ensure(!$a->verifySecond('buyer',$backup[0]),'backup cannot replay');
 $a->request('buyer','reset','reader@example.invalid');$reset=end($mail)[1];ensure($a->reset('buyer',$reset,'new unique example password'),'reset');
 ensure(!$a->current('buyer')&&!$a->pending('buyer'),'reset invalidates sessions');
 ensure(!$a->reset('buyer',$reset,'some other example password'),'reset replay');
 ensure(!$a->login('buyer','reader','a unique example password'),'old password rejected');
 ensure($a->login('buyer','reader','new unique example password')===$id,'new password works');
 $a->begin($id);ensure(!$a->skipBuyer()&&$a->verifySecond('buyer',$backup[1]),'MFA persists through reset');
 $fake=new class{public function buyer($ref,$code){return $ref==='fixture-order'&&$code==='private-order-code';}};
 ensure(!$a->linkBuyerOrder('fixture-order','wrong',$fake)&&$a->linkBuyerOrder('fixture-order','private-order-code',$fake),'order attachment proof');
 ensure($a->linkedBuyerCode('fixture-order')==='private-order-code'&&!str_contains((string)$p->query('SELECT code_cipher FROM site_buyer_orders')->fetchColumn(),'private-order-code'),'encrypted order access');
 $a->clear('buyer');ensure(!$a->linkedBuyerCode('fixture-order'),'logged out cannot read code');
 SellerRegistrationCrypto::initialize($c,$p);$crypto=SellerRegistrationCrypto::load($c);
 $key='professional:12345678900012';$email='seller@example.invalid';
 $p->prepare("INSERT INTO seller_agreements(seller_key,signed_at,signature_reference) VALUES(?,'2026-01-01','FIXTURE')")->execute([$key]);
 $p->prepare("INSERT INTO seller_registrations(seller_key,email_tag,identity_cipher,status,checked_at) VALUES(?,?,?,'approved',CURRENT_TIMESTAMP)")->execute([$key,$crypto->emailTag($email),$crypto->encrypt($key,['private_email'=>$email])]);
 $terms=new SellerCommissions($p);$old=$terms->invite($key);
 $a->request('seller','seller',$email);$token=end($mail)[1];
 ensure(end($mail)[0]===$email,'seller email proof');
 $sid=$a->register('seller',$token,'seller-test','seller unique password');
 ensure($p->query("SELECT email FROM site_accounts WHERE role='seller'")->fetchColumn()===$crypto->emailTag($email),'seller email not plaintext');
 $_SESSION['seller_commission_code']=$old;ensure(!$a->seller(),'legacy session cannot bypass MFA');
 $a->begin($sid);ensure(!$a->seller()&&!$a->skipBuyer(),'seller mandatory MFA');
 $seed=$a->enrollmentSecret('seller');$codes=$a->enroll('seller',SiteAccounts::totp($seed,intdiv(time(),30)));
 ensure(count($codes??[])===10&&$a->seller()===$key,'seller MFA');
 $terms->revoke($key);ensure(!$a->seller(),'revocation blocks active account');
 $a->request('seller','reset',$email);ensure(end($mail)[1]===$token,'revoked seller no mail');
 echo "SiteAccountsTest OK: email proof, mandatory seller MFA, buyer option, recovery, replay, encrypted secrets, order proof, revocation\n";
}finally{foreach(glob($dir.'/*')?:[] as $f)@unlink($f);@rmdir($dir);}
