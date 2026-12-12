<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/VergerSocialDrm.php';
require __DIR__.'/fixtures/VergerEpubFixture.php';

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function rejects(callable $call, string $message): void { try { $call(); } catch (DomainException|InvalidArgumentException $e) { return; } throw new RuntimeException($message); }
function changeZip(string $path, callable $edit): void { $zip=new ZipArchive(); check($zip->open($path)===true,'ZIP fixture'); $edit($zip); check($zip->close(),'ZIP fixture close'); }
$dir = sys_get_temp_dir().'/verger-drm-test-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec(file_get_contents(dirname(__DIR__).'/database/schema.sql'));
    $service=new VergerSocialDrm($pdo);
    $original=$dir.'/original.epub'; vergerFixture($original);
    $originalHash=hash_file('sha256',$original);
    $empty=static function() use($dir): string {return tempnam($dir,'out-');};
    $out1=$empty(); $out2=$empty(); $out3=$empty();
    check($service->verify($original)['status']==='unmarked','Original détecté comme marqué.');
    $one=$service->issue($original,$out1,'SELLER01-CMD0001');
    $two=$service->issue($original,$out2,'SELLER01-CMD0002',true);
    $three=$service->issue($original,$out3,'SELLER01-CMD0001');
    check($one['copy_code']!==$two['copy_code']&&$one['copy_code']===$three['copy_code'],'Code distinct par achat, stable en réédition.');
    check(hash_file('sha256',$original)===$originalHash,'Original modifié.');
    check($service->verify($out1)['status']==='exact'&&$service->verify($out1)['reference']==='SELLER01-CMD0001','Vérification exacte.');
    check($service->verify($out2)['reference']==='SELLER01-CMD0002','Commande erronée.');
    check($service->verify($out3)['status']==='exact','Réédition non reconnue.');
    $archive=new ZipArchive(); check($archive->open($out1)===true,'Sortie invalide.');
    check($archive->getNameIndex(0)==='mimetype'&&$archive->statIndex(0)['comp_method']===ZipArchive::CM_STORE,'Mimetype non conforme.');
    $opf=$archive->getFromName('OPS/package.opf');
    check(str_contains($opf,'unique-identifier="pub-id"')&&str_contains($opf,'urn:uuid:ed1447d3-d8fd-4a7c-b0c0-cf715ab36a05'),'Identifiant original altéré.');
    check(str_contains($opf,$one['copy_code']),'Code OPF absent.');
    check($archive->getFromName('OPS/style.css')==='body {font-family: serif;}','CSS modifié.');
    foreach(['OPS/chapter one.xhtml','OPS/two.xhtml','OPS/nav.xhtml'] as $name) {
        $xml=$archive->getFromName($name);
        check(substr_count($xml,$one['copy_code'])===2&&!str_contains($xml,'SELLER01-CMD0001'),'Marquage redondant ou confidentialité incorrecte.');
        check(!str_contains($xml,'verger-social-drm-copy'),'Mention visible non demandée.');
    }
    check(str_contains($archive->getFromName('OPS/chapter one.xhtml'),'Le texte et ses accents : é à œ.'),'Texte source perdu.');
    $archive->close();
    check($archive->open($out2)===true,'EPUB visible illisible.');
    check(str_contains($archive->getFromName('OPS/two.xhtml'),'id="verger-social-drm-copy"')&&!str_contains($archive->getFromName('OPS/chapter one.xhtml'),'verger-social-drm-copy'),'Mention visible mal placée.');
    $archive->close();
    $repack=$dir.'/repacked.epub'; copy($out1,$repack);
    changeZip($repack,static fn($z)=>$z->setArchiveComment('Conteneur différent, ressources intactes.'));
    check($service->verify($repack)['status']==='repacked','Repakaging non reconnu.');
    $changed=$dir.'/changed.epub'; copy($out1,$changed);
    changeZip($changed,static fn($z)=>$z->addFromString('OPS/style.css','body {color: red;}'));
    check($service->verify($changed)['status']==='modified','Fichier altéré reconnu comme intact.');
    $conflict=$dir.'/conflict.epub'; copy($out1,$conflict);
    changeZip($conflict,static fn($z)=>$z->addFromString('OPS/two.xhtml',str_replace($one['copy_code'],$two['copy_code'],$z->getFromName('OPS/two.xhtml'))));
    check($service->verify($conflict)['status']==='conflict'&&$service->verify($conflict)['reference']===null,'Conflit attribué à une commande.');
    $other=$dir.'/other.epub'; copy($out1,$other); $unknown=VergerEpubWatermark::newCode();
    changeZip($other,static function($z)use($one,$unknown){foreach(['OPS/package.opf','OPS/chapter one.xhtml','OPS/two.xhtml','OPS/nav.xhtml'] as $name)$z->addFromString($name,str_replace($one['copy_code'],$unknown,$z->getFromName($name)));});
    check($service->verify($other)['status']==='unknown','Code non enregistré accepté.');
    rejects(fn()=>$service->issue($out1,$empty(),'SELLER01-CMD0003'),'Double marquage autorisé.');
    rejects(fn()=>$service->issue($original,$empty(),'buyer@example.org'),'Adresse e-mail acceptée.');
    // EPUB 2 legacy DOCTYPE, font/NCX support, and fixed-layout safety.
    $old=$dir.'/epub2.epub'; vergerFixture($old,true); $oldOut=$empty();
    $service->issue($old,$oldOut,'SELLER02-OLD'); check($service->verify($oldOut)['status']==='exact','EPUB 2 non reconnu.');
    $fixed=$dir.'/fixed.epub'; vergerFixture($fixed,false,true); $fixedOut=$empty();
    rejects(fn()=>$service->issue($fixed,$empty(),'SELLER01-FIXED',true),'Mention ajoutée à mise en page fixe.');
    $service->issue($fixed,$fixedOut,'SELLER01-FIXED'); check($service->verify($fixedOut)['status']==='exact','Marquage discret mise en page fixe refusé.');
    $bad=$dir.'/malformed.epub'; vergerFixture($bad,false,false,['OPS/two.xhtml'=>'<html><bad>']);
    rejects(fn()=>$service->verify($bad),'XML invalide accepté.');
    $xxe=$dir.'/xxe.epub'; vergerFixture($xxe,false,false,['OPS/two.xhtml'=>'<!DOCTYPE html [<!ENTITY leak SYSTEM "file:///etc/passwd">]><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Book</title></head><body>&leak;</body></html>']);
    rejects(fn()=>$service->verify($xxe),'DTD/XXE accepté.');
    $traversal=$dir.'/traversal.epub'; vergerFixture($traversal,false,false,['../bad.txt'=>'no']);
    rejects(fn()=>$service->verify($traversal),'Traversée de chemins acceptée.');
    $protected=$dir.'/encrypted.epub'; vergerFixture($protected,false,false,['META-INF/rights.xml'=>'<rights/>']);
    rejects(fn()=>$service->verify($protected),'DRM existante acceptée.');
    $signed=$dir.'/signed.epub'; vergerFixture($signed,false,false,['META-INF/signatures.xml'=>'<signature/>']);
    rejects(fn()=>$service->verify($signed),'Signature existante ignorée.');
    $wrongMime=$dir.'/bad-mime.epub'; vergerFixture($wrongMime,false,false,['mimetype'=>'application/zip']);
    rejects(fn()=>$service->verify($wrongMime),'Mimetype incorrect accepté.');
    $symlink=$dir.'/symlink.epub';vergerFixture($symlink,false,false,['OPS/link'=>'/etc/passwd']);
    changeZip($symlink,static fn($z)=>$z->setExternalAttributesName('OPS/link',ZipArchive::OPSYS_UNIX,0120777<<16));
    rejects(fn()=>$service->verify($symlink),'Lien symbolique ZIP accepté.');
    $font=$dir.'/font.epub'; vergerFixture($font);
    changeZip($font,static function($z){
        $z->addFromString('OPS/book.otf','synthetic-obfuscated-font-bytes');
        $z->addFromString('OPS/package.opf',str_replace('</manifest>','<item id="font" href="book.otf" media-type="font/otf"/></manifest>',$z->getFromName('OPS/package.opf')));
        $z->addFromString('META-INF/encryption.xml','<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container" xmlns:enc="http://www.w3.org/2001/04/xmlenc#"><enc:EncryptedData><enc:EncryptionMethod Algorithm="http://www.idpf.org/2008/embedding"/><enc:CipherData><enc:CipherReference URI="OPS/book.otf"/></enc:CipherData></enc:EncryptedData></encryption>');
    });
    $fontOut=$empty(); $service->issue($font,$fontOut,'SELLER01-FONT');
    check($archive->open($fontOut)===true&&$archive->getFromName('OPS/book.otf')==='synthetic-obfuscated-font-bytes','Police obfusquée modifiée.');$archive->close();
    $actualEncryption=$dir.'/actual-encryption.epub';copy($font,$actualEncryption);
    changeZip($actualEncryption,static fn($z)=>$z->addFromString('META-INF/encryption.xml',str_replace('http://www.idpf.org/2008/embedding','http://www.w3.org/2001/04/xmlenc#aes128-cbc',$z->getFromName('META-INF/encryption.xml'))));
    rejects(fn()=>$service->verify($actualEncryption),'Chiffrement réel accepté.');
    check($service->unlinkReference($one['copy_code']),'Suppression du rattachement impossible.');
    check($service->verify($out1)['status']==='exact'&&$service->verify($out1)['reference']===null,'Suppression du rattachement inefficace.');
    check($service->issue($original,$empty(),'SELLER01-CMD0001')['copy_code']!==$one['copy_code'],'Ancien code réutilisé après dissociation.');
    echo "VergerSocialDrm : EPUB 2/3, 3 emplacements redondants, re-issue, visible, empreintes, confidentialité, refus DRM/DTD/ZIP, police obfusquée, dissociation OK\n";
} finally {
    foreach (glob($dir.'/*') as $file) @unlink($file);
    @rmdir($dir);
}
