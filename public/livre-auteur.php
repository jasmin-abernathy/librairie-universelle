<?php
declare(strict_types=1);
[$config,$pdo] = require dirname(__DIR__).'/src/bootstrap.php';
$service=new AuthorBookListings($pdo);
require_once dirname(__DIR__).'/src/views/author-book-media.php';
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$item=$id?$service->visible((int)$id,'',1):[];
if(!$item){http_response_code(404);header('X-Robots-Tag: noindex');header('Content-Type: text/html; charset=UTF-8');echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Livre introuvable</title></head><main><h1>Fiche introuvable</h1><p>Ce livre n’est pas publié ou n’existe plus.</p><a href="/livres-auteurs.php">Retour aux livres d’auteurs</a></main></html>';exit;}
$book=$item[0];
$bookshopOffers=(new BookshopPartnerships($pdo))->publicOffers('',null,(int)$book['id']);
$distributionLinks=(new DistributionLinks($pdo))->forAuthorBook((int)$book['id']);
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$price=number_format((int)$book['price_cents']/100,2,',',' ').' €';
$ebookPrice=number_format((int)($book['ebook_price_cents'] ?? $book['price_cents'])/100,2,',',' ').' €';
$format=['paper'=>'Papier','ebook'=>'Numérique','both'=>'Papier et numérique'][$book['book_format']]??'Livre';
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
$paidListing=(int)$book['price_cents']>0||($book['book_format']==='both'&&(int)$book['ebook_price_cents']>0);
$onlineOffer=null;$ebookOffer=null;
if(OnlineBookOrders::configured($config)){try{$orders=OnlineBookOrders::fromConfig($pdo,$config);$onlineOffer=$orders->offer((int)$book['id']);$ebookOffer=$orders->ebookOffer((int)$book['id']);}catch(Throwable){}}

?>
<!doctype html><html lang="fr"><head>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $e($book['title']) ?> — <?= $e($book['author_name']) ?> — Librairie universelle</title>
<meta name="description" content="<?= $e(mb_strimwidth($book['description'],0,155,'…','UTF-8')) ?>">
<link rel="canonical" href="https://librairie.lepotager.org/livre-auteur.php?id=<?= (int)$book['id'] ?>">
<link rel="stylesheet" href="/assets/css/app.css?v=20261104-nav2"><link rel="stylesheet" href="/assets/css/author-listings.css?v=20261228-5">
</head><body><a class="skip-link" href="#main">Aller au contenu</a>
<?php $currentNav='authorbooks'; require dirname(__DIR__).'/src/views/site-header.php'; ?>
<main id="main" class="author-books-page">
<section class="page-hero compact"><p class="eyebrow">Fiche vérifiée par la Librairie</p>
<h1><?= $e($book['title']) ?></h1>
<?php if(!empty($book['subtitle'])): ?><p class="lede"><?= $e($book['subtitle']) ?></p><?php endif; ?>
<p>Par <strong><?= $e($book['author_name']) ?></strong></p>
<a class="text-link" href="/livres-auteurs.php">← Retour aux livres d’auteurs</a></section>
<section class="content-section author-book-detail">
<div><?php if(!empty($book['has_cover'])):?><img class="book-cover book-cover-detail" src="/livre-media.php?id=<?= (int)$book['id'] ?>&amp;type=cover" alt="Couverture de <?= $e($book['title']) ?>"><?php endif;?><?php book_genres_display((string)$book['genre_keys']); ?><h2>Résumé</h2><p class="author-book-description"><?= nl2br($e($book['description'])) ?></p></div>
<aside class="author-book-contact">
<h2><?= $paidListing?'Commander ce livre':'Accéder au livre gratuit' ?></h2>
<dl><dt>Format</dt><dd><?= $e($format) ?></dd><dt><?= $book['book_format']==='both'?'Prix public papier':'Prix public annoncé' ?></dt><dd><?= $e($price) ?></dd>
<?php if($book['book_format']==='both'): ?><dt>Prix public EPUB</dt><dd><?= $e($ebookPrice) ?></dd><?php endif; ?>
<dt>Statut déclaré</dt><dd><?= $book['seller_type']==='professional'?'Professionnel':'Particulier' ?></dd>
<?php if($book['seller_type']==='professional' && !empty($book['siret'])): ?>
<dt>SIRET (registre public)</dt><dd><?= $e($book['siret']) ?></dd>
<dt>Dénomination officielle</dt><dd><?= $e($book['registered_company_name']??'') ?></dd>
<?php endif; ?>
<?php if($book['isbn']): ?><dt>ISBN déclaré</dt><dd><?= $e($book['isbn']) ?></dd><?php endif; ?></dl>
<?php if($paidListing): ?>
<?php if($onlineOffer): ?><p>Livraison suivie : <?= $e(SellerCommissions::euros((int)$onlineOffer['shipping_cents'])) ?></p><p><strong>Total : <?= $e(SellerCommissions::euros((int)$onlineOffer['price_cents']+(int)$onlineOffer['shipping_cents'])) ?></strong></p><p><a class="button-link" href="/commande.php?id=<?= (int)$book['id'] ?>">Commander le livre papier</a><?php if(!empty($onlineOffer['pickup_enabled'])): ?> · Remise en mains propres possible à <?= $e($onlineOffer['pickup_city']) ?><?php endif; ?></p><?php elseif(!$ebookOffer): ?><p>Ce livre n’est pas actuellement disponible à la commande en ligne.</p><?php endif; ?>
<?php if(in_array($book['book_format'],['ebook','both'],true)): ?><?php if($ebookOffer):?><p><a class="button-link" href="/commande.php?id=<?= (int)$book['id'] ?>&amp;format=ebook">Commander l’EPUB · <?= $e($ebookPrice) ?></a></p><p>Exemplaire numérique personnalisé, sans frais de livraison.</p><?php else:?><p>La commande numérique n’est pas actuellement disponible.</p><?php endif;?><?php endif; ?>
<p class="field-help"><a href="/conditions-commandes.php">Paiement et protection des commandes</a> · <a href="/suivi-commande.php">Suivre une commande</a>.</p>
<?php else: ?>
<?php if($book['seller_url']): ?><p><a class="button-link" href="<?= $e($book['seller_url']) ?>" target="_blank" rel="noopener noreferrer nofollow">Accéder au livre gratuit ↗</a></p><?php endif; ?>
<?php if($book['public_email']): ?><p><a href="mailto:<?= $e($book['public_email']) ?>">Écrire à l’auteur pour le livre gratuit</a></p><?php endif; ?>
<?php endif; ?>
</aside></section>
<section class="content-section"><?php book_qr_downloads((int)$book['id'],true); ?></section>
<?php if(!$paidListing&&$bookshopOffers):?><section class="content-section"><h2>Commander auprès d’une librairie partenaire</h2><ul><?php foreach($bookshopOffers as $o):if($o['availability']==='unavailable')continue;?><li><?= $e($o['shop']) ?> (<?= $e($o['city']) ?>) — <?= $e($price) ?> · <?php if($o['order_url']):?><a href="<?= $e($o['order_url']) ?>" target="_blank" rel="noopener noreferrer">Commander auprès du libraire</a><?php else:?><a href="mailto:<?= $e($o['email']) ?>?subject=<?= rawurlencode('Commande : '.$book['title']) ?>">Demander au libraire</a><?php endif;?></li><?php endforeach;?></ul><p>Disponibilité et achat à confirmer directement auprès de la librairie.</p></section><?php endif;?>
<?php if(!$paidListing&&$distributionLinks): ?>
<section class="content-section"><h2>Également disponible ailleurs</h2>
<p>Plusieurs circuits peuvent distribuer un même livre. Ces fiches ont été vérifiées à la date indiquée, sans garantie de prix, de stock ni d’accord avec la plateforme.</p>
<ul>
<?php foreach($distributionLinks as $dest): ?>
<li><strong><?= $e($dest['platform']) ?></strong> — <?= $e($dest['medium']) ?> · vérifié le <?= $e(substr($dest['checked_at'],0,10)) ?>
<a href="<?= $e($dest['url']) ?>" target="_blank" rel="noopener noreferrer">Consulter la fiche sur la plateforme ↗</a></li>
<?php endforeach; ?>
</ul></section>
<?php endif; ?>
</main>
<footer><div class="footer-links"><a href="/livres-auteurs.php">Livres indépendants</a><a href="/proposer-livre.php">Proposer mon livre</a></div></footer>
</body></html>

