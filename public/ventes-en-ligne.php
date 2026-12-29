<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
require_once dirname(__DIR__).'/src/views/online-order-ui.php';
order_headers();$csrf=Csrf::token();$err='';$seller=SiteAccounts::get()->seller();
if(!$seller){header('Location: /declarations-vendeur.php',true,303);exit;}
require_once dirname(__DIR__).'/src/views/author-book-media.php';
$listings=[];
$enabled=OnlineBookOrders::configured($config);$account=null;$books=[];$orders=[];$s=null;$ref='';
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){$ref=(string)($_SESSION['sales_open_order']??'');unset($_SESSION['sales_open_order']);}
$section=is_string($_GET['section']??null)&&in_array($_GET['section'],['payment','books','listings','orders'],true)?$_GET['section']:'';
try{
 $s=OnlineBookOrders::fromConfig($pdo,$config);
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!$_POST&&!$_FILES&&(int)($_SERVER['CONTENT_LENGTH']??0)>0)throw new InvalidArgumentException('Envoi trop volumineux ou incomplet. Choisissez un justificatif de 2 Mo maximum.');
  if(!Csrf::validate(order_post('csrf')))throw new InvalidArgumentException('Session expirée.');
  $action=order_post('action');$ref=order_post('ref');
  if($action==='onboard'&&$enabled){$url=$s->onboarding($seller,order_post('accept')==='1');header('Location: '.$url,true,303);exit;}
  if($action==='refresh'&&$enabled)$s->refreshAccount($seller);
  elseif($action==='offer'&&$enabled){
   $vals=[];foreach(['id','grams','thickness','days'] as $k){$v=filter_var(order_post($k),FILTER_VALIDATE_INT);if($v===false)throw new InvalidArgumentException('Valeur invalide.');$vals[]=$v;}
   $s->setOffer($seller,$vals[0],$vals[1],$vals[2],$vals[3],order_post('enabled')==='1',order_post('pickup')==='1',order_post('pickup_city'));
  }elseif($action==='ship'&&$enabled)$s->ship($seller,$ref,order_post('carrier'),order_post('tracking'),OnlineBookOrders::uploadedShippingProof($_FILES['proof']??null));
  elseif($action==='pickup-message'&&$enabled)$s->pickupMessage($ref,'seller',$seller,order_post('message'));
  elseif($action==='pickup-incident'&&$enabled)$s->pickupIncident($ref,$seller,order_post('message'));
  elseif($action==='pickup-confirm'&&$enabled)$s->confirmPickup($seller,$ref,order_post('handover_code'));
  elseif($action==='respond')$s->respond($ref,'seller',$seller,order_post('message'));
  elseif($action!=='refresh')throw new InvalidArgumentException('Action indisponible.');
  $section=match($action){'offer'=>'books','refresh','onboard'=>'payment',default=>'orders'};
  if($section==='orders'&&preg_match('/\A[a-f0-9]{32}\z/D',$ref))$_SESSION['sales_open_order']=$ref;
  header('Location: /ventes-en-ligne.php?section='.$section.($section==='orders'&&preg_match('/\A[a-f0-9]{32}\z/D',$ref)?'#order-'.$ref:''),true,303);exit;
 }
 if($enabled&&isset($_GET['stripe_return']))$s->refreshAccount($seller);
 if($enabled&&isset($_GET['stripe_refresh'])&&($existing=$s->account($seller))&&$existing['terms_version']===OnlineBookOrders::TERMS){
  header('Location: '.$s->onboarding($seller,true),true,303);exit;
 }
 $account=$s->account($seller);$books=$s->sellerBooks($seller);$orders=$s->sellerOrders($seller);$listings=$s->sellerListings($seller);
}catch(InvalidArgumentException $x){$err=$x->getMessage();http_response_code(422);}
catch(Throwable){$err='Action non confirmée. Réessayez ou contactez la Librairie.';http_response_code(503);}
if($err!==''&&$s){try{$account=$s->account($seller);$books=$s->sellerBooks($seller);$orders=$s->sellerOrders($seller);$listings=$s->sellerListings($seller);}catch(Throwable){}}
if($section==='')$section=isset($_GET['stripe_return'])||($enabled&&empty($account['ready']))?'payment':'orders';
if($err!==''&&isset($action))$section=match($action){'offer'=>'books','onboard','refresh'=>'payment',default=>'orders'};
order_head('Mes ventes en ligne','seller-sales');?>
<p class="sales-back"><a href="/declarations-vendeur.php">← Mon espace vendeur</a></p>
<nav class="sales-tabs" aria-label="Mes ventes en ligne"><?php foreach(['orders'=>'Commandes','books'=>'Livres papier','listings'=>'Fiches et QR codes','payment'=>'Compte Stripe'] as $key=>$label):?><a href="/ventes-en-ligne.php?section=<?=$key?>"<?=$section===$key?' aria-current="page"':''?>><?=order_e($label)?></a><?php endforeach;?></nav>
<?php if($err):?><p class="error-box" role="alert"><?=order_e($err)?></p><?php endif;?>
<?php if($section==='payment'):?><?php if(!$enabled):?><section class="seller-card"><p>Les nouvelles commandes en ligne ne sont pas encore ouvertes. Vos déclarations antérieures restent accessibles.</p></section>
<?php else:?><section class="seller-card"><h2>Mon compte de paiement Stripe<?php if(($config['env']??'production')!=='production'):?> — test<?php endif;?></h2><?php if(($config['env']??'production')!=='production'):?><p>Aucun argent réel ne circule dans cet environnement.</p><?php endif;?><?php if($account):?><?php if($notice=$s->payoutNotice($seller)):?><p class="error-box" role="alert"><?=order_e($notice)?></p><?php endif;?><p><a href="https://dashboard.stripe.com/" target="_blank" rel="noopener noreferrer">Ouvrir mon tableau de bord Stripe</a></p><?php endif;?><?php if(!empty($account['ready'])&&($account['terms_version']??'')===OnlineBookOrders::TERMS):?><p><strong>Paiements activés.</strong> Stripe verse vos recettes sur votre compte bancaire suivant son calendrier normal. Les frais de Stripe vous sont imputés.</p><?php else:?><p>Stripe vérifie votre identité et vos coordonnées bancaires. La Librairie ne collecte pas votre IBAN.</p><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','onboard');?><label class="seller-check"><input type="checkbox" name="accept" value="1" required><span>J’accepte les <a href="/conditions-commandes.php">conditions des commandes en ligne</a>, notamment la déduction de la commission de 3 % hors livraison, les frais Stripe et le traitement des réclamations.</span></label><button class="button-link">Configurer mon compte de paiement</button></form><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','refresh');?><button class="button-link secondary">Vérifier mon compte Stripe</button></form><?php endif;?></section>
<?php endif; ?>
<?php elseif($section==='books'):?><?php if(!$enabled):?><section class="seller-card"><p>Les nouvelles commandes en ligne ne sont pas encore ouvertes.</p></section><?php else:?>
<section class="seller-card sales-panel"><h2>Mes livres papier</h2><p>Seuls les livres validés et publiés par la Librairie peuvent être vendus en ligne.</p><p><strong>Commandes avec livraison :</strong> la Librairie vous transmettra le bon d’envoi après confirmation du paiement. Attendez de le recevoir avant d’expédier le livre. Vous devrez ensuite transmettre la preuve de dépôt.</p><p>Indiquez le poids du livre avec son emballage et son épaisseur. Les frais de Lettre verte suivie sont calculés automatiquement. La vente en ligne est limitée aux plis admissibles (2 kg et 3 cm maximum).</p><?php if(!$books):?><p>Aucun livre papier proposé.</p><?php endif;?>
<?php foreach($books as $b):?><article class="sales-item"><h3><?=order_e($b['title'])?></h3><?php if($b['status']!=='published'):?><p><?=order_e(match($b['status']){'pending'=>'En attente de validation par la Librairie','rejected'=>'Refusé par la Librairie','hidden'=>'Masqué par la Librairie',default=>'Non publié'})?>. La vente en ligne n’est pas disponible.</p></article><?php continue;endif;?><?php if($b['weight_grams']&&$b['thickness_mm']&&(int)$b['price_cents']>0):try{?><p>Affranchissement actuel : <strong><?=order_money(LetterTrackedPricing::cents((int)$b['weight_grams'],(int)$b['thickness_mm'],(int)$b['price_cents']))?></strong></p><?php }catch(Throwable){}endif;?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','offer');order_hidden('id',(string)$b['id']);?><label>Poids emballé (g)<input type="number" name="grams" min="1" max="2000" required value="<?=order_e($b['weight_grams']??'')?>"></label><label>Épaisseur emballée (mm)<input type="number" name="thickness" min="1" max="30" required value="<?=order_e($b['thickness_mm']??'')?>"></label><label>Délai maximal de livraison (jours)<input type="number" name="days" min="1" max="30" required value="<?=order_e($b['delivery_days']??7)?>"></label><label class="seller-check"><input type="checkbox" name="enabled" value="1" <?=!empty($b['enabled'])?'checked':''?>><span>J’ai le livre disponible et j’active la vente en ligne.</span></label><label class="seller-check"><input type="checkbox" name="pickup" value="1" <?=!empty($b['pickup_enabled'])?'checked':''?>><span>Proposer aussi la remise en mains propres, sans frais de port.</span></label><label>Commune de remise (si activée)<input name="pickup_city" maxlength="100" value="<?=order_e($b['pickup_city']??'')?>" placeholder="Ex. Metz"></label><button class="button-link secondary">Enregistrer</button></form></article><?php endforeach;?></section>
<?php endif;?>
<?php elseif($section==='listings'):?>
<section class="seller-card sales-panel"><h2>Mes fiches et QR codes</h2><?php if(!$listings):?><p>Aucune fiche proposée.</p><?php endif;?><?php foreach($listings as $b):?><article class="seller-return"><h3><?=order_e($b['title'])?></h3><p><?=order_e(match($b['status']){'published'=>'Publiée','pending'=>'En attente de validation','rejected'=>'Refusée','hidden'=>'Masquée',default=>'Non publiée'})?></p><?php if(in_array($b['book_format'],['ebook','both'],true)):?><p><?=$b['has_epub']?'EPUB original enregistré en privé.':'EPUB original absent ; vente numérique indisponible.'?></p><?php endif;?><p class="sales-qr-actions"><a class="button-link secondary" href="/livre-media.php?id=<?=(int)$b['id']?>&amp;type=png">QR PNG</a> <a class="button-link secondary" href="/livre-media.php?id=<?=(int)$b['id']?>&amp;type=svg">QR SVG</a></p></article><?php endforeach;?></section>
<?php else:?>
<section class="sales-orders" aria-labelledby="sales-orders-title"><h2 id="sales-orders-title">Mes commandes</h2><?php if(!$orders):?><section class="seller-card"><p>Aucune commande.</p></section><?php endif;?>
<?php foreach($orders as $o):
 $state=$o['payment_state'];$status=['paid'=>'Paiement confirmé','pending'=>'Paiement en attente','expired'=>'Session expirée','refunded'=>'Remboursé','partial_refund'=>'Remboursement partiel','disputed'=>'Paiement contesté'][$state]??'Indisponible';
 $tone=match($state){'paid'=>'good','pending','partial_refund'=>'waiting','disputed'=>'danger',default=>'neutral'};
 $method=match($o['delivery_method']){'pickup'=>'Remise en mains propres','ebook'=>'Livre numérique',default=>'Lettre suivie'};
 $delivery=match($o['fulfillment']){'delivered'=>'Terminé','shipped'=>'Expédié',default=>$o['delivery_method']==='pickup'?'Rendez-vous à convenir':($o['delivery_method']==='ebook'?'Téléchargement':'En préparation')};
 ?><details class="sales-order seller-card" id="order-<?=order_e($o['ref'])?>"<?=$ref===$o['ref']?' open':''?>>
 <summary><span class="sales-order-top"><span class="sales-title"><?=order_e($o['title'])?></span><strong class="sales-price"><?=order_money((int)$o['book_cents']+(int)$o['shipping_cents'])?></strong></span>
 <span class="sales-order-meta"><span class="tracking-badge tracking-badge--<?=$tone?>"><?=order_e($status)?></span><span><?=order_e($method)?></span><?php if($o['claim_state']==='open'):?><strong class="sales-claim">Réclamation en cours</strong><?php endif;?></span>
 <span class="sales-detail-label">Détails et actions</span></summary>
 <div class="sales-order-body"><dl class="tracking-facts"><div class="tracking-facts-wide"><dt>Référence</dt><dd class="order-code"><?=order_e($o['ref'])?></dd></div><div><dt>Statut de remise</dt><dd><?=order_e($delivery)?></dd></div><div><dt>Commission hors livraison</dt><dd><?=order_money((int)$o['commission_cents'])?></dd></div><?php if($o['tracking']):?><div class="tracking-facts-wide"><dt>Suivi</dt><dd><?=order_e($o['carrier'])?> · <?=order_e($o['tracking'])?></dd></div><?php endif;?></dl>
