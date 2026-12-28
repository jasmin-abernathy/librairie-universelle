<?php
declare(strict_types=1);
[$config,$pdo]=require dirname(__DIR__,2).'/src/bootstrap.php';
$role='admin';require dirname(__DIR__,2).'/src/views/account.php';
