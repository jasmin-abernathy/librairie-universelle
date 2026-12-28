<?php
declare(strict_types=1);
/** No write to Stripe: register sandbox destinations explicitly in Workbench. */
if(PHP_SAPI!=='cli')exit(1);
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
try{
 $config=require dirname(__DIR__).'/config/app.php';
 if(($argv[1]??'')!=='test'||($config['env']??'production')==='production')throw new RuntimeException('Bac à sable uniquement.');
 $url=OnlineBookOrders::origin($config).'/stripe-commandes-webhook.php';
 echo "Configurer les deux destinations de test dans Stripe Workbench : $url\n";
 echo "Snapshot : comptes connectés, version ".StripeOnlineGateway::API_VERSION."\n";
 echo "checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, checkout.session.expired, payment_intent.succeeded, payment_intent.payment_failed, charge.refunded, charge.dispute.created, charge.dispute.updated, charge.dispute.closed, payout.failed\n";
 echo "Thin : comptes connectés, v2.core.account.updated, v2.core.account[requirements].updated, v2.core.account[configuration.merchant].capability_status_updated, v2.core.account[configuration.customer].capability_status_updated\n";
 echo "Renseigner les deux secrets dans les variables d’environnement (jamais dans Git).\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}
