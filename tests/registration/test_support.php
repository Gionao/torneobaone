<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

function regtest_root(): PDO
{
    $pdo = new PDO('mysql:host=127.0.0.1;port=13307;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $data = strtolower(str_replace('\\','/', (string)$pdo->query('SELECT @@datadir')->fetchColumn()));
    $expected = strtolower(str_replace('\\','/', dirname(__DIR__,2).'/storage/registration-test/mysql-identity/'));
    if ($data !== $expected) throw new RuntimeException('Il server non usa la cartella dati isolata attesa.');
    return $pdo;
}

function regtest_database(PDO $root, string $name): PDO
{
    if (!preg_match('/^tb_registration_[a-z0-9_]+$/D',$name) && !in_array($name,['tb_auth_migration_test','tb_auth_p07_clean_20261104','tb_auth_p07_legacy_20261104'],true)) throw new RuntimeException('Nome database test non ammesso.');
    $root->exec('DROP DATABASE IF EXISTS `'.$name.'`');
    $root->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    return new PDO('mysql:host=127.0.0.1;port=13307;dbname='.$name.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}

function regtest_import(PDO $pdo, string $sql): void
{
    // Schema files that select/create the application DB must stay in the test DB.
    $sql=preg_replace('/^CREATE DATABASE\b.*?;|^USE\b[^;]*;/ms','',$sql);
    $delimiter=';'; $buffer='';
    foreach (explode("\n",$sql) as $line) {
        if (preg_match('/^DELIMITER\s+(\S+)/',trim($line),$m)) { $delimiter=$m[1]; continue; }
        $buffer.=$line."\n";
        if (str_ends_with(trim($line),$delimiter)) {
            $stmt=$pdo->prepare(substr(rtrim($buffer),0,-strlen($delimiter))); $stmt->execute();
            do { if ($stmt->columnCount()) $stmt->fetchAll(); } while ($stmt->nextRowset());
            $buffer='';
        }
    }
    $pdo->exec("SET time_zone='".date('P')."'");
}
