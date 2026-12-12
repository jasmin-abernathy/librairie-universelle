<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, follow');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
$csrf=Csrf::token();$e=static fn(mixed $s):string=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$old=static fn(string $k):string=>is_string($_POST[$k]??null)?htmlspecialchars($_POST[$k],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'):'';
$pro=($_POST['seller_type']??'')==='professional';$error='';$available=false;
try{$service=new SellerRegistrations($pdo,SellerRegistrationCrypto::load($config));SellerRegistrationCrypto::operator($config);$available=true;}
catch(Throwable $ex){$error='L’inscription est temporairement indisponible. Contactez la Librairie.';http_response_code(503);}
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET')$_SESSION['seller_registration_loaded']=time();
if($available&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  $token=is_string($_POST['csrf_token']??null)?$_POST['csrf_token']:'';
  if(!Csrf::validate($token)){http_response_code(403);throw new InvalidArgumentException('Session expirée. Actualisez la page.');}
  if(($_POST['website']??'')!==''||time()-(int)($_SESSION['seller_registration_loaded']??time())<3||time()-(int)($_SESSION['seller_registration_last']??0)<120)
    throw new InvalidArgumentException('Relisez le formulaire puis réessayez dans quelques instants.');
  $service->purgeExpired();$id=$service->submit($_POST);$_SESSION['seller_registration_last']=time();
  $_SESSION['seller_registration_received']=true;
  // Notification to the site's operator, no identity, address or attached document.
  if($id!==null&&($config['env']??'')!=='testing'&&function_exists('mail')&&(int)$pdo->query("SELECT COUNT(*) FROM seller_registrations WHERE notification_sent_at>datetime('now','-1 hour')")->fetchColumn()<8){
   try{
    $message="Une nouvelle demande de vendeur est à examiner dans l’administration de la Librairie universelle.\nhttps://librairie.lepotager.org/admin/inscriptions-vendeurs.php\n";
    if(@mail('contact@lepotager.org','Librairie universelle - nouvelle inscription vendeur',$message,"Content-Type: text/plain; charset=UTF-8\r\nFrom: contact@lepotager.org"))
      $service->notification($id);
   }catch(Throwable $ex){/* The private dashboard remains the durable notification. */}
  }
  header('Location: /inscription-vendeur.php?received=1',true,303);exit;
 }catch(InvalidArgumentException|DomainException $ex){$error=$ex->getMessage();if(http_response_code()!==403)http_response_code(422);}
 catch(Throwable $ex){$error='La demande n’a pas pu être enregistrée. Réessayez ultérieurement.';http_response_code(503);}
}
$received=!empty($_SESSION['seller_registration_received']);unset($_SESSION['seller_registration_received']);
?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,follow"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Devenir vendeur — Librairie universelle</title><link rel="stylesheet" href="/assets/css/app.css?v=20261104-nav2"><link rel="stylesheet" href="/assets/css/author-listings.css?v=20261104-2"><link rel="stylesheet" href="/assets/css/seller-commissions.css?v=2"><script src="/assets/js/author-listing-form.js?v=20261104-3" defer></script></head><body>
<a class="skip-link" href="#main">Aller au contenu</a><?php $currentNav='propose';require dirname(__DIR__).'/src/views/site-header.php';?>
<main id="main" class="seller-page"><section class="page-hero compact"><p class="eyebrow">Auteurs et autrices · Librairie universelle</p><h1>Devenir vendeur</h1><p>Inscrivez-vous une fois pour tous vos livres. Après vérification, vous recevrez une convention de référencement à signer. L’inscription est gratuite.</p><a class="button-link secondary" href="/declarations-vendeur.php">J’ai déjà un accès vendeur</a></section>
<?php if($error): ?><div class="error-box" role="alert"><?= $e($error) ?></div><?php endif; ?>
<?php if($received): ?><section class="seller-card"><h2>Demande reçue</h2><p>La Librairie examinera votre demande et vous contactera pour la signature de votre convention. Ne transmettez aucun justificatif d’identité par e-mail. Vous pourrez proposer vos livres une fois la convention signée.</p></section>
<?php elseif($available): ?>
<form method="post" action="/inscription-vendeur.php" class="author-book-form seller-form">
<input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>"><div class="hp-field" aria-hidden="true"><label>Site web<input name="website" tabindex="-1" autocomplete="off"></label></div>
<section class="seller-card"><h2>1. Identité juridique</h2>
<div class="seller-form"><label for="listing-seller-type">Statut du vendeur</label><select id="listing-seller-type" name="seller_type" required><option value="individual"<?= !$pro?' selected':'' ?>>Particulier</option><option value="professional"<?= $pro?' selected':'' ?>>Professionnel / entreprise</option></select>
<small>Indiquez votre statut réel. La vente habituelle peut nécessiter une activité déclarée.</small>
<div id="professional-siret-field"<?= $pro?'':' hidden' ?>><label for="listing-siret">SIRET (14 chiffres)</label><input id="listing-siret" name="siret" inputmode="numeric" maxlength="14" minlength="14" pattern="[0-9]{14}" value="<?= $old('siret') ?>"<?= $pro?' required':' disabled' ?>><button type="button" class="button-link secondary" id="siret-search-button">Rechercher mon entreprise</button><input type="hidden" name="selected_company_siret" id="selected-company-siret" value="<?= $old('selected_company_siret') ?>"><div id="siret-search-results" aria-live="polite"></div><small>La dénomination officielle est vérifiée dans le registre des entreprises.</small></div>
<label for="legal-name">Nom et prénom légaux du signataire</label><input id="legal-name" name="seller_legal_name" required minlength="3" maxlength="150" autocomplete="name" value="<?= $old('seller_legal_name') ?>">
<label for="seller-capacity">Qualité du signataire (si professionnel)</label><input id="seller-capacity" name="seller_capacity" maxlength="120" placeholder="Entrepreneur individuel, gérant, représentant…" value="<?= $old('seller_capacity') ?>">
<label for="postal-address">Adresse postale contractuelle complète</label><textarea id="postal-address" name="seller_postal_address" autocomplete="street-address" required minlength="12" maxlength="350" rows="4" placeholder="Numéro et rue, code postal, commune, pays"><?= $old('seller_postal_address') ?></textarea>
</div></section>
<section class="seller-card"><h2>2. Coordonnées de signature</h2><div class="seller-form"><label for="private-email">Adresse e-mail privée</label><input id="private-email" type="email" name="private_email" autocomplete="email" maxlength="254" required value="<?= $old('private_email') ?>"><small>Elle sert à vous contacter et à transmettre la demande de signature ; elle n’est pas publiée.</small><label for="seller-phone">Téléphone (facultatif)</label><input id="seller-phone" type="tel" name="seller_phone" maxlength="32" autocomplete="tel" value="<?= $old('seller_phone') ?>"></div></section>
<section class="seller-card"><h2>3. Convention et confidentialité</h2><p>Commission standard de 3 % sur les ventes réellement apportées par la Librairie, sauf accord signé différent. Déclaration trimestrielle, règlement volontaire, aucun prélèvement automatique. Lisez les <a href="/conditions-generales.php" target="_blank" rel="noopener noreferrer">conditions de référencement</a>.</p>
<div class="seller-form"><label class="seller-check"><input type="checkbox" name="authority_confirmed" value="1" required><span>J’agis en mon nom ou je suis habilité à représenter l’entreprise indiquée.</span></label><label class="seller-check"><input type="checkbox" name="terms_confirmed" value="1" required><span>J’ai lu les conditions de référencement. Cette inscription n’est pas une signature du contrat.</span></label><label class="seller-check"><input type="checkbox" name="privacy_confirmed" value="1" required><span>J’ai lu la notice de confidentialité ci-dessous et demandé la préparation de ma convention.</span></label>
<details><summary>Notice de confidentialité</summary><p>Le Potager du Web, exploitant de la Librairie, traite les données nécessaires à votre demande et à la préparation, vérification et exécution de la convention. Vos coordonnées sont réservées aux personnes habilitées et chiffrées au stockage. Elles ne sont pas publiées ni transmises dans un e-mail de notification. Le document de signature sera transmis par un service de signature électronique sécurisé. Aucun justificatif d’identité n’est demandé à ce stade ; une vérification proportionnée pourra être organisée si nécessaire, sans conserver de copie systématique. Les demandes non traitées ou refusées sont supprimées après 90 jours ; les dossiers contractuels sont conservés selon les besoins de la convention et les obligations légales. Pour exercer vos droits, demander une correction ou retirer une demande, écrivez à <a href="mailto:contact@lepotager.org">contact@lepotager.org</a>. Vous pouvez introduire une réclamation auprès de la <a href="https://www.cnil.fr/" target="_blank" rel="noopener noreferrer">CNIL</a>.</p></details>
<button type="submit" class="button-link author-book-submit">Envoyer ma demande d’inscription</button></div></section>
</form><?php endif; ?></main></body></html>
