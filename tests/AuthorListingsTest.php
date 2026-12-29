<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Isbn.php';
require dirname(__DIR__).'/src/OfficialSiretLookup.php';
require dirname(__DIR__).'/src/AuthorBookListings.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec((string)file_get_contents(dirname(__DIR__).'/database/schema.sql'));
$service=new AuthorBookListings($pdo);
$assert=static function(bool $ok,string $why):void{if(!$ok){fwrite(STDERR,$why."\n");exit(1);}};
$valid=[
'title'=>'Un livre indépendant','author_name'=>'Autrice publique','subtitle'=>'',
'description'=>'Un livre descriptif de test dont le synopsis est suffisamment long pour le catalogue public.',
'book_format'=>'both','isbn'=>'','price'=>'15,50','ebook_price'=>'8,00','seller_type'=>'individual',
'private_email'=>'secret@example.org','public_email'=>'public@example.org',
'seller_legal_name'=>'Camille Exemple','seller_postal_address'=>'12 rue du Livre, 57000 Metz, France',
'seller_phone'=>'+33 6 12 34 56 78',
'seller_url'=>'https://example.org/acheter','rights_confirmed'=>'1',
'public_contact_confirmed'=>'1','seller_responsibility_confirmed'=>'1'];
$id=$service->submit($valid);
$assert($id>0,'Proposition non enregistrée');
$assert($service->visible()===[],'Fiche en attente déjà publique');
$assert($service->counts()['pending']===1,'File de modération absente');
$assert($service->contractData($id)['seller_legal_name']==='Camille Exemple','Coordonnées privées manquantes au contrat.');
try{$service->moderate($id,'publish','Contenu du livre fictif examiné',true);$assert(false,'Publication sans contrat signé autorisée.');}
catch(InvalidArgumentException $e){$assert(str_contains($e->getMessage(),'convention'),'Motif du blocage non explicite.');}
$assert($service->visibleEbooks()===[],'Un EPUB sans convention apparaît dans le catalogue.');
try {$service->recordSignature($id,'');$assert(false,'Référence de signature vide acceptée.');}
catch(InvalidArgumentException $e) {}
$service->recordSignature($id,'CONTRAT-TEST-2026-001');
$assert(($service->pendingReview('pending')[0]['agreement_signed_at']??null)!==null,'Signature non visible en administration.');
try{$service->moderate($id,'publish','Relecture humaine');$assert(false,'Publication sans confirmation de contenu autorisée.');}catch(InvalidArgumentException $expected){}
try{$service->moderate($id,'publish','',true);$assert(false,'Publication sans note de contenu autorisée.');}catch(InvalidArgumentException $expected){}
$assert($service->moderate($id,'publish','Relecture humaine',true),'Approbation impossible');
$second=$valid;
$second['title']='Un second livre du même auteur';
$secondId=$service->submit($second);
$assert($service->moderate($secondId,'publish','Contenu du livre fictif examiné',true),
    'La convention du vendeur ne couvre pas un second livre portant la même identité.');
$assert(count($service->visible())===2,'Les deux livres du vendeur signataire ne sont pas visibles.');
$assert($service->moderate($secondId,'hide'),'Impossible de masquer le second livre de test.');
$public=$service->visible($id);
$assert(count($public)===1,'Fiche approuvée invisible');
$assert((int)$public[0]['price_cents']===1550,'Prix incorrect');
$assert(!array_key_exists('private_email',$public[0]),'E-mail de suivi exposé publiquement');
$assert(!array_key_exists('seller_postal_address',$public[0]),'Adresse postale privée exposée publiquement.');
$assert(!array_key_exists('seller_legal_name',$public[0]),'Identité légale privée exposée publiquement.');
$assert(!array_key_exists('review_note',$public[0]),'Note privée exposée');
$assert($public[0]['seller_url']==='https://example.org/acheter','Contact direct absent');
$assert((int)$public[0]['ebook_price_cents']===800,'Prix EPUB distinct non enregistré.');
$assert((int)$service->visibleEbooks()[0]['digital_price_cents']===800,'Prix EPUB incorrect dans le catalogue.');
$assert(count($service->visible(null,'Autrice'))===1,'Recherche impossible');
$assert(count($service->visibleEbooks()) === 1,
    'Une fiche papier et numérique publiée doit figurer dans le catalogue EPUB.');
