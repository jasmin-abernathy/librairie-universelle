<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Database.php';
require dirname(__DIR__).'/src/Csrf.php';
require dirname(__DIR__).'/src/AdminAccounts.php';
require dirname(__DIR__).'/src/SiteAccounts.php';

$dir=sys_get_temp_dir().'/admin-accounts-'.bin2hex(random_bytes(8));mkdir($dir,0700);$path=$dir.'/test.sqlite';
$config = require dirname(__DIR__).'/config/app.php';
$config['database_path']=$path;
$config['seed_path']=null;
try {
    $pdo=Database::connect($config);
    if (AdminAccounts::exists($pdo)) throw new RuntimeException('Database must start without accounts.');
    $token=AdminAccounts::setupToken($pdo);
    if (strlen($token)!==64 || !AdminAccounts::tokenValid($pdo,$token)) throw new RuntimeException('Setup token unusable.');
    if (AdminAccounts::tokenValid($pdo,str_repeat('0',64))) throw new RuntimeException('Forged setup token accepted.');
    $blocked=false;
    try { AdminAccounts::createFirst($pdo,$token,'test@example.org','short'); }
    catch(InvalidArgumentException $e) {$blocked=true;}
    if (!$blocked) throw new RuntimeException('Weak password accepted.');
    $id=AdminAccounts::createFirst($pdo,$token,'test@example.org','very-strong-example-passphrase');
    if ($id<1 || !AdminAccounts::exists($pdo) || AdminAccounts::tokenValid($pdo,$token)) {
        throw new RuntimeException('One-use setup failed.');
    }
    $blocked=false;
    try { AdminAccounts::setupToken($pdo); } catch(RuntimeException $e) {$blocked=true;}
    if (!$blocked) throw new RuntimeException('Second setup allowed.');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';
    if (AdminAccounts::attemptLogin($pdo,'test@example.org','wrong')!==null) {
        throw new RuntimeException('Invalid password accepted.');
    }
    for($i=0;$i<7;$i++) AdminAccounts::attemptLogin($pdo,'bad@example.org','wrong');
    if (AdminAccounts::attemptLogin($pdo,'bad@example.org','wrong')!==null) {
        throw new RuntimeException('Rate limiting failure.');
    }
    if (AdminAccounts::attemptLogin($pdo,'test@example.org','very-strong-example-passphrase')!==$id) {
        throw new RuntimeException('Valid password rejected.');
    }
    SiteAccounts::boot($pdo,$config);$auth=SiteAccounts::get();
    $new=$auth->migrateAdmin($id,'very-strong-example-passphrase');
    $auth->begin($new);
    if(AdminAccounts::signedIn())throw new RuntimeException('Password-only session accepted.');
    $seed=$auth->enrollmentSecret('admin');
    $codes=$auth->enroll('admin',SiteAccounts::totp($seed,intdiv(time(),30)),'test-admin');
    if(count($codes??[])!==10||!AdminAccounts::signedIn())throw new RuntimeException('Admin enrollment failed.');
    $auth->clear('admin');
    if($auth->login('admin','test-admin','very-strong-example-passphrase')!==$new)throw new RuntimeException('Pseudo login rejected.');
    $auth->begin($new);
    if($auth->verifySecond('admin',SiteAccounts::totp($seed,intdiv(time(),30))))throw new RuntimeException('TOTP replay accepted.');
    if(!$auth->verifySecond('admin',$codes[0])||!AdminAccounts::signedIn())throw new RuntimeException('Backup code rejected.');
    AdminAccounts::clearLogin();
    if (AdminAccounts::signedIn()) throw new RuntimeException('Sign-out not enforced.');
    echo "AdminAccountTest OK\n";
} finally {
    $pdo=null;
    @unlink($path);
    @unlink($path.'-wal');
    @unlink($path.'-shm');
    @unlink($dir.'/site-mfa.key');@rmdir($dir);
}
