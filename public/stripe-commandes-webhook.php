<?php
declare(strict_types=1);
header('Cache-Control: no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit;}
$mode=is_string($_GET['mode']??null)?$_GET['mode']:'';
if(!in_array($mode,['live','test'],true)){http_response_code(400);exit;}
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
try{
 $config=require dirname(__DIR__).'/config/app.php';
 $paths=OnlineBookOrders::modeConfig($config,$mode);
 $secret=StripeOnlineGateway::privateSecret($paths['webhook']);
 $body=file_get_contents('php://input',false,null,0,1048577);$sig=(string)($_SERVER['HTTP_STRIPE_SIGNATURE']??'');
 if(!is_string($body)||!StripeOnlineGateway::validWebhook($body,$sig,$secret)){http_response_code(400);exit;}
 $event=json_decode($body,true,512,JSON_THROW_ON_ERROR);
 if(!is_array($event)){http_response_code(400);exit;}
 if(($event['livemode']??null)!==($mode==='live')){http_response_code(204);exit;}
 // Only open the database after checking the Stripe signature and mode.
 [$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
 OnlineBookOrders::fromWebhookConfig($pdo,$config,$mode)->webhook($event);http_response_code(204);
}catch(Throwable){http_response_code(503);}