$assert(count($service->visibleEbooks('Autrice','paid')) === 1,
    'Recherche EPUB payante indisponible.');
$invalidDigital=$valid;unset($invalidDigital['ebook_price']);
try{$service->submit($invalidDigital);$assert(false,'Prix EPUB obligatoire pour les deux formats.');}catch(InvalidArgumentException $e){}
$assert($service->visibleEbooks('Autrice','free') === [],
    'Le filtre EPUB gratuit présente un livre payant.');
$assert($service->moderate($id,'hide'),'Masquage impossible');
$assert($service->visible()===[],'Fiche masquée toujours publique');
$assert($service->moderate($id,'publish','Contenu du livre fictif examiné',true),'Republication impossible');
$assert($service->moderate($id,'reject'),'Refus impossible');
$assert($service->visible()===[],'Fiche refusée toujours publique');
$assert($service->visibleEbooks() === [], 'Fiche EPUB refusée toujours publique');
$missingContact=$valid;$missingContact['public_email']='';$missingContact['seller_url']='';
try{$service->submit($missingContact);$assert(false,'Contact manquant autorisé');}
catch(InvalidArgumentException $e){}
$unsafe=$valid;$unsafe['seller_url']='javascript:alert(1)';
try{$service->submit($unsafe);$assert(false,'URL dangereuse acceptée');}
catch(InvalidArgumentException $e){}
$noRights=$valid;$noRights['rights_confirmed']='';
try{$service->submit($noRights);$assert(false,'Droits non confirmés acceptés');}
catch(InvalidArgumentException $e){}
$linkOnly=$valid;$linkOnly['public_email']='';$linkOnly['private_email']='another@example.org';
$service->submit($linkOnly);
$assert($service->counts()['pending']===1,'Contact par URL seule refusé');

