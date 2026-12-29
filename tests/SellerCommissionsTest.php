<?php
declare(strict_types=1);
require __DIR__.'/../src/AuthorBookListings.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec(file_get_contents(__DIR__.'/../database/schema.sql'));
$s=new SellerCommissions($pdo);$books=new AuthorBookListings($pdo);
function check(bool $v,string $why): void{if(!$v)throw new RuntimeException($why);}
function refuses(callable $fn): void{try{$fn();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Action invalide acceptée');}
function listing(PDO $pdo,string $siret,string $name): int{
 $key='professional:'.$siret;
 $pdo->prepare("INSERT INTO author_book_listings(status,title,author_name,description,book_format,price_cents,ebook_price_cents,seller_type,siret,registered_company_name,siret_verified_at,private_email,seller_key,seller_legal_name,seller_postal_address,public_email,rights_confirmed,public_contact_confirmed,seller_responsibility_confirmed) VALUES('pending',?,?,'Synopsis fictif pour recette isolée','both',1500,500,'professional',?,?,CURRENT_TIMESTAMP,'fixture@example.invalid',?,?,'Adresse fictive de recette','contact@example.invalid',1,1,1)")
 ->execute([$name,$name,$siret,$name,$key,$name]);return (int)$pdo->lastInsertId();
}
$legacy=listing($pdo,'12345678900012','Vendeur externe test');
$book=$books->contractData($legacy);$key=$book['seller_key'];
$pdo->prepare("INSERT INTO seller_agreements(seller_key,signed_at,signature_reference) VALUES(?,'2020-01-01 00:00:00','LEGACY')")->execute([$key]);
check($s->profile($key)['current_bps']===300&&$s->profile($key)['payment_days']===30,'Convention existante modifiée');
check($books->moderate($legacy,'publish','Contenu du livre fictif examiné',true),'Ancienne convention non publiable');
$s->policy($book,'custom',125,false);
check($s->profile($key)['current_bps']===300,'Projet de changement appliqué');
refuses(fn()=>$s->sign($book,'AVENANT',300));
$s->sign($book,'AVENANT',125);
check($s->profile($key)['current_bps']===300 && (int)$s->profile($key)['future']['rate_bps']===125,'Avenant rétroactif');
check((int)$s->profile($key)['future']['payment_days']===60,'Délai nouveau absent');
refuses(fn()=>$s->policy($book,'own',0,true));
$own=listing($pdo,SellerCommissions::OPERATOR_SIREN.'00032','Potager fixture');
$ownBook=$books->contractData($own);$ownKey=$ownBook['seller_key'];
refuses(fn()=>$books->moderate($own,'publish','Contenu du livre fictif examiné',true));
refuses(fn()=>$s->policy($ownBook,'own',0,false));
$s->policy($ownBook,'own',0,true);check($s->profile($ownKey)['current_bps']===0,'Ventes propres facturées');
check($books->moderate($own,'publish','Contenu du livre fictif examiné',true)&&count($books->visible($own))===1,'Ventes propres invisibles');
check(count($books->visibleEbooks('Potager fixture'))===1,'Vente propre EPUB invisible');
refuses(fn()=>$s->invite($ownKey));refuses(fn()=>$s->sign($ownBook,'CONTRAT',0));
$other=listing($pdo,'23456789000013','Autre vendeur');
$otherBook=$books->contractData($other);$otherKey=$otherBook['seller_key'];
$s->policy($otherBook,'custom',0,false);
refuses(fn()=>$books->moderate($other,'publish','Contenu du livre fictif examiné',true));
$s->sign($otherBook,'GRATUITE',0);
check($s->profile($otherKey)['current_bps']===0&&$s->profile($otherKey)['payment_days']===60,'Taux particulier signé non accepté');
check($books->moderate($other,'publish','Contenu du livre fictif examiné',true),'Accord particulier non publié');
$token=$s->invite($key);check($s->authenticate($token)===$key,'Accès privé');
$token2=$s->invite($key);check($s->authenticate($token)===null&&$s->authenticate($token2)===$key,'Rotation');
$qs=$s->availableQuarters($key);$q=array_key_first($qs);
check($q!==null&&$q<SellerCommissions::quarter(),'Trimestre courant déclarable');
$month=1+3*((int)substr($q,-1)-1);$paidAt=sprintf('%04d-%02d-02 12:00:00',(int)substr($q,0,4),$month);
$s->recordPaidEbook('BOOK-ORDER-A',$legacy,500,$paidAt);$s->recordPaidEbook('BOOK-ORDER-A',$legacy,500,$paidAt);
$s->recordPaidEbook('BOOK-ORDER-B',$legacy,700,$paidAt);$s->refundEbook('BOOK-ORDER-B',100);$s->refundEbook('BOOK-ORDER-B',100);
refuses(fn()=>$s->recordPaidEbook('BOOK-ORDER-A',$legacy,900,$paidAt));
check($s->ebookTotals($key,$q)===['count'=>2,'cents'=>1100],'Ventes doubles ou remboursement mal compté');
check($s->ebookTotals($otherKey,$q)===['count'=>0,'cents'=>0],'Fuite inter-vendeur');
refuses(fn()=>$s->declare($key,SellerCommissions::quarter(),1,100));
$d=$s->declare($key,$q,2,1500);$row=$s->declarations($key)[0];
check((int)$row['commission_cents']===78&&(int)$row['ebook_total_cents']===1100&&(int)$row['paper_total_cents']===1500,'Calcul papier+EPUB');
refuses(fn()=>$s->declare($key,$q,0,0));
$today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Paris')));$issued=$today->format('Y-m-d');$due=$today->modify('+30 days')->format('Y-m-d');
refuses(fn()=>$s->invoice($key,$d,'FACTURE-TEST',80,$issued,$today->modify('+31 days')->format('Y-m-d')));
$s->refundEbook('BOOK-ORDER-A',500);
refuses(fn()=>$s->invoice($key,$d,'FACTURE-TEST',80,$issued,$due));
$s->refreshEbookDeclaration($key,$d);
check((int)$s->declarations($key)[0]['commission_cents']===63,'Rapprochement avant facture absent');
refuses(fn()=>$s->invoice($otherKey,$d,'FACTURE-TEST',80,$issued,$due));
$s->invoice($key,$d,'FACTURE-TEST',80,$issued,$due);
$row=$s->declarations($key)[0];check(str_contains(SellerCommissions::paymentUrl($row),'reference=FACTURE-TEST&montant=0.80'),'Lien ponctuel facture');
check(!SellerCommissions::overdue($row,$due)&&SellerCommissions::overdue($row,$today->modify('+31 days')->format('Y-m-d')),'Échéance');
$s->paid($key,$d);check(SellerCommissions::paymentUrl($s->declarations($key)[0])===null,'Facture réglée encore payable');
$s->revoke($key);check($s->authenticate($token2)===null,'Révocation');
check(SellerCommissions::percent(0)==='0 %'&&SellerCommissions::percent(125)==='1,25 %','Affichage des taux');
echo "Vendeurs : conventions, taux signés et échéances, ventes propres, accès révocable, registre EPUB idempotent, déclaration papier, facture volontaire et retard OK\n";
