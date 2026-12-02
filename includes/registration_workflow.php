<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/registration_validation.php';
require_once __DIR__ . '/token_helper.php';
require_once __DIR__ . '/mailer.php';

class RegistrationError extends RuntimeException {}
class RegistrationPendingVerification extends RegistrationError {}

function registration_begin(PDO $pdo): void
{
    // Metadata/token reads can precede the tournament lock. Counts after waiting
    // must see the preceding commit rather than an older REPEATABLE READ snapshot.
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
}

function registration_transaction(PDO $pdo, callable $work): mixed
{
    registration_begin($pdo);
    try { $result = $work(); $pdo->commit(); return $result; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function registration_error(Throwable $e): string
{
    if ($e instanceof RegistrationError) return $e->getMessage();
    error_log('[REGISTRATION] ' . $e->getMessage());
    return 'Operazione non riuscita. Riprova o contatta l’organizzazione.';
}

function registration_tournament(PDO $pdo, int $id = 0, bool $lock = false): array
{
    $sql = $id ? 'SELECT * FROM tornei WHERE id = ?' : 'SELECT * FROM tornei WHERE attivo = 1 ORDER BY id DESC LIMIT 1';
    $stmt = $pdo->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute($id ? [$id] : []);
    return $stmt->fetch() ?: throw new RegistrationError('Le iscrizioni non sono ancora configurate dall’organizzazione.');
}

function registration_open(array $t, ?array $team = null, ?array $invitation = null): bool
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Rome'));
    if (!empty($t['data_inizio']) && $now >= new DateTimeImmutable($t['data_inizio'])) return false;
    if ($invitation && empty($invitation['usato_at']) && empty($invitation['invalidato_at']) && $now < new DateTimeImmutable($invitation['scadenza'])) return true;
    if (!empty($team['iscrizione_eccezione_fino']) && $now < new DateTimeImmutable($team['iscrizione_eccezione_fino'])) return true;
    return empty($t['iscrizioni_chiuse']) && (empty($t['scadenza_iscrizioni']) || $now < new DateTimeImmutable($t['scadenza_iscrizioni']));
}

function registration_lock_team(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT id_torneo FROM squadre WHERE id = ?'); $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) throw new RegistrationError('Squadra non trovata.');
    $t = registration_tournament($pdo, (int) $row['id_torneo'], true);
    $stmt = $pdo->prepare('SELECT * FROM squadre WHERE id = ? FOR UPDATE'); $stmt->execute([$id]);
    $team = $stmt->fetch();
    if (empty($team['id_torneo'])) {
        $pdo->prepare('UPDATE squadre SET id_torneo = ? WHERE id = ?')->execute([$t['id'], $id]);
        $team['id_torneo'] = $t['id'];
    }
    return [$team, $t];
}

function registration_assert_open(array $t, ?array $team = null, ?array $invitation = null): void
{
    if (!registration_open($t, $team, $invitation)) throw new RegistrationError('Le iscrizioni sono chiuse. Contatta l’organizzazione.');
}

function registration_rate_limit(PDO $pdo, string $key, int $limit = 5, int $seconds = 600): void
{
    $key = hash('sha256', $key);
    $seconds = max(1, $seconds);
    $sql = 'INSERT INTO iscrizioni_rate_limit (chiave, tentativi, finestra) VALUES (?, 1, NOW()) ON DUPLICATE KEY UPDATE tentativi = IF(finestra <= DATE_SUB(NOW(), INTERVAL ? SECOND), 1, tentativi + 1), finestra = IF(finestra <= DATE_SUB(NOW(), INTERVAL ? SECOND), NOW(), finestra)';
    $pdo->prepare($sql)->execute([$key, $seconds, $seconds]);
    $stmt = $pdo->prepare('SELECT tentativi FROM iscrizioni_rate_limit WHERE chiave = ?'); $stmt->execute([$key]);
    if ((int) $stmt->fetchColumn() > $limit) throw new RegistrationError('Troppe richieste. Attendi qualche minuto prima di riprovare.');
}

function registration_audit(PDO $pdo, string $action, ?int $teamId, ?int $playerId, ?int $staffId = null, array $details = []): void
{
    $pdo->prepare('INSERT INTO audit_iscrizioni (id_admin,id_squadra,id_giocatore,azione,dettagli,ip_address) VALUES (?,?,?,?,?,?)')->execute([$staffId, $teamId, $playerId, $action, json_encode($details, JSON_THROW_ON_ERROR), $_SERVER['REMOTE_ADDR'] ?? null]);
}

function registration_documents(PDO $pdo): array
{
    $files = ['privacy' => ['Informativa privacy','privacy'], 'regolamento' => ['Regolamento','regolamento'], 'responsabilita' => ['Partecipazione e responsabilità','liberatoria'], 'liberatoria_foto' => ['Foto e video','liberatoria']];
    $docs = [];
    foreach ($files as $code => [$name, $file]) {
        $relative = 'shared/documentazione/2026_v1/torneoBaone2026-' . $file . '.pdf';
        $hash = hash_file('sha256', dirname(__DIR__) . '/' . $relative);
        $archive = dirname(__DIR__) . '/storage/registration-documents';
        if (!is_dir($archive) && !mkdir($archive,0750,true) && !is_dir($archive)) throw new RegistrationError('Archivio documenti non disponibile.');
        if (!is_file($archive.'/'.$hash.'.pdf') && !copy(dirname(__DIR__).'/'.$relative,$archive.'/'.$hash.'.pdf')) throw new RegistrationError('Impossibile conservare la versione del documento.');
        $pdo->prepare('INSERT INTO tipi_documento (codice,nome) VALUES (?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')->execute([$code, $name]);
        $typeId = (int) $pdo->lastInsertId();
        $version = substr($hash, 0, 10);
        $pdo->prepare('INSERT INTO documenti (id_tipo,versione,titolo,url_file,sha256,data_pubblicazione) VALUES (?,?,?,?,?,CURDATE()) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')->execute([$typeId, $version, $name, '/' . $relative, $hash]);
        $docId=(int)$pdo->lastInsertId();
        $docs[$code] = ['id' => $docId, 'nome' => $name, 'versione' => $version, 'sha256' => $hash, 'url' => SITE_URL . '/iscrizione/documento.php?id='.$docId];
    }
    return $docs;
}

function registration_consent_values(array $input): array
{
    foreach (['accetta_privacy','accetta_regolamento','accetta_responsabilita'] as $name) {
        if (($input[$name] ?? '') !== '1') throw new RegistrationError('Privacy, regolamento e dichiarazione di partecipazione sono obbligatori.');
    }
    if (!in_array($input['accetta_foto'] ?? null, ['0','1'], true)) throw new RegistrationError('Indica se acconsenti oppure no a foto e video. La scelta è facoltativa ai fini dell’iscrizione.');
    return ['privacy' => true, 'regolamento' => true, 'responsabilita' => true, 'liberatoria_foto' => $input['accetta_foto'] === '1'];
}

function registration_record_consents(PDO $pdo, int $playerId, array $values, array $docs, string $channel = 'web', ?int $staffId = null): void
{
    foreach ($values as $code => $accepted) {
        $doc = $docs[$code];
        $pdo->prepare('INSERT INTO consensi_eventi (id_giocatore,codice_controllo,id_documento,valore,attore_tipo,id_staff,canale,ip_address,user_agent) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$playerId,$code,$doc['id'],$accepted ? 'accettato' : 'rifiutato',$staffId ? 'staff' : 'partecipante',$staffId,$channel,$_SERVER['REMOTE_ADDR'] ?? null,substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,255)]);
        $pdo->prepare('INSERT INTO consensi (id_documento,id_giocatore,concesso,ip_address,user_agent) VALUES (?,?,?,?,?)')->execute([$doc['id'],$playerId,$accepted ? 1 : 0,$_SERVER['REMOTE_ADDR'] ?? null,substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,255)]);
    }
}

function registration_latest_consents(PDO $pdo, int $playerId): array
{
    $stmt = $pdo->prepare('SELECT e.* FROM consensi_eventi e WHERE e.id_giocatore = ? ORDER BY e.id DESC'); $stmt->execute([$playerId]);
    $values = [];
    foreach ($stmt->fetchAll() as $row) $values[$row['codice_controllo']] ??= $row;
    return $values;
}

function registration_invalidate_approval(PDO $pdo, int $teamId): void
{
    $pdo->prepare("UPDATE squadre SET autorizzata=0, stato_approvazione='in_attesa', approvata_da=NULL, approvata_at=NULL WHERE id=?")->execute([$teamId]);
}

function registration_assert_identity(PDO $pdo, array $team, string $cf, string $email, int $playerId = 0): void
{
    // The tournament row is locked by every participant mutation, including staff edits.
    $email = registration_normalize_email($email);
    $stmt = $pdo->prepare('SELECT g.stato_iscrizione, g.id_capitano_account, c.email_verificata_at, (g.codice_fiscale=?) AS stesso_cf FROM giocatori g JOIN squadre s ON s.id=g.id_squadra LEFT JOIN capitani c ON c.id=g.id_capitano_account WHERE (s.id_torneo=? OR s.id_torneo IS NULL) AND g.id<>? AND (g.codice_fiscale=? OR LOWER(TRIM(g.email))=?) LIMIT 1');
    $stmt->execute([$cf, $team['id_torneo'], $playerId, $cf, $email]);
    if ($conflict = $stmt->fetch()) {
        $field = $conflict['stesso_cf'] ? 'codice fiscale' : 'indirizzo email';
        if ($conflict['id_capitano_account'] && empty($conflict['email_verificata_at'])) {
            throw new RegistrationPendingVerification('Esiste già una richiesta con questo ' . $field . ', in attesa di verifica email. Se è la tua richiesta, usa l’indirizzo della prima registrazione per richiedere un nuovo link di verifica.');
        }
        if ($conflict['stato_iscrizione'] === 'annullato') {
            throw new RegistrationError('Questo ' . $field . ' è associato a un partecipante ritirato. Contatta lo staff per verificare la precedente iscrizione.');
        }
        if ($conflict['stato_iscrizione'] !== 'completo') {
            throw new RegistrationError('È già presente una richiesta di iscrizione con questo ' . $field . '. Usa il link ricevuto per completarla oppure contatta il capitano o lo staff.');
        }
        throw new RegistrationError('Questo ' . $field . ' è già associato a un partecipante del torneo. Contatta lo staff per verificare i dati.');
    }
    $stmt = $pdo->prepare('SELECT id FROM capitani WHERE LOWER(TRIM(email))=? AND id<>? LIMIT 1'); $stmt->execute([$email, (int) ($team['id_capitano'] ?? 0)]);
    if ($stmt->fetchColumn()) throw new RegistrationError('Questa email appartiene già a un capitano.');
}

function registration_captain_player(PDO $pdo, array $team): array
{
    $stmt = $pdo->prepare('SELECT * FROM giocatori WHERE id_capitano_account=? AND id_squadra=?'); $stmt->execute([$team['id_capitano'], $team['id']]);
    if ($row = $stmt->fetch()) return $row;
    $stmt = $pdo->prepare('SELECT * FROM capitani WHERE id=?'); $stmt->execute([$team['id_capitano']]); $cap = $stmt->fetch();
    if (!$cap) throw new RegistrationError('Capitano non trovato.');
    $stmt = $pdo->prepare('SELECT id FROM giocatori WHERE id_squadra=? AND (LOWER(TRIM(email))=? OR stato_iscrizione<>"annullato")'); $stmt->execute([$team['id'], registration_normalize_email($cap['email'])]);
    $rows = $stmt->fetchAll();
    $same = $pdo->prepare('SELECT id FROM giocatori WHERE id_squadra=? AND LOWER(TRIM(email))=?'); $same->execute([$team['id'], registration_normalize_email($cap['email'])]);
    if ($same->fetchColumn()) throw new RegistrationError('Esiste già un giocatore con l’email del capitano: chiedi allo staff di collegarlo dopo la verifica.');
    if (count($rows) >= 10) throw new RegistrationError('La rosa è piena: lo staff deve verificare il collegamento del capitano.');
    $pdo->prepare('INSERT INTO giocatori (id_squadra,id_torneo,id_capitano_account,nome,cognome,email,telefono,data_nascita,indirizzo,numero_maglia,ruolo,ruolo_roster,email_verificata_at) VALUES (?,?,?,?,?,?,?,?,?,?,"Capitano","capitano",?)')->execute([$team['id'],$team['id_torneo'],$cap['id'],$cap['nome'],$cap['cognome'],$cap['email'],$cap['telefono'],$cap['data_nascita'],$cap['indirizzo'],$team['numero_maglia_capitano'] ?? null,$cap['email_verificata_at']]);
    $stmt = $pdo->prepare('SELECT * FROM giocatori WHERE id=?'); $stmt->execute([$pdo->lastInsertId()]); return $stmt->fetch();
}

function registration_player_hash(array $p): string
{
    $data=[];
    foreach (['nome','cognome','email','telefono','data_nascita','indirizzo','codice_fiscale'] as $key) $data[$key]=(string)($p[$key] ?? '');
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}

function registration_make_paper(PDO $pdo, array $p, array $docs): array
{
    $pdo->prepare("UPDATE autorizzazioni_cartacee SET stato='sostituita' WHERE id_giocatore=? AND stato IN ('generata','ricevuta','validata')")->execute([$p['id']]);
    $ref = bin2hex(random_bytes(18));
    $pdo->prepare('INSERT INTO autorizzazioni_cartacee (id_giocatore,riferimento,versioni_documenti,dati_hash) VALUES (?,?,?,?)')->execute([$p['id'],$ref,json_encode($docs, JSON_THROW_ON_ERROR),registration_player_hash($p)]);
    return ['id' => (int) $pdo->lastInsertId(), 'riferimento' => $ref];
}

function registration_refresh_player(PDO $pdo, int $id): string
{
    $stmt = $pdo->prepare('SELECT * FROM giocatori WHERE id=?'); $stmt->execute([$id]); $p = $stmt->fetch();
    if (!$p || $p['stato_iscrizione'] === 'annullato') return 'annullato';
    $validation = registration_validate_person($p);
    $state = 'non_registrato';
    if (!$validation['errors'] && $p['eta_iscrizione'] !== null) {
        $state = 'email_da_verificare';
        if (!empty($p['email_verificata_at'])) {
            $docs = registration_documents($pdo); $events = registration_latest_consents($pdo, $id);
            $ok = true;
            foreach (['privacy','regolamento','responsabilita'] as $code) $ok = $ok && ($events[$code]['valore'] ?? '') === 'accettato' && (int) ($events[$code]['id_documento'] ?? 0) === $docs[$code]['id'];
            $state = $ok ? 'completo' : 'non_registrato';
            if ((int) $p['eta_iscrizione'] < 18) {
                $paper = $pdo->prepare("SELECT * FROM autorizzazioni_cartacee WHERE id_giocatore=? AND stato='validata' ORDER BY id DESC LIMIT 1"); $paper->execute([$id]); $paper = $paper->fetch();
                $state = $ok && $paper && hash_equals($paper['dati_hash'], registration_player_hash($p)) ? 'completo' : 'in_attesa_genitore';
            }
        }
    }
    $pdo->prepare('UPDATE giocatori SET stato_iscrizione=? WHERE id=?')->execute([$state,$id]);
    return $state;
}

function registration_team_requirements(PDO $pdo, array $team): array
{
    $stmt = $pdo->prepare('SELECT id,stato_iscrizione,id_capitano_account FROM giocatori WHERE id_squadra=? AND stato_iscrizione<>"annullato"'); $stmt->execute([$team['id']]); $players = $stmt->fetchAll();
    $problems = [];
    if (count($players) < 8 || count($players) > 10) $problems[] = 'La rosa deve comprendere da 8 a 10 persone, incluso il capitano.';
    if (!array_filter($players, fn($p) => (int) $p['id_capitano_account'] === (int) $team['id_capitano'] && $p['id_capitano_account'])) $problems[] = 'Il capitano deve completare la propria iscrizione nella rosa.';
    if (array_filter($players, fn($p) => $p['stato_iscrizione'] !== 'completo')) $problems[] = 'Tutti i partecipanti devono completare iscrizione, verifica email e autorizzazioni.';
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(importo),0) FROM transazioni WHERE id_squadra=? AND stato="confermata"'); $stmt->execute([$team['id']]);
    if ((float) $stmt->fetchColumn() < (float) $team['quota_iscrizione']) $problems[] = 'La quota di iscrizione deve essere interamente pagata.';
    return $problems;
}

