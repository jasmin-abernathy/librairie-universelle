<?php

declare(strict_types=1);
[$config, $pdo] = require dirname(__DIR__, 2) . '/src/bootstrap.php';
AdminAuth::enforce($config);
require_once dirname(__DIR__, 2) . '/src/VergerSocialDrm.php';
require_once dirname(__DIR__, 2) . '/src/UploadLimits.php';
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$csrf = Csrf::token();
$service = new VergerSocialDrm($pdo);
$escape = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$post = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$limit = UploadLimits::effective(min(VergerEpubWatermark::MAX_FILE_BYTES, (int)$config['max_epub_bytes']),
    UploadLimits::iniBytes((string)ini_get('upload_max_filesize')), UploadLimits::iniBytes((string)ini_get('post_max_size')));
$result = null; $error = ''; $message = '';
$reference = ''; $visible = false;

$uploadedEpub = static function() use ($limit): string {
    $file = $_FILES['epub'] ?? null;
    if (!is_array($file) || !is_int($file['error'] ?? null)) throw new DomainException('Sélectionnez un EPUB.');
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new DomainException('Fichier supérieur à la limite de transfert.');
    if ($file['error'] !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new DomainException('Le transfert du fichier a échoué.');
    }
    if (!is_string($file['name'] ?? null) || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'epub') throw new DomainException('Choisissez un fichier .epub.');
    $size = filesize($file['tmp_name']);
    if ($size === false || $size < 22 || $size > $limit) throw new DomainException('Fichier EPUB absent ou trop volumineux.');
    return $file['tmp_name'];
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = $post('action');
    $reference = substr($post('order_reference'), 0, 97);
    $visible = $post('visible') === '1';
    try {
        if (UploadLimits::postExceeded((int)($_SERVER['CONTENT_LENGTH'] ?? 0))) {
            throw new DomainException('Le fichier dépasse la limite de transfert de l’hébergement.');
        }
        if (!Csrf::validate($post('csrf'))) { http_response_code(403); throw new DomainException('Session expirée ou formulaire invalide. Rechargez la page.'); }
        if ($action === 'issue') {
            if ($post('attest') !== '1') throw new DomainException('Confirmez que la commande et le droit de délivrer cet EPUB ont été vérifiés.');
            $source = $uploadedEpub();
            $temp = tempnam(sys_get_temp_dir(), 'vlu-');
            if ($temp === false) throw new RuntimeException('Stockage temporaire indisponible.');
            // Also clean up on interrupted download or fatal errors. No archive is retained by the site.
            register_shutdown_function(static fn() => @unlink($temp));
            try {
                $issued = $service->issue($source, $temp, $reference, $visible);
                $size = filesize($temp);
                if ($size === false) throw new RuntimeException('Copie temporaire indisponible.');
                header('Cache-Control: private, no-store, max-age=0');
                header('Content-Type: application/epub+zip');
                header('Content-Disposition: attachment; filename="verger-' . $issued['copy_code'] . '.epub"');
                header('Content-Length: ' . $size);
                session_write_close();
                readfile($temp);
            } finally { @unlink($temp); }
            exit;
        }
        if ($action === 'verify') $result = $service->verify($uploadedEpub());
        elseif ($action === 'unlink') {
            if ($post('confirm_unlink') !== '1') throw new DomainException('Confirmez la suppression de la liaison avec la commande.');
            $message = $service->unlinkReference($post('code')) ? 'Liaison avec la commande supprimée.' : 'Aucune liaison active pour ce code.';
        } else throw new DomainException('Action inconnue.');
    } catch (DomainException $e) {
        $error = $e->getMessage();
        if (http_response_code() !== 403) http_response_code(422);
    } catch (Throwable $e) {
        // Do not expose SQL errors, filenames, paths or order identifiers in responses/logs.
        $error = 'Le traitement a échoué. Aucun fichier ne doit être transmis. Réessayez avec l’EPUB original.';
        http_response_code(500);
    }
}
$labels = [
    'exact'=>['Exemplaire enregistré','Le fichier est identique, octet pour octet, à un exemplaire généré.'],
    'repacked'=>['Contenu identique','Les ressources sont identiques à un exemplaire enregistré ; son conteneur ZIP a changé.'],
    'modified'=>['Marque connue, contenu modifié','Le code est enregistré, mais le contenu diffère. Il peut avoir été modifié ou le code transplanté.'],
    'conflict'=>['Marquages contradictoires','Plusieurs codes différents sont présents. Aucun rattachement à une commande ne peut être établi.'],
    'unknown'=>['Marque inconnue','Le code ne figure pas dans ce registre.'],
    'unmarked'=>['Aucune marque détectée','Aucun code Verger reconnu dans les ressources analysées. Une marque peut avoir été retirée.'],
];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <title>DRM sociale Verger de l’Utile™ — Administration</title>
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/verger-social-drm.css?v=1">
</head>
<body>
<a class="skip-link" href="#main">Aller au contenu</a>
<header class="site-header"><a class="brand" href="/admin/">Administration</a><nav class="site-nav"><a href="/admin/">Tableau de bord</a><a href="/admin/drm-sociale.php" aria-current="page">DRM sociale</a></nav></header>
<main id="main" class="verger-drm">
    <section class="page-hero compact">
        <p class="eyebrow">Protection des exemplaires numériques</p>
        <h1>DRM sociale Verger de l’Utile™</h1>
        <p>Individualisez un EPUB après une commande confirmée, ou identifiez un exemplaire déjà marqué. Les lecteurs conservent un fichier EPUB sans chiffrement ni compte imposé.</p>
        <p class="drm-disclaimer"><strong>Le marquage dissuade et facilite la traçabilité ; il n’empêche pas la copie.</strong> Un identifiant ne permet jamais, à lui seul, d’accuser une personne d’avoir partagé le livre.</p>
    </section>
    <?php if ($error !== ''): ?><div class="error-box" role="alert" id="drm-error"><?= $escape($error) ?></div><?php endif; ?>
    <?php if ($message !== ''): ?><div class="success-box" role="status"><?= $escape($message) ?></div><?php endif; ?>
    <?php if ($result !== null): ?>
        <section class="drm-result content-section" id="drm-result" role="status" aria-live="polite">
            <p class="eyebrow">Résultat de la vérification</p>
            <h2><?= $escape($labels[$result['status']][0]) ?></h2>
            <p><?= $escape($labels[$result['status']][1]) ?></p>
            <?php if (count($result['codes']) === 1): ?><dl><dt>Code de copie</dt><dd><code><?= $escape($result['codes'][0]) ?></code></dd>
                <?php if ($result['issued_at'] !== null): ?><dt>Référence de commande (privée)</dt><dd><?= $escape($result['reference'] ?? 'Liaison supprimée') ?></dd><dt>Enregistrement (UTC)</dt><dd><?= $escape($result['issued_at']) ?></dd><?php endif; ?>
            </dl><?php endif; ?>
            <?php if ($result['reference'] !== null): ?>
                <details class="drm-unlink"><summary>Supprimer la liaison avec la commande</summary>
                    <p>Le code de copie et les empreintes resteront vérifiables, mais la référence de commande sera définitivement retirée du registre actif.</p>
                    <form method="post" class="drm-form">
                        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="action" value="unlink"><input type="hidden" name="code" value="<?= $escape($result['codes'][0]) ?>">
                        <label class="drm-check"><input type="checkbox" name="confirm_unlink" value="1" required><span>Je confirme la suppression de cette liaison.</span></label>
                        <button class="button-link secondary" type="submit">Supprimer la liaison</button>
                    </form>
                </details>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <div class="drm-grid">
        <section class="drm-card" aria-labelledby="drm-issue-title">
            <h2 id="drm-issue-title">1. Marquer un EPUB</h2>
            <p>À effectuer après avoir vérifié la commande et informé le lecteur du marquage.</p>
            <form method="post" enctype="multipart/form-data" class="drm-form" id="drm-issue">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="action" value="issue">
                <label for="drm-source">EPUB original non marqué</label>
                <input type="file" id="drm-source" name="epub" accept=".epub,application/epub+zip" required>
                <small>EPUB 2 ou 3 · maximum <?= $escape(number_format($limit/1048576, $limit<10485760?1:0, ',', ' ')) ?> Mio.</small>
                <label for="drm-reference">Référence de commande technique</label>
                <input type="text" id="drm-reference" name="order_reference" maxlength="96" minlength="3" pattern="[A-Za-z0-9][A-Za-z0-9_.:\-]{2,95}" value="<?= $escape($reference) ?>" autocomplete="off" required placeholder="VENDEUR01-CMD456">
                <small>Identifiant distinct par vendeur et commande. Ne saisissez ni nom, ni adresse, ni contact. Même référence et même fichier original : même code de copie.</small>
                <label class="drm-check"><input type="checkbox" name="visible" value="1"<?= $visible ? ' checked' : '' ?>><span>Ajouter une mention visible en fin de livre <small>Facultatif ; uniquement pour les EPUB à mise en page adaptable.</small></span></label>
                <label class="drm-check"><input type="checkbox" name="attest" value="1" required><span>Je confirme la commande, le droit de délivrer cet EPUB et l’information du lecteur.</span></label>
                <button type="submit" class="button-link">Télécharger l’EPUB marqué</button>
            </form>
        </section>
        <section class="drm-card" aria-labelledby="drm-verify-title">
            <h2 id="drm-verify-title">2. Identifier un exemplaire</h2>
            <p>Importez une copie à examiner. La référence n’apparaît que si un code unique correspond au registre privé.</p>
            <form method="post" enctype="multipart/form-data" class="drm-form" id="drm-verify">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="action" value="verify">
                <label for="drm-copy">EPUB à vérifier</label>
                <input type="file" id="drm-copy" name="epub" accept=".epub,application/epub+zip" required>
                <button type="submit" class="button-link secondary">Vérifier le marquage</button>
            </form>
        </section>
    </div>
    <section class="content-section drm-privacy"><h2>Confidentialité</h2><p>Les deux EPUB sont traités temporairement puis supprimés. Seuls le code aléatoire de copie, les empreintes numériques, la référence technique et la date d’émission sont conservés dans le registre privé. Aucune donnée d’identité de l’acheteur n’est inscrite dans le fichier. Le paiement reste géré par le vendeur.</p></section>
</main>
</body>
</html>
