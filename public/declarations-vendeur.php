<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$csrf=Csrf::token();$service=new SellerCommissions($pdo);
$e=static fn(mixed $s):string=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$post=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
$sellerKey=$service->authenticate((string)($_SESSION['seller_commission_code']??''));
$error='';$paperCount=$post('paper_count');$paperTotal=$post('paper_total');$selected=$post('quarter');
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  if(!Csrf::validate($post('csrf'))){http_response_code(403);throw new InvalidArgumentException('Session expirée. Rechargez la page.');}
  if($post('action')==='login'){
    $code=trim($post('access_code'));
    $found=$service->authenticate($code);
    if(!$found)throw new InvalidArgumentException('Code invalide ou expiré. Demandez un nouveau code à la Librairie.');
    session_regenerate_id(true);$_SESSION['seller_commission_code']=$code;
  }elseif($post('action')==='logout'){
    unset($_SESSION['seller_commission_code']);session_regenerate_id(true);
  }elseif($post('action')==='declare'&&$sellerKey){
    if($post('confirm')!=='1')throw new InvalidArgumentException('Confirmez la déclaration.');
    $n=filter_var($paperCount,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1000000]]);
    if($n===false)throw new InvalidArgumentException('Nombre de ventes papier invalide.');
    $service->declare($sellerKey,$selected,$n,SellerCommissions::parseDecimal($paperTotal,9999999999));
  }else{http_response_code(403);throw new InvalidArgumentException('Accès au vendeur requis.');}
  header('Location: /declarations-vendeur.php'.($post('action')==='declare'?'?saved=1':''),true,303);exit;
 }catch(InvalidArgumentException $ex){$error=$ex->getMessage();if(http_response_code()!==403)http_response_code(422);}
 catch(Throwable $ex){$error='Déclaration non enregistrée. Réessayez.';http_response_code(500);}
}
if($sellerKey){
 $quarters=$service->availableQuarters($sellerKey);$rows=$service->declarations($sellerKey);
 $current=SellerCommissions::quarter();$now=$service->ebookTotals($sellerKey,$current);
 if(!$selected)$selected=is_string($_GET['quarter']??null)?$_GET['quarter']:'';
 if(!isset($quarters[$selected]))$selected=array_key_first($quarters)??'';
 $auto=$selected?$service->ebookTotals($sellerKey,$selected):null;
}
?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Déclarations vendeur — Librairie universelle</title><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css?v=2"></head>
<body><a class="skip-link" href="#main">Aller au contenu</a><?php $currentNav='propose';require dirname(__DIR__).'/src/views/site-header.php';?>
<main id="main" class="seller-page"><section class="page-hero compact"><p class="eyebrow">Espace vendeur</p><h1>Déclarer mes ventes</h1><p>Déclarez vos ventes papier historiques non encaissées par Stripe à la fin de chaque trimestre. Les ventes d’ebooks encaissées sur le site sont comptabilisées séparément, automatiquement. Aucun prélèvement automatique. Si des ventes numériques éligibles ont encore lieu hors du tunnel de la Librairie, communiquez-les séparément au Potager.</p></section>
<?php if($error): ?><p class="error-box" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if(!$sellerKey): ?><section class="seller-card"><h2>Accéder à mes déclarations</h2><p>Utilisez le code privé que la Librairie vous a communiqué après signature de votre convention.</p><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="login"><label for="access-code">Code d’accès</label><input id="access-code" type="password" name="access_code" required autocomplete="current-password" maxlength="64"><button class="button-link" type="submit">Accéder à mon espace</button></form><p>Pas encore inscrit ? <a href="/inscription-vendeur.php">Devenir vendeur</a>.</p><p>Code perdu ou expiré ? <a href="mailto:contact@lepotager.org">Contactez la Librairie</a>.</p></section>
<?php else: ?>
<?php if(isset($_GET['saved'])): ?><p class="success-box" role="status">Votre déclaration est enregistrée. Vous pourrez régler une éventuelle commission après mise à disposition de la facture.</p><?php endif; ?>
<div class="cta-row"><a class="button-link" href="/proposer-livre.php">Proposer un nouveau livre</a><form method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="logout"><button type="submit" class="button-link secondary">Se déconnecter</button></form></div><section class="seller-card seller-wide"><h2>Mes commandes en ligne</h2><p>Configurez le paiement Stripe, les livres disponibles et suivez les réclamations. Les commissions des commandes Stripe ne doivent pas être déclarées ni réglées une seconde fois.</p><a href="/ventes-en-ligne.php" class="button-link">Gérer mes ventes en ligne</a></section><section class="seller-card seller-wide"><h2>Mes ventes EPUB · trimestre en cours (<?= $e($current) ?>)</h2><div class="seller-metrics"><strong><?= $e($now['count']) ?> vente(s)</strong><strong><?= $e(SellerCommissions::euros($now['cents'])) ?></strong></div><p>Montants encaissés grâce au site, après remboursements. Le trimestre n’est pas encore clos.</p></section>
<div class="seller-grid">
<section class="seller-card" id="declare-paper"><h2>1. Déclaration trimestrielle</h2>
<?php if(!$quarters): ?><p>Aucun trimestre clos à déclarer.</p><?php else: ?>
<form class="seller-form" method="get"><label for="quarter-select">Trimestre à déclarer</label><select name="quarter" id="quarter-select"><?php foreach($quarters as $q=>$bps): ?><option value="<?= $e($q) ?>"<?= $q===$selected?' selected':'' ?>><?= $e($q) ?> · <?= $e(SellerCommissions::percent($bps)) ?></option><?php endforeach; ?></select><button class="button-link secondary" type="submit">Afficher ce trimestre</button></form>
<div class="seller-highlight"><h3>Ventes EPUB comptabilisées par le site</h3><p><strong><?= $e($auto['count']) ?> vente(s) · <?= $e(SellerCommissions::euros($auto['cents'])) ?></strong> après remboursements.</p><p>Ces montants sont ajoutés automatiquement à votre déclaration. Vous n’avez pas à les saisir.</p></div>
<form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="declare"><input type="hidden" name="quarter" value="<?= $e($selected) ?>">
<label for="paper-count">Nombre de ventes papier historiques (hors Stripe)</label><input id="paper-count" name="paper_count" inputmode="numeric" type="number" min="0" max="1000000" value="<?= $e($paperCount?:'0') ?>" required>
<label for="paper-total">Montant TTC des livres papier historiques (hors Stripe) (€)</label><input id="paper-total" name="paper_total" inputmode="decimal" maxlength="11" value="<?= $e($paperTotal?:'0,00') ?>" required><small>Hors frais de livraison, annulations et remboursements. Si aucune vente papier, laissez 0.</small>
<p>Commission au taux signé : <strong><?= $e(SellerCommissions::percent($quarters[$selected])) ?></strong> sur les deux montants, hors TVA éventuelle de la prestation.</p>
<label class="seller-check"><input type="checkbox" required name="confirm" value="1"><span>Je confirme que ma déclaration papier est exacte et que les ventes EPUB sont affichées séparément.</span></label><button class="button-link" type="submit">Déclarer ce trimestre</button>
</form><?php endif; ?></section>
<section class="seller-card" id="voluntary-payment"><h2>2. Mes déclarations et règlements</h2><?php if(!$rows): ?><p>Aucune déclaration enregistrée.</p><?php endif; ?>
<?php foreach($rows as $row): $url=SellerCommissions::paymentUrl($row);$live=$service->ebookTotals($sellerKey,$row['quarter']);$changed=$live!==['count'=>(int)$row['ebook_count'],'cents'=>(int)$row['ebook_total_cents']]; ?>
<article class="seller-return"><h3><?= $e($row['quarter']) ?></h3><dl><dt>Papier déclaré</dt><dd><?= $e($row['paper_count']) ?> · <?= $e(SellerCommissions::euros((int)$row['paper_total_cents'])) ?></dd><dt>EPUB au moment de la déclaration</dt><dd><?= $e($row['ebook_count']) ?> · <?= $e(SellerCommissions::euros((int)$row['ebook_total_cents'])) ?></dd><dt>Commission (hors TVA éventuelle)</dt><dd><strong><?= $e(SellerCommissions::euros((int)$row['commission_cents'])) ?></strong></dd></dl>
<?php if($changed): ?><p class="seller-highlight">EPUB mis à jour : <?= $e($live['count']) ?> vente(s), <?= $e(SellerCommissions::euros($live['cents'])) ?>. Contactez la Librairie pour le rapprochement.</p><?php endif; ?>
<?php if($row['paid_at']): ?><p><strong>Règlement rapproché</strong></p>
<?php elseif($url&&!$changed): ?><p>Facture <?= $e($row['invoice_reference']) ?> · <?= $e(SellerCommissions::euros((int)$row['invoice_total_cents'])) ?> à régler avant le <?= $e($row['invoice_due_on']) ?>.</p><?php if(SellerCommissions::overdue($row)): ?><p class="seller-highlight">Échéance dépassée : contactez la Librairie si nécessaire. Le montant de la facture n’est pas automatiquement majoré.</p><?php endif; ?><a class="button-link" href="<?= $e($url) ?>" target="_blank" rel="noopener noreferrer">Régler volontairement ma facture ↗</a>
<?php elseif((int)$row['commission_cents']===0&&!$changed): ?><p>Aucun règlement dû.</p>
<?php else: ?><p>En attente de la facture ou du rapprochement.</p><?php endif; ?></article>
<?php endforeach; ?><p>Pour corriger une déclaration déjà enregistrée, <a href="mailto:contact@lepotager.org">contactez la Librairie</a>.</p></section></div>
<?php endif; ?></main></body></html>

