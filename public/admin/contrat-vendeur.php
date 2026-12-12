<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__,2).'/src/bootstrap.php';AdminAuth::enforce($config);
header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
require_once dirname(__DIR__,2).'/src/SellerAgreementPdf.php';
try{
 $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 $service=new SellerRegistrations($pdo,SellerRegistrationCrypto::load($config));$row=$id?$service->get((int)$id):null;
 if(!$row||!in_array($row['status'],['ready','sent'],true))throw new InvalidArgumentException('Dossier non validé.');
 $p=(new SellerCommissions($pdo))->profile($row['seller_key']);
 if($p['own']||$p['agreement'])throw new InvalidArgumentException('Aucune nouvelle convention externe nécessaire.');
 $row['commission_bps']=(int)$row['contract_bps'];
 $pdf=SellerAgreementPdf::generate($row,SellerRegistrationCrypto::operator($config));
 header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="convention-vendeur-'.(int)$id.'.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;
}catch(InvalidArgumentException $ex){http_response_code(422);echo $ex->getMessage();}
catch(Throwable $ex){http_response_code(503);echo 'Le coffre ou la génération du document est indisponible.';}
