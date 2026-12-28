<?php
declare(strict_types=1);
function order_e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function order_headers():void{
 header('Cache-Control: private, no-store, max-age=0');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex,nofollow');
}
function order_head(string $title,string $pageClass=''):void{?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=order_e($title)?> — Librairie universelle</title><link rel="icon" href="/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/seller-commissions.css?v=2"><link rel="stylesheet" href="/assets/css/online-orders.css?v=20261228-4"></head><body><a class="skip-link" href="#main">Aller au contenu</a><?php $currentNav='authorbooks';require __DIR__.'/site-header.php';?><main class="seller-page<?= $pageClass!==''?' '.order_e($pageClass):''?>" id="main"><section class="page-hero compact"><h1><?=order_e($title)?></h1></section><?php }
function order_foot():void{echo '</main></body></html>';}
function order_post(string $k):string{return is_string($_POST[$k]??null)?$_POST[$k]:'';}
function order_hidden(string $name,string $value):void{echo '<input type="hidden" name="'.order_e($name).'" value="'.order_e($value).'">';}
function order_money(int $c):string{return SellerCommissions::euros($c);}
function order_status(array $o):void{
 $p=['pending'=>'Paiement en attente','expired'=>'Session expirée','paid'=>'Paiement confirmé','partial_refund'=>'Remboursement partiel','refunded'=>'Remboursé','disputed'=>'Paiement contesté'];
 $f=['awaiting'=>'En préparation','shipped'=>'Expédié','delivered'=>'Réception confirmée'];
 ?><dl class="order-summary"><dt>Référence</dt><dd class="order-code"><?=order_e($o['ref'])?></dd><dt>Livre</dt><dd><?=order_e($o['title'])?></dd><dt>Total payé ou à payer</dt><dd><?=order_money((int)$o['book_cents']+(int)$o['shipping_cents'])?></dd><dt>Paiement</dt><dd><strong><?=order_e($p[$o['payment_state']]??'Indisponible')?></strong></dd><dt>Mode de remise</dt><dd><?=$o['delivery_method']==='pickup'?'Remise en mains propres · '.order_e($o['pickup_city']):($o['delivery_method']==='ebook'?'EPUB à télécharger':'Lettre suivie')?></dd><dt>Statut</dt><dd><?=order_e($o['delivery_method']==='pickup'&&$o['fulfillment']==='awaiting'?'Rendez-vous / confirmations en attente':($f[$o['fulfillment']]??''))?></dd><?php if($o['tracking']):?><dt>Suivi</dt><dd><?=order_e($o['carrier'])?> · <?=order_e($o['tracking'])?></dd><?php endif;?><?php if($o['claim_state']!=='none'):?><dt>Réclamation</dt><dd><?=$o['claim_state']==='open'?'En cours':'Traitée'?></dd><?php endif;?></dl><?php }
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

