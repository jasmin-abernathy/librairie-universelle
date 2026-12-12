<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__,2).'/src/bootstrap.php';
AdminAuth::enforce($config);
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$csrf=Csrf::token();
$e=static fn(mixed $s):string=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$post=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
$listings=new AuthorBookListings($pdo);$service=new SellerCommissions($pdo);
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$book=$id?$listings->contractData((int)$id):null;
if(!$book||empty($book['seller_key'])){http_response_code(404);$book=null;}
$message='';$error='';$invite='';
if($book){
 $key=$book['seller_key'];
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  try{
   if(!Csrf::validate($post('csrf'))){http_response_code(403);throw new InvalidArgumentException('Session expirée. Actualisez la page.');}
   $action=$post('action');$declarationId=filter_var($post('declaration_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if($action==='policy'){
    $category=$post('category');$bps=$category==='custom'?SellerCommissions::parseDecimal($post('custom_rate'),10000):300;
    $service->policy($book,$category,$bps,$post('own_confirm')==='1');
   }elseif($action==='mark_signed'){
    if($post('signed_confirm')!=='1')throw new InvalidArgumentException('Confirmez les signatures et le taux du document.');
    $bps=filter_var($post('signed_bps'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
    if($bps===false)throw new InvalidArgumentException('Taux signé invalide.');
    $listings->recordSignature((int)$id,$post('signature_reference'),$bps);
   }elseif($action==='invite'){
    if($post('invite_confirm')!=='1')throw new InvalidArgumentException('Confirmez la création ou le remplacement du code.');
    $_SESSION['seller_invite_once']=['id'=>(int)$id,'code'=>$service->invite($key)];
   }elseif($action==='revoke'){
    if($post('revoke_confirm')!=='1')throw new InvalidArgumentException('Confirmez la révocation.');
    $service->revoke($key);
   }elseif($action==='refresh_ebooks' && $declarationId){
    if($post('refresh_confirm')!=='1')throw new InvalidArgumentException('Confirmez le rapprochement des ventes EPUB.');
    $service->refreshEbookDeclaration($key,(int)$declarationId);
   }elseif($action==='invoice' && $declarationId){
    if($post('invoice_confirm')!=='1')throw new InvalidArgumentException('Vérifiez la facture validée et le solde dans Dolibarr.');
    $service->invoice($key,(int)$declarationId,$post('invoice_reference'),SellerCommissions::parseDecimal($post('invoice_total'),9999999999),$post('issued_on'),$post('due_on'));
   }elseif($action==='paid' && $declarationId){
    if($post('paid_confirm')!=='1')throw new InvalidArgumentException('Confirmez le rapprochement effectif dans Dolibarr.');
    $service->paid($key,(int)$declarationId);
   }else throw new InvalidArgumentException('Action inconnue.');
   header('Location: /admin/vendeur.php?id='.(int)$id.'&saved=1',true,303);exit;
  }catch(InvalidArgumentException $ex){$error=$ex->getMessage();if(http_response_code()!=403)http_response_code(422);}
   catch(Throwable $ex){$error='Enregistrement impossible. Aucune nouvelle opération de paiement effectuée.';http_response_code(500);}
 }
 if(isset($_GET['saved']))$message='Enregistrement effectué.';
 if(($_SESSION['seller_invite_once']['id']??null)===(int)$id){$invite=(string)$_SESSION['seller_invite_once']['code'];unset($_SESSION['seller_invite_once']);}
 $p=$service->profile($key);$rows=$service->declarations($key);$canOwn=SellerCommissions::ownEligible($book)&&!$p['agreement'];
 $quarter=SellerCommissions::quarter();$ebook=$service->ebookTotals($key,$quarter);
 $draft=$p['proposed_bps'];$current=$p['current_bps'];
 $category=$p['own']?'own':($draft===300?'standard':'custom');
}
?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Vendeur et commissions — Librairie universelle</title><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css?v=1"></head><body>
<a class="skip-link" href="#main">Aller au contenu</a>
<header class="site-header"><a class="brand" href="/admin/">Administration</a><nav class="site-nav"><a href="/admin/livres-auteurs.php">Fiches d’auteurs</a><a href="/admin/">Tableau de bord</a></nav></header>
<main id="main" class="seller-page">
<section class="page-hero compact"><p class="eyebrow">Vendeurs et commissions</p><h1><?= $book?$e($book['seller_legal_name']??$book['author_name']):'Vendeur introuvable' ?></h1><?php if($book): ?><p>Gestion commune à tous les livres de ce vendeur.</p><?php endif; ?></section>
<?php if(!$book): ?><p>Choisissez une fiche dans la liste des auteurs.</p><?php else: ?>
<?php if($message): ?><p class="success-box" role="status"><?= $e($message) ?></p><?php endif; ?>
<?php if($error): ?><p class="error-box" role="alert"><?= $e($error) ?></p><?php endif; ?>
<div class="seller-grid">
<section class="seller-card" id="seller-policy"><h2>1. Catégorie du vendeur</h2>
<p class="seller-highlight">Taux applicable : <strong><?= $current===null?'Convention non signée':$e(SellerCommissions::percent($current)) ?></strong><?= $p['own']?' · Vente propre':'' ?></p>
<?php if($p['future']): ?><p>Nouveau taux signé : <strong><?= $e(SellerCommissions::percent((int)$p['future']['rate_bps'])) ?></strong> à partir de <?= $e($p['future']['effective_quarter']) ?> (délai <?= (int)$p['future']['payment_days'] ?> jours).</p><?php endif; ?>
<?php if(!$p['own']): ?><form method="post" class="seller-form">
<input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="policy">
<label for="seller-category">Catégorie proposée</label><select name="category" id="seller-category">
<option value="standard"<?= $category==='standard'?' selected':'' ?>>Vendeur externe standard · 3 %</option>
<option value="custom"<?= $category==='custom'?' selected':'' ?>>Accord particulier · taux négocié</option>
<?php if($canOwn): ?><option value="own">Vente propre du Potager · 0 %</option><?php endif; ?></select>
<label for="custom-rate">Taux négocié (%)</label><input id="custom-rate" name="custom_rate" inputmode="decimal" value="<?= $e(number_format($draft/100,2,',','')) ?>" maxlength="6"><small>Utilisé uniquement pour un accord particulier.</small>
<?php if($canOwn): ?><label class="seller-check"><input type="checkbox" name="own_confirm" value="1"><span>Pour une vente propre : je confirme que cette fiche est vendue par la même entreprise que la Librairie et que le vendeur est bien l’exploitant.</span></label><?php endif; ?>
<button class="button-link" type="submit">Enregistrer la catégorie</button><small>Une proposition ne modifie jamais un taux déjà signé.</small>
</form><?php else: ?><p>Les ventes propres ne génèrent ni déclaration de commission ni facture à soi-même.</p><?php endif; ?></section>
<section class="seller-card" id="seller-agreement"><h2>2. Convention et accès vendeur</h2>
<?php if($p['own']): ?><p>Pas de convention de mise en relation. Les ventes propres sont à facturer directement dans Dolibarr.</p><a class="button-link secondary" href="<?= $e(SellerCommissions::DOLIBARR) ?>" target="_blank" rel="noopener noreferrer">Ouvrir Dolibarr ↗</a>
<?php else: ?>
<?php if($p['agreement']): ?><p>Convention initiale : <?= $e($p['agreement']['signature_reference']) ?>. Délai actuellement convenu : <?= (int)$p['payment_days'] ?> jours.</p><?php endif; ?>
<?php if(!$p['agreement']||(!$p['future']&&($draft!==$current||$p['payment_days']!==60))): ?>
<p>Document proposé : <strong><?= $e(SellerCommissions::percent($draft)) ?></strong>. <?= $p['agreement']?'Le taux et le délai de 60 jours signés s’appliqueront au trimestre suivant.':'La première signature autorise la publication après vérification.' ?></p>
<a class="button-link secondary" href="/admin/contrat-auteur.php?id=<?= (int)$id ?>" download>Télécharger la convention PDF</a>
<form class="seller-form" method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="mark_signed"><input type="hidden" name="signed_bps" value="<?= (int)$draft ?>">
<label for="signature-reference">Référence du document signé</label><input id="signature-reference" name="signature_reference" required minlength="3" maxlength="160">
<label class="seller-check"><input type="checkbox" required name="signed_confirm" value="1"><span>J’ai vérifié les deux signatures et le taux de <?= $e(SellerCommissions::percent($draft)) ?>.</span></label><button class="button-link" type="submit">Enregistrer la signature</button></form>
<?php endif; ?>
<?php if($p['agreement']): ?>
<h3>Accès aux déclarations</h3><p>Transmettez au vendeur le lien et le code d’accès privé. Aucun envoi automatique.</p>
<p><a href="/declarations-vendeur.php" target="_blank" rel="noopener noreferrer">Espace de déclaration ↗</a></p>
<?php if($invite): ?><p class="success-box">Copiez ce code maintenant. Il ne sera plus affiché.</p><label for="invite-code">Code privé valable un an</label><input id="invite-code" class="seller-code" readonly value="<?= $e($invite) ?>"><?php endif; ?>
<details><summary>Créer ou remplacer le code d’accès</summary><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="invite"><label class="seller-check"><input type="checkbox" required name="invite_confirm" value="1"><span>Le nouveau code invalidera l’ancien accès.</span></label><button class="button-link" type="submit">Générer le code</button></form></details>
<details><summary>Révoquer l’accès</summary><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="revoke"><label class="seller-check"><input type="checkbox" required name="revoke_confirm" value="1"><span>Je confirme la révocation.</span></label><button type="submit" class="button-link secondary">Révoquer</button></form></details>
<?php endif; endif; ?></section>
</div>
<section class="seller-card seller-wide"><h2>3. Ventes numériques enregistrées · <?= $e($quarter) ?></h2><p><strong><?= $e($ebook['count']) ?></strong> vente(s) EPUB encaissée(s), nettes des remboursements complets · <strong><?= $e(SellerCommissions::euros($ebook['cents'])) ?></strong> après remboursements.</p>
<p>Les montants numériques proviendront du paiement confirmé sur le site. Aucun montant EPUB n’est saisi par l’auteur.</p></section>
<?php if(!$p['own']): ?><section class="seller-card seller-wide" id="seller-billing"><h2>4. Déclarations et facturation Dolibarr</h2>
<p>Le vendeur déclare ses ventes papier. La commission inclut les ventes EPUB enregistrées par le site. Après réception, créez une facture de commission dans le Dolibarr du Potager, puis associez son numéro et le solde réellement dû. Le vendeur déclenche lui-même le règlement ponctuel.</p>
<a class="button-link secondary" href="<?= $e(SellerCommissions::DOLIBARR) ?>" target="_blank" rel="noopener noreferrer">Ouvrir Dolibarr du Potager ↗</a>
<?php if(!$rows): ?><p>Aucune déclaration reçue.</p><?php endif; ?>
<?php foreach($rows as $row): $live=$service->ebookTotals($key,$row['quarter']);$changed=$live!==['count'=>(int)$row['ebook_count'],'cents'=>(int)$row['ebook_total_cents']]; ?>
<article class="seller-return"><h3><?= $e($row['quarter']) ?></h3><dl><dt>Papier déclaré</dt><dd><?= $e($row['paper_count']) ?> · <?= $e(SellerCommissions::euros((int)$row['paper_total_cents'])) ?></dd><dt>EPUB enregistrés</dt><dd><?= $e($row['ebook_count']) ?> · <?= $e(SellerCommissions::euros((int)$row['ebook_total_cents'])) ?></dd><dt>Commission au taux signé (hors TVA éventuelle)</dt><dd><strong><?= $e(SellerCommissions::euros((int)$row['commission_cents'])) ?></strong> · <?= $e(SellerCommissions::percent((int)$row['rate_bps'])) ?></dd></dl>
<?php if($changed): ?><p class="error-box">Les chiffres EPUB ont changé depuis la déclaration : <?= $e(SellerCommissions::euros($live['cents'])) ?> net actuellement. Rapprochez la correction avant facturation.</p><?php if(!$row['invoice_reference']): ?><form class="seller-form" method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="refresh_ebooks"><input type="hidden" name="declaration_id" value="<?= (int)$row['id'] ?>"><label class="seller-check"><input type="checkbox" name="refresh_confirm" value="1" required><span>Je confirme la mise à jour des ventes EPUB uniquement, avant facturation.</span></label><button class="button-link secondary" type="submit">Actualiser les chiffres EPUB</button></form><?php else: ?><p>Facture déjà liée : vérifier un avoir ou une régularisation dans Dolibarr.</p><?php endif; ?><?php endif; ?>
<?php if($row['invoice_reference']): ?><p>Facture <?= $e($row['invoice_reference']) ?> · <?= $e(SellerCommissions::euros((int)$row['invoice_total_cents'])) ?> · Échéance <?= $e($row['invoice_due_on']) ?> · <?= $row['paid_at']?'Réglée (rapprochée)':(SellerCommissions::overdue($row)?'En retard':'En attente de règlement volontaire') ?>.</p><?php if(SellerCommissions::overdue($row)): ?><p class="seller-highlight">Relance amiable recommandée ; vérifier dans Dolibarr les intérêts et indemnités légalement applicables. Aucun frais ni débit automatique.</p><?php endif; ?>
<?php if(!$row['paid_at']): ?><form class="seller-form" method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="paid"><input type="hidden" name="declaration_id" value="<?= (int)$row['id'] ?>"><label class="seller-check"><input type="checkbox" name="paid_confirm" value="1" required><span>J’ai vérifié le règlement intégral dans Dolibarr.</span></label><button class="button-link secondary" type="submit">Rapprocher le règlement</button></form><?php endif; ?>
<?php elseif((int)$row['commission_cents']===0): ?><p>Aucun règlement dû.</p>
<?php elseif(!$changed): ?>
<form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="invoice"><input type="hidden" name="declaration_id" value="<?= (int)$row['id'] ?>">
<label>Numéro de facture Dolibarr validée<input name="invoice_reference" required maxlength="80"></label><label>Solde exact TTC à régler (€)<input name="invoice_total" inputmode="decimal" required maxlength="11"></label><label>Date d’émission de la facture<input type="date" name="issued_on" required></label><label>Échéance exacte indiquée sur la facture<input type="date" name="due_on" required></label><small>Plafond contractuel : <?= (int)$service->daysForQuarter($key,$row['quarter']) ?> jours ; respecter tout délai légal plus court.</small><label class="seller-check"><input type="checkbox" name="invoice_confirm" value="1" required><span>J’ai vérifié le tiers, la facturation et le solde dans Dolibarr.</span></label><button class="button-link" type="submit">Associer la facture</button></form><?php endif; ?></article>
<?php endforeach; ?></section><?php endif; ?>
<?php endif; ?></main></body></html>
