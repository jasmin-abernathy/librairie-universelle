<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__,2).'/src/bootstrap.php';
AdminAuth::enforce($config);
require_once dirname(__DIR__,2).'/src/AuthorBookEpub.php';
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
try{$bytes=$id?AuthorBookEpub::original($pdo,(int)$id):null;if($bytes===null){http_response_code(404);exit;}header('Content-Type: application/epub+zip');header('Content-Disposition: attachment; filename="livre-'.$id.'-original.epub"');header('Content-Length: '.strlen($bytes));echo $bytes;}catch(Throwable){http_response_code(503);}
