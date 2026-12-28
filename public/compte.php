<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__).'/src/bootstrap.php';
$role=($_GET['role']??'')==='seller'?'seller':'buyer';
require dirname(__DIR__).'/src/views/account.php';