$officialResponse = [
    'results' => [[
        'siren'=>'123456789','nom_complet'=>'MAISON DES LIVRES TEST',
        'etat_administratif'=>'A',
        'siege'=>['siret'=>'12345678900012','libelle_commune'=>'METZ','etat_administratif'=>'A'],
    ]],
];
$lookup = new OfficialSiretLookup(static function(string $url) use ($officialResponse): array {
    if (!str_contains($url, 'recherche-entreprises.api.gouv.fr/search?q=12345678900012')) {
        throw new RuntimeException('Mauvaise requête officielle.');
    }
    return $officialResponse;
});
$verified = $lookup->search('123 456 789 00012');
$assert($verified['name']==='MAISON DES LIVRES TEST','Dénomination officielle absente');
$assert($verified['siret']==='12345678900012','SIRET trouvé incorrect');
$pro = $valid;
$pro['seller_type']='professional';
$pro['siret']='12345678900012';
$pro['selected_company_siret']='12345678900012';
$pro['private_email']='professionnel@example.org';
$professionalService = new AuthorBookListings($pdo, $lookup);
$proId = $professionalService->submit($pro);
$assert($proId>0,'Professionnel vérifié non accepté');
$statement = $pdo->prepare('SELECT status,siret,registered_company_name,siret_verified_at FROM author_book_listings WHERE id=:id');
$statement->execute([':id'=>$proId]);
$stored=$statement->fetch();
$assert($stored['siret']==='12345678900012','SIRET non enregistré');
$assert($stored['registered_company_name']==='MAISON DES LIVRES TEST','Dénomination du registre non sauvegardée');
$assert($stored['siret_verified_at']!==null,'Date de vérification absente');
$assert($professionalService->visible($proId)===[],'Professionnel visible avant modération');
try {$professionalService->moderate($proId,'publish','Contenu du livre fictif examiné',true);$assert(false,'Entreprise publiée sans contrat.');}
catch(InvalidArgumentException $e) {}
$professionalService->recordSignature($proId,'REF-PRO-2026-02');
$assert($professionalService->moderate($proId,'publish','Contenu du livre fictif examiné',true),'Publication humaine du professionnel impossible');
$assert(count($professionalService->visible($proId))===1,'Publication professionnelle non visible');
$missingSiret=$pro;$missingSiret['siret']='';
try {$professionalService->submit($missingSiret);$assert(false,'SIRET professionnel facultatif');}
catch(InvalidArgumentException $e) {}
$unselected=$pro;$unselected['selected_company_siret']='';
try {$professionalService->submit($unselected);$assert(false,'Entreprise non sélectionnée acceptée');}
catch(InvalidArgumentException $e) {}
$forged=$pro;$forged['selected_company_siret']='99999999999999';
try {$professionalService->submit($forged);$assert(false,'Sélection d’une autre entreprise acceptée');}
catch(InvalidArgumentException $e) {}
$invalidSiret=$pro;$invalidSiret['siret']='123';
try {$professionalService->submit($invalidSiret);$assert(false,'SIRET invalide accepté');}
catch(InvalidArgumentException $e) {}
$inactive = new OfficialSiretLookup(static fn(string $url):array => [
    'results'=>[['siren'=>'123456789','nom_complet'=>'FERMÉE','etat_administratif'=>'C']],
]);
try {(new AuthorBookListings($pdo,$inactive))->submit($pro);$assert(false,'Entreprise cessée acceptée');}
catch(DomainException $e) {}
$noResults = new OfficialSiretLookup(static fn(string $url):array => ['results'=>[]]);
try {(new AuthorBookListings($pdo,$noResults))->submit($pro);$assert(false,'SIRET introuvable accepté');}
catch(DomainException $e) {}
$badTransport = new OfficialSiretLookup(static function(string $url):array {throw new RuntimeException('API hors service');});
try {(new AuthorBookListings($pdo,$badTransport))->submit($pro);$assert(false,'Professionnel accepté sans consultation officielle');}
catch(RuntimeException $e) {}
$legacyProfessional=$pdo->prepare("INSERT INTO author_book_listings (title,author_name,description,book_format,price_cents,seller_type,private_email,public_email,rights_confirmed,public_contact_confirmed,seller_responsibility_confirmed) VALUES ('ANCIEN','Autrice','Résumé manuscrit de longueur suffisante pour le test','paper',1200,'professional','historique@example.org','public@example.org',1,1,1)");
$legacyProfessional->execute();
$oldId=(int)$pdo->lastInsertId();
try {$professionalService->moderate($oldId,'publish','Contenu du livre fictif examiné',true);$assert(false,'Fiche professionnelle historique sans SIRET publiée');}
catch(InvalidArgumentException $e) {}
$individualWithFakeSiret=$valid;
$individualWithFakeSiret['private_email']='particulier@example.org';
$individualWithFakeSiret['siret']='00000000000000';
$individualWithFakeSiret['selected_company_siret']='00000000000000';
$individualId=$professionalService->submit($individualWithFakeSiret);
$stmt=$pdo->query('SELECT siret FROM author_book_listings WHERE id='.$individualId);
$assert($stmt->fetchColumn()===null,'SIRET particulier enregistré sans raison');
$assert($professionalService->visible($individualId)===[],'Un autre vendeur hérite de la convention.');

