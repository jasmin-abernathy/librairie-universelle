<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
require_once dirname(__DIR__).'/src/views/online-order-ui.php';
order_headers();$csrf=Csrf::token();$err='';$created=null;$offer=null;
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
try{
 $s=OnlineBookOrders::fromConfig($pdo,$config);$offer=$id&&OnlineBookOrders::configured($config)?$s->offer((int)$id):null;
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!Csrf::validate(order_post('csrf')))throw new InvalidArgumentException('Session expirée.');
  if(order_post('action')==='checkout'){
   $ref=order_post('ref');$code=(string)($_SESSION['online_buyer'][$ref]??'');
   $url=$s->checkout($ref,$code);header('Location: '.$url,true,303);exit;
  }
  if(!$offer||order_post('action')!=='create'||!ctype_digit(order_post('quote')))throw new InvalidArgumentException('Commande indisponible.');
  $created=$s->createOrder((int)$id,order_post('accept')==='1',order_post('method'),(int)order_post('quote'));
  $_SESSION['online_buyer'][$created['ref']]=$created['code'];
 }
}catch(InvalidArgumentException $x){$err=$x->getMessage();http_response_code(422);}
catch(Throwable){$err='Le paiement est momentanément indisponible. Aucun paiement n’a été confirmé.';http_response_code(503);}
order_head('Commander un livre');?>
<p><strong>Environnement de test — aucun paiement réel.</strong></p>
<?php if($err):?><p class="error-box" role="alert"><?=order_e($err)?></p><?php endif;?>
<?php if($created):?><section class="seller-card"><h2>Conservez vos informations de suivi</h2><p>Votre commande n’est pas encore payée. Conservez cette référence et ce code privé pour accéder au suivi même depuis un autre appareil.</p><dl class="order-summary"><dt>Référence</dt><dd class="order-code"><?=order_e($created['ref'])?></dd><dt>Code de suivi</dt><dd class="order-code"><?=order_e($created['code'])?></dd></dl><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','checkout');order_hidden('ref',$created['ref']);?><button class="button-link" type="submit">Continuer vers le paiement sécurisé</button></form></section>
<?php elseif($offer):?><section class="seller-card"><h2><?=order_e($offer['title'])?></h2><p>Vendu par <?=order_e($offer['seller_legal_name'])?> (<?=$offer['seller_type']==='professional'?'professionnel':'particulier'?>).</p><p>Prix du livre : <strong><?=order_money((int)$offer['price_cents'])?></strong>. Le paiement est sécurisé par Stripe ; la commission est déduite du prix du livre hors livraison.</p>
<?php if($offer['seller_type']==='professional'):?><p>Vous disposez en principe de 14 jours à compter de la réception pour exercer votre droit de rétractation, sous réserve des exceptions légales.</p><?php endif;?>
<?php foreach(['post','pickup'] as $method):if($method==='pickup'&&!$offer['pickup_enabled'])continue;$shipping=$method==='post'?(int)$offer['shipping_cents']:0;$total=(int)$offer['price_cents']+$shipping;?>
<form method="post" class="order-form seller-return"><h3><?=$method==='post'?'Livraison suivie':'Remise en mains propres'?></h3>
<?php if($method==='post'):?><p>Envoi suivi : <?=order_money($shipping)?> · délai annoncé : <?= (int)$offer['delivery_days']?> jours calendaires.</p><?php else:?><p>À <?=order_e($offer['pickup_city'])?>, sur rendez-vous convenu dans le suivi de commande. Aucun frais de port. L’acheteur reçoit un code à communiquer au vendeur uniquement au rendez-vous après inspection et acceptation du livre.</p><?php endif;?>
<p>Total : <strong><?=order_money($total)?></strong></p>
<?php order_hidden('csrf',$csrf);order_hidden('action','create');order_hidden('method',$method);order_hidden('quote',(string)$total);?>
<label class="seller-check"><input type="checkbox" name="accept" value="1" required><span>J’accepte les <a href="/conditions-commandes.php">conditions des commandes en ligne</a> et ce montant.</span></label>
<button class="button-link" type="submit"><?=$method==='post'?'Commander avec livraison':'Commander avec remise en mains propres'?></button></form>
<?php endforeach;?></section>
<?php else:?><section class="seller-card"><p>Cette offre n’est pas actuellement disponible à l’achat en ligne.</p><a class="button-link secondary" href="/livres-auteurs.php">Retour au catalogue</a></section><?php endif;?>
<?php order_foot();
