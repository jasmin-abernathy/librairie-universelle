<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Isbn.php';
require dirname(__DIR__).'/src/OfficialSiretLookup.php';
require dirname(__DIR__).'/src/AuthorBookListings.php';
require dirname(__DIR__).'/src/BookshopPartnerships.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec((string)file_get_contents(dirname(__DIR__).'/database/schema.sql'));
$s=new BookshopPartnerships($pdo);
$check=static function(bool $v,string $msg):void{if(!$v)throw new RuntimeException($msg);};
$deny=static function(callable $fn):void{try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException('Action non autorisée acceptée');};
$input=['name'=>'Librairie test','city'=>'Metz','postcode'=>'57000','address'=>'Adresse professionnelle','email'=>'shop@example.org','software'=>'csv','contact'=>'1','consent'=>'1'];
$id=$s->apply($input);
$check($s->publicPartners()===[],'Demande publiée sans accord');
$deny(fn()=>$s->approve($id,['verified'=>'1','catalogue'=>'1','agreement_ref'=>'test']));
$s->approve($id,['verified'=>'1','contact'=>'1']);
$check(count($s->publicPartners(true))===1,'Contact volontaire absent');
$t=$s->issue($id);$check((int)$s->authenticate($t)['id']===$id,'Accès invalide');
$deny(fn()=>$s->submitOffer($id,['kind'=>'catalogue']));
$full=$input;$full['email']='other@example.org';$full['name']='Librairie B';$full['catalogue']='1';$full['distribution']='1';
$b=$s->apply($full);$deny(fn()=>$s->approve($b,['verified'=>'1','catalogue'=>'1']));
$s->approve($b,['verified'=>'1','catalogue'=>'1','distribution'=>'1','agreement_ref'=>'Convention test','territory_id'=>'15']);
$check(count($s->publicPartners(true))===1,'Contact non approuvé publié');
$offer=['kind'=>'catalogue','title'=>'Ouvrage test','author'=>'Auteur','isbn'=>'9782070409228','price'=>'12,50','condition'=>'new','availability'=>'available','confirmed'=>'1'];
$o=$s->submitOffer($b,$offer);$check($s->publicOffers()===[],'Offre non modérée publiée');
$s->moderate($o,true);$check(count($s->publicOffers('Ouvrage'))===1,'Offre approuvée absente');
$s->hideOffer($id,$o);$check(count($s->publicOffers())===1,'Autre librairie a masqué une offre');
$deny(fn()=>$s->submitOffer($b,['kind'=>'author','author_id'=>'999','confirmed'=>'1']));
$authorSvc=new AuthorBookListings($pdo);
$valid=[
'title'=>'Un livre indépendant','author_name'=>'Autrice publique','subtitle'=>'',
'description'=>'Un livre descriptif de test dont le synopsis est suffisamment long pour le catalogue public.',
'book_format'=>'both','isbn'=>'','price'=>'15,50','ebook_price'=>'8,00','seller_type'=>'individual',
'private_email'=>'secret@example.org','public_email'=>'public@example.org',
'seller_legal_name'=>'Camille Exemple','seller_postal_address'=>'12 rue du Livre, 57000 Metz, France',
'seller_phone'=>'+33 6 12 34 56 78',
'seller_url'=>'https://example.org/acheter','rights_confirmed'=>'1',
'public_contact_confirmed'=>'1','seller_responsibility_confirmed'=>'1'];

$bookId=$authorSvc->submit($valid);
$deny(fn()=>$s->submitOffer($b,['kind'=>'author','author_id'=>(string)$bookId,'confirmed'=>'1','availability'=>'available']));
$authorSvc->recordSignature($bookId,'TEST-AGREEMENT');$authorSvc->moderate($bookId,'publish','Contenu du livre fictif examiné',true);
$dist=$s->submitOffer($b,['kind'=>'author','author_id'=>(string)$bookId,'confirmed'=>'1','availability'=>'available']);
$s->moderate($dist,true);$check((int)$s->publicOffers('',null,$bookId)[0]['price_cents']===1550,'Prix auteur non repris');
$authorSvc->moderate($bookId,'hide');$check($s->publicOffers('',null,$bookId)===[],'Livre auteur masqué encore proposé');
$s->suspend($b,'paused');$check($s->publicOffers()===[],'Offre suspendue encore visible');
$s->suspend($id,'paused');$check($s->authenticate($t)===null&&$s->publicPartners()===[],'Retrait des accès ou du consentement incomplet');
echo "Bookshop partnerships: OK\n";
