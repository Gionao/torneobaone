<?php
declare(strict_types=1);
require __DIR__.'/test_support.php';
date_default_timezone_set('Europe/Rome');
$root=regtest_root(); $repo=dirname(__DIR__,2); $checks=0;
function migration_check(bool $ok,string $label): void { global $checks; if (!$ok) throw new RuntimeException($label); ++$checks; echo "PASS $label\n"; }
function migration_columns(PDO $pdo,string $table): array {
    $rows=$pdo->query('SHOW FULL COLUMNS FROM `'.$table.'`')->fetchAll(); $result=[];
    foreach ($rows as $row) $result[$row['Field']]=[$row['Type'],$row['Null'],$row['Default'],$row['Extra']];
    ksort($result); return $result;
}
function migration_foreign_keys(PDO $pdo): array {
    $rows=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll();
    return array_map(fn($r)=>implode(':',$r),$rows);
}
$target=regtest_database($root,'tb_registration_migration_target');
regtest_import($target,file_get_contents($repo.'/database/schema_complete.sql'));
$process=proc_open(['git','show','9cc22b2:database/schema_complete.sql'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,$repo);
$baseline=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
if (proc_close($process)!==0) throw new RuntimeException($error);
foreach (['unified','legacy'] as $variant) {
    $pdo=regtest_database($root,'tb_registration_migration_'.$variant);
    if ($variant==='unified') regtest_import($pdo,$baseline);
    else {
        foreach (['torneo','pos','archivio'] as $part) regtest_import($pdo,file_get_contents($repo.'/assets/sql/database_schema_'.$part.'.sql'));
    }
    $pdo->exec("INSERT INTO admin (username,password_hash) VALUES ('migration_fixture','!disabled-fixture')");
    $pdo->exec("INSERT INTO tornei (nome,attivo) VALUES ('Torneo sintetico',1)");
    $pdo->exec("INSERT INTO capitani (nome,cognome,email,password_hash) VALUES ('Nome','Sintetico','migration@example.invalid','!disabled-fixture')");
    $pdo->exec("INSERT INTO squadre (nome,id_capitano,id_torneo,quota_iscrizione) VALUES ('Squadra sintetica',1,1,180)");
    $pdo->exec("INSERT INTO giocatori (id_squadra,nome,cognome,email) VALUES (1,'Nome','Partecipante','player@example.invalid')");
    $pdo->exec("INSERT INTO consensi (id_documento,id_giocatore,concesso) VALUES (1,1,1)");
    $pdo->exec("INSERT INTO metodi_pagamento (nome) VALUES ('Metodo sintetico')");
    $pdo->exec("INSERT INTO transazioni (id_squadra,importo,id_metodo_pagamento,data_pagamento,id_organizzatore) VALUES (1,20,1,CURDATE(),1)");
    $before=[]; foreach (['admin','capitani','squadre','giocatori','consensi','transazioni'] as $table) $before[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    if ($variant==='legacy') {
        foreach (['20261104_unified_staff_auth','20261105_registration_workflow','20261201_team_settings'] as $migration) regtest_import($pdo,file_get_contents($repo.'/database/migrations/'.$migration.'.sql'));
        if (!$pdo->query("SHOW COLUMNS FROM pos_orders LIKE 'is_staff'")->fetch()) regtest_import($pdo,file_get_contents($repo.'/database/migrations/20261123_pos_staff_orders.sql'));
    }
    regtest_import($pdo,file_get_contents($repo.'/database/migrations/20261201_registration_complete.sql'));
    foreach ($before as $table=>$count) migration_check((int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===$count,$variant.': conservati record '.$table);
    migration_check((string)$pdo->query('SELECT importo FROM transazioni WHERE id=1')->fetchColumn()==='20.00',$variant.': importo pagamento conservato');
    foreach (['tornei','squadre','giocatori','documenti','token_verifica','autorizzazioni_cartacee','inviti_squadra','iscrizioni_outbox','iscrizioni_rate_limit'] as $table) {
        $actual=migration_columns($pdo,$table); $expected=migration_columns($target,$table);
        foreach ($expected as $name=>$definition) {
            if ($variant==='legacy' && $table==='squadre' && $name==='quota_iscrizione') continue; // Existing business defaults are preserved.
            migration_check(isset($actual[$name]) && $actual[$name]===$definition,$variant.': colonna compatibile '.$table.'.'.$name);
        }
    }
    $actual=migration_foreign_keys($pdo);
    foreach (migration_foreign_keys($target) as $fk) {
        if (str_starts_with($fk,'pos_') || str_starts_with($fk,'staff_audit_log:')) continue; // Existing POS/audit differences are outside the registration migration.
        migration_check(in_array($fk,$actual,true),$variant.': vincolo '.$fk);
    }
    $triggers=$pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='giocatori'")->fetchAll(PDO::FETCH_COLUMN);
    migration_check(count($triggers)===2 && !array_filter($triggers,fn($s)=>str_contains($s,'nove')),$variant.': trigger aggiornati a dieci partecipanti attivi');
}
foreach (['tb_auth_migration_test','tb_auth_p07_clean_20261104','tb_auth_p07_legacy_20261104'] as $db) regtest_import(regtest_database($root,$db),file_get_contents($repo.'/database/schema_complete.sql'));
echo "SUCCESS: $checks controlli migrazione. Database isolati pronti per le suite autorizzazioni.\n";
