<?php
declare(strict_types=1);
require __DIR__.'/../src/StripeLiveProvisioning.php';
$dir = sys_get_temp_dir().'/stripe-provision-test-'.bin2hex(random_bytes(12));
if (!mkdir($dir,0700)) throw new RuntimeException('Test directory unavailable.');
$path = $dir.'/settings.php';
$check = static function(bool $ok):void { if (!$ok) throw new RuntimeException('Provisioning regression.'); };
try {
    file_put_contents($path, "<?php return ['ready'=>false,'enabled'=>false,'key'=>'','snapshot'=>'','thin'=>''];");
    chmod($path,0600);
    $p = StripeLiveProvisioning::inPrivateDirectory($dir);
    $check($p->available());
    $a='whsec_'.str_repeat('a',32); $b='whsec_'.str_repeat('b',32);
    $key='rk_live_'.str_repeat('x',32);
    foreach ([['rk_test_'.str_repeat('x',32),$a,$b],[$key,$a,$a]] as $bad) {
        try {$p->store(...$bad);throw new LogicException('Invalid input accepted.');}
        catch(InvalidArgumentException) {}
        $check($p->available());
    }
    $p->store($key,$a,$b);
    $check(!$p->available());
    $check((fileperms($path)&0777)===0600);
    $saved=require $path;
    $check($saved===['ready'=>false,'enabled'=>false,'key'=>$key,'snapshot'=>$a,'thin'=>$b]);
    try {$p->store($key,$b,$a);throw new LogicException('Second use accepted.');} catch(RuntimeException) {}
    $check((require $path)===$saved);
    echo "Stripe provisioning: one-use, validation, permissions and closed payments OK\n";
} finally {
    foreach(glob($dir.'/*')?:[] as $f) unlink($f);
    rmdir($dir);
}