<?php if($o['delivery_method']==='post'&&$o['payment_state']==='paid'&&$o['fulfillment']==='awaiting'&&$o['claim_state']!=='open'&&$enabled):$addr=json_decode((string)$o['shipping_json'],true);?><h3>Préparer l’envoi</h3><p class="order-note"><strong>Attendez le bon d’envoi transmis par la Librairie.</strong> Une fois le colis déposé, renseignez le suivi et joignez le justificatif de dépôt.</p><h3>Adresse de livraison</h3><p class="order-address"><?=order_e(implode("\n",array_filter([$addr['name']??'',$addr['line1']??'',$addr['line2']??'',trim(($addr['postal_code']??'').' '.($addr['city']??'')),'France'])))?></p><form method="post" enctype="multipart/form-data" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$o['ref']);order_hidden('action','ship');?><label>Transporteur<input name="carrier" value="La Poste" required maxlength="80"></label><label>Numéro de suivi<input name="tracking" required maxlength="100"></label><label>Preuve de dépôt obligatoire<input type="file" name="proof" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required aria-describedby="proof-note-<?=order_e($o['ref'])?>"></label><p class="order-note" id="proof-note-<?=order_e($o['ref'])?>">Photographiez ou numérisez le récépissé du transporteur indiquant le dépôt effectif et le numéro de suivi. PDF, JPEG ou PNG, 2 Mo maximum. Ce document est accessible seulement à la Librairie ; il n’est pas publié dans le suivi de l’acheteur.</p><button class="button-link">Déclarer l’expédition</button></form><?php endif;?>
<?php if($o['delivery_method']==='post'&&$o['fulfillment']!=='awaiting'):?><p><?=!empty($o['proof_received'])?'Justificatif d’envoi transmis à la Librairie.':'Justificatif non disponible pour cette commande antérieure.'?></p><?php endif;?>
<?php if($o['delivery_method']==='pickup'&&$o['payment_state']==='paid')order_pickup_panel($s,$o,$csrf,'seller',$enabled);?>
<?php if($o['claim_state']!=='none'):?><h3>Réclamation</h3><?php order_messages($s,$o['ref']);if($o['claim_state']==='open'):?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$o['ref']);order_hidden('action','respond');?><label>Votre réponse<textarea name="message" maxlength="2000" required></textarea></label><button class="button-link">Répondre</button></form><?php endif;endif;?></div></details><?php endforeach;?></section>
<?php endif;order_foot();
