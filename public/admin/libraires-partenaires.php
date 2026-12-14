<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__,2).'/src/bootstrap.php';AdminAuth::enforce($config);header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');$csrf=Csrf::token();
$svc=new BookshopPartnerships($pdo);$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$post=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
$error='';$code=null;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
 if(!Csrf::validate($post('csrf')))throw new InvalidArgumentException('Session expirée.');
 $id=filter_var($post('id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new InvalidArgumentException('Identifiant invalide.');
 switch($post('action')){
 case 'approve':$svc->approve($id,$_POST);break;
 case 'pause':$svc->suspend($id,'paused');break;
 case 'reject':$svc->suspend($id,'rejected');break;
 case 'issue':if($post('confirm')!=='1')throw new InvalidArgumentException('Confirmez le remplacement.');$code=$svc->issue($id);break;
 case 'publish':$svc->moderate($id,true);break;
 case 'hide':$svc->moderate($id,false);break;
 default:throw new InvalidArgumentException('Action inconnue.');
 }
 if($code!==null)$_SESSION['bookshop_admin_code_once']=$code;
 header('Location: /admin/libraires-partenaires.php?saved=1',true,303);exit;
 }catch(InvalidArgumentException $ex){$error=$ex->getMessage();http_response_code(422);}catch(Throwable){$error='Action non enregistrée.';http_response_code(503);}
}
$code=$_SESSION['bookshop_admin_code_once']??null;unset($_SESSION['bookshop_admin_code_once']);
?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>Partenariats libraires — Administration</title><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css"></head><body><header class="site-header"><a href="/admin/">Administration</a></header><main class="seller-page"><section class="page-hero compact"><h1>Partenariats libraires</h1><p>Vérifiez les coordonnées, les rôles demandés et les accords commerciaux. Un contact auteur seul ne nécessite pas de convention de vente. Le rattachement technique est un identifiant partenaire vérifié dans Librairie Moselle.</p></section>
<?php if($error):?><p role="alert" class="error-box"><?= $e($error) ?></p><?php elseif(isset($_GET['saved'])):?><p role="status" class="success-box">Action enregistrée.</p><?php endif;?>
<?php if($code):?><section class="seller-card"><h2>Code privé à transmettre une seule fois</h2><p><code style="overflow-wrap:anywhere"><?= $e($code) ?></code></p><p>Communiquez-le après vérification par un canal privé. L’ancien code est invalidé.</p></section><?php endif;?>
<?php foreach($svc->adminRows() as $p):?><section class="seller-card"><h2><?= $e($p['name']) ?> · <?= $e($p['status']) ?></h2><p><?= $e($p['address']) ?>, <?= $e($p['postcode']) ?> <?= $e($p['city']) ?> · <?= $e($p['email']) ?></p><p>Logiciel : <?= $e(BookshopPartnerships::SOFTWARE[$p['software']]??'Autre') ?> · <?= $e($p['software_detail']) ?></p><?php if($p['website']):?><a href="<?= $e($p['website']) ?>" target="_blank" rel="noopener noreferrer">Site déclaré</a><?php endif;?>
<?php if($p['status']!=='rejected'):?><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<?php foreach(['catalogue'=>'Vente catalogue','distribution'=>'Diffusion autoédités','contact'=>'Contact auteurs'] as $key=>$label):$requested=$p['requested_'.$key];$active=$p[$key==='contact'?'author_contact':$key];?><label class="seller-check"><input type="checkbox" name="<?= $e($key) ?>" value="1" <?= !$requested?'disabled':'' ?> <?= ($active||($p['status']==='pending'&&$requested))?'checked':'' ?>><span><?= $e($label) ?> <?= $requested?'(demandé)':'(non demandé)' ?></span></label><?php endforeach;?>
<label>Référence de l’accord commercial signé (vente ou diffusion)<input name="agreement_ref" maxlength="200" value="<?= $e($p['agreement_ref']) ?>"></label><label>Identifiant partenaire Librairie Moselle (facultatif, vente catalogue)<input type="number" min="1" name="territory_id" value="<?= $e($p['territory_id']) ?>"></label>
<label class="seller-check"><input type="checkbox" name="verified" value="1" required><span>Identité et coordonnées vérifiées, consentement et rôles confirmés ; si vente/diffusion, accord commercial vérifié ; si raccordement, partenaire territorial correspondant vérifié.</span></label><button name="action" value="approve" class="button-link">Activer les rôles vérifiés</button></form>
<?php if($p['status']==='active'):?><form method="post" class="seller-form"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><label class="seller-check"><input type="checkbox" name="confirm" value="1" required><span>Créer ou remplacer l’accès de cette librairie.</span></label><button name="action" value="issue" class="button-link secondary">Générer le code privé</button></form><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button name="action" value="pause" class="button-link secondary">Suspendre</button> <button name="action" value="reject" class="button-link secondary">Refuser</button></form><?php endif;?></section><?php endforeach;?>
<section class="seller-card"><h2>Offres à modérer</h2><?php foreach($svc->allOffers() as $o):?><article class="seller-return"><h3><?= $e($o['title']) ?> · <?= $e($o['shop']) ?></h3><p><?= $e($o['author']) ?> · <?= $e($o['isbn']) ?> · <?= $e(SellerCommissions::euros((int)$o['price_cents'])) ?> · <?= $e($o['kind']) ?> · <?= $e($o['status']) ?></p><?php if($o['order_url']):?><a href="<?= $e($o['order_url']) ?>" target="_blank" rel="noopener noreferrer">Vérifier le lien de vente</a><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button name="action" value="publish" class="button-link">Publier après contrôle</button> <button name="action" value="hide" class="button-link secondary">Masquer</button></form></article><?php endforeach;?></section></main></body></html>