$root=dirname(__DIR__);
$form=(string)file_get_contents($root.'/public/proposer-livre.php');
$admin=(string)file_get_contents($root.'/public/admin/livres-auteurs.php');
$legacy=(string)file_get_contents($root.'/public/autoedition.php');
$index=(string)file_get_contents($root.'/public/index.php');
$listing=(string)file_get_contents($root.'/public/livres-auteurs.php');
$detail=(string)file_get_contents($root.'/public/livre-auteur.php');
$assert(str_contains($form,'Csrf::validate('),'CSRF absent');
$assert(str_contains($form,'name="website"'),'Anti-spam absent');
$assert(str_contains($form,'id="listing-siret"'),'Champ SIRET conditionnel absent');
$assert(str_contains($form,'id="siret-search-button"'),'Recherche officielle absente');
$assert(str_contains($form,'name="selected_company_siret"'),'Choix explicite de la société absent');
$assert(str_contains($form,'author-listing-form.js'),'Script de recherche absent');
$assert(str_contains($form,'class="button-link author-book-submit"'),'Bouton de validation sans le composant visuel du site');
$assert(str_contains($form,'class="button-link secondary" type="button"'),'Bouton de recherche SIRET sans le style secondaire du site');
$assert(str_contains($form,'author-listings.css?v=20261228-5'),'Version du CSS de la fiche non actualisée');
$assert(str_contains($form,'author-listing-form.js?v=20261104-3'),'La dernière version JS n’est pas appelée');
$assert(str_contains($admin,'class="button-link" name="action" value="publish"'),'Publication admin sans style partagé');
$css=(string)file_get_contents($root.'/public/assets/css/author-listings.css');
$assert(str_contains($css,'var(--accent)') && str_contains($css,'@media(max-width:620px)'),'Charte et largeur mobile du bouton absentes');
$assert(str_contains($form,'type="file" name="cover"')&&!str_contains($form,'name="manuscript"'),'Dépôt de couverture uniquement, pas de manuscrit');
$assert(str_contains($admin,'AdminAuth::enforce('),'Administration non protégée');
$assert(str_contains($admin,'value="publish"'),'Approbation manuelle absente');
$assert(str_contains($admin,'/admin/vendeur.php?id=') && str_contains((string)file_get_contents(dirname(__DIR__).'/public/admin/vendeur.php'),'value="mark_signed"') && str_contains((string)file_get_contents(dirname(__DIR__).'/public/admin/vendeur.php'),'/admin/contrat-auteur.php?id='),
  'Contrat prérempli ou confirmation manuelle de la signature absents.');
$assert(str_contains($form,'name="seller_legal_name"') && str_contains($form,'name="seller_postal_address"'),
  'Coordonnées contractuelles du vendeur absentes du dépôt.');
$assert(str_contains($admin,'agreement_signed_at') && str_contains($admin,'disabled aria-disabled'),
  'Bouton Publier non verrouillé en attente de signature.');
