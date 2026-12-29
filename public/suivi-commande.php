<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
require_once dirname(__DIR__).'/src/views/online-order-ui.php';
order_headers();$csrf=Csrf::token();$err='';$o=null;$s=null;
$ref=is_string($_GET['ref']??null)?$_GET['ref']:'';
try{
 $s=OnlineBookOrders::fromConfig($pdo,$config);
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!Csrf::validate(order_post('csrf')))throw new InvalidArgumentException('Session expirée.');
  $ref=order_post('ref');
  if(order_post('action')==='login'){
   $code=trim(order_post('code'));if(!$s->buyer($ref,$code))throw new InvalidArgumentException('Informations de suivi incorrectes.');
   session_regenerate_id(true);$_SESSION['online_buyer'][$ref]=$code;
  }else{
   $code=(string)($_SESSION['online_buyer'][$ref]??SiteAccounts::get()->linkedBuyerCode($ref)??'');if(!$s->buyer($ref,$code))throw new InvalidArgumentException('Accès refusé.');
   match(order_post('action')){
    'link'=>SiteAccounts::get()->linkBuyerOrder($ref,$code,$s)?:throw new InvalidArgumentException('Connectez-vous pour enregistrer cette commande.'),
    'receive'=>$s->receive($ref,$code),
    'pickup-message'=>$s->pickupMessage($ref,'buyer',$code,order_post('message')),
    'claim'=>$s->claim($ref,$code,order_post('reason'),order_post('message')),
    'respond'=>$s->respond($ref,'buyer',$code,order_post('message')),
    default=>throw new InvalidArgumentException('Action inconnue.')
   };
  }
  header('Location: /suivi-commande.php?ref='.rawurlencode($ref),true,303);exit;
 }
 $code=(string)($_SESSION['online_buyer'][$ref]??SiteAccounts::get()->linkedBuyerCode($ref)??'');$o=$s->buyer($ref,$code);
 if($o&&OnlineBookOrders::configured($config)){try{$o=$s->reconcile($ref);}catch(Throwable){$err='La dernière vérification Stripe est momentanément indisponible. Le statut enregistré est affiché.';}}
}catch(InvalidArgumentException $x){$err=$x->getMessage();http_response_code(422);}
catch(Throwable){$err='Accès momentanément indisponible.';http_response_code(503);}
order_head('Suivre ma commande','order-tracking');?>
<?php if($err):?><p role="alert" class="error-box"><?=order_e($err)?></p><?php endif;?>
<?php if(!$o):?><section class="seller-card tracking-login"><h2>Retrouver ma commande</h2><p class="tracking-muted">Renseignez les informations privées reçues lors de votre commande.</p><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','login');?><label>Référence<input name="ref" required maxlength="32" value="<?=order_e($ref)?>"></label><label>Code privé de suivi<input name="code" type="password" maxlength="48" required autocomplete="off"></label><button class="button-link">Accéder au suivi</button></form><p class="recovery-link"><a href="/recuperer-acces.php?type=buyer&amp;ref=<?=order_e(rawurlencode($ref))?>">Code de suivi oublié ?</a></p></section>
<?php else:?><div class="tracking-layout"><div class="tracking-main"><?php order_tracking_summary($o,$code);?><?php if(SiteAccounts::get()->current('buyer')):?><section class="seller-card"><h2>Mon compte lecteur</h2><?php if(in_array($ref,SiteAccounts::get()->buyerRefs(),true)&&$s->buyer($ref,SiteAccounts::get()->linkedBuyerCode($ref)??'')):?><p>Cette commande est enregistrée dans votre compte.</p><a href="/compte.php?role=buyer">Mes commandes</a><?php else:?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);order_hidden('action','link');?><button class="button-link secondary">Ajouter cette commande à mon compte</button></form><?php endif;?></section><?php else:?><p><a href="/compte.php?role=buyer">Se connecter pour retrouver mes commandes</a></p><?php endif;?>
<?php if($o['payment_state']==='pending'&&OnlineBookOrders::configured($config)):?><section class="seller-card tracking-next"><h2>Finaliser la commande</h2><form method="post" action="/commande.php" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('action','checkout');order_hidden('ref',$ref);?><button class="button-link">Reprendre le paiement</button></form></section><?php endif;?>
<?php if($o['delivery_method']==='pickup'&&$o['payment_state']==='paid')order_tracking_pickup($s,$o,$csrf,OnlineBookOrders::configured($config),$code);?>
<?php if($o['delivery_method']==='ebook'&&$o['payment_state']==='paid'&&OnlineBookOrders::configured($config)):?><section class="seller-card tracking-next"><h2>Mon livre numérique</h2><p>Téléchargez votre exemplaire EPUB personnalisé. Conservez-le pour votre usage personnel ; il contient un marquage associé à votre commande.</p><form method="post" action="/telecharger-ebook.php" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);?><button class="button-link">Télécharger mon EPUB</button></form></section><?php endif;?>
<?php if($o['delivery_method']==='post'&&$o['payment_state']==='paid')order_tracking_delivery($o,$csrf);?></div>
<?php if(in_array($o['payment_state'],['paid','partial_refund','disputed'],true)):?><section class="seller-card tracking-help" aria-labelledby="tracking-help-heading"><h2 id="tracking-help-heading">Besoin d’aide ?</h2><?php if($o['claim_state']==='open'):?><?php order_messages($s,$ref);?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);order_hidden('action','respond');?><label>Message complémentaire<textarea name="message" maxlength="2000" required></textarea></label><button class="button-link">Envoyer</button></form><?php else:?><?php if($o['claim_state']==='closed')order_messages($s,$ref);?><form method="post" class="order-form"><?php order_hidden('csrf',$csrf);order_hidden('ref',$ref);order_hidden('action','claim');?><label>Motif<select name="reason"><option value="non_delivery">Livre non reçu</option><option value="defect">Livre non conforme ou endommagé</option><option value="withdrawal">Rétractation</option><option value="other">Autre problème</option></select></label><label>Expliquez votre demande<textarea name="message" minlength="5" maxlength="2000" required></textarea></label><button class="button-link">Signaler un problème</button></form><?php endif;?><p>La Librairie facilite les échanges et le remboursement lorsqu’il est justifié, sans supprimer les recours légaux ni ceux auprès de votre banque.</p></section><?php endif;?>
</div><?php endif;order_foot();
