<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
[$config,$pdo]=require __DIR__.'/../src/bootstrap.php';
try{
 SellerRegistrationCrypto::initialize($config,$pdo);
 try{SellerRegistrationCrypto::operator($config);}
 catch(RuntimeException $missing){
  // One-time migration from the historical checkout already on this server.
  // Do not print, send or commit the legal identity, and never execute old code.
  $old='0a8bbcaa0dff316675e97412aa75a5769425c486:src/SellerAgreementPdf.php';
  $proc=proc_open(['git','show',$old],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));
  if(!is_resource($proc))throw new RuntimeException('Ancienne identité indisponible.');
  fclose($pipes[0]);$source=stream_get_contents($pipes[1],65536);fclose($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[2]);$status=proc_close($proc);
  $pattern = <<<'RX'
~\$paragraph\('([^'\r\n]*entreprise individuelle[^'\r\n]*)'\);~
RX;
  if($status!==0||!preg_match($pattern,$source,$m))
      throw new RuntimeException('Ancienne identité indisponible ; configuration manuelle requise.');
  SellerRegistrationCrypto::provisionOperator($config,$m[1]);
 }
 echo "Coffre des inscriptions et identité contractuelle de l’exploitant disponibles.\n";
}catch(Throwable $e){fwrite(STDERR,"Coffre non initialisé ; vérifier la configuration privée sans afficher de secret.\n");exit(1);}