function registration_refresh_team(PDO $pdo, int $teamId, bool $refreshPlayers = true): void
{
    $stmt = $pdo->prepare('SELECT * FROM squadre WHERE id=?'); $stmt->execute([$teamId]); $team = $stmt->fetch(); if (!$team) return;
    $stmt = $pdo->prepare('SELECT id FROM giocatori WHERE id_squadra=? AND stato_iscrizione<>"annullato"'); $stmt->execute([$teamId]); $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($refreshPlayers) foreach ($ids as $id) registration_refresh_player($pdo, (int) $id);
    $problems = registration_team_requirements($pdo, $team);
    $complete = !$problems && $team['stato_approvazione'] === 'approvata' && $team['autorizzata'];
    if ($problems && $team['stato_approvazione'] === 'approvata') registration_invalidate_approval($pdo, $teamId);
    $pdo->prepare('UPDATE squadre SET stato_iscrizione=? WHERE id=?')->execute([$complete ? 'completa' : ($ids ? 'in_corso' : 'bozza'),$teamId]);
}

function registration_enqueue(PDO $pdo, string $email, string $subject, string $body, ?int $paperId = null): void
{
    $pdo->prepare('INSERT INTO iscrizioni_outbox (destinatario,oggetto,corpo,id_cartaceo) VALUES (?,?,?,?)')->execute([$email,$subject,$body,$paperId]);
}

