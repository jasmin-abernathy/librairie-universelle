<?php
declare(strict_types=1);
require __DIR__.'/../src/AuthorBookListings.php';
require __DIR__.'/../src/OfficialSiretLookup.php';
require __DIR__.'/../src/SellerRegistrations.php';
require __DIR__.'/../src/SellerAgreementPdf.php';
function check(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);}
function refuses(callable $fn):void{try{$fn();}catch(InvalidArgumentException|RuntimeException $e){return;}throw new RuntimeException('Action non autorisée effectuée');}
$dir=sys_get_temp_dir().'/seller-registration-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);$config=['database_path'=>$dir.'/app.sqlite'];
try{
 $pdo=new PDO('sqlite:'.$config['database_path'],null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec(file_get_contents(__DIR__.'/../database/schema.sql'));
 refuses(fn()=>SellerRegistrationCrypto::load($config));
 SellerRegistrationCrypto::initialize($config,$pdo);SellerRegistrationCrypto::initialize($config,$pdo);$crypto=SellerRegistrationCrypto::load($config);
 check((fileperms($dir.'/seller-registration.key')&0777)===0600,'Clé lisible par un tiers');
 $s=new SellerRegistrations($pdo,$crypto);
 $input=['seller_type'=>'individual','seller_legal_name'=>'Camille Inscription Test','seller_postal_address'=>'Adresse contractuelle fictive pour la recette','private_email'=>'private-seller@example.invalid','seller_phone'=>'+33 6 00 00 00 00','authority_confirmed'=>'1','terms_confirmed'=>'1','privacy_confirmed'=>'1'];
 $bad=$input;$bad['authority_confirmed']='0';refuses(fn()=>$s->submit($bad));
 $id=$s->submit($input);check(is_int($id)&&$s->countPending()===1,'Dossier pas reçu');
 $raw=$pdo->query('SELECT * FROM seller_registrations')->fetch();
 check(!str_contains($raw['identity_cipher'],$input['private_email'])&&!str_contains($raw['identity_cipher'],$input['seller_legal_name'])&&$raw['email_tag']!==$input['private_email'],'Identité en clair');
 refuses(fn()=>$crypto->decrypt('other-seller',$raw['identity_cipher']));
 $corrupt=base64_decode($raw['identity_cipher']);$corrupt[30]=chr(ord($corrupt[30])^1);
 refuses(fn()=>$crypto->decrypt($raw['seller_key'],base64_encode($corrupt)));
 check($s->get($id)['private_email']===$input['private_email'],'Déchiffrement');
 check($s->submit($input)===null&&$s->countPending()===1,'Doublon ou écrasement');
 check((int)$pdo->query('SELECT COUNT(*) FROM author_book_listings')->fetchColumn()===0,'Livre fictif créé');
 refuses(fn()=>$s->approve($id,'INVALID',true));refuses(fn()=>$s->review($id,'contact','standard',300,false));
 $s->review($id,'visual','custom',150,true);
 check($s->get($id)['status']==='ready'&&(int)$s->get($id)['contract_bps']===150,'Contrat non prêt');
 if(is_executable('/usr/bin/gs')&&function_exists('proc_open')){
  $data=$s->get($id);$data['commission_bps']=$data['contract_bps'];$pdf=SellerAgreementPdf::generate($data,'Librairie de recette, entreprise FICTIVE, adresse et identité contractuelles de test uniquement.');
  check(str_starts_with($pdf,'%PDF-')&&strlen($pdf)>2000,'PDF de contrat mémoire invalide');
 }
 $s->sent($id);$s->approve($id,'SIGN-FIXTURE-001',true);$row=$s->get($id);
 check($row['status']==='approved','Signature non enregistrée');
 $terms=new SellerCommissions($pdo);check($terms->profile($row['seller_key'])['current_bps']===150,'Taux signé perdu');
 $code=$terms->invite($row['seller_key']);check($s->approvedFor($terms->authenticate($code))['private_email']===$input['private_email'],'Profil non accessible après signature');
 // Refusal and retention on a separate fictitious candidate.
 $second=$input;$second['private_email']='other@example.invalid';$second['seller_legal_name']='Autre Vendeur Test';$id2=$s->submit($second);$s->reject($id2);
 $pdo->prepare("UPDATE seller_registrations SET created_at='2020-01-01' WHERE id=?")->execute([$id2]);$s->purgeExpired();check($s->get($id2)===null,'Dossier ancien retenu');
 $professional=$input;$professional['private_email']='pro@example.invalid';$professional['seller_type']='professional';$professional['seller_capacity']='Gérante';$professional['siret']='12345678900012';$professional['selected_company_siret']='12345678900012';
 $lookup=new OfficialSiretLookup(static fn(string $url):array=>['results'=>[['siren'=>'123456789','nom_complet'=>'SOCIETE FICTIVE','etat_administratif'=>'A','siege'=>['siret'=>'12345678900012','etat_administratif'=>'A']]]]);
 $pr=new SellerRegistrations($pdo,$crypto,$lookup);$id3=$pr->submit($professional);
 check($pr->get($id3)['registered_company_name']==='SOCIETE FICTIVE','Registre pro non utilisé');
 refuses(fn()=>$pr->review($id3,'contact','standard',300,true));$pr->review($id3,'registry_and_contact','standard',300,true);
 echo "Inscription vendeur : coffre chiffré authentifié, refus sans clé, identité officielle, vérification, PDF mémoire, signature, accès et rétention OK\n";
}finally{unset($pdo);foreach(glob($dir.'/*')?:[] as $file)@unlink($file);@rmdir($dir);}
