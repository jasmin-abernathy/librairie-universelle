<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

[$config,$pdo] = require dirname(__DIR__,2).'/src/bootstrap.php';
AdminAuth::enforce($config);
header('Cache-Control: private, no-store, max-age=0');
require_once dirname(__DIR__,2).'/src/StripeLiveProvisioning.php';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET','POST'], true)) { http_response_code(405); header('Allow: GET, POST'); exit; }
if (($config['env'] ?? '') !== 'production' || ($config['stripe_online_mode'] ?? '') !== 'live'
    || ($config['stripe_connect_origin'] ?? '') !== 'https://librairie.lepotager.org'
    || ($_SERVER['HTTP_HOST'] ?? '') !== 'librairie.lepotager.org'
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(404); exit;
}
$issued = (int)($_SESSION['site_accounts']['admin']['issued'] ?? 0);
$fresh = $issued > 0 && $issued <= time() && time()-$issued <= 900;
$csrf = Csrf::token();
$available = false;
$closed = false;
$error = '';
try {
    $provision = StripeLiveProvisioning::forProduction(dirname(__DIR__,2));
    $available = $provision->available();
    $closed = !$available;
    if ($method === 'POST') {
        if (!$fresh || !$available || !Csrf::validate(is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : null)
            || (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== 'https://librairie.lepotager.org')) {
            http_response_code(403);
            $error = 'Saisie refusée. Reconnectez-vous si nécessaire.';
        } else {
            $field = static fn(string $name): string => is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
            $provision->store($field('key'), $field('snapshot'), $field('thin'));
            unset($_POST['key'], $_POST['snapshot'], $_POST['thin']);
            header('Location: /admin/stripe-production.php', true, 303);
            exit;
        }
    }
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    $error = 'Vérifiez les formats : une clé rk_live_ et deux secrets whsec_ distincts.';
} catch (Throwable) {
    http_response_code(503);
    $available = false;
    $error = 'Configuration indisponible. Aucun paiement n’a été activé.';
}
unset($_POST['key'], $_POST['snapshot'], $_POST['thin']);
function stripe_provision_e(string $value): string {return htmlspecialchars($value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');}
?>
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Configuration Stripe — Librairie universelle</title><link rel="icon" href="/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css?v=2"><link rel="stylesheet" href="/assets/css/stripe-provision.css?v=1"></head>
<body><main id="main" class="seller-page stripe-provision"><p><a href="/admin/">← Administration</a></p><section class="page-hero compact"><h1>Stripe — Production</h1></section>
<section class="seller-card">
<?php if($error!==''):?><p class="error-box" role="alert"><?=stripe_provision_e($error)?></p><?php endif;?>
<?php if($closed):?><h2>Configuration renseignée</h2><p>Le formulaire est fermé. Les valeurs ne sont pas affichées et les paiements ne sont pas activés par cette page.</p>
<?php elseif(!$fresh):?><h2>Connexion récente nécessaire</h2><p>Pour saisir les secrets, déconnectez-vous puis reconnectez-vous avec votre double authentification. Vous disposerez de 15 minutes pour valider la saisie.</p><form method="post" action="/admin/deconnexion.php"><input type="hidden" name="csrf" value="<?=stripe_provision_e($csrf)?>"><button class="button-link" type="submit">Se déconnecter</button></form>
<?php elseif($available):?><h2>Renseigner les trois secrets</h2><p>Cette saisie est à usage unique. Les paiements resteront désactivés jusqu'à la vérification de la configuration.</p>
<form method="post" action="/admin/stripe-production.php" autocomplete="off" class="stripe-provision-form">
<input type="hidden" name="csrf" value="<?=stripe_provision_e($csrf)?>">
<label for="stripe-key">Clé API restreinte (production)</label><input id="stripe-key" type="password" name="key" placeholder="rk_live_…" required maxlength="488" autocomplete="off" autocapitalize="none" spellcheck="false">
<label for="stripe-snapshot">Secret de signature — Snapshot</label><input id="stripe-snapshot" type="password" name="snapshot" placeholder="whsec_…" required maxlength="486" autocomplete="off" autocapitalize="none" spellcheck="false">
<label for="stripe-thin">Secret de signature — Thin</label><input id="stripe-thin" type="password" name="thin" placeholder="whsec_…" required maxlength="486" autocomplete="off" autocapitalize="none" spellcheck="false">
<button class="button-link" type="submit">Enregistrer et fermer le formulaire</button>
</form>
<?php endif;?>
</section></main></body></html>
