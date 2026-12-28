<?php
declare(strict_types=1);

[$config,$pdo] = require dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__).'/src/PublicationCharter.php';
$listingService = new AuthorBookListings($pdo);
require_once dirname(__DIR__).'/src/views/author-book-media.php';
Csrf::token();
$registeredProfile=null;
$sellerKey=null;
try {
    $sellerKey=(new SellerCommissions($pdo))->authenticate((string)($_SESSION['seller_commission_code']??''));
    if($sellerKey)$registeredProfile=(new SellerRegistrations($pdo,SellerRegistrationCrypto::load($config)))->approvedFor($sellerKey);
} catch(Throwable $e) { /* Existing independent listing flow remains available. */ }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $_SESSION['author_listing_loaded_at'] = time();
}
$errors = [];
$accepted = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $loadedAt = (int)($_SESSION['author_listing_loaded_at'] ?? 0);
    if (!$_POST&&!$_FILES&&(int)($_SERVER['CONTENT_LENGTH']??0)>0) {
        $errors[]='Envoi trop volumineux. Vérifiez la taille de la couverture et de l’EPUB.';
    } elseif (!Csrf::validate($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Session expirée. Actualisez la page puis réessayez.';
    } elseif (($_POST['website'] ?? '') !== '') {
        $errors[] = 'La proposition ne peut pas être traitée.';
    } elseif ($loadedAt < 1 || time() - $loadedAt < 3) {
        $errors[] = 'Prenez un instant pour relire les informations avant l’envoi.';
    } elseif (time() - (int)($_SESSION['author_listing_last_sent'] ?? 0) < 120) {
        $errors[] = 'Une proposition vient d’être reçue. Réessayez plus tard.';
    } elseif (trim((string)($config['admin_token'] ?? '')) === '') {
        $errors[] = 'Le service de validation n’est pas encore configuré. Aucun contenu n’a été envoyé.';
    } else {
        try {
            if($sellerKey && $listingService->sellerModeration($sellerKey)['banned']) throw new InvalidArgumentException('Les propositions de ce vendeur sont suspendues. Contactez la Librairie.');
            $input=$_POST;
            PublicationCharter::requireAcceptance($input);
            if($registeredProfile){
                foreach(['seller_type','seller_legal_name','seller_postal_address','private_email','seller_phone','siret'] as $field)
                    $input[$field]=(string)($registeredProfile[$field]??'');
                $input['selected_company_siret']=(string)($registeredProfile['siret']??'');
            }
            $input['genres']=$_POST['genres']??[];
            $epub=AuthorBookEpub::upload($_FILES['ebook']??null);
            if(in_array($input['book_format']??'', ['ebook','both'],true)&&$epub===null)throw new InvalidArgumentException('Pour un livre numérique, déposez son EPUB original.');
            $createdId=$listingService->submit($input,AuthorBookMedia::uploadedCover($_FILES['cover']??null),$epub);
            $_SESSION['author_listing_receipts']=array_slice(array_merge((array)($_SESSION['author_listing_receipts']??[]),[$createdId]),-100);
            $_SESSION['author_listing_last_sent'] = time();
            $accepted = true;
        } catch (InvalidArgumentException | DomainException | RuntimeException $e) {
            $errors[] = $e->getMessage();
        } catch (PDOException $e) {
            error_log('author_listings_submission: '.$e->getCode());
            $errors[] = 'Enregistrement impossible pour le moment. Réessayez ultérieurement.';
        }
    }
}
$e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$old = static fn(string $key): string => htmlspecialchars(is_string($_POST[$key]??null)?$_POST[$key]:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
header('Referrer-Policy: no-referrer');
?>
<!doctype html>
<html lang="fr"><head>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,follow">
<meta name="referrer" content="no-referrer">
<title>Proposer la fiche de mon livre — Librairie universelle</title>
<meta name="description" content="Proposez une fiche de votre livre indépendant, avec couverture et EPUB pour les éditions numériques. Chaque fiche est examinée avant publication.">
<link rel="stylesheet" href="/assets/css/app.css?v=20261104-nav2">
<link rel="stylesheet" href="/assets/css/author-listings.css?v=20261228-5">
<script src="/assets/js/author-listing-form.js?v=20261104-3" defer></script>
</head><body>
<a class="skip-link" href="#main">Aller au contenu</a>
<?php $currentNav='propose'; require dirname(__DIR__).'/src/views/site-header.php'; ?>
<main id="main" class="author-books-page">
<section class="page-hero compact">
<p class="eyebrow">Catalogue indépendant · livres d’auteurs</p>
<h1>Proposer la fiche de mon livre</h1>
<p class="lede">Décrivez votre ouvrage pour le référencer. Les commandes payantes passent par le parcours de paiement en ligne du site. Pour une édition numérique, déposez l’EPUB original : il est stocké en privé et les exemplaires achetés sont marqués individuellement. N’envoyez aucun manuscrit papier ni PDF. Stripe traite les paiements sur le compte du vendeur.</p>
<div class="cta-row"><a class="text-link" href="/livres-auteurs.php">Voir les livres déjà référencés →</a><a class="text-link" href="/diffuser-mon-livre.php">Découvrir le parcours vers les librairies →</a></div>
</section>
<section class="content-section">
<?php if(!$registeredProfile): ?><div class="cta-row"><a class="button-link" href="/inscription-vendeur.php">S’inscrire d’abord comme vendeur</a><a class="button-link secondary" href="/declarations-vendeur.php">J’ai déjà mon accès vendeur</a></div><?php else: ?><p class="success-box">Votre profil vendeur validé est associé à cette fiche. Vous n’avez pas à ressaisir vos coordonnées contractuelles.</p><?php endif; ?>
<h2>Avant l’envoi</h2>
<p>La proposition est <strong>privée tant que l’administrateur ne l’a pas validée</strong>. La Librairie examine la fiche et le contenu du livre avant de l’autoriser à la vente. Elle peut vous demander un extrait ou un exemplaire. Aucun paiement ne peut être accepté avant cette validation. Vous conservez la responsabilité des prix, du paiement, de la livraison, des retours et des obligations légales liées à la vente.</p>
<p>La proposition d'une fiche est gratuite. Pour les vendeurs externes, le référencement est soumis à une convention signée (taux standard de 3 %, sauf accord particulier). Les fiches restent en attente de vérification avant publication. Voir les <a href="/conditions-generales.php">conditions générales</a> et la <a href="/charte-publication.php">charte de publication</a>.</p>
<p>L’adresse de suivi reste privée. L’adresse de contact publique et le lien de vente seront visibles par tous <strong>seulement après validation</strong>. Ne renseignez pas d’adresse personnelle que vous ne souhaitez pas diffuser.</p>
</section>
<?php if($accepted): ?>
<section class="content-section"><div class="success-box" role="status"><h2>Proposition reçue</h2><p>Votre fiche est en attente de vérification. Si votre convention n’est pas encore signée, elle vous sera proposée avant publication. Aucun paiement n’a été reçu.</p><p>Le QR code mène à votre fiche dès que la Librairie l’a validée. Conservez-le pour vos supports de communication.</p><?php book_qr_downloads((int)$createdId,true); ?><p><a href="/livres-auteurs.php">Voir le catalogue →</a></p></div></section>
<?php else: ?>
<?php if($errors): ?><div class="error-box" role="alert"><strong>La fiche n’a pas été envoyée.</strong><ul><?php foreach($errors as $err): ?><li><?= $e($err) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="content-section">
<form class="author-book-form" method="post" action="/proposer-livre.php" enctype="multipart/form-data">
<input type="hidden" name="csrf_token" value="<?= $e(Csrf::token()) ?>">
<div class="hp-field" aria-hidden="true"><label>Site web <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
<fieldset><legend>Le livre</legend>
<div class="form-grid two-columns">
<label>Titre <input required maxlength="200" name="title" value="<?= $old('title') ?>"></label>
<label>Sous-titre (facultatif) <input maxlength="200" name="subtitle" value="<?= $old('subtitle') ?>"></label>
<label>Nom public de l’auteur ou de l’autrice <input required maxlength="140" name="author_name" value="<?= $old('author_name') ?>"></label>
<label>Format
<select name="book_format" id="listing-book-format" required>
<?php foreach(['paper'=>'Papier','ebook'=>'Numérique','both'=>'Papier et numérique'] as $val=>$label): ?><option value="<?= $val ?>"<?= ($_POST['book_format']??'paper')===$val?' selected':'' ?>><?= $label ?></option><?php endforeach; ?>
</select></label>
<label>ISBN (facultatif, si attribué) <input name="isbn" maxlength="24" value="<?= $old('isbn') ?>" inputmode="numeric"></label>
<label>Prix public (€ ; 0 si gratuit) <input name="price" required maxlength="12" inputmode="decimal" placeholder="15,00" value="<?= $old('price') ?>"></label>
<label id="listing-ebook-price-field">Prix public de l'EPUB (€ ; si papier et numérique) <input name="ebook_price" id="listing-ebook-price" maxlength="12" inputmode="decimal" placeholder="9,00" value="<?= $old('ebook_price') ?>"><small>Le numérique peut avoir un prix différent du papier.</small></label>
</div>
<label>Résumé de quatrième de couverture (30 à 1 600 caractères) <textarea required minlength="30" maxlength="1600" name="description" rows="6"><?= $old('description') ?></textarea></label>
<label>Fichier EPUB original (obligatoire pour une édition numérique)<input type="file" name="ebook" accept=".epub,application/epub+zip"><small><?= $e(number_format(AuthorBookEpub::uploadLimit()/1048576,1,',',' ')) ?> Mio maximum (limite actuelle du serveur). Réservé à la validation et à la délivrance aux acheteurs. Aucun lien public vers l’original.</small></label>
<label>Image de couverture (facultative)<input type="file" name="cover" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"><small>JPEG, PNG ou WebP, 2 Mo maximum. Utilisez une image dont vous détenez les droits.</small></label>
<?php book_genres_fields(array_filter((array)($_POST['genres']??[]),'is_string')); ?>
</fieldset>
<fieldset><legend>Le vendeur et la prise de contact</legend>
<div class="form-grid two-columns">
<?php if(!$registeredProfile): ?>
<label>Je vends en tant que
<select name="seller_type" id="listing-seller-type" required><option value="individual"<?= ($_POST['seller_type']??'individual')==='individual'?' selected':'' ?>>Particulier</option><option value="professional"<?= ($_POST['seller_type']??'')==='professional'?' selected':'' ?>>Professionnel</option></select></label>
<div id="professional-siret-field"<?= ($_POST['seller_type']??'individual')==='professional'?'':' hidden' ?>>
<label for="listing-siret">SIRET (obligatoire pour les professionnels)
<input name="siret" id="listing-siret" type="text" inputmode="numeric" minlength="14" maxlength="14" pattern="[0-9]{14}" autocomplete="off" placeholder="14 chiffres" value="<?= $old('siret') ?>"<?= ($_POST['seller_type']??'individual')==='professional'?' required':' disabled' ?> aria-describedby="siret-help">
</label>
<p id="siret-help" class="field-help">Recherchez votre entreprise dans l’<a href="https://annuaire-entreprises.data.gouv.fr/" target="_blank" rel="noopener noreferrer">Annuaire officiel</a>, puis sélectionnez le résultat. Le SIRET et la dénomination seront affichés après validation. Cette recherche vérifie l’immatriculation publique, pas votre identité ni votre habilitation à représenter l’entreprise.</p>
<button id="siret-search-button" class="button-link secondary" type="button">Rechercher l’entreprise</button>
<div id="siret-search-results" role="status" aria-live="polite"></div>
<input type="hidden" id="selected-company-siret" name="selected_company_siret" value="">
</div>
<label>Nom légal complet du vendeur ou du signataire (privé, pour le contrat) <input required maxlength="150" name="seller_legal_name" autocomplete="name" value="<?= $old('seller_legal_name') ?>"></label>
<label>Adresse postale complète du vendeur (privée, pour le contrat) <textarea required minlength="12" maxlength="350" rows="2" name="seller_postal_address" autocomplete="street-address"><?= $old('seller_postal_address') ?></textarea></label>
<label>Téléphone de contact pour la signature (facultatif, privé) <input type="tel" maxlength="32" name="seller_phone" autocomplete="tel" value="<?= $old('seller_phone') ?>"></label>
<label>E-mail de suivi et de signature (jamais affiché publiquement) <input type="email" required maxlength="254" name="private_email" autocomplete="email" value="<?= $old('private_email') ?>"></label>
<?php else: ?><p>Profil vendeur validé : <?= $e($registeredProfile['seller_legal_name']) ?>. Pour modifier vos informations contractuelles, contactez la Librairie.</p><?php endif; ?>
<label>Adresse e-mail publique pour les lecteurs (facultatif) <input type="email" maxlength="254" name="public_email" value="<?= $old('public_email') ?>"></label>
<label>Lien HTTPS vers votre boutique ou page de contact (facultatif) <input type="url" maxlength="500" name="seller_url" placeholder="https://…" value="<?= $old('seller_url') ?>"></label>
</div>
<p class="field-help">Indiquez au moins une adresse publique ou un lien HTTPS. Pour les professionnels, l’immatriculation doit être vérifiée avant l’envoi. La Librairie ne fournit pas de commande, de paiement ni de livraison.</p>
</fieldset>
<fieldset><legend>Avant d’envoyer ma fiche</legend>
<label class="check-row"><input type="checkbox" name="publication_charter_confirmed" value="1" required<?= ($_POST['publication_charter_confirmed']??null)==='1'?' checked':'' ?>> <span>J’ai lu et j’accepte la <a href="/charte-publication.php">charte de publication des livres et ebooks</a>.</span></label>
<p class="field-help">Consultez les <a href="/conditions-generales.php">conditions générales</a>. Les fiches de vendeurs externes sont publiées après vérification de la convention signée et de la fiche.</p>
<label class="check-row"><input type="checkbox" name="rights_confirmed" value="1" required<?= !empty($_POST['rights_confirmed'])?' checked':'' ?>> Je confirme être habilité à présenter ce livre et ses informations.</label>
<label class="check-row"><input type="checkbox" name="public_contact_confirmed" value="1" required<?= !empty($_POST['public_contact_confirmed'])?' checked':'' ?>> J’accepte la publication de la fiche, de la couverture, du moyen de contact choisi et, si je suis professionnel, du SIRET et de la dénomination officielle après validation de la fiche. Mon adresse de suivi reste privée.</label>
<label class="check-row"><input type="checkbox" name="seller_responsibility_confirmed" value="1" required<?= !empty($_POST['seller_responsibility_confirmed'])?' checked':'' ?>> Je comprends que les commandes de livres payants passent par le parcours en ligne et que je reste responsable des droits, de la livraison et des retours.</label>
</fieldset>
<button type="submit" class="button-link author-book-submit">Envoyer ma fiche pour vérification</button>
</form>
</section>
<?php endif; ?>
</main><footer><div class="footer-links"><a href="/livres-auteurs.php">Livres d’auteurs</a><a href="/autoedition.php">Préparer un livre</a><a href="/diffuser-mon-livre.php">Diffuser mon livre</a></div><p>Les propositions sont examinées avant publication.</p></footer>
</body></html>