/** Buyer-specific overview. The seller summary remains unchanged. */
function order_tracking_summary(array $o,string $buyerCode):void{
 $state=(string)$o['payment_state'];
 $labels=['pending'=>'Paiement en attente','expired'=>'Session expirée','paid'=>'Paiement confirmé','partial_refund'=>'Remboursement partiel','refunded'=>'Remboursé','disputed'=>'Paiement contesté'];
 $tone=match($state){'paid'=>'good','disputed'=>'danger','refunded'=>'neutral','partial_refund','pending'=>'waiting',default=>'neutral'};
 $pickup=$o['delivery_method']==='pickup';$digital=$o['delivery_method']==='ebook';
 $fulfillment=match($o['fulfillment']){'delivered'=>$digital?'Exemplaire délivré':'Réception confirmée','shipped'=>'Expédié',default=>$digital?'Téléchargement disponible':($pickup?'Rendez-vous à convenir':'En préparation')};
 $total=(int)$o['book_cents']+(int)$o['shipping_cents'];
 ?>
 <section class="seller-card tracking-overview" aria-labelledby="tracking-book">
  <div class="tracking-overview-top">
   <div><p class="tracking-kicker">Votre livre</p><h2 id="tracking-book"><?=order_e($o['title'])?></h2></div>
   <div class="tracking-price"><small>Montant de la commande</small><strong><?=order_money($total)?></strong></div>
  </div>
  <div class="tracking-status-line"><span class="tracking-badge tracking-badge--<?=order_e($tone)?>"><?=order_e($labels[$state]??'Statut indisponible')?></span><?php if($state==='paid'&&$o['claim_state']!=='open'):?><span class="tracking-fulfillment"><?=order_e($fulfillment)?></span><?php endif;?></div>
  <?php if($state==='disputed'):?><p class="tracking-alert">Une contestation bancaire est en cours. La remise ou l’expédition ne peut pas être poursuivie tant que ce paiement est contesté.</p><?php elseif($state==='refunded'||$state==='partial_refund'):?><p class="tracking-refund">Montant remboursé : <strong><?=order_money((int)$o['refund_cents'])?></strong></p><?php endif;?>
  <dl class="tracking-facts">
   <div><dt>Mode de remise</dt><dd><?=$pickup?'En mains propres · '.order_e($o['pickup_city']):($digital?'EPUB à télécharger':'Livraison suivie')?></dd></div>
   <div><dt>Prix du livre</dt><dd><?=order_money((int)$o['book_cents'])?></dd></div>
   <?php if(!$pickup&&!$digital):?><div><dt>Livraison</dt><dd><?=order_money((int)$o['shipping_cents'])?></dd></div><?php endif;?>
   <?php if($o['claim_state']!=='none'):?><div><dt>Réclamation</dt><dd><?=$o['claim_state']==='open'?'En cours':'Traitée'?></dd></div><?php endif;?>
   <?php if($o['tracking']&&($pickup||$state!=='paid')):?><div class="tracking-facts-wide"><dt>Suivi de l’envoi</dt><dd><?=order_e($o['carrier'])?> · <?=order_e($o['tracking'])?></dd></div><?php endif;?>
  </dl>
  <details class="tracking-access"><summary>Mes informations de suivi</summary>
   <p class="tracking-muted">Conservez ces deux informations pour retrouver votre commande sur un autre appareil. Ne partagez pas le code privé.</p>
   <dl><dt>Référence</dt><dd class="order-code"><?=order_e($o['ref'])?></dd><dt>Code privé de suivi</dt><dd class="order-code"><?=order_e($buyerCode)?></dd></dl>
  </details>
 </section>
 <?php
}
/** Buyer pickup actions, with the same authorization and state checks as the shared panel. */
function order_tracking_pickup(OnlineBookOrders $s,array $o,string $csrf,bool $enabled,string $buyerCode):void{
 $ref=$o['ref'];$handover=$enabled&&$o['fulfillment']==='awaiting'&&$o['claim_state']!=='open'?$s->buyerPickupCode($ref,$buyerCode):null;
 ?>
 <section class="seller-card tracking-pickup" aria-labelledby="tracking-pickup-heading">
  <h2 id="tracking-pickup-heading">Remise en mains propres</h2>
  <p class="tracking-location"><?=order_e($o['pickup_city'])?></p>
  <?php if($o['fulfillment']==='delivered'):?><p>La réception du livre est confirmée.</p><?php else:?><p>Convenez d’un rendez-vous dans un lieu public, sans publier d’adresse personnelle.</p><?php endif;?>
  <?php if($handover):?><div class="tracking-handover"><h3>Code de remise à usage unique</h3><div class="order-code tracking-handover-code"><?=order_e(implode('-',str_split($handover,4)))?></div><p><strong>À donner uniquement au rendez-vous, après inspection et acceptation du livre.</strong> Le vendeur saisit le code devant vous et vous remet le livre.</p><p>Ne transmettez jamais ce code à l’avance, ni votre code privé de suivi.</p></div><?php endif;?>
  <?php $messages=$s->pickupMessages($ref);?>
  <div class="tracking-conversation"><h3>Échanges avec le vendeur</h3>
   <?php if(!$messages):?><p class="tracking-muted">Aucun échange pour le moment.</p><?php endif;?>
   <?php foreach($messages as $m):?><article class="tracking-message<?= $m['actor']==='buyer'?' tracking-message--own':''?>"><div><strong><?=$m['actor']==='seller'?'Vendeur':'Vous'?></strong><small><?=order_e($m['created_at'])?> UTC</small></div><p><?=nl2br(order_e($m['message']))?></p></article><?php endforeach;?>
   <?php if($enabled&&$o['fulfillment']==='awaiting'):?><form method="post" class="order-form tracking-message-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);order_hidden('action','pickup-message');?><label>Votre message<textarea name="message" maxlength="1000" required placeholder="Proposer un jour, une heure ou un lieu public…"></textarea></label><button class="button-link">Envoyer</button></form><?php endif;?>
  </div>
  <small class="tracking-muted">La validation par code ne supprime pas les droits légaux ni l’accès aux réclamations.</small>
 </section>
 <?php
}

/** Accept only the displayed quote associated with the selected delivery method.
 * The order service still recomputes and compares the authoritative total. */
