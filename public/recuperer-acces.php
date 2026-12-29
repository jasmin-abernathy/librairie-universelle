<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/AccessRecovery.php';
require_once dirname(__DIR__).'/src/views/online-order-ui.php';
order_headers();header('X-Content-Type-Options: nosniff');
$csrf=Csrf::token();$kind=($_GET['type']??'')==='buyer'?'buyer':'seller';
$ref=is_string($_GET['ref']??null)&&preg_match('/\A[a-f0-9]{32}\z/D',$_GET['ref'])?$_GET['ref']:'';
if($kind==='seller'){header('Location: /compte.php?role=seller&action=reset',true,303);exit;}
$self='/recuperer-acces.php?type='.$kind;
$back=$kind==='buyer'?'/suivi-commande.php':'/declarations-vendeur.php';
$err='';$requested=false;$result=null;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    if(!Csrf::validate(order_post('csrf'))){http_response_code(403);$err='Session expirée. Rechargez la page.';}
    else{
        $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
        $action=order_post('action');
        try{
            $crypto=null;try{$crypto=SellerRegistrationCrypto::load($config);}catch(Throwable){}
            $sender=static function(string $email,string $token,string $type)use($config):bool{
                if(($config['env']??'')==='testing'||!function_exists('mail'))return false;
                $label=$type==='buyer'?'de suivi de commande':'vendeur';
                $message="Une demande de récupération de votre accès ".$label." a été reçue.\n\nCode temporaire à saisir sur le formulaire de récupération :\n".$token."\n\nCe code est valable 15 minutes et utilisable une seule fois. Ne le communiquez à personne. Si vous n’êtes pas à l’origine de la demande, ignorez ce message : votre accès actuel reste inchangé.\n";
                return @mail($email,'Librairie universelle - code de recuperation',$message,"Content-Type: text/plain; charset=UTF-8\r\nFrom: contact@lepotager.org");
            };
            $svc=new AccessRecovery($pdo,$crypto,OnlineBookOrders::fromConfig($pdo,$config),$sender);
            if($action==='request'){
                $ref=order_post('ref');$svc->request($kind,order_post('email'),$ref,$ip);
                $_SESSION['access_recovery_requested']=$kind;
                header('Location: '.$self,true,303);exit;
            }elseif($action==='redeem'){
                $result=$svc->redeem($kind,order_post('token'),$ip);
                if(!$result){$err='Code invalide, expiré ou déjà utilisé. Demandez un nouveau code.';http_response_code(422);}
                else{
                    session_regenerate_id(true);
                    if($kind==='seller')$_SESSION['seller_commission_code']=$result['code'];
                    else $_SESSION['online_buyer'][$result['target']]=$result['code'];
                    unset($_SESSION['access_recovery_requested']);
                }
            }else{$err='Action indisponible.';http_response_code(422);}
        }catch(Throwable){
            if($action==='request'){
                $_SESSION['access_recovery_requested']=$kind;
                header('Location: '.$self,true,303);exit;
            }
            $err='La récupération est momentanément indisponible. Réessayez plus tard.';http_response_code(503);
        }
    }
}
$requested=($_SESSION['access_recovery_requested']??'')===$kind;
order_head($kind==='buyer'?'Retrouver mon accès au suivi':'Retrouver mon accès vendeur','access-recovery');
?>
<p class="recovery-back"><a href="<?=order_e($back)?>">← Revenir à la connexion</a></p>
<?php if($err):?><p class="error-box" role="alert"><?=order_e($err)?></p><?php endif;?>
<?php if($result):?>
<section class="seller-card recovery-card"><h2>Votre nouvel accès</h2><p>L’ancien code est désormais inutilisable. Conservez le nouveau dans un endroit sûr.</p>
<?php if($kind==='buyer'):?><p>Référence : <span class="recovery-secret"><?=order_e($result['target'])?></span></p><?php endif;?>
<p class="recovery-secret"><?=order_e($result['code'])?></p><a class="button-link" href="<?=order_e($back.($kind==='buyer'?'?ref='.rawurlencode($result['target']):''))?>">Accéder à mon espace</a></section>
<?php else:?>
<?php if($requested):?><p class="success-box" role="status">Si les informations correspondent à un accès éligible, un code temporaire vous a été envoyé par e-mail. Vérifiez aussi vos courriers indésirables.</p><?php endif;?>
<div class="recovery-grid">
<section class="seller-card recovery-card"><h2>Demander un code temporaire</h2><p><?= $kind==='buyer'?'Saisissez la référence et l’adresse e-mail utilisée lors du paiement.':'Saisissez l’adresse e-mail utilisée lors de votre inscription.'?></p>
<form method="post" action="<?=order_e($self)?>" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','request');?>
<?php if($kind==='buyer'):?><label>Référence de commande<input name="ref" required maxlength="32" minlength="32" autocomplete="off" value="<?=order_e($ref)?>"></label><?php endif;?>
<label>Adresse e-mail<input type="email" name="email" required maxlength="254" autocomplete="email"></label><button class="button-link">Envoyer un code</button></form></section>
<section class="seller-card recovery-card"><h2>J’ai reçu mon code</h2><p>Le code est valable 15 minutes et ne peut être utilisé qu’une seule fois.</p><form method="post" action="<?=order_e($self)?>" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','redeem');?><label>Code reçu par e-mail<input type="text" name="token" required minlength="64" maxlength="64" autocomplete="one-time-code" spellcheck="false" autocapitalize="off"></label><button class="button-link">Renouveler mon accès</button></form></section>
</div>
<p class="recovery-help"><?= $kind==='buyer'?'Vous n’avez pas encore réglé la commande, ou vous avez perdu sa référence ?':'Vous n’avez plus accès à votre adresse, ou votre accès n’est pas encore validé ?'?> <a href="mailto:contact@lepotager.org">Contactez la Librairie</a>.</p>
<?php endif;order_foot();
