<?php
declare(strict_types=1);
/** CLI-only setup. Never emits the signing secret. Requires an already deployed receiver. */
if(PHP_SAPI!=='cli')exit(1);
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
$mode=$argv[1]??'';
if(!in_array($mode,['test','live'],true)){fwrite(STDERR,"Usage: php bin/configure-stripe-webhook.php test|live\n");exit(1);}
try{
 $config=require dirname(__DIR__).'/config/app.php';
 $paths=OnlineBookOrders::modeConfig($config,$mode);
 $api=new StripeOnlineGateway($paths['key'],$mode==='live');
 $url=OnlineBookOrders::ORIGIN.'/stripe-commandes-webhook.php?mode='.$mode;
 $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>10]);
 curl_exec($ch);if(curl_getinfo($ch,CURLINFO_HTTP_CODE)!==405)throw new RuntimeException('Déployez d’abord le récepteur.');
 $events=['account.updated','checkout.session.completed','checkout.session.expired','charge.refunded','charge.dispute.created','charge.dispute.closed','charge.dispute.updated'];
 $cursor=null;
 do{
   $params=['limit'=>100];if($cursor)$params['starting_after']=$cursor;
   $list=$api->request('GET','/v1/webhook_endpoints',$params);
   foreach($list['data']??[] as $endpoint){
     $cursor=$endpoint['id']??null;
     if(($endpoint['url']??'')!==$url)continue;
     if(($endpoint['status']??'')!=='enabled'||array_diff($events,$endpoint['enabled_events']??[]))throw new RuntimeException('Endpoint existant à vérifier dans Stripe.');
     $secret=StripeOnlineGateway::privateSecret($paths['webhook']);
     if(!str_starts_with($secret,'whsec_'))throw new RuntimeException('Secret existant absent ou invalide.');
     echo "Endpoint déjà présent, secret privé disponible.\n";exit;
   }
 }while(!empty($list['has_more'])&&$cursor);
 if(is_file($paths['webhook']))throw new RuntimeException('Secret préexistant sans endpoint correspondant : ne pas écraser.');
 $dir=dirname($paths['webhook']);if(!is_dir($dir)||!is_writable($dir)||(fileperms($dir)&0077)!==0)throw new RuntimeException('Dossier privé non disponible.');
 $r=$api->request('POST','/v1/webhook_endpoints',['url'=>$url,'connect'=>'true','enabled_events'=>$events,'description'=>'Librairie universelle '.$mode],'librairie-webhook-'.$mode.'-20261226');
 $secret=(string)($r['secret']??'');if(!str_starts_with($secret,'whsec_'))throw new RuntimeException('Stripe n’a pas retourné de secret.');
 umask(0077);$file=fopen($paths['webhook'],'x');if(!$file)throw new RuntimeException('Secret non enregistré : vérifiez l’endpoint dans Stripe.');
 if(fwrite($file,$secret."\n")!==strlen($secret)+1){fclose($file);throw new RuntimeException('Écriture incomplète.');}fclose($file);chmod($paths['webhook'],0600);
 echo "Endpoint Connect $mode créé, secret enregistré en privé.\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}
