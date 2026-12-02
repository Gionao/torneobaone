<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once dirname(__DIR__, 2) . '/includes/team_settings.php';

$checks = 0;
function check(bool $ok, string $message): void
{
    global $checks;
    ++$checks;
    if (!$ok) throw new RuntimeException($message);
}
function rejects(callable $fn, string $message): void
{
    try { $fn(); } catch (RuntimeException $e) { check(true, $message); return; }
    check(false, $message);
}
$zone = new DateTimeZone('Europe/Rome');
check(team_settings_open('2027-06-01', new DateTimeImmutable('2027-05-31 23:59:59', $zone)), 'Aperto prima della mezzanotte');
check(!team_settings_open('2027-06-01', new DateTimeImmutable('2027-06-01 00:00:00', $zone)), 'Bloccato esattamente all’inizio');
check(!team_settings_open('2027-06-01', new DateTimeImmutable('2027-06-02', $zone)), 'Bloccato dopo l’inizio');
check(team_settings_open(null), 'Senza data rimane aperto');
check(team_jersey_number('') === null && team_jersey_number(null) === null, 'Numero facoltativo');
check(team_jersey_number('1') === 1 && team_jersey_number('99') === 99, 'Estremi inclusi');
foreach (['0', '-1', '100', '1.5', '01', 'abc', [], '1e1'] as $value) {
    rejects(fn() => team_jersey_number($value), 'Numero non valido respinto');
}
check(team_logo_upload([]) === null, 'Nessun logo caricato');
rejects(fn() => team_logo_upload(['error' => UPLOAD_ERR_INI_SIZE]), 'Limite PHP gestito');
rejects(fn() => team_logo_upload(['error' => UPLOAD_ERR_OK, 'size' => 2097153]), 'Logo oltre 2 MB respinto');
rejects(fn() => team_logo_upload(['error' => UPLOAD_ERR_OK, 'size' => 12, 'tmp_name' => __FILE__]), 'File locale non caricato respinto');

$pdo = db();
// Le tabelle temporanee nascondono quelle applicative solo per questa connessione.
$pdo->exec('CREATE TEMPORARY TABLE tornei (id INT PRIMARY KEY, data_inizio DATE NULL, attivo INT) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE squadre (id INT PRIMARY KEY, numero_maglia_capitano INT NULL, id_capitano INT NULL DEFAULT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE giocatori (id INT PRIMARY KEY, id_squadra INT, numero_maglia INT NULL, id_capitano_account INT NULL DEFAULT NULL, stato_iscrizione VARCHAR(40) DEFAULT "non_registrato") ENGINE=InnoDB');
$pdo->exec("INSERT INTO tornei VALUES (1, '2000-01-01', 0), (2, '2999-01-01', 1)");
$pdo->exec('INSERT INTO squadre (id,numero_maglia_capitano) VALUES (1, 10), (2, NULL)');
$pdo->exec('INSERT INTO giocatori (id,id_squadra,numero_maglia) VALUES (1, 1, 7), (2, 1, 9), (3, 2, 7)');
check(!team_captain_can_edit($pdo, ['id_torneo' => 1]), 'Usa il torneo associato, anche se non attivo');
check(team_captain_can_edit($pdo, ['id_torneo' => null]), 'Fallback al torneo attivo');
rejects(fn() => team_check_number($pdo, 1, 10, 1), 'Duplicato con capitano respinto');
rejects(fn() => team_check_number($pdo, 1, 9, 1), 'Duplicato con giocatore respinto');
team_check_number($pdo, 1, 7, 1);
check(true, 'Numero invariato consentito e altra squadra ignorata');
$pdo->beginTransaction();
team_save_numbers($pdo, ['id' => 1], ['capitano' => '9', 1 => '10', 2 => '7']);
$pdo->commit();
check((int) $pdo->query('SELECT numero_maglia_capitano FROM squadre WHERE id=1')->fetchColumn() === 9, 'Scambio numero capitano salvato');
check((int) $pdo->query('SELECT numero_maglia FROM giocatori WHERE id=1')->fetchColumn() === 10, 'Scambio numero giocatore salvato');
$pdo->beginTransaction();
rejects(fn() => team_save_numbers($pdo, ['id' => 1], ['capitano' => '8', 1 => '8', 2 => '7']), 'Duplicati nel salvataggio multiplo respinti');
$pdo->rollBack();
check((int) $pdo->query('SELECT numero_maglia_capitano FROM squadre WHERE id=1')->fetchColumn() === 9, 'Errore non altera i numeri salvati');
$pdo->beginTransaction();
team_save_numbers($pdo, ['id' => 1], ['capitano' => '', 1 => '', 2 => '']);
$pdo->commit();
check($pdo->query('SELECT numero_maglia_capitano FROM squadre WHERE id=1')->fetchColumn() === null, 'Rimozione numero capitano');
check((int) $pdo->query('SELECT COUNT(*) FROM giocatori WHERE id_squadra=1 AND numero_maglia IS NOT NULL')->fetchColumn() === 0, 'Rimozione numeri giocatori');
check((int) $pdo->query('SELECT numero_maglia FROM giocatori WHERE id=3')->fetchColumn() === 7, 'Altra squadra inalterata');
$pdo->exec('UPDATE squadre SET id_capitano=1,numero_maglia_capitano=8 WHERE id=1');
$pdo->exec('INSERT INTO giocatori (id,id_squadra,numero_maglia,id_capitano_account) VALUES (4,1,8,1)');
$pdo->exec('INSERT INTO giocatori (id,id_squadra,numero_maglia,stato_iscrizione) VALUES (5,1,99,"annullato")');
team_check_number($pdo,1,8,4);
check(true,'Numero del capitano non considerato duplicato della sua membership');
rejects(fn()=>team_check_number($pdo,1,8,1),'Altro partecipante non usa il numero del capitano');
team_check_number($pdo,1,99,1);
check(true,'Numero di un ritirato non riservato');
$pdo->beginTransaction();
team_save_numbers($pdo,['id'=>1],['capitano'=>'4',1=>'7',2=>'9']);
$pdo->commit();
check((int)$pdo->query('SELECT numero_maglia FROM giocatori WHERE id=4')->fetchColumn()===4,'Numero capitano sincronizzato nella membership');
check((int)$pdo->query('SELECT numero_maglia FROM giocatori WHERE id=5')->fetchColumn()===99,'Salvataggio rosa non modifica il giocatore ritirato');

echo "Test impostazioni squadra: $checks verifiche superate.\n";
