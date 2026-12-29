<?php
declare(strict_types=1);
[$config,$pdo] = require dirname(__DIR__,2).'/src/bootstrap.php';
AdminAuth::enforce($config);
Csrf::token(); // La session doit démarrer avant le premier octet HTML.
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
$service=new AuthorBookListings($pdo);
require_once dirname(__DIR__,2).'/src/views/author-book-media.php';
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$allowed=['pending','published','rejected','hidden'];
$status=(string)($_GET['status']??'pending');
if(!in_array($status,$allowed,true))$status='pending';
$message='';
$error='';
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 if(!Csrf::validate($_POST['csrf_token']??null)){
  $error='Session expirée : aucune modification enregistrée.';
 }else{
  $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $action=is_string($_POST['action']??null)?$_POST['action']:'';
  $note=is_string($_POST['review_note']??null)?$_POST['review_note']:'';
  try{
   if (!$id) throw new RuntimeException('Fiche introuvable.');
   if ($action==='update_media') {
     $service->adminUpdateMedia((int)$id,is_string($_POST['description']??null)?$_POST['description']:'',is_array($_POST['genres']??null)?$_POST['genres']:[],AuthorBookMedia::uploadedCover($_FILES['cover']??null));
   } elseif ($action==='ban_seller') {
     $service->banSeller((int)$id,$note,($_POST['confirm_ban']??null)==='1');
   } elseif ($action==='lift_ban') {
     $service->liftSellerBan((int)$id);
   } elseif (!$service->moderate((int)$id,$action,$note,($_POST['content_reviewed']??null)==='1')) {
     throw new RuntimeException('Fiche introuvable.');
   }
   header('Location: /admin/livres-auteurs.php?status='.rawurlencode($status).'&saved=1',true,303);
   exit;
  }catch(InvalidArgumentException|RuntimeException $ex){$error=$ex->getMessage();}
 }
}
if(isset($_GET['saved']))$message='Décision enregistrée.';
$counts=$service->counts();
$items=$service->pendingReview($status);
$bans=$service->activeBans();
$moderationCache=[];
?>
<!doctype html><html lang="fr"><head>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Modérer les livres d’auteurs — Librairie universelle</title>
<link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/author-listings.css?v=20261228-6"></head>
<body><a class="skip-link" href="#main">Aller au contenu</a>
<header class="site-header"><a class="brand" href="/admin/">Administration</a><nav class="site-nav"><a href="/admin/">Tableau de bord</a><a href="/admin/vendeurs.php">Vendeurs</a><a href="/admin/submissions.php">Anciens dépôts</a><a href="/livres-auteurs.php" target="_blank" rel="noopener noreferrer">Voir le catalogue ↗</a></nav></header>
<main id="main" class="author-books-page">
<section class="page-hero compact"><p class="eyebrow">Fiches à examiner</p><h1>Valider les fiches d’auteurs</h1>
<p>Examinez le contenu du livre (demandez un extrait ou un exemplaire à l’auteur si nécessaire), la fiche et les droits déclarés. Vérifiez ensuite l’identité et, pour un vendeur externe, la convention signée. Aucun livre en attente ne peut être commandé.</p><p>Vérifiez la conformité de chaque ouvrage à la <a href="/charte-publication.php">charte de publication</a> avant de prendre une décision.</p><a class="button-link secondary" href="/proposer-livre.php">Proposer un livre du Potager</a></section>
<?php if($error): ?><div class="error-box" role="alert"><?= $e($error) ?></div><?php endif; ?>
<?php if($message): ?><div class="success-box" role="status"><?= $e($message) ?></div><?php endif; ?>
<nav class="author-book-status-nav" aria-label="Statut des fiches">
<?php foreach(['pending'=>'À examiner','published'=>'Publiées','rejected'=>'Refusées','hidden'=>'Masquées'] as $key=>$label): ?>
<a href="/admin/livres-auteurs.php?status=<?= $key ?>"<?= $status===$key?' aria-current="page"':'' ?>><?= $label ?> (<?= $counts[$key] ?>)</a>
<?php endforeach; ?>
</nav>
<?php if($bans): ?><section class="content-section"><h2>Vendeurs bannis (<?= count($bans) ?>)</h2>
<?php foreach($bans as $ban): ?><article class="author-book-card"><h3><?= $e($ban['author_name']) ?> · <?= $e($ban['seller_legal_name']) ?></h3><p><?= $e($ban['reason']) ?></p><p>Depuis le <?= $e($ban['banned_at']) ?> UTC</p>
<form method="post"><input type="hidden" name="csrf_token" value="<?= $e(Csrf::token()) ?>"><input type="hidden" name="id" value="<?= (int)$ban['listing_id'] ?>"><button type="submit" class="button-link secondary" name="action" value="lift_ban">Lever le bannissement</button></form></article><?php endforeach; ?>
</section><?php endif; ?>
<?php if(!$items): ?><section class="content-section"><p>Aucune fiche dans cette catégorie.</p></section>
<?php else: ?><div class="author-book-grid">
<?php foreach($items as $item): $sellerKey=(string)($item['seller_key']??''); $sellerProfile=(new SellerCommissions($pdo))->profile($sellerKey); $moderation=$moderationCache[$sellerKey]??= $service->sellerModeration($sellerKey); ?>
<article class="author-book-card"><p class="eyebrow">N° <?= (int)$item['id'] ?> · <?= $e($item['status']) ?> · <?= $e($item['submitted_at']) ?></p>
<h2><?= $e($item['title']) ?></h2><p><strong><?= $e($item['author_name']) ?></strong></p>
<?php if($item['subtitle']): ?><p><?= $e($item['subtitle']) ?></p><?php endif; ?>
<?php book_cover_display($item);?>
<p><?= nl2br($e($item['description'])) ?></p><?php book_genres_display((string)$item['genre_keys']); ?>
<details class="book-edit"><summary>Modifier la présentation du livre</summary><form method="post" class="author-book-form" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= $e(Csrf::token()) ?>"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
<label>Résumé de quatrième de couverture<textarea required minlength="30" maxlength="1600" rows="5" name="description"><?= $e($item['description']) ?></textarea></label>
<label>Nouvelle couverture (facultative)<input type="file" name="cover" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"><small>2 Mo maximum. Laissez vide pour conserver l’image actuelle.</small></label>
<?php book_genres_fields(explode(',',(string)$item['genre_keys'])); ?>
<button type="submit" class="button-link secondary" name="action" value="update_media">Enregistrer la présentation</button></form></details>
<?php book_qr_downloads((int)$item['id']); ?>
<?php if(in_array($item['book_format'],['ebook','both'],true)):?><p><?php if(!empty($item['has_epub'])):?><a class="button-link secondary" href="/admin/ebook-original.php?id=<?= (int)$item['id'] ?>">Examiner l’EPUB original</a><?php else:?>Aucun EPUB déposé : vente numérique désactivée.<?php endif;?></p><?php endif;?>
<dl><dt>Prix</dt><dd><?= $e(number_format((int)$item['price_cents']/100,2,',',' ')) ?> €</dd>
<dt>Format</dt><dd><?= $e($item['book_format']) ?></dd>
<dt>Statut du vendeur (déclaré)</dt><dd><?= $e($item['seller_type']) ?></dd>
<?php if($item['seller_type']==='professional'): ?>
<dt>SIRET confirmé via le registre</dt><dd><?= $e($item['siret']??'Non vérifié') ?></dd>
<dt>Dénomination officielle</dt><dd><?= $e($item['registered_company_name']??'Inconnue') ?></dd>
<dt>Consulté le</dt><dd><?= $e($item['siret_verified_at']??'—') ?></dd>
<?php if(!empty($item['siret'])): ?><dt>Annuaire officiel</dt><dd><a href="https://annuaire-entreprises.data.gouv.fr/entreprise/<?= $e(substr($item['siret'],0,9)) ?>" target="_blank" rel="noopener noreferrer">Vérifier l’immatriculation ↗</a></dd><?php endif; ?>
<?php endif; ?>
<dt>Vendeur / signataire (privé)</dt><dd><?= $e($item['seller_legal_name']??'Non renseigné') ?></dd>
<dt>Adresse contractuelle (privée)</dt><dd><?= nl2br($e($item['seller_postal_address']??'Non renseignée')) ?></dd>
<dt>Téléphone de signature</dt><dd><?= $e($item['seller_phone']??'—') ?></dd>
<dt>E-mail privé de suivi / signature</dt><dd><?= $e($item['private_email']) ?></dd>
<dt>E-mail public</dt><dd><?= $e($item['public_email']??'—') ?></dd>
<dt>ISBN</dt><dd><?= $e($item['isbn']??'—') ?></dd>
<?php if($item['seller_url']): ?><dt>Contact ou boutique</dt><dd><a href="<?= $e($item['seller_url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($item['seller_url']) ?></a></dd><?php endif; ?></dl>
<section class="author-agreement-box" aria-label="Catégorie et convention du vendeur">
<h3><?= $sellerProfile['own']?'Vente propre · 0 %':($sellerProfile['current_bps']!==null?'Commission signée · '.$e(SellerCommissions::percent($sellerProfile['current_bps'])):'Convention à enregistrer') ?></h3>
<?php if($sellerProfile['own']): ?><p>Vendeur : l’exploitant de la Librairie. Pas de commission à soi-même.</p>
<?php elseif($sellerProfile['agreement']): ?><p>Convention signée. Les nouvelles propositions de taux ne changent pas l’accord en cours.</p>
<?php else: ?><p>La convention externe doit être signée avant publication.</p><?php endif; ?>
<a class="button-link secondary" href="/admin/vendeur.php?id=<?= (int)$item['id'] ?>">Catégorie, convention et déclarations</a>
</section>
<?php if($moderation['banned']): ?><p class="error-box">Vendeur banni : nouvelles propositions et validations bloquées.</p>
<?php elseif($moderation['consecutive']>=6): ?><section class="author-agreement-box"><h3><?= (int)$moderation['consecutive'] ?> refus consécutifs</h3><p>Vous pouvez bloquer les nouvelles propositions de ce vendeur. Ses livres déjà publiés et ses commandes restent inchangés.</p>
<form method="post"><input type="hidden" name="csrf_token" value="<?= $e(Csrf::token()) ?>"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>"><label>Motif privé du bannissement<textarea name="review_note" maxlength="1000" rows="2" required></textarea></label><label class="check-row"><input type="checkbox" name="confirm_ban" value="1" required> Je confirme le bannissement de ce vendeur.</label><button type="submit" name="action" value="ban_seller" class="button-link secondary">Bannir le vendeur</button></form></section>
<?php elseif($moderation['consecutive']>0): ?><p><?= (int)$moderation['consecutive'] ?> / 6 refus consécutifs</p><?php endif; ?>
<form method="post" action="/admin/livres-auteurs.php?status=<?= $e($status) ?>">
<input type="hidden" name="csrf_token" value="<?= $e(Csrf::token()) ?>">
<input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
<label>Note de vérification (privée, obligatoire pour publier)<textarea name="review_note" maxlength="1000" rows="3" placeholder="Ex. extrait et sommaire consultés, fiche conforme…"><?= $e($item['review_note']??'') ?></textarea></label>
<?php if($item['status']!=='published'): ?><label class="check-row"><input type="checkbox" name="content_reviewed" value="1"> J’ai examiné le contenu de ce livre, vérifié sa conformité à la charte de publication et j’autorise son référencement et sa vente.</label><?php endif; ?>
<div class="author-book-actions">
<?php if($item['status']!=='published'): ?><button type="submit" class="button-link" name="action" value="publish" <?= ($moderation['banned']||(empty($item['agreement_signed_at'])&&!($sellerProfile['own']&&SellerCommissions::ownEligible($item))))?'disabled aria-disabled="true"':'' ?>>Valider et publier</button><?php endif; ?>
<?php if($item['status']!=='rejected'): ?><button type="submit" name="action" value="reject" class="button-link secondary">Refuser</button><?php endif; ?>
<?php if($item['status']==='published'): ?><button type="submit" name="action" value="hide" class="button-link secondary">Masquer</button><?php endif; ?>
</div></form>
</article>
<?php endforeach; ?></div><?php endif; ?>
</main></body></html>