$assert(str_contains($admin,'registered_company_name'),'Vérification SIRET absente de l’administration');
$assert(str_contains($legacy,'http_response_code(410)'),'Ancien dépôt non désactivé');
$assert(!str_contains($legacy,'$service->submit($_POST, $_FILES)'),'Ancienne réception de fichiers encore active');
$assert(str_contains($index,'/livres-auteurs.php'),'Catalogue non relié à l’accueil');
$assert(str_contains($listing,'$service->visible('),'Catalogue non limité aux publications');
$assert(str_contains($listing,'class="button-link">Rechercher</button>'),'Recherche du catalogue sans style primaire');
$js=(string)file_get_contents($root.'/public/assets/js/author-listing-form.js');
$assert(str_contains($js,"choose.className = 'button-link'"),'Bouton de sélection du SIRET sans style du site');
$assert(str_contains($detail,'$service->visible('),'Fiche non publiée accessible');
echo "Fiches d’auteurs : dépôt sans fichiers, modération, confidentialité et accès public OK\n";

 // Isolated fixture: the threshold is strictly more than five refusals.
 $banDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $banDb->exec('PRAGMA foreign_keys=ON');$banDb->exec((string)file_get_contents($root.'/database/schema.sql'));
 $banSvc=new AuthorBookListings($banDb);
 $base=$valid;$base['private_email']='ban-fixture@example.invalid';
 $first=$banSvc->submit($base);$banSvc->recordSignature($first,'BAN-FIXTURE');
 $banSvc->moderate($first,'publish','Extrait consulté',true);
 $key=(string)$banSvc->contractData($first)['seller_key'];
 $oldDate=fn()=> $banDb->exec("UPDATE author_book_listings SET submitted_at='2020-01-01 00:00:00'");
 $oldDate();
 for($i=1;$i<=5;$i++){
   $entry=$base;$entry['title']='Refus fictif '.$i;$rejected=$banSvc->submit($entry);
   $banSvc->moderate($rejected,'reject','Motif fictif');$oldDate();
 }
 $assert($banSvc->sellerModeration($key)===['consecutive'=>5,'banned'=>false],'Cinq refus ne suffisent pas');
 try{$banSvc->banSeller($rejected,'Test',true);$assert(false,'Bannissement prématuré');}catch(InvalidArgumentException $expected){}
 $sixth=$banSvc->submit($base);$banSvc->moderate($sixth,'reject');$banSvc->moderate($sixth,'reject');$oldDate();
 $pending=$banSvc->submit($base);$oldDate();
 $assert($banSvc->sellerModeration($key)===['consecutive'=>6,'banned'=>false],'Six refus distincts, pas de bannissement automatique');
 try{$banSvc->banSeller($sixth,'Test',false);$assert(false,'Bannissement sans confirmation');}catch(InvalidArgumentException $expected){}
 $banSvc->banSeller($sixth,'Six décisions motivées',true);
 $assert($banSvc->sellerModeration($key)['banned']&&count($banSvc->activeBans())===1,'Bannissement non enregistré');
 try{$banSvc->submit($base);$assert(false,'Auteur banni peut proposer');}catch(InvalidArgumentException $expected){}
 try{$banSvc->moderate($pending,'publish','Extrait consulté',true);$assert(false,'Auteur banni peut publier une demande en attente');}catch(InvalidArgumentException $expected){}
 $assert(count($banSvc->visible($first))===1,'Le bannissement ne doit pas masquer les ouvrages précédemment validés');
 $other=$base;$other['private_email']='unrelated@example.invalid';$banSvc->submit($other);
 $banSvc->liftSellerBan($sixth);
 $assert(!$banSvc->sellerModeration($key)['banned']&&$banSvc->activeBans()===[],'Bannissement impossible à lever');
 $new=$banSvc->submit($base);$banSvc->moderate($new,'publish','Extrait consulté',true);
 $assert($banSvc->sellerModeration($key)['consecutive']===0,'Une validation doit réinitialiser les refus successifs');
 $banSvc->moderate($new,'hide');
 $assert($banSvc->sellerModeration($key)['consecutive']===0,'Masquer un ouvrage approuvé ne constitue pas un refus');
 $assert(str_contains($admin,'value="ban_seller"')&&str_contains($admin,'value="lift_ban"')&&str_contains($admin,'name="confirm_ban"'),'Commandes de bannissement manquantes');
 echo "Bannissement manuel après six refus consécutifs : OK\n";

 // New editorial metadata uses a separate private image table and normalized genres.
 $mediaInput=$valid;$mediaInput['private_email']='cover-fixture@example.invalid';$mediaInput['genres']=['fantasy','adventure','fantasy'];
 $pic=imagecreatetruecolor(60,90);imagefill($pic,0,0,imagecolorallocate($pic,35,90,75));ob_start();imagepng($pic);$image=ob_get_clean();
 $mediaId=$banSvc->submit($mediaInput,$image);
 $assert($banSvc->cover($mediaId)===null&&str_starts_with($banSvc->cover($mediaId,true),"\xFF\xD8"),'Couverture privée avant publication et réencodée');
 try{$banSvc->submit(array_replace($mediaInput,['genres'=>['unknown']]),$image);$assert(false,'Genre inconnu accepté');}catch(InvalidArgumentException $expected){}
 try{$banSvc->submit($mediaInput,'<svg onload="alert(1)"></svg>');$assert(false,'Image active acceptée');}catch(InvalidArgumentException $expected){}
 $banSvc->recordSignature($mediaId,'MEDIA-FIXTURE');
 $banSvc->moderate($mediaId,'publish','Couverture et contenu examinés',true);
 $result=$banSvc->visible($mediaId)[0];
 $assert(count(AuthorBookMedia::genreLabels($result['genre_keys']))===2&&(int)$result['has_cover']===1&&!array_key_exists('content',$result),'Genres et couverture dans la fiche publique');
 $assert($banSvc->cover($mediaId)!==null,'Couverture publiée inaccessible');
 $banSvc->adminUpdateMedia($mediaId,'Nouveau résumé suffisamment long pour cette fiche fictive.', ['poetry'],null);
 $assert($banSvc->visible($mediaId)[0]['genre_keys']==='poetry'&&$banSvc->cover($mediaId)!==null,'Modification des genres et conservation de couverture');
 $banSvc->moderate($mediaId,'hide');$assert($banSvc->cover($mediaId)===null,'Couverture masquée encore accessible');
 $assert(AuthorBookMedia::url([],42)==='https://librairie.lepotager.org/livre-auteur.php?id=42','QR URL publique stable');
 $configMedia=['env'=>'test','stripe_connect_origin'=>'https://stripe-test-librairie.lepotager.org'];
 $assert(AuthorBookMedia::url($configMedia,42)==='https://stripe-test-librairie.lepotager.org/livre-auteur.php?id=42','QR sandbox isolé');
 $png=AuthorBookMedia::qr($configMedia,42,'png');$svg=AuthorBookMedia::qr($configMedia,42,'svg');
 $assert(str_starts_with($png,"\x89PNG\r\n\x1a\n")&&str_contains($svg,'<svg'),'QR PNG et SVG générés');
 echo "Couverture, genres, QR PNG/SVG et confidentialité : OK\n";