function order_checkout_selection(array $post):array{
 $method=is_string($post['method']??null)?$post['method']:'';
 if(!in_array($method,['post','pickup'],true))throw new InvalidArgumentException('Choisissez un mode de remise.');
 $quote=$post['quote_'.$method]??$post['quote']??null;
 if(!is_string($quote)||!ctype_digit($quote)||strlen($quote)>9)throw new InvalidArgumentException('Montant indisponible.');
 return [$method,(int)$quote];
}
function order_checkout_choices(array $offer,string $csrf,string $selected=''):void{
 $price=(int)$offer['price_cents'];$postTotal=$price+(int)$offer['shipping_cents'];
 $pickup=!empty($offer['pickup_enabled']);$selected=$pickup&&$selected==='pickup'?'pickup':'post';
 ?>
 <form method="post" class="order-form checkout-choice-form" data-checkout-choices>
  <?php order_hidden('csrf',$csrf);order_hidden('action','create');order_hidden('quote_post',(string)$postTotal);if($pickup)order_hidden('quote_pickup',(string)$price);?>
  <fieldset class="checkout-methods"><legend>Choisissez le mode de remise</legend>
   <div class="checkout-method-grid<?=$pickup?'':' checkout-method-grid--single'?>">
    <label class="checkout-method"><input type="radio" name="method" value="post" data-total="<?=order_e(order_money($postTotal))?>" <?= $selected==='post'?'checked':''?> required><span class="checkout-method-text"><span class="checkout-method-title">Livraison suivie</span><small><?=order_money((int)$offer['shipping_cents'])?> de port · <?= (int)$offer['delivery_days']?> jours annoncés</small></span><strong class="checkout-method-price"><?=order_money($postTotal)?></strong></label>
    <?php if($pickup):?><label class="checkout-method"><input type="radio" name="method" value="pickup" data-total="<?=order_e(order_money($price))?>" <?= $selected==='pickup'?'checked':''?> required><span class="checkout-method-text"><span class="checkout-method-title">Remise en mains propres</span><small><?=order_e($offer['pickup_city'])?> · Sans frais de port</small></span><strong class="checkout-method-price"><?=order_money($price)?></strong></label><?php endif;?>
   </div>
  </fieldset>
  <?php if($pickup):?><p class="checkout-method-note">Pour une remise en mains propres, convenez d’un rendez-vous dans le suivi de commande. Le code de remise ne doit être communiqué qu’au rendez-vous, après inspection et acceptation du livre.</p><?php endif;?>
  <div class="checkout-selected-total" data-checkout-total hidden><span>Total de la commande</span><output aria-live="polite"></output></div>
  <label class="seller-check checkout-accept"><input type="checkbox" name="accept" value="1" required><span>J’accepte les <a href="/conditions-commandes.php">conditions des commandes en ligne</a> et le montant sélectionné.</span></label>
  <button class="button-link" type="submit">Commander</button>
 </form>
 <script src="/assets/js/order-choice.js?v=20261228-1" defer></script>
 <?php
}
/** Dedicated parcel follow-up, usable without exposing the buyer's postal address. */
function order_tracking_delivery(array $o,string $csrf):void{
 if($o['delivery_method']!=='post'||$o['payment_state']!=='paid')return;
 $stage=match($o['fulfillment']){'delivered'=>2,'shipped'=>1,default=>0};
 $steps=['En préparation','Expédié','Réception confirmée'];
 ?>
 <section class="seller-card tracking-delivery" aria-labelledby="tracking-delivery-heading">
  <h2 id="tracking-delivery-heading">Livraison suivie</h2>
  <?php if($o['claim_state']==='open'&&$stage===0):?><p class="tracking-muted">Une réclamation est en cours.</p><?php else:?><ol class="tracking-delivery-steps" aria-label="Progression de la livraison"><?php foreach($steps as $i=>$step):?><li class="<?=$i<=$stage?'tracking-step--done':'tracking-step--next'?>" <?=$i===$stage?'aria-current="step"':''?>><?=order_e($step)?></li><?php endforeach;?></ol><?php endif;?>
  <?php if($stage===0&&$o['claim_state']!=='open'):?><p>Le vendeur prépare votre livre. Délai de livraison annoncé : <strong><?= (int)$o['delivery_days']?> jours calendaires</strong>.</p><?php endif;?>
  <?php if(!empty($o['tracking'])):?><dl class="tracking-parcel"><div><dt>Transporteur</dt><dd><?=order_e($o['carrier'])?></dd></div><div><dt>Numéro de suivi</dt><dd class="order-code"><?=order_e($o['tracking'])?></dd></div></dl><?php endif;?>
  <?php if($stage===1):?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$o['ref']);order_hidden('action','receive');?><button class="button-link">Confirmer que j’ai reçu le livre</button><small>Cette confirmation ne supprime pas vos droits légaux.</small></form><?php elseif($stage===2):?><p>Vous avez confirmé la réception du livre.</p><?php endif;?>
 </section>
 <?php
}
