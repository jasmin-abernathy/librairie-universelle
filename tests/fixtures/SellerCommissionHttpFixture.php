<?php
declare(strict_types=1);
[$config,$pdo]=require __DIR__.'/../../src/bootstrap.php';
$token=AdminAccounts::setupToken($pdo);
AdminAccounts::createFirst($pdo,$token,'fixture-admin@example.invalid','fixture-only-very-strong-password');
$key='individual:fixture-http';
$pdo->prepare("INSERT INTO author_book_listings(status,title,author_name,description,book_format,price_cents,ebook_price_cents,seller_type,private_email,seller_key,seller_legal_name,seller_postal_address,public_email,rights_confirmed,public_contact_confirmed,seller_responsibility_confirmed) VALUES('published','Livre fictif de recette','Autrice de recette','Synopsis fictif pour recette isolée','both',1500,500,'individual','fixture@example.invalid',?,'Vendeuse test','Adresse de recette uniquement','fixture-public@example.invalid',1,1,1)")->execute([$key]);
$id=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO seller_agreements(seller_key,signed_at,signature_reference) VALUES(?,'2020-01-01 00:00:00','FIXTURE-CONTRACT')")->execute([$key]);
$s=new SellerCommissions($pdo);$q=array_key_first($s->availableQuarters($key));
$month=1+3*((int)substr($q,-1)-1);$paidAt=sprintf('%04d-%02d-02 12:00:00',(int)substr($q,0,4),$month);
$s->recordPaidEbook('FIXTURE-ORDER-LINE',$id,500,$paidAt);
echo json_encode(['id'=>$id,'quarter'=>$q,'code'=>$s->invite($key)]);
