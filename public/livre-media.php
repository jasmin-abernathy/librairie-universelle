<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
$service=new AuthorBookListings($pdo);
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$type=is_string($_GET['type']??null)?$_GET['type']:'';
header('Cache-Control: private, no-store');header('X-Robots-Tag: noindex, nofollow');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
if(!$id||!in_array($type,['cover','png','svg'],true)){http_response_code(404);exit;}
$public=(bool)$service->visible((int)$id,'',1);
$private=false;
if(!$public){
 Csrf::token();$record=$service->contractData((int)$id);
 $private=$record&&(AdminAccounts::signedIn()||in_array((int)$id,(array)($_SESSION['author_listing_receipts']??[]),true));
 if($record&&!$private){
  try{$seller=(new SellerCommissions($pdo))->authenticate((string)($_SESSION['seller_commission_code']??''));$private=$seller&&hash_equals((string)$record['seller_key'],$seller);}catch(Throwable){}
 }
 if(!$private){http_response_code(404);exit;}
}
try{
 if($type==='cover'){
  $bytes=$service->cover((int)$id,$private);if($bytes===null){http_response_code(404);exit;}
  header('Content-Type: image/jpeg');
 }else{
  $bytes=AuthorBookMedia::qr($config,(int)$id,$type);
  header('Content-Type: '.($type==='png'?'image/png':'image/svg+xml'));
  if($type==='svg'||($_GET['preview']??null)!=='1')header('Content-Disposition: attachment; filename="livre-'.$id.'-qr.'.$type.'"');
  header("Content-Security-Policy: default-src 'none'; sandbox");
 }
 header('Content-Length: '.strlen($bytes));echo $bytes;
}catch(Throwable){http_response_code(503);exit;}