require_once $root.'/src/views/author-book-media.php';
ob_start();book_cover_display(['id'=>1,'title'=>'Titre & <test>','has_cover'=>false]);$fallback=ob_get_clean();
$assert(str_contains($fallback,'book-cover-placeholder')&&str_contains($fallback,'Titre &amp; &lt;test&gt;')&&!str_contains($fallback,'<img'),'Couverture typographique manquante.');
ob_start();book_cover_display(['id'=>1,'title'=>'Test','has_cover'=>true]);$provided=ob_get_clean();
$assert(str_contains($provided,'<img')&&!str_contains($provided,'book-cover-placeholder'),'Couverture réelle remplacée.');
echo "Fallback cover, escaping and real cover: OK\n";

require_once $root.'/src/PublicationCharter.php';
foreach ([[],['publication_charter_confirmed'=>'0'],['publication_charter_confirmed'=>['1']]] as $invalid) {
    $rejected=false;
    try{PublicationCharter::requireAcceptance($invalid);}catch(InvalidArgumentException){$rejected=true;}
    $assert($rejected,'Dépôt sans acceptation de la charte autorisé.');
}
PublicationCharter::requireAcceptance(['publication_charter_confirmed'=>'1']);
$assert(str_contains($form,'name="publication_charter_confirmed" value="1" required')&&strpos($form,'PublicationCharter::requireAcceptance($input)')<strpos($form,'$listingService->submit('),'Validation de la charte absente ou trop tardive.');
$charter=(string)file_get_contents($root.'/public/charte-publication.php');
foreach(['promotion de l’extrême droite','Incitant à la haine','analyse critique','six refus consécutifs'] as $phrase)$assert(str_contains($charter,$phrase),'Charte incomplète.');
$assert(str_contains($admin,'/charte-publication.php')&&str_contains($listing,'/charte-publication.php'),'Charte inaccessible depuis la modération ou le catalogue.');
echo "Charte de publication : acceptation obligatoire, contrôle serveur et liens OK\n";
