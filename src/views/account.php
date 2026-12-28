<?php
declare(strict_types=1);
/** Shared identity controller, role set only by server entry point. */
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex,nofollow');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$auth=SiteAccounts::get();$csrf=Csrf::token();$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$post=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
$url=$role==='admin'?'/admin/connexion.php':'/compte.php?role='.$role;
$dest=match($role){'admin'=>'/admin/','seller'=>'/declarations-vendeur.php',default=>'/compte.php?role=buyer'};
$label=match($role){'admin'=>'Administration','seller'=>'Espace vendeur',default=>'Espace lecteur'};
$action=is_string($_GET['action']??null)?$_GET['action']:'';
$error='';$notice='';
$go=static function(string $suffix='')use($url):never{header('Location: '.$url.$suffix,true,303);exit;};
$finish=static function()use($role,$dest):never{
    if($role==='admin'){
        $r=(string)($_SESSION['librairie_admin_return']??'');unset($_SESSION['librairie_admin_return']);
        $path=(string)(parse_url($r,PHP_URL_PATH)?:'');
        if(str_starts_with($r,'/')&&!str_starts_with($r,'//')&&!str_contains($r,"\\")&&!preg_match('/[\r\n]/',$r)&&
            (str_starts_with($path,'/admin/')||in_array($path,['/enquete-lecteurs.php','/enquete-libraires.php'],true))&&!str_contains($path,'connexion.php'))$dest=$r;
    }
    header('Location: '.$dest,true,303);exit;
};
if($role==='admin'&&is_string($_GET['initialisation']??null)&&$_GET['initialisation']!==''){
    if(AdminAccounts::tokenValid($pdo,$_GET['initialisation'])){$_SESSION['librairie_admin_setup_token']=$_GET['initialisation'];$go();}
    $error='Lien d’initialisation invalide ou expiré.';
}
$setup=(string)($_SESSION['librairie_admin_setup_token']??'');
$canSetup=$role==='admin'&&!AdminAccounts::exists($pdo)&&$setup!==''&&AdminAccounts::tokenValid($pdo,$setup);
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        if(!Csrf::validate($post('csrf')))throw new InvalidArgumentException('Le formulaire a expiré. Rechargez la page.');
        $operation=$post('operation');
        switch($operation){
        case 'login':
            $login=$post('login');$password=$post('password');
            $id=$auth->login($role,$login,$password);
            if(!$id&&$role==='admin'&&!$canSetup){
                // Old password is accepted only to enroll an administrator not yet migrated.
                $legacy=strlen($login)<=254&&strlen($password)<=256?AdminAccounts::attemptLogin($pdo,$login,$password):null;
                if($legacy&&!$auth->subjectAccount('admin',(string)$legacy))$id=$auth->migrateAdmin($legacy,$password);
            }
            if(!$id)throw new InvalidArgumentException('Identifiants incorrects ou trop de tentatives.');
            $auth->begin($id);$go();
        case 'create-admin':
            if(!$canSetup)throw new InvalidArgumentException('Initialisation indisponible.');
            if(!hash_equals($post('password'),$post('confirm')))throw new InvalidArgumentException('Les mots de passe ne correspondent pas.');
            SiteAccounts::password($post('password'));
            $id=AdminAccounts::createFirst($pdo,$setup,$post('email'),$post('password'));
            unset($_SESSION['librairie_admin_setup_token']);
            $auth->begin($auth->migrateAdmin($id,$post('password')));$go();
        case 'request':
            $purpose=$post('purpose');
            if(!in_array($purpose,['reset',$role==='seller'?'seller':'signup'],true)||($role==='admin'&&$purpose!=='reset'))throw new InvalidArgumentException('Demande indisponible.');
            try{$auth->request($role,$purpose,$post('email'));}catch(Throwable){}
            $_SESSION['site_mail_notice']=$role.':'.$purpose;$go(($role==='admin'?'?':'&').'action='.($purpose==='reset'?'reset':'register'));
        case 'register':
            if($role==='admin')throw new InvalidArgumentException('Inscription indisponible.');
            if(!hash_equals($post('password'),$post('confirm')))throw new InvalidArgumentException('Les mots de passe ne correspondent pas.');
            $auth->begin($auth->register($role,$post('token'),$post('username'),$post('password')));$go();
        case 'reset':
            if(!hash_equals($post('password'),$post('confirm')))throw new InvalidArgumentException('Les mots de passe ne correspondent pas.');
            if(!$auth->reset($role,$post('token'),$post('password')))throw new InvalidArgumentException('Code invalide, expiré ou déjà utilisé.');
            $auth->clear($role);unset($_SESSION['site_pending'],$_SESSION['site_mfa_seed'],$_SESSION['site_mail_notice']);
            $_SESSION['site_notice']='Mot de passe modifié. Connectez-vous avec votre nouveau mot de passe.';$go();
        case 'enroll':
            if(!$auth->enroll($role,$post('code'),$role==='admin'?$post('username'):null))throw new InvalidArgumentException('Code incorrect ou expiré. Vérifiez l’heure de votre appareil.');
            $go();
        case 'second':
            if(!$auth->verifySecond($role,$post('code')))throw new InvalidArgumentException('Code incorrect, déjà utilisé ou expiré.');
            $finish();
        case 'skip':
            if($role!=='buyer'||!$auth->skipBuyer())throw new InvalidArgumentException('Double authentification obligatoire.');
            $finish();
        case 'done':
            if(!$auth->current($role))throw new InvalidArgumentException('Connectez-vous.');
            unset($_SESSION['site_backup_display']);$finish();
        case 'cancel':
            unset($_SESSION['site_pending'],$_SESSION['site_mfa_seed']);$go();
        case 'logout':
            $auth->clear($role);unset($_SESSION['site_pending'],$_SESSION['site_mfa_seed'],$_SESSION['site_backup_display']);session_regenerate_id(true);$go();
        case 'enable':
            if($role!=='buyer'||!$auth->startBuyerMfa($post('password')))throw new InvalidArgumentException('Mot de passe incorrect ou opération indisponible.');
            $go();
        case 'username':
            if(!$auth->changeUsername($role,$post('username'),$post('password')))throw new InvalidArgumentException('Pseudo ou mot de passe incorrect.');
            $notice='Pseudo mis à jour.';break;
        default:throw new InvalidArgumentException('Action indisponible.');
        }
    }
}catch(InvalidArgumentException $x){$error=$x->getMessage();http_response_code(422);}
catch(Throwable){$error='Opération momentanément indisponible. Réessayez ou contactez la Librairie.';http_response_code(503);}
$current=$auth->current($role);$pending=$auth->pending($role);
$backup=$_SESSION['site_backup_display']??null;
$showBackup=$current&&is_array($backup)&&($backup['role']??'')===$role&&($backup['until']??0)>time();
if(isset($_SESSION['site_notice'])){$notice=(string)$_SESSION['site_notice'];unset($_SESSION['site_notice']);}
if($current&&!$showBackup&&$role!=='buyer'&&$action!=='profile')$finish();
$seed='';$uri='';
if($pending&&!$pending['totp_cipher']&&!$current){$seed=$auth->enrollmentSecret($role);$issuer='Librairie universelle';$uri='otpauth://totp/'.rawurlencode($issuer.':'.$pending['username']).'?secret='.$seed.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits=6&period=30';}
$csrf=Csrf::token();
$hidden=static function(string $operation)use($csrf,$e):void{echo '<input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="operation" value="'.$e($operation).'">';};
$title=$showBackup?'Vos codes de secours':($pending?'Double authentification':($current?'Mon compte':($action==='reset'?'Mot de passe oublié':($action==='register'?'Créer mon compte':'Connexion'))));
?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?=$e($title)?> — Librairie universelle</title><link rel="icon" href="/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/account.css?v=20261228-1"><?php if($seed):?><script src="/assets/js/account-qr.js?v=1" defer></script><?php endif;?></head>
<body><a class="skip-link" href="#main">Aller au formulaire</a><header class="site-header account-header"><a class="brand" href="/">📚 Librairie universelle</a></header><main id="main" class="account-main"><section class="account-card">
<p class="account-context"><?=$e($label)?></p><h1><?=$e($title)?></h1>
<?php if($error):?><p class="account-error" role="alert"><?=$e($error)?></p><?php endif;?>
<?php if($notice):?><p class="account-success" role="status"><?=$e($notice)?></p><?php endif;?>
<?php if($showBackup):?>
<p>Conservez ces codes dans un endroit sûr : chacun remplace une seule fois le code de votre application. Ils ne seront plus affichés.</p><ul class="account-backup"><?php foreach($backup['codes'] as $c):?><li><code><?=$e($c)?></code></li><?php endforeach;?></ul><form method="post"><?php $hidden('done');?><button class="button-link">J’ai conservé mes codes</button></form>
<?php elseif($pending&&!$current):?>
<?php if($pending['totp_cipher']):?><p>Saisissez le code à six chiffres de votre application ou l’un de vos codes de secours.</p><form method="post" class="account-form"><?php $hidden('second');?><label for="code">Code de vérification</label><input id="code" name="code" required autocomplete="one-time-code" maxlength="24" autocapitalize="off" spellcheck="false"><button class="button-link">Vérifier et se connecter</button></form>
<?php else:?><p>Ajoutez un compte dans votre application d’authentification (Aegis, FreeOTP, KeePassXC…), puis scannez ce QR code.</p><div class="account-qr" data-otp-uri="<?=$e($uri)?>" aria-label="QR de configuration TOTP"></div><details><summary>Configurer manuellement</summary><p>Clé secrète (TOTP, SHA-1, 6 chiffres, 30 secondes) :</p><code class="account-secret"><?=$e($seed)?></code></details>
<form method="post" class="account-form"><?php $hidden('enroll');?>
<?php if($role==='admin'):?><label for="username">Votre pseudonyme</label><input id="username" name="username" required minlength="3" maxlength="40" autocomplete="username" placeholder="Votre pseudo"><?php endif;?>
<label for="code">Code à six chiffres affiché dans l’application</label><input id="code" name="code" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"><button class="button-link">Activer la double authentification</button></form>
<?php if($role==='buyer'):?><form method="post"><?php $hidden('skip');?><button class="button-link secondary">Continuer sans double authentification</button></form><?php endif;?>
<?php endif;?><form method="post" class="account-inline"><?php $hidden('cancel');?><button type="submit" class="account-text-button">Annuler et revenir à la connexion</button></form>
<?php elseif($current):?>
<p>Connecté avec le pseudo <strong><?=$e($current['username'])?></strong>.</p><p class="account-status">Double authentification : <strong><?=$current['totp_cipher']?'activée':'non activée'?></strong></p>
<?php if($role==='buyer'&&!$current['totp_cipher']):?><form method="post" class="account-form"><?php $hidden('enable');?><label for="enable-password">Mot de passe</label><input type="password" id="enable-password" name="password" required autocomplete="current-password"><button class="button-link">Activer la double authentification</button></form><?php endif;?>
<details class="account-profile"><summary>Modifier mon pseudonyme</summary><form method="post" class="account-form"><?php $hidden('username');?><label for="new-username">Nouveau pseudo</label><input id="new-username" name="username" required minlength="3" maxlength="40" value="<?=$e($current['username'])?>"><label for="profile-password">Mot de passe actuel</label><input type="password" id="profile-password" name="password" required autocomplete="current-password"><button class="button-link">Enregistrer</button></form></details>
<?php if($role==='buyer'&&is_file(dirname(__DIR__,2).'/public/suivi-commande.php')):?><h2>Mes commandes</h2><?php $refs=$auth->buyerRefs();if(!$refs):?><p>Aucune commande enregistrée. Retrouvez une commande avec son code privé pour l’ajouter à votre compte.</p><?php else:?><ul><?php foreach($refs as $ref):?><li><a href="/suivi-commande.php?ref=<?=$e($ref)?>">Commande <?=$e(substr($ref,0,8))?></a></li><?php endforeach;?></ul><?php endif;?><p><a href="/suivi-commande.php">Retrouver une commande</a></p><?php elseif($role!=='buyer'):?><p><a href="<?=$e($dest)?>">Revenir à mon espace</a></p><?php endif;?>
<form method="post"><?php $hidden('logout');?><button class="button-link secondary">Se déconnecter</button></form>
<?php elseif($canSetup):?>
<p>Créez le compte administrateur à partir de votre invitation privée.</p><form method="post" class="account-form"><?php $hidden('create-admin');?><label for="email">Adresse e-mail</label><input id="email" name="email" type="email" autocomplete="email" required maxlength="254"><label for="password">Mot de passe (12 caractères minimum)</label><input id="password" type="password" name="password" autocomplete="new-password" required minlength="12" maxlength="72"><label for="confirm">Confirmer le mot de passe</label><input id="confirm" type="password" name="confirm" autocomplete="new-password" required minlength="12" maxlength="72"><button class="button-link">Créer mon compte</button></form>
<?php elseif($action==='register'||$action==='reset'): $purpose=$action==='reset'?'reset':($role==='seller'?'seller':'signup');?>
<?php if($role==='admin'&&$action==='register'):?><p>Les inscriptions administrateur sont privées.</p><?php else:?>
<?php if($purpose==='seller'):?><p>Saisissez l'adresse e-mail de votre convention vendeur validée pour activer votre compte.</p><?php endif;?>
<?php if(($_SESSION['site_mail_notice']??'')===$role.':'.$purpose):?><p class="account-success" role="status">Si cette adresse est éligible, vous recevrez un code par e-mail. Vérifiez aussi vos courriers indésirables.</p><?php endif;?>
<form method="post" class="account-form"><?php $hidden('request');?><input type="hidden" name="purpose" value="<?=$e($purpose)?>"><label for="email">Votre adresse e-mail</label><input id="email" type="email" name="email" required maxlength="254" autocomplete="email"><button class="button-link">Envoyer un code</button></form>
<hr><h2>J’ai reçu mon code</h2><form method="post" class="account-form"><?php $hidden($action);?><label for="token">Code reçu par e-mail</label><input id="token" name="token" required minlength="64" maxlength="64" autocomplete="one-time-code" spellcheck="false" autocapitalize="off">
<?php if($action==='register'):?><label for="username">Pseudonyme</label><input id="username" name="username" required minlength="3" maxlength="40" autocomplete="username"><p class="account-hint">3 à 40 caractères, lettres, chiffres, point, tiret ou soulignement.</p><?php endif;?>
<label for="password">Nouveau mot de passe (12 caractères minimum)</label><input id="password" name="password" required type="password" minlength="12" maxlength="72" autocomplete="new-password"><label for="confirm">Confirmez votre mot de passe</label><input id="confirm" name="confirm" required type="password" minlength="12" maxlength="72" autocomplete="new-password"><button class="button-link"><?=$action==='reset'?'Réinitialiser mon mot de passe':'Créer mon compte'?></button></form>
<?php endif;?><p><a href="<?=$e($url)?>">Revenir à la connexion</a></p>
<?php else:?>
<?php if($role==='admin'&&!AdminAccounts::exists($pdo)):?><p>Le premier compte nécessite une invitation privée.</p><?php else:?>
<form method="post" class="account-form"><?php $hidden('login');?><label for="login">Pseudonyme ou adresse e-mail</label><input id="login" name="login" required maxlength="254" autocomplete="username" autocapitalize="off"><label for="password">Mot de passe</label><input id="password" name="password" required type="password" maxlength="256" autocomplete="current-password"><button class="button-link">Me connecter</button></form>
<p><a href="<?=$e($url.($role==='admin'?'?':'&').'action=reset')?>">Mot de passe oublié ?</a></p>
<?php if($role!=='admin'):?><p><a class="button-link secondary" href="<?=$e($url.'&action=register')?>"><?=$role==='seller'?'Activer mon compte vendeur':'Créer un compte'?></a></p><?php endif;?>
<?php if($role==='seller'):?><p>Pas encore de convention ? <a href="/inscription-vendeur.php">Devenir vendeur</a>.</p><?php elseif($role==='buyer'):?><p>Vous pouvez acheter et consulter les livres sans compte.</p><?php endif;?>
<?php endif;endif;?>
<p class="account-help">Vous n'avez plus accès à votre application ou à vos codes de secours ? <a href="mailto:contact@lepotager.org">Contactez la Librairie</a>.</p>
</section></main></body></html>
