<?php

declare(strict_types=1);

[$config, $pdo] = require dirname(__DIR__, 2) . '/src/bootstrap.php';
AdminAuth::enforce($config);

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$submissionCounts = [];
foreach ($pdo->query('SELECT status, COUNT(*) AS count FROM author_submissions GROUP BY status')->fetchAll() as $row) {
    $submissionCounts[$row['status']] = (int) $row['count'];
}
$listingCounts = (new AuthorBookListings($pdo))->counts();
$registrationCount=(int)$pdo->query("SELECT COUNT(*) FROM seller_registrations WHERE status='pending'")->fetchColumn();
$feedbackCount = (int) $pdo->query("SELECT COUNT(*) FROM feedback WHERE status = 'new'")->fetchColumn();
$worksCount = (int) $pdo->query('SELECT COUNT(*) FROM works')->fetchColumn();
$editionsCount = (int) $pdo->query('SELECT COUNT(*) FROM editions')->fetchColumn();
$latestSyncs = $pdo->query('SELECT * FROM sync_runs ORDER BY started_at DESC, id DESC LIMIT 10')->fetchAll();
$latestFeedback = $pdo->query("SELECT * FROM feedback ORDER BY created_at DESC, id DESC LIMIT 10")->fetchAll();
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <title>Administration — <?= e($config['name']) ?></title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<header class="site-header">
    <a class="brand" href="/admin/">🛠️ <span>Administration <small>alpha</small></span></a>
    <nav class="site-nav"><a href="/admin/connexion.php?action=profile">Mon compte et sécurité</a><a href="/admin/libraires-partenaires.php">Partenariats libraires</a><a href="/admin/livres-auteurs.php">Fiches d’auteurs</a><a href="/admin/distribution-links.php">Rattachements multicanaux</a><a href="/admin/submissions.php">Archives de dépôts</a><a href="/admin/interviews.php">Entretiens écrits</a><a href="/" target="_blank" rel="noopener noreferrer">Voir le site ↗</a><form method="post" action="/admin/deconnexion.php"><input type="hidden" name="csrf" value="<?= e(Csrf::token()) ?>"><button type="submit">Se déconnecter</button></form></nav>
