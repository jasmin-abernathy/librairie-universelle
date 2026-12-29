<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
require_once dirname(__DIR__).'/src/StripeOnlineEventQueue.php';
try{
 [$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
 $mode=OnlineBookOrders::contextMode($config);
 $s=OnlineBookOrders::fromWebhookConfig($pdo,$config,$mode);
 $n=(new StripeOnlineEventQueue($pdo,$mode==='live'))->drain(fn(array $e)=>$s->webhook($e));
 echo "Événements traités : $n\n";
}catch(Throwable $e){fwrite(STDERR,"Worker Stripe indisponible : ".get_class($e)."\n");exit(1);}
