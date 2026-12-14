<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
header('Cache-Control: private, no-store'); header('X-Robots-Tag: noindex,nofollow');header('Referrer-Policy: no-referrer');
$csrf=Csrf::token();$svc=new BookshopPartnerships($pdo);
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$post=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
$p=$svc->authenticate((string)($_SESSION['bookshop_code']??''));
$error='';
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  if(!Csrf::validate($post('csrf')))throw new InvalidArgumentException('Session expirée.');
  $action=$post('action');
  if($action==='login'){
   if(time()<(int)($_SESSION['bookshop_login_after']??0))throw new InvalidArgumentException('Patientez avant de réessayer.');
   $_SESSION['bookshop_login_after']=time()+2;$code=trim($post('code'));if(!$svc->authenticate($code))throw new InvalidArgumentException('Code incorrect ou accès suspendu.');
   session_regenerate_id(true);$_SESSION['bookshop_code']=$code;
  }elseif($action==='logout'){unset($_SESSION['bookshop_code']);session_regenerate_id(true);}
  elseif(!$p)throw new InvalidArgumentException('Accès libraire requis.');
  elseif($action==='offer'){$svc->submitOffer((int)$p['id'],$_POST);}
  elseif($action==='hide'){$svc->hideOffer((int)$p['id'],(int)$post('offer_id'));}
  elseif($action==='pause'&&$post('confirm')==='1'){$svc->suspend((int)$p['id'],'paused');unset($_SESSION['bookshop_code']);}
  else throw new InvalidArgumentException('Action inconnue.');
  header('Location: /espace-libraire.php?saved=1',true,303);exit;
 }catch(InvalidArgumentException $ex){$error=$ex->getMessage();http_response_code(422);}catch(Throwable){$error='Action non enregistrée.';http_response_code(503);}
}
$offers=$p?$svc->ownOffers((int)$p['id']):[];
$edit=null;if($p&&isset($_GET['edit'])&&is_string($_GET['edit']))foreach($offers as $o){if((string)$o['id']===$_GET['edit']){$edit=$o;break;}}
$kind=$edit['kind']??(!empty($p['catalogue'])?'catalogue':'author');
?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Espace libraire — Librairie universelle</title><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css"></head><body><a class="skip-link" href="#main">Aller au contenu</a><?php $currentNav='bookshop-partner';require dirname(__DIR__).'/src/views/site-header.php';?>
<main id="main" class="seller-page"><section class="page-hero compact"><h1>Espace libraire</h1><?php if($p):?><p><?= $e($p['name']) ?> · <?= $e($p['city']) ?></p><?php endif;?></section>
<?php if($error):?><p role="alert" class="error-box"><?= $e($error) ?></p><?php elseif(isset($_GET['saved'])):?><p role="status" class="success-box">Action enregistrée.</p><?php endif;?>
<?php if(!$p):?><section class="seller-card"><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="login"><label>Code privé libraire<input type="password" name="code" required autocomplete="current-password" maxlength="64"></label><button class="button-link">Se connecter</button></form><p><a href="/partenariat-libraires.php">Demander un partenariat</a></p></section>
<?php else:?><section class="seller-card"><h2>Vos participations actives</h2><ul><?php if($p['catalogue']):?><li>Catalogue à vendre</li><?php endif;?><?php if($p['distribution']):?><li>Diffusion d’ouvrages autoédités</li><?php endif;?><?php if($p['author_contact']):?><li>Contact volontaire pour les auteurs</li><?php endif;?></ul><p>Logiciel : <?= $e(BookshopPartnerships::SOFTWARE[$p['software']]??'Autre') ?>. <?= $p['territory_id']?'Rattachement territorial enregistré ; la visibilité du flux dépend de sa validation et de sa fraîcheur.':'Pas de flux rattaché à ce compte.' ?></p><p>Pour changer vos participations ou activer un raccordement, <a href="mailto:contact@lepotager.org">contactez la Librairie</a>.</p><a href="/libraires-partenaires.php?librairie=<?= (int)$p['id'] ?>">Voir ma fiche publique</a><form method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><button name="action" value="logout" class="button-link secondary">Déconnexion</button></form></section>
<?php if($p['catalogue']||$p['distribution']):?><section class="seller-card"><h2><?= $edit?'Modifier une offre':'Proposer un livre' ?></h2><p>La fiche est soumise à validation. Pour les livres autoédités, indiquez l’identifiant d’une fiche papier déjà publiée (<a href="/livres-auteurs.php">catalogue des auteurs</a>). Votre accord avec l’auteur doit être établi au préalable.</p>
<form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="offer"><?php if($edit):?><input type="hidden" name="offer_id" value="<?= (int)$edit['id'] ?>"><?php endif;?>
<label>Type d’offre<select name="kind"><?php if($p['catalogue']):?><option value="catalogue" <?= $kind==='catalogue'?'selected':'' ?>>Catalogue de la librairie</option><?php endif;?><?php if($p['distribution']):?><option value="author" <?= $kind==='author'?'selected':'' ?>>Livre autoédité référencé</option><?php endif;?></select></label>
<label>Identifiant de fiche auteur (uniquement diffusion)<input type="number" min="1" name="author_id" value="<?= $e($edit['author_book_id']??'') ?>"></label>
<p>Pour une offre catalogue, complétez les informations ci-dessous ; pour une fiche auteur, titre et prix sont repris automatiquement.</p>
<label>Titre<input name="title" maxlength="220" value="<?= $e($edit['title']??'') ?>"></label><label>Auteur<input name="author" maxlength="160" value="<?= $e($edit['author']??'') ?>"></label><label>ISBN<input name="isbn" maxlength="24" value="<?= $e($edit['isbn']??'') ?>"></label><label>Prix TTC (€)<input name="price" inputmode="decimal" value="<?= $edit?$e(number_format((int)$edit['price_cents']/100,2,'.','')):'' ?>"></label><label>État<select name="condition"><option value="new">Neuf</option><option value="used" <?= ($edit['condition']??'')==='used'?'selected':'' ?>>Occasion</option></select></label>
<label>Disponibilité déclarée<select name="availability"><?php foreach(['on_request'=>'Sur demande','available'=>'Disponible (à confirmer)','unavailable'=>'Indisponible'] as $key=>$label):?><option value="<?= $e($key) ?>" <?= ($edit['availability']??'on_request')===$key?'selected':'' ?>><?= $e($label) ?></option><?php endforeach;?></select></label><label>Lien HTTPS vers la commande chez vous (facultatif)<input type="url" name="order_url" maxlength="700" value="<?= $e($edit['order_url']??'') ?>"></label>
<label class="seller-check"><input type="checkbox" name="confirmed" value="1" required><span>Je confirme les informations commerciales, le droit de proposer cette offre et, le cas échéant, l’accord avec l’auteur.</span></label><button class="button-link">Soumettre pour validation</button></form></section>
<section class="seller-card"><h2>Mes offres</h2><?php if(!$offers):?><p>Aucune offre manuelle.</p><?php endif;?><ul><?php foreach($offers as $o):?><li><strong><?= $e($o['title']) ?></strong> · <?= $e(['pending'=>'En attente','published'=>'Publiée','hidden'=>'Masquée'][$o['status']]??'') ?> · <a href="/espace-libraire.php?edit=<?= (int)$o['id'] ?>">Modifier</a><form method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="offer_id" value="<?= (int)$o['id'] ?>"><button name="action" value="hide" class="button-link secondary">Masquer</button></form></li><?php endforeach;?></ul></section><?php endif;?>
<section class="seller-card"><h2>Suspendre ma participation</h2><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><label class="seller-check"><input required type="checkbox" name="confirm" value="1"><span>Masquer toutes mes offres et mes coordonnées et désactiver mon accès. Je pourrai demander une réactivation.</span></label><button class="button-link secondary" name="action" value="pause">Suspendre</button></form></section>
<?php endif;?></main></body></html>