</header>
<main>
    <section class="page-hero compact">
        <p class="eyebrow">État du MVP</p>
        <h1>Ce qu’il faut regarder avant le reste.</h1>
        <div class="admin-stats">
            <article><strong><?= $worksCount ?></strong><span>œuvres</span></article>
            <article><strong><?= $editionsCount ?></strong><span>éditions</span></article>
            <article><strong><?= (int)$listingCounts['pending'] ?></strong><span>fiches d’auteurs à vérifier</span></article>
            <article><strong><?= $feedbackCount ?></strong><span>retours nouveaux</span></article>
        </div>
    </section>

    <section class="content-section">
        <h2>Inscriptions de vendeurs</h2>
        <p><strong><?= $registrationCount ?></strong> nouvelle(s) demande(s) à examiner.</p>
        <a class="button-link" href="/admin/inscriptions-vendeurs.php">Vérifier les dossiers et préparer les contrats</a>
    </section>
    <section class="content-section">
        <h2>DRM sociale Verger de l’Utile™</h2>
        <p>Marquer individuellement un EPUB après une commande confirmée et vérifier un exemplaire à partir du registre privé.</p>
        <a class="button-link" href="/admin/drm-sociale.php">Marquer ou vérifier un EPUB</a>
    </section>
    <section class="content-section">
        <div class="section-heading"><h2>Archives des anciens dépôts</h2><a class="text-link" href="/admin/submissions.php">Consulter →</a></div>
        <div class="proof-grid">
            <?php foreach (['pending' => 'À lire', 'needs_changes' => 'Corrections demandées', 'approved' => 'Validées', 'published' => 'Publiées', 'rejected' => 'Refusées'] as $status => $label): ?>
                <article><strong><?= (int) ($submissionCounts[$status] ?? 0) ?></strong><span><?= e($label) ?></span></article>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="content-section">
        <div class="section-heading"><h2>Fiches d’auteurs : vérification avant publication</h2><a class="text-link" href="/admin/livres-auteurs.php">Examiner →</a></div>
        <div class="proof-grid">
            <article><strong><?= (int)$listingCounts['pending'] ?></strong><span>En attente</span></article>
            <article><strong><?= (int)$listingCounts['published'] ?></strong><span>Publiées</span></article>
            <article><strong><?= (int)$listingCounts['rejected'] ?></strong><span>Refusées</span></article>
            <article><strong><?= (int)$listingCounts['hidden'] ?></strong><span>Masquées</span></article>
        </div>
        <p>Examinez les fiches, gérez les catégories de vendeurs et leurs déclarations trimestrielles. Les auteurs ne transmettent aucun manuscrit.</p><a class="button-link secondary" href="/admin/vendeurs.php">Vendeurs, conventions et déclarations</a>
    </section>
    <section class="content-section">
        <h2>Commandes en ligne et réclamations</h2><a class="button-link" href="/admin/commandes-en-ligne.php">Suivre les commandes et les remboursements</a></section><section class="content-section"><h2>Un livre, plusieurs distributeurs</h2>
        <p>Ajouter les véritables liens de vente ou de consultation d’une édition ou d’une fiche auteur, sans inventer de disponibilité ou de partenariat.</p>
        <a class="button-link secondary" href="/admin/distribution-links.php">Gérer les rattachements</a>
    </section>
    <section class="content-section">
        <h2>Enquête 2026 — lecteurs et libraires</h2>
        <p>Les deux questionnaires possèdent leurs propres exports CSV et JSON, protégés par le même accès administrateur.</p>
        <div class="cta-row">
            <a class="button-link secondary" href="/enquete-lecteurs.php?admin=1">Réponses des lecteurs</a>
            <a class="button-link secondary" href="/enquete-libraires.php?admin=1">Réponses des libraires</a>
        </div>
    </section>
    <section class="content-section">
        <h2>Entretiens écrits — édition 2026</h2>
        <p>Préparer une invitation individuelle, puis consulter et exporter les réponses avant toute publication.</p>
        <a class="button-link secondary" href="/admin/interviews.php">Gérer l’entretien avec Cécile Bory-Saillant</a>
    </section>
    <section class="content-section">
        <h2>Dernières synchronisations</h2>
        <?php if ($latestSyncs === []): ?><p>Aucune synchronisation journalisée pour l’instant.</p><?php else: ?>
            <div class="table-wrap"><table><thead><tr><th>Source</th><th>Début</th><th>Statut</th><th>Ajouts</th><th>Ignorés</th><th>Conflits</th><th>Erreur</th></tr></thead><tbody>
            <?php foreach ($latestSyncs as $sync): ?><tr><td><?= e($sync['source_name']) ?></td><td><?= e($sync['started_at']) ?></td><td><?= e($sync['status']) ?></td><td><?= (int) $sync['imported_count'] ?></td><td><?= (int) $sync['skipped_count'] ?></td><td><?= (int) $sync['conflict_count'] ?></td><td><?= e($sync['error_message']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>

    <section class="content-section">
        <h2>Derniers retours alpha</h2>
        <?php if ($latestFeedback === []): ?><p>Aucun retour pour l’instant.</p><?php else: ?>
            <div class="result-list">
            <?php foreach ($latestFeedback as $feedback): ?><article class="work-card"><div><p class="work-kind"><?= e($feedback['kind']) ?> · <?= e($feedback['status']) ?></p><p><?= nl2br(e($feedback['message'])) ?></p><?php if ($feedback['page_url']): ?><p><code><?= e($feedback['page_url']) ?></code></p><?php endif; ?></div><small><?= e($feedback['created_at']) ?></small></article><?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>

