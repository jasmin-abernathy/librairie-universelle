<?php
declare(strict_types=1);
header('Cache-Control: no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit;}
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
require_once dirname(__DIR__).'/src/StripeOnlineEventQueue.php';
try{
 $config=require dirname(__DIR__).'/config/app.php';
 if(!OnlineBookOrders::credentialsReady($config)){http_response_code(403);exit;}
 $mode=OnlineBookOrders::contextMode($config);
 if(isset($_GET['mode'])&&$_GET['mode']!==$mode){http_response_code(400);exit;}
 $paths=OnlineBookOrders::modeConfig($config,$mode);
 $body=file_get_contents('php://input',false,null,0,1048577);$sig=(string)($_SERVER['HTTP_STRIPE_SIGNATURE']??'');
 if(!is_string($body)||strlen($body)>1048576){http_response_code(400);exit;}
 $event=json_decode($body,true,512,JSON_THROW_ON_ERROR);
 if(!is_array($event)){http_response_code(400);exit;}
 $thin=is_string($event['type']??null)&&str_starts_with($event['type'],'v2.');
 $secret=$thin?$paths['thin_webhook']:$paths['webhook'];
 if(!StripeOnlineGateway::validWebhook($body,$sig,$secret)||($event['livemode']??null)!==($mode==='live')){http_response_code(400);exit;}
 if(!StripeOnlineEventQueue::supported((string)$event['type'])){http_response_code(204);exit;}
 [$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
 (new StripeOnlineEventQueue($pdo,$mode==='live'))->enqueue($event);
 http_response_code(204);
}catch(JsonException|InvalidArgumentException){http_response_code(400);}
catch(Throwable){http_response_code(503);}
