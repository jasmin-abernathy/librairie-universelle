<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
header('Cache-Control: no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit;}
if(!OnlineBookOrders::configured($config)){http_response_code(503);exit;}
try{
 $p=realpath((string)$config['stripe_online_webhook_path']);$root=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
 if(!$p||!is_file($p)||($root&&str_starts_with($p,$root.'/'))){http_response_code(503);exit;}
 $body=file_get_contents('php://input',false,null,0,1048577);$sig=(string)($_SERVER['HTTP_STRIPE_SIGNATURE']??'');
 if(!is_string($body)||!StripeOnlineGateway::validWebhook($body,$sig,trim((string)file_get_contents($p)))){http_response_code(400);exit;}
 $event=json_decode($body,true,512,JSON_THROW_ON_ERROR);
 if(!is_array($event)){http_response_code(400);exit;}
 OnlineBookOrders::fromConfig($pdo,$config)->webhook($event);http_response_code(204);
}catch(Throwable){http_response_code(503);}
