<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__,2).'/src/bootstrap.php';
AdminAuth::enforce($config);
require_once dirname(__DIR__,2).'/src/OnlineBookOrders.php';
require_once dirname(__DIR__,2).'/src/views/online-order-ui.php';
order_headers();$csrf=Csrf::token();$err='';$orders=[];$s=null;
try{
 $s=OnlineBookOrders::fromConfig($pdo,$config);
 if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'&&isset($_GET['proof'])){
  $ref=is_string($_GET['proof'])?$_GET['proof']:'';
  $proof=$s->adminShippingProof($ref);
  $ext=match($proof['mime_type']??''){'application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png',default=>null};
  if(!$ext||!is_string($proof['content']??null)){http_response_code(404);exit('Justificatif introuvable.');}
  header('Content-Type: application/octet-stream');
  header('X-Content-Type-Options: nosniff');
  header('Content-Disposition: attachment; filename="preuve-envoi-'.$ref.'.'.$ext.'"');
  header('Content-Length: '.strlen($proof['content']));
  echo $proof['content'];exit;
 }
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!Csrf::validate(order_post('csrf')))throw new InvalidArgumentException('Session expirée.');
  $ref=order_post('ref');if(!$s->order($ref))throw new InvalidArgumentException('Commande introuvable.');
  match(order_post('action')){
   'refresh'=>$s->reconcile($ref),
   'respond'=>$s->respond($ref,'admin','',order_post('message')),
   'close'=>$s->closeClaim($ref,order_post('message')),
   'refund'=>$s->refund($ref,order_post('confirm')==='1'),
   default=>throw new InvalidArgumentException('Action inconnue.')
  };
  header('Location: /admin/commandes-en-ligne.php',true,303);exit;
 }
 $orders=$s->adminOrders();
}catch(InvalidArgumentException $x){$err=$x->getMessage();http_response_code(422);}
catch(Throwable){$err='Opération non confirmée. Vérifiez le dossier Stripe avant de réessayer.';http_response_code(503);}
order_head('Commandes et réclamations');?>
<p><a href="/admin/index.php">← Administration</a></p><?php if($err):?><p class="error-box" role="alert"><?=order_e($err)?></p><?php endif;?>
<section class="seller-card"><p>Le remboursement intégral est une action financière : vérifiez la demande, les éléments du vendeur et les droits de l’acheteur. Stripe rembourse la commission de plateforme et débite le compte vendeur.</p><?php if(!$orders):?><p>Aucune commande enregistrée.</p><?php endif;?>
<?php foreach($orders as $o):?><article class="seller-return"><?php order_status($o);?><p>Commission contractuelle : <?=order_money((int)$o['commission_cents'])?> · <?=SellerCommissions::percent((int)$o['rate_bps'])?></p><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$o['ref']);order_hidden('action','refresh');?><button class="button-link secondary">Rapprocher avec Stripe</button></form>
<?php if($o['delivery_method']==='post'&&$o['payment_state']==='paid'&&$o['fulfillment']==='awaiting'):?><p class="order-note"><strong>Bon d’envoi :</strong> vérifiez qu’il a été transmis au vendeur pour qu’il puisse expédier le livre.</p><?php endif;?>
<?php if($o['delivery_method']==='post'&&$o['fulfillment']!=='awaiting'):?><h3>Preuve d’envoi</h3><?php if(!empty($o['proof_received'])):?><p><a class="button-link secondary" href="/admin/commandes-en-ligne.php?proof=<?=order_e($o['ref'])?>">Télécharger le justificatif</a></p><?php else:?><p>Aucun justificatif enregistré (commande antérieure).</p><?php endif;endif;?>
<?php if($o['delivery_method']==='pickup'):?><h3>Rendez-vous et remise par code</h3><?php foreach($s->pickupMessages($o['ref']) as $m):?><p><?=order_e($m['actor'])?> : <?=order_e($m['message'])?></p><?php endforeach;endif;?>
<?php if($o['claim_state']!=='none'):?><?php order_messages($s,$o['ref']);if($o['claim_state']==='open'):?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$o['ref']);?><label>Réponse ou décision motivée<textarea name="message" required maxlength="2000"></textarea></label><div class="order-actions"><button class="button-link secondary" name="action" value="respond">Répondre</button><button class="button-link secondary" name="action" value="close">Clore la réclamation</button></div></form>
<?php if($o['payment_state']==='paid'):?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$o['ref']);order_hidden('action','refund');?><label class="seller-check"><input type="checkbox" required name="confirm" value="1"><span>Je confirme le remboursement intégral et la restitution de la commission.</span></label><button class="button-link">Rembourser avec Stripe</button></form><?php endif;endif;endif;?></article><?php endforeach;?></section>
<?php order_foot();
