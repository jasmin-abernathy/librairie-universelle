<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__,2).'/src/bootstrap.php';AdminAuth::enforce($config);
header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
$csrf=Csrf::token();$e=static fn(mixed $s):string=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$post=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
$labels=['pending'=>'À examiner','ready'=>'Prêtes à signer','sent'=>'Signature envoyée','approved'=>'Validées','rejected'=>'Refusées'];
$status=is_string($_GET['status']??null)&&isset($labels[$_GET['status']])?$_GET['status']:'pending';$error='';$items=[];$code='';$codeId=0;$svc=null;
try{$svc=new SellerRegistrations($pdo,SellerRegistrationCrypto::load($config));}
catch(Throwable $ex){http_response_code(503);$error='Coffre des inscriptions indisponible. Vérifier l’initialisation privée.';}
$terms=new SellerCommissions($pdo);
if($svc){
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  try{
   if(!Csrf::validate($post('csrf'))){http_response_code(403);throw new InvalidArgumentException('Session expirée.');}
   $id=filter_var($post('id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new InvalidArgumentException('Dossier introuvable.');
   $action=$post('action');$r=$svc->get((int)$id);if(!$r)throw new InvalidArgumentException('Dossier introuvable.');
   if($action==='review'){$cat=$post('category');$bps=$cat==='custom'?SellerCommissions::parseDecimal($post('custom_rate'),10000):300;$svc->review((int)$id,$post('identity_method'),$cat,$bps,$post('checked')==='1');}
   elseif($action==='sent'){if($post('sent_confirm')!=='1')throw new InvalidArgumentException('Confirmez l’envoi réel dans Odoo Sign.');$svc->sent((int)$id);}
   elseif($action==='approve')$svc->approve((int)$id,$post('signature_reference'),$post('signed_confirm')==='1');
   elseif($action==='reject'){if($post('reject_confirm')!=='1')throw new InvalidArgumentException('Confirmez le refus.');$svc->reject((int)$id);}
   elseif($action==='purge'){if($post('purge_confirm')!=='1')throw new InvalidArgumentException('Confirmez la suppression définitive.');$svc->purgeRejected((int)$id);}
   elseif($action==='invite'){if($r['status']!=='approved'||$post('invite_confirm')!=='1')throw new InvalidArgumentException('Validation et confirmation requises.');$_SESSION['registration_code_once']=['id'=>$id,'code'=>$terms->invite($r['seller_key'])];}
   else throw new InvalidArgumentException('Action inconnue.');
   $next=match($action){'review'=>'ready','sent'=>'sent','approve'=>'approved','reject'=>'rejected',default=>$status};
   header('Location: /admin/inscriptions-vendeurs.php?status='.$next.'&saved=1',true,303);exit;
  }catch(InvalidArgumentException $ex){$error=$ex->getMessage();if(http_response_code()!==403)http_response_code(422);}
  catch(Throwable $ex){$error='Impossible de traiter le dossier. Aucune signature ni facture envoyée automatiquement.';http_response_code(500);}
 }
 if(isset($_SESSION['registration_code_once'])){$code=(string)($_SESSION['registration_code_once']['code']??'');$codeId=(int)($_SESSION['registration_code_once']['id']??0);unset($_SESSION['registration_code_once']);}
 try{$svc->purgeExpired();$items=$svc->rows($status);}catch(Throwable $ex){$error='Impossible de lire les dossiers chiffrés.';http_response_code(503);}
}
?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Inscriptions vendeurs — Administration</title><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css?v=2"></head><body>
<a class="skip-link" href="#main">Aller au contenu</a><header class="site-header"><a class="brand" href="/admin/">Administration</a><nav class="site-nav"><a href="/admin/vendeurs.php">Vendeurs</a><a href="/admin/">Tableau de bord</a></nav></header>
<main id="main" class="seller-page"><section class="page-hero compact"><p class="eyebrow">Inscription et signature</p><h1>Demandes de vendeurs</h1><p>Vérifiez l’identité et la capacité à signer, préparez le PDF puis transmettez-le vous-même via Odoo Sign. Aucun justificatif d’identité n’est conservé.</p><a class="button-link secondary" href="/inscription-vendeur.php">Voir le formulaire d’inscription</a></section>
<?php if(isset($_GET['saved'])&&!$error): ?><p class="success-box" role="status">Dossier mis à jour.</p><?php endif; ?>
<?php if($error): ?><p class="error-box" role="alert"><?= $e($error) ?></p><?php endif; ?>
<nav class="seller-tabs" aria-label="État des demandes"><?php foreach($labels as $k=>$v): ?><a href="/admin/inscriptions-vendeurs.php?status=<?= $e($k) ?>"<?= $status===$k?' aria-current="page"':'' ?>><?= $e($v) ?></a><?php endforeach; ?></nav>
<?php if(!$items): ?><section class="seller-card seller-wide"><p>Aucune demande dans cette catégorie.</p></section><?php endif; ?>
<div class="seller-grid"><?php foreach($items as $r): $id=(int)$r['id'];$p=$terms->profile($r['seller_key']); ?>
<article class="seller-card"><p class="eyebrow">Dossier <?= $id ?> · <?= $e($r['created_at']) ?></p><h2><?= $e($r['seller_legal_name']) ?></h2>
<dl class="seller-return"><dt>Statut déclaré</dt><dd><?= $r['seller_type']==='professional'?'Professionnel':'Particulier' ?></dd>
<?php if($r['seller_type']==='professional'): ?><dt>Dénomination vérifiée au registre</dt><dd><?= $e($r['registered_company_name']) ?> · <?= $e($r['siret']) ?></dd><dt>Qualité du signataire</dt><dd><?= $e($r['seller_capacity']) ?></dd><dt>Registre consulté</dt><dd><?= $e($r['siret_verified_at']) ?></dd><?php endif; ?>
<dt>Adresse contractuelle privée</dt><dd><?= nl2br($e($r['seller_postal_address'])) ?></dd><dt>Courriel de signature</dt><dd><a href="mailto:<?= $e($r['private_email']) ?>"><?= $e($r['private_email']) ?></a></dd><dt>Téléphone</dt><dd><?= $e($r['seller_phone']?:'Non renseigné') ?></dd></dl>
<?php if($r['status']==='pending'): ?>
<form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="review">
<label>Mode de contrôle<select name="identity_method" required><option value="">Choisir…</option><?php if($r['seller_type']==='individual'): ?><option value="contact">Identité vérifiée par échange et éléments concordants</option><?php else: ?><option value="registry_and_contact">Registre officiel et contrôle du représentant</option><?php endif; ?><option value="visual">Présentation d’un justificatif en rendez-vous, sans copie</option></select></label>
<small>La vérification du registre seule ne prouve pas l’identité du signataire. En cas de doute, organisez un contrôle proportionné ; pas de copie par e-mail.</small>
<?php if(!$p['agreement']): ?><label>Catégorie<select name="category"><option value="standard">Vendeur externe standard · 3 %</option><option value="custom">Accord particulier</option><?php if(SellerCommissions::ownEligible($r)): ?><option value="own">Vente propre du Potager · 0 %</option><?php endif; ?></select></label><label>Taux négocié (%)<input name="custom_rate" inputmode="decimal" value="3,00" maxlength="6"></label><?php else: ?><input type="hidden" name="category" value="standard"><p>Une convention existe : rattachement après vérification de l’identité.</p><?php endif; ?>
<label class="seller-check"><input type="checkbox" name="checked" value="1" required><span>J’ai vérifié l’identité, le pouvoir de signer, la cohérence des données et, pour une vente propre, la même entité juridique.</span></label><button class="button-link" type="submit">Valider le dossier</button></form>
<details><summary>Refuser cette demande</summary><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="reject"><label class="seller-check"><input type="checkbox" name="reject_confirm" value="1" required><span>Je confirme le refus.</span></label><button class="button-link secondary" type="submit">Refuser</button></form></details>
<?php elseif(in_array($r['status'],['ready','sent'],true)): ?>
<p class="seller-highlight">Contrôle effectué le <?= $e($r['checked_at']) ?> · <?= $e(SellerCommissions::percent((int)$r['contract_bps'])) ?></p>
<?php if(!$p['own']&&!$p['agreement']): ?><a class="button-link" href="/admin/contrat-vendeur.php?id=<?= $id ?>" download>Télécharger le contrat PDF pour Odoo Sign</a>
<?php if($r['status']==='ready'): ?><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="sent"><label class="seller-check"><input type="checkbox" name="sent_confirm" value="1" required><span>J’ai transmis la demande de signature via Odoo Sign.</span></label><button class="button-link secondary" type="submit">Indiquer l’envoi effectué</button></form><?php endif; ?><?php endif; ?>
<form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="approve">
<?php if(!$p['own']): ?><label>Référence du contrat signé conservé en sécurité<input name="signature_reference" required minlength="3" maxlength="160"<?= $p['agreement']?' value="'.$e($p['agreement']['signature_reference']).'"':'' ?>></label><?php endif; ?>
<label class="seller-check"><input type="checkbox" name="signed_confirm" value="1" required><span><?= $p['own']?'Je confirme qu’il s’agit d’une vente propre de l’exploitant.':'Je confirme avoir vérifié les signatures des deux parties, leur identité et le taux de la convention.' ?></span></label><button class="button-link" type="submit">Activer le vendeur</button></form>
<?php elseif($r['status']==='approved'): ?><p class="success-box">Vendeur validé.</p>
<?php if(!$p['own']): ?><p>Transmettez le code d’accès à l’espace vendeur. Le code ne sera jamais envoyé automatiquement.</p>
<?php if($code&&$codeId===$id): ?><label for="code-<?= $id ?>">Code privé à communiquer séparément</label><input class="seller-code" id="code-<?= $id ?>" readonly value="<?= $e($code) ?>"><?php endif; ?>
<form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="invite"><label class="seller-check"><input type="checkbox" name="invite_confirm" value="1" required><span>Je confirme la création ou le remplacement du code ; l’ancien sera invalidé.</span></label><button class="button-link secondary" type="submit">Générer l’accès vendeur</button></form><?php else: ?><p>Vente propre ; aucun code de commission nécessaire.</p><?php endif; ?>
<?php else: ?><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="purge"><label class="seller-check"><input type="checkbox" name="purge_confirm" value="1" required><span>Je confirme la suppression définitive du dossier refusé.</span></label><button class="button-link secondary" type="submit">Supprimer le dossier</button></form><?php endif; ?>
</article><?php endforeach; ?></div></main></body></html>