function registration_receipt(PDO $pdo, array $p, ?int $paperId = null): void
{
    $token = create_verification_token($pdo, 'gestione_iscrizione', null, (int) $p['id'], null, 24 * 30);
    $summary = "Ciao {$p['nome']},\nla tua registrazione è stata salvata.\n";
    foreach (registration_latest_consents($pdo, (int) $p['id']) as $code => $event) $summary .= $code . ': ' . $event['valore'] . ' (documento #' . $event['id_documento'] . ")\n";
    if ($paperId) $summary .= "Il genitore deve compilare e firmare il modulo allegato. Puoi consegnarlo all’organizzazione anche tramite WhatsApp. L’iscrizione richiede la validazione dello staff.\n";
    $summary .= 'Puoi scaricare i documenti e revocare il consenso foto dalla pagina personale.';
    registration_enqueue($pdo,$p['email'],'Riepilogo iscrizione',build_email_template('Iscrizione al torneo',$summary,'La tua iscrizione',build_site_link('/iscrizione/stato.php',$token)), $paperId);
}

function registration_dispatch_outbox(PDO $pdo, int $limit = 10, ?callable $transport = null): array
{
    if ($pdo->inTransaction()) throw new LogicException('Le email devono essere inviate dopo il commit.');
    $ids = $pdo->query("SELECT id FROM iscrizioni_outbox WHERE stato='in_attesa' ORDER BY id LIMIT " . max(1,min(100,$limit)))->fetchAll(PDO::FETCH_COLUMN);
    $result = ['inviate'=>0,'errori'=>0];
    foreach ($ids as $id) {
        $claim = $pdo->prepare("UPDATE iscrizioni_outbox SET stato='invio',tentativi=tentativi+1 WHERE id=? AND stato='in_attesa'"); $claim->execute([$id]); if (!$claim->rowCount()) continue;
        $stmt = $pdo->prepare('SELECT * FROM iscrizioni_outbox WHERE id=?'); $stmt->execute([$id]); $job = $stmt->fetch(); $error = null;
        try {
            $attachments = [];
            if ($job['id_cartaceo']) {
                require_once __DIR__ . '/registration_pdf.php';
                $attachments[] = ['name'=>'modulo-genitore.pdf','data'=>registration_paper_pdf($pdo,(int) $job['id_cartaceo'])];
                $snapshot=$pdo->prepare('SELECT versioni_documenti FROM autorizzazioni_cartacee WHERE id=?'); $snapshot->execute([$job['id_cartaceo']]);
                foreach (json_decode($snapshot->fetchColumn(),true,512,JSON_THROW_ON_ERROR) as $code=>$doc) {
                    if (!preg_match('/^[a-f0-9]{64}$/D',$doc['sha256'])) throw new RegistrationError('Versione documento non valida.');
                    $attachments[] = ['name'=>$code.'.pdf','data'=>file_get_contents(dirname(__DIR__).'/storage/registration-documents/'.$doc['sha256'].'.pdf')];
                }
            }
            $ok = $transport ? $transport($job,$attachments) : send_email($job['destinatario'],$job['oggetto'],$job['corpo'],$error,$attachments);
        } catch (Throwable $e) { $ok = false; error_log('[REGISTRATION MAIL] ' . $e->getMessage()); }
        $pdo->prepare('UPDATE iscrizioni_outbox SET stato=?,ultimo_errore=?,inviata_at=? WHERE id=?')->execute([$ok ? 'inviata' : 'errore',$ok ? null : 'Invio non riuscito; riprovare dallo staff.',$ok ? date('Y-m-d H:i:s') : null,$id]);
        ++$result[$ok ? 'inviate' : 'errori'];
    }
    return $result;
}
