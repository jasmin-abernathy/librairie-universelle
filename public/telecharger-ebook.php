<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/OnlineBookOrders.php';
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'||!Csrf::validate($_POST['csrf']??null)||!OnlineBookOrders::configured($config)){http_response_code(403);exit('Téléchargement non autorisé.');}
$ref=is_string($_POST['ref']??null)?$_POST['ref']:'';
$code=(string)($_SESSION['online_buyer'][$ref]??SiteAccounts::get()->linkedBuyerCode($ref)??'');
try{
 $bytes=OnlineBookOrders::fromConfig($pdo,$config)->downloadEbook($ref,$code);
 header('Content-Type: application/epub+zip');header('Content-Disposition: attachment; filename="livre-'.$ref.'.epub"');header('Content-Length: '.strlen($bytes));echo $bytes;
}catch(InvalidArgumentException){http_response_code(403);echo 'Téléchargement non autorisé ou paiement non confirmé.';}
catch(Throwable){http_response_code(503);echo 'Téléchargement momentanément indisponible. Réessayez depuis votre suivi de commande.';}
