<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/src/VergerEpubWatermark.php';
require __DIR__.'/VergerEpubFixture.php';
$dir=$argv[1]??'';
if (!is_dir($dir)) throw new RuntimeException('Répertoire de recette absent.');
foreach ([2,3] as $version) {
    $source=$dir.'/source-'.$version.'.epub';vergerFixture($source,$version===2);
    $destination=tempnam($dir,'copy-');
    try {
        VergerEpubWatermark::mark($source,$destination,VergerEpubWatermark::newCode(),$version===3);
        if (!rename($destination,$dir.'/marked-'.$version.'.epub')) throw new RuntimeException('Fixture marquée non créée.');
    } finally {@unlink($destination);}
}
