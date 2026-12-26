<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/PrintSettings.php';
function check(bool $x):void{if(!$x)throw new RuntimeException('Profil Dropcom invalide');}
$in=['print_provider'=>'dropcom_metz','print_bleed_mm'=>3];$a=PrintSettings::normalize($in);check($a['provider']==='dropcom_metz'&&$a['bleed_mm']===3&&$a['trim_size']==='a5');
foreach([['print_trim_size'=>'a4'],['print_bleed_mm'=>0],['print_binding'=>'hardcover'],['print_paper_stock'=>'olin90'],['print_gutter_mode'=>'custom','print_gutter_mm'=>'10']] as $bad){try{PrintSettings::normalize(array_replace($in,$bad));throw new RuntimeException('Profil incompatible accepté');}catch(InvalidArgumentException){}}
check(PrintSettings::normalize([])['provider']==='corep_metz');check(PrintSettings::normalize(['print_provider'=>'bookelis','print_trim_size'=>'a4'])['trim_size']==='a4');
check(PrintSettings::normalize(array_replace($in,['print_paper_stock'=>'dropcom90']))['paper_stock']==='dropcom90');
check(PrintSettings::normalize(array_replace($in,['print_paper_stock'=>'dropcom135gloss']))['paper_stock']==='dropcom135gloss');
echo "Profil Dropcom et isolation des autres profils : OK\n";
