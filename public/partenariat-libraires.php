<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
header('Cache-Control: private, no-store');
$csrf=Csrf::token();$svc=new BookshopPartnerships($pdo);
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$error='';$saved=isset($_GET['received']);
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  if(!Csrf::validate(is_string($_POST['csrf']??null)?$_POST['csrf']:null))throw new InvalidArgumentException('Session expirée.');
  if(!empty($_POST['fax'])||time()-(int)($_SESSION['bookshop_form_at']??time())<2)throw new InvalidArgumentException('Rechargez la page et réessayez.');
  if(time()-(int)($_SESSION['bookshop_last_request']??0)<60)throw new InvalidArgumentException('Veuillez patienter avant une nouvelle demande.');
  $svc->apply($_POST);$_SESSION['bookshop_last_request']=time();
  header('Location: /partenariat-libraires.php?received=1',true,303);exit;
 }catch(InvalidArgumentException $ex){$error=$ex->getMessage();http_response_code(422);}catch(Throwable){$error='Demande non enregistrée. Réessayez.';http_response_code(503);}
}
$_SESSION['bookshop_form_at']=time();
$val=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Devenir librairie partenaire — Librairie universelle</title><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css"></head>
<body><a class="skip-link" href="#main">Aller au contenu</a><?php $currentNav='bookshop-partner';require dirname(__DIR__).'/src/views/site-header.php';?>
<main id="main" class="seller-page"><section class="page-hero compact"><h1>Devenir librairie partenaire</h1><p class="lede">En Moselle, choisissez comment participer, sans exclusivité ni obligation de changer de logiciel.</p><div class="cta-row"><a class="button-link secondary" href="/espace-libraire.php">Accéder à mon espace libraire</a><a href="/libraires-partenaires.php">Voir le réseau et les livres</a></div></section>
<?php if($saved):?><section class="seller-card" role="status"><h2>Demande reçue</h2><p>Nous vérifierons votre établissement et prendrons contact pour activer les rôles convenus. Aucune fiche n’est publiée sans validation.</p></section><?php endif;?>
<?php if($error):?><p role="alert" class="error-box"><?= $e($error) ?></p><?php endif;?>
<section class="seller-card"><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><div hidden aria-hidden="true"><label>Fax<input name="fax" tabindex="-1" autocomplete="off"></label></div>
<h2>Votre participation</h2>
<label class="seller-check"><input type="checkbox" name="catalogue" value="1" <?= $val('catalogue')==='1'?'checked':'' ?>><span><strong>Vendre les livres de votre catalogue.</strong> Référencer une sélection de titres et orienter les lecteurs vers votre boutique ou une demande de commande directe.</span></label>
<label class="seller-check"><input type="checkbox" name="distribution" value="1" <?= $val('distribution')==='1'?'checked':'' ?>><span><strong>Diffuser des livres autoédités.</strong> Choisir des ouvrages d’auteurs, convenir avec eux des modalités et publier vos offres.</span></label>
<label class="seller-check"><input type="checkbox" name="contact" value="1" <?= $val('contact')==='1'?'checked':'' ?>><span><strong>Être contacté par les auteurs.</strong> Publier vos coordonnées professionnelles dans l’annuaire des librairies volontaires, sans obligation d’accepter les propositions.</span></label>
<h2>Votre établissement</h2><label>Nom commercial<input required name="name" maxlength="160" value="<?= $e($val('name')) ?>"></label><label>Adresse professionnelle<input required name="address" maxlength="220" value="<?= $e($val('address')) ?>"></label><label>Code postal (Moselle)<input required name="postcode" inputmode="numeric" pattern="57[0-9]{3}" maxlength="5" value="<?= $e($val('postcode')) ?>"></label><label>Commune<input required name="city" maxlength="100" value="<?= $e($val('city')) ?>"></label><label>E-mail professionnel destiné au public<input type="email" required name="email" maxlength="254" value="<?= $e($val('email')) ?>"></label><label>Site ou boutique en ligne (facultatif)<input type="url" name="website" maxlength="700" placeholder="https://" value="<?= $e($val('website')) ?>"></label>
<h2>Votre logiciel et vos flux</h2><label>Logiciel de gestion<select name="software" required><?php foreach(BookshopPartnerships::SOFTWARE as $key=>$label):?><option value="<?= $e($key) ?>" <?= $val('software')===$key?'selected':'' ?>><?= $e($label) ?></option><?php endforeach;?></select></label><label>Précision sur le logiciel ou l’export disponible (facultatif)<input name="software_detail" maxlength="180" value="<?= $e($val('software_detail')) ?>" placeholder="Ex. export CSV quotidien"></label>
<p>Avec un logiciel de gestion, nous privilégions son export ou son interface officielle. Sans logiciel, vous pouvez saisir vos titres dans l’espace libraire. Les commandes et réservations ne sont pas envoyées dans la caisse sans raccordement validé.</p>
<label class="seller-check"><input name="consent" value="1" type="checkbox" required><span>Je suis habilité à proposer ce partenariat et j’autorise la publication des coordonnées professionnelles indiquées après validation. Les conditions de vente seront définies séparément.</span></label>
<button class="button-link" type="submit">Demander à rejoindre le réseau</button></form></section></main></body></html>