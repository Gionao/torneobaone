<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once dirname(__DIR__, 2) . '/includes/registration_actions.php';

$pdo = db();
$checks = 0;
function identity_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    ++$checks;
    echo "PASS $label\n";
}
function identity_rejects(callable $action, string $message, bool $pending, string $label): void
{
    try { $action(); }
    catch (RegistrationError $e) {
        identity_check(str_contains($e->getMessage(), $message) && ($e instanceof RegistrationPendingVerification) === $pending, $label);
        return;
    }
    identity_check(false, $label);
}

// Temporary tables shadow application tables only on this connection.
$pdo->exec('CREATE TEMPORARY TABLE capitani (id INT PRIMARY KEY, nome VARCHAR(100), email VARCHAR(190), email_verificata_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE squadre (id INT PRIMARY KEY, id_torneo INT NULL, id_capitano INT NULL)');
$pdo->exec('CREATE TEMPORARY TABLE giocatori (id INT PRIMARY KEY, id_squadra INT, id_capitano_account INT NULL, codice_fiscale VARCHAR(16) NULL, email VARCHAR(190), stato_iscrizione VARCHAR(40))');
$pdo->exec('CREATE TEMPORARY TABLE token_verifica (id INT AUTO_INCREMENT PRIMARY KEY, tipo VARCHAR(40), token VARCHAR(255), id_capitano INT NULL, id_giocatore INT NULL, id_genitore INT NULL, scadenza DATETIME, usato_at DATETIME NULL, invalidato_at DATETIME NULL, created_at DATETIME)');
$pdo->exec('CREATE TEMPORARY TABLE iscrizioni_rate_limit (chiave CHAR(64) PRIMARY KEY, tentativi INT UNSIGNED NOT NULL DEFAULT 1, finestra DATETIME)');
$pdo->exec('CREATE TEMPORARY TABLE iscrizioni_outbox (id INT AUTO_INCREMENT PRIMARY KEY, destinatario VARCHAR(190), oggetto VARCHAR(190), corpo MEDIUMTEXT, id_cartaceo INT NULL, stato VARCHAR(20) NOT NULL DEFAULT "in_attesa", tentativi INT NOT NULL DEFAULT 0, ultimo_errore VARCHAR(255) NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, inviata_at DATETIME NULL)');
$pdo->exec("INSERT INTO capitani VALUES (1,'Capitano sintetico','pending@example.invalid',NULL),(2,'Capitano verificato','verified@example.invalid','2026-01-01 10:00:00')");
$pdo->exec('INSERT INTO squadre VALUES (1,1,1),(2,1,2),(3,2,NULL),(4,NULL,NULL)');
$pdo->exec("INSERT INTO giocatori VALUES
 (1,1,1,'ZZZZZZ00A00Z000A','pending@example.invalid','email_da_verificare'),
 (2,2,NULL,'ZZZZZZ00A00Z001A','complete@example.invalid','completo'),
 (3,2,NULL,'ZZZZZZ00A00Z002A','retired@example.invalid','annullato'),
 (4,3,NULL,'ZZZZZZ00A00Z003A','other-edition@example.invalid','completo'),
 (5,4,NULL,NULL,'legacy@example.invalid','non_registrato')");

$team = ['id_torneo' => 1, 'id_capitano' => 1];
registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z099A', 'new@example.invalid');
identity_check(true, 'Dati nuovi accettati');
registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z000A', 'pending@example.invalid', 1);
identity_check(true, 'Aggiornamento del proprio giocatore non genera un duplicato');
identity_rejects(fn() => registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z000A', 'new@example.invalid'), 'codice fiscale', true, 'CF di una richiesta pendente distinto da iscrizione confermata');
identity_rejects(fn() => registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z099A', ' PENDING@EXAMPLE.INVALID '), 'indirizzo email', true, 'Email pendente riconosciuta anche con spazi e maiuscole');
identity_rejects(fn() => registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z001A', 'new@example.invalid'), 'codice fiscale', false, 'Duplicato reale del CF mantenuto');
identity_rejects(fn() => registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z099A', 'complete@example.invalid'), 'indirizzo email', false, 'Duplicato reale della email mantenuto');
identity_rejects(fn() => registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z002A', 'new@example.invalid'), 'ritirato', false, 'Partecipante ritirato distinto da richiesta pendente');
identity_rejects(fn() => registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z099A', 'legacy@example.invalid'), 'richiesta di iscrizione', false, 'Richiesta legacy incompleta descritta senza dichiararla confermata');
registration_assert_identity($pdo, $team, 'ZZZZZZ00A00Z003A', 'other-edition@example.invalid');
identity_check(true, 'Nessun conflitto con un’altra edizione');

$oldToken = create_verification_token($pdo, 'email_verifica', 1, 1, null, 72);
$beforeCaptains = (int) $pdo->query('SELECT COUNT(*) FROM capitani')->fetchColumn();
$beforeTeams = (int) $pdo->query('SELECT COUNT(*) FROM squadre')->fetchColumn();
registration_request_captain_verification($pdo, ' PENDING@EXAMPLE.INVALID ');
identity_check((int) $pdo->query('SELECT COUNT(*) FROM capitani')->fetchColumn() === $beforeCaptains && (int) $pdo->query('SELECT COUNT(*) FROM squadre')->fetchColumn() === $beforeTeams, 'Recupero verifica conserva account e squadra esistenti');
identity_check(get_valid_token($pdo, $oldToken) === null, 'Reinvio invalida il precedente link inutilizzato');
$job = $pdo->query('SELECT * FROM iscrizioni_outbox ORDER BY id DESC LIMIT 1')->fetch();
identity_check($job['destinatario'] === 'pending@example.invalid' && $job['stato'] === 'in_attesa', 'Nuova verifica accodata dopo il commit');
preg_match('/token=([a-f0-9]{64})/', $job['corpo'], $match);
$newToken = $match[1] ?? '';
$tokenRow = get_valid_token($pdo, $newToken);
identity_check($tokenRow && (int) $tokenRow['id_capitano'] === 1 && (int) $tokenRow['id_giocatore'] === 1, 'Nuovo link riferito al capitano e al giocatore corretti');
registration_request_captain_verification($pdo, 'unknown@example.invalid');
registration_request_captain_verification($pdo, 'verified@example.invalid');
identity_check((int) $pdo->query('SELECT COUNT(*) FROM iscrizioni_outbox')->fetchColumn() === 1, 'Email sconosciute o account già verificati non generano messaggi');

$result = registration_dispatch_outbox($pdo, 10, static fn() => false);
identity_check($result['errori'] === 1 && $pdo->query('SELECT stato FROM iscrizioni_outbox LIMIT 1')->fetchColumn() === 'errore', 'Errore SMTP registrato senza perdere la richiesta');
identity_check($pdo->query('SELECT email_verificata_at FROM capitani WHERE id=1')->fetchColumn() === null, 'Fallimento email non verifica automaticamente l’account');
$pdo->exec("UPDATE iscrizioni_outbox SET stato='in_attesa' WHERE stato='errore'");
$result = registration_dispatch_outbox($pdo, 10, static fn() => true);
identity_check($result['inviate'] === 1, 'Retry simulato riuscito senza inviare email reali');
identity_check(consume_token($pdo, $newToken) && !consume_token($pdo, $newToken), 'Nuovo link monouso');

// Exercise the rate limit with different PHP/MySQL timezone offsets.
$pdo->exec("SET time_zone='+00:00'");
for ($i = 0; $i < 3; ++$i) registration_rate_limit($pdo, 'timezone-regression', 3, 60);
identity_rejects(fn() => registration_rate_limit($pdo, 'timezone-regression', 3, 60), 'Troppe richieste', false, 'Rate limit valido anche se PHP e MySQL usano fusi diversi');
echo "SUCCESS: $checks verifiche; solo tabelle temporanee, nessuna email reale.\n";
