<?php
declare(strict_types=1);
function order_e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function order_headers():void{
 header('Cache-Control: private, no-store, max-age=0');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex,nofollow');
}
function order_head(string $title):void{?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=order_e($title)?> — Librairie universelle</title><link rel="icon" href="/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css?v=2"><link rel="stylesheet" href="/assets/css/online-orders.css?v=20261226-1"></head><body><a class="skip-link" href="#main">Aller au contenu</a><?php $currentNav='authorbooks';require __DIR__.'/site-header.php';?><main class="seller-page" id="main"><section class="page-hero compact"><h1><?=order_e($title)?></h1></section><?php }
function order_foot():void{echo '</main></body></html>';}
function order_post(string $k):string{return is_string($_POST[$k]??null)?$_POST[$k]:'';}
function order_hidden(string $name,string $value):void{echo '<input type="hidden" name="'.order_e($name).'" value="'.order_e($value).'">';}
function order_money(int $c):string{return SellerCommissions::euros($c);}
function order_status(array $o):void{
 $p=['pending'=>'Paiement en attente','expired'=>'Session expirée','paid'=>'Paiement confirmé','partial_refund'=>'Remboursement partiel','refunded'=>'Remboursé','disputed'=>'Paiement contesté'];
 $f=['awaiting'=>'En préparation','shipped'=>'Expédié','delivered'=>'Réception confirmée'];
 ?><dl class="order-summary"><dt>Référence</dt><dd class="order-code"><?=order_e($o['ref'])?></dd><dt>Livre</dt><dd><?=order_e($o['title'])?></dd><dt>Total payé ou à payer</dt><dd><?=order_money((int)$o['book_cents']+(int)$o['shipping_cents'])?></dd><dt>Paiement</dt><dd><strong><?=order_e($p[$o['payment_state']]??'Indisponible')?></strong></dd><dt>Mode de remise</dt><dd><?=$o['delivery_method']==='pickup'?'Remise en mains propres · '.order_e($o['pickup_city']):'Lettre suivie'?></dd><dt>Statut</dt><dd><?=order_e($o['delivery_method']==='pickup'&&$o['fulfillment']==='awaiting'?'Rendez-vous / confirmations en attente':($f[$o['fulfillment']]??''))?></dd><?php if($o['tracking']):?><dt>Suivi</dt><dd><?=order_e($o['carrier'])?> · <?=order_e($o['tracking'])?></dd><?php endif;?><?php if($o['claim_state']!=='none'):?><dt>Réclamation</dt><dd><?=$o['claim_state']==='open'?'En cours':'Traitée'?></dd><?php endif;?></dl><?php }
function order_messages(OnlineBookOrders $s,string $ref):void{
 foreach($s->messages($ref) as $m):?><article class="seller-return"><strong><?=order_e(['buyer'=>'Acheteur','seller'=>'Vendeur','admin'=>'Librairie'][$m['actor']]??'')?></strong> · <small><?=order_e($m['created_at'])?> UTC</small><p><?=nl2br(order_e($m['message']))?></p></article><?php endforeach;
}

function order_pickup_panel(OnlineBookOrders $s,array $o,string $csrf,string $actor,bool $enabled,string $buyerCode=''):void{
 $ref=$o['ref'];
 ?><h3>Remise en mains propres</h3><p>Commune : <?=order_e($o['pickup_city'])?>. Convenez d’un rendez-vous dans un lieu public, sans publier d’adresse personnelle.</p>
 <?php foreach($s->pickupMessages($ref) as $m):?><p><strong><?=$m['actor']==='seller'?'Vendeur':'Acheteur'?></strong> · <small><?=order_e($m['created_at'])?> UTC</small><br><?=nl2br(order_e($m['message']))?></p><?php endforeach;?>
 <?php if($enabled&&$o['fulfillment']==='awaiting'):?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);order_hidden('action','pickup-message');?><label>Proposer un rendez-vous / répondre<textarea name="message" maxlength="1000" required></textarea></label><button class="button-link secondary">Envoyer</button></form>
 <?php if($o['claim_state']!=='open'):?>
 <?php if($actor==='buyer'&&($handover=$s->buyerPickupCode($ref,$buyerCode))):?><h4>Votre code de remise à usage unique</h4><p class="order-code"><strong><?=order_e(implode('-',str_split($handover,4)))?></strong></p><p>Inspectez le livre au rendez-vous. Si vous l’acceptez, communiquez ce code au vendeur en sa présence pour finaliser la remise. Ne l’envoyez jamais avant le rendez-vous. Ne communiquez jamais votre code privé de suivi. Le vendeur saisit le code devant vous et vous remet le livre.</p>
 <?php elseif($actor==='seller'):?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);order_hidden('action','pickup-confirm');?><label>Code de remise donné par l’acheteur<input name="handover_code" maxlength="14" autocomplete="off" required placeholder="XXXX-XXXX-XXXX"></label><button class="button-link">Valider la remise</button></form><p>Laissez l’acheteur inspecter le livre. S’il l’accepte, saisissez son code devant lui et remettez-lui le livre. En cas de refus, conservez le livre et signalez l’incident.</p><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);order_hidden('action','pickup-incident');?><label>Incident au rendez-vous<textarea name="message" minlength="5" maxlength="2000" required></textarea></label><button class="button-link secondary">Signaler un incident</button></form><?php endif;endif;endif;?>
 <small>La validation par code ne supprime pas les droits légaux ni l’accès aux réclamations.</small><?php
}
