<?php
declare(strict_types=1);
require_once __DIR__ . '/registration_workflow.php';

function registration_invitation(PDO $pdo, string $token, bool $lock = false): ?array
{
    if ($token === '') return null;
    $stmt = $pdo->prepare('SELECT * FROM inviti_squadra WHERE token_hash=? AND usato_at IS NULL AND invalidato_at IS NULL AND scadenza>NOW()' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([hash_token($token)]); return $stmt->fetch() ?: null;
}

function registration_create_team(PDO $pdo, array $input, string $invitationToken = '', ?string $logo = null): int
{
    $v = registration_validate_person($input);
    if ($v['errors']) throw new RegistrationError(implode(' ', $v['errors']));
    if ($v['age'] < 18) throw new RegistrationError('Il capitano deve avere almeno 18 anni alla registrazione.');
    $values = registration_consent_values($input);
    $name = trim((string) ($input['nome_squadra'] ?? '')); $color = $input['colore_squadra'] ?? '#1a3a5c';
    $expected = filter_var($input['numero_giocatori_previsto'] ?? '', FILTER_VALIDATE_INT);
    if ($name === '' || strlen($name)>80 || !preg_match('/^#[0-9a-fA-F]{6}$/D',$color) || $expected<7 || $expected>9) throw new RegistrationError('Inserisci nome e colore della squadra e da 7 a 9 giocatori oltre al capitano.');
    if (strlen($input['password'] ?? '')<8) throw new RegistrationError('La password deve avere almeno 8 caratteri.');
    return registration_transaction($pdo, function () use ($pdo,$input,$v,$values,$name,$color,$expected,$invitationToken,$logo): int {
        $inv = registration_invitation($pdo,$invitationToken);
        if ($invitationToken !== '' && !$inv) throw new RegistrationError('Invito squadra non valido o scaduto.');
        $t = registration_tournament($pdo,(int) ($inv['id_torneo'] ?? 0),true);
        $inv = $inv ? registration_invitation($pdo,$invitationToken,true) : null;
        if ($invitationToken !== '' && !$inv) throw new RegistrationError('Invito già utilizzato.');
        if ($inv && $v['email'] !== registration_normalize_email($inv['email'])) throw new RegistrationError('L’invito è riservato all’indirizzo email indicato dall’organizzazione.');
        $check = $pdo->prepare('SELECT id,email_verificata_at FROM capitani WHERE LOWER(TRIM(email))=?'); $check->execute([$v['email']]);
        if ($existing = $check->fetch()) {
            if (empty($existing['email_verificata_at'])) throw new RegistrationPendingVerification('La richiesta per questo indirizzo email è già stata salvata, ma l’account non è ancora verificato. Richiedi un nuovo link di verifica usando l’email della prima registrazione.');
            throw new RegistrationError('Esiste già un account con questa email. Accedi all’area capitano oppure recupera la password.');
        }
        registration_assert_identity($pdo,['id_torneo'=>$t['id']],$v['codice_fiscale'],$v['email']);
        registration_assert_open($t,null,$inv);
        $count = $pdo->prepare('SELECT COUNT(*) FROM squadre WHERE id_torneo=? OR id_torneo IS NULL'); $count->execute([$t['id']]);
        if ((int) $count->fetchColumn() >= (int) ($t['max_squadre'] ?? MAX_SQUADRE)) throw new RegistrationError('È stato raggiunto il numero massimo di squadre.');
        $pdo->prepare('INSERT INTO capitani (nome,cognome,email,telefono,data_nascita,indirizzo,password_hash) VALUES (?,?,?,?,?,?,?)')->execute([trim($input['nome']),trim($input['cognome']),$v['email'],trim($input['telefono']),$input['data_nascita'],trim($input['indirizzo']),password_hash($input['password'],PASSWORD_BCRYPT,['cost'=>12])]);
        $capId = (int) $pdo->lastInsertId();
        $quota = $pdo->query("SELECT valore FROM impostazioni WHERE chiave='quota_iscrizione_default'")->fetchColumn() ?: '200.00';
        $pdo->prepare('INSERT INTO squadre (nome,colore,logo_url,id_capitano,id_torneo,attiva,numero_giocatori_previsto,quota_iscrizione,iscrizione_eccezione_fino) VALUES (?,?,?,?,?,1,?,?,?)')->execute([$name,$color,$logo,$capId,$t['id'],$expected,$quota,$inv['scadenza'] ?? null]);
        $teamId = (int) $pdo->lastInsertId();
        if ($inv) $pdo->prepare('UPDATE inviti_squadra SET usato_at=NOW() WHERE id=?')->execute([$inv['id']]);
        $stmt = $pdo->prepare('SELECT * FROM squadre WHERE id=?'); $stmt->execute([$teamId]); $team=$stmt->fetch();
        $p = registration_captain_player($pdo,$team);
        $pdo->prepare('UPDATE giocatori SET codice_fiscale=?,eta_iscrizione=?,stato_iscrizione="email_da_verificare" WHERE id=?')->execute([$v['codice_fiscale'],$v['age'],$p['id']]);
        registration_record_consents($pdo,(int) $p['id'],$values,registration_documents($pdo));
        $token = create_verification_token($pdo,'email_verifica',$capId,(int) $p['id'],null,72);
        registration_enqueue($pdo,$v['email'],'Verifica account capitano',build_email_template('Verifica account capitano','Conferma la tua email per accedere alla squadra.','Verifica email',build_site_link('/capitano/verifica-email.php',$token),'Il link scade tra 72 ore.'));
        registration_audit($pdo,'squadra_creata',$teamId,(int) $p['id']);
        return $teamId;
    });
}

function registration_request_captain_verification(PDO $pdo, string $email): void
{
    $email = registration_normalize_email($email);
    if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RegistrationError('Inserisci un indirizzo email valido.');
    registration_rate_limit($pdo, 'captain-verification-ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 10, 600);
    registration_rate_limit($pdo, 'captain-verification-email:' . $email, 3, 300);
    registration_transaction($pdo, function () use ($pdo, $email): void {
        $stmt = $pdo->prepare('SELECT id,nome,email_verificata_at FROM capitani WHERE LOWER(TRIM(email))=? FOR UPDATE');
        $stmt->execute([$email]);
        $captain = $stmt->fetch();
        if (!$captain || !empty($captain['email_verificata_at'])) return;
        $pdo->prepare('UPDATE token_verifica SET invalidato_at=NOW() WHERE tipo="email_verifica" AND id_capitano=? AND usato_at IS NULL AND invalidato_at IS NULL')->execute([$captain['id']]);
        $stmt = $pdo->prepare('SELECT id FROM giocatori WHERE id_capitano_account=? AND stato_iscrizione<>"annullato" LIMIT 1');
        $stmt->execute([$captain['id']]);
        $playerId = (int) $stmt->fetchColumn();
        $token = create_verification_token($pdo, 'email_verifica', (int) $captain['id'], $playerId ?: null, null, 72);
        if (!$token) throw new RegistrationError('Non è stato possibile creare il link di verifica. Riprova.');
        registration_enqueue($pdo, $email, 'Verifica account capitano', build_email_template('Verifica il tuo account', 'La richiesta di iscrizione è già salvata. Conferma la tua email per accedere alla squadra esistente.', 'Verifica il tuo account', build_site_link('/capitano/verifica-email.php', $token), 'Il link scade tra 72 ore.'));
    });
}

function registration_invite_player(PDO $pdo, int $teamId, int $capId, array $input, ?int $replaceId = null): array
{
    $email = registration_normalize_email((string) ($input['email'] ?? ''));
    $name = trim((string) ($input['nome'] ?? '')); $surname = trim((string) ($input['cognome'] ?? ''));
    if (!$name || !$surname || strlen($name)>100 || strlen($surname)>100 || strlen($email)>190 || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RegistrationError('Inserisci nome, cognome e un’email valida.');
    return registration_transaction($pdo,function () use($pdo,$teamId,$capId,$input,$email,$name,$surname,$replaceId): array {
        [$team,$t] = registration_lock_team($pdo,$teamId);
        if ((int) $team['id_capitano'] !== $capId) throw new RegistrationError('Squadra non autorizzata.');
        registration_assert_open($t,$team);
        registration_captain_player($pdo,$team);
        $check = $pdo->prepare('SELECT id FROM capitani WHERE LOWER(TRIM(email))=?'); $check->execute([$email]);
        if ($check->fetchColumn()) throw new RegistrationError('Non puoi invitare un account capitano come giocatore.');
        $check = $pdo->prepare('SELECT id FROM giocatori WHERE LOWER(TRIM(email))=?'); $check->execute([$email]);
        if ($check->fetchColumn()) throw new RegistrationError('Questa email è già associata a un partecipante, anche ritirato. Chiedi allo staff di verificare.');
        if ($replaceId) registration_withdraw_locked($pdo,$team,$replaceId);
        $check = $pdo->prepare('SELECT COUNT(*) FROM giocatori WHERE id_squadra=? AND stato_iscrizione<>"annullato"'); $check->execute([$teamId]);
        if ((int) $check->fetchColumn()>=10) throw new RegistrationError('La rosa comprende già 10 partecipanti, incluso il capitano.');
        $pdo->prepare('INSERT INTO giocatori (id_squadra,id_torneo,nome,cognome,email,sostituisce_id) VALUES (?,?,?,?,?,?)')->execute([$teamId,$team['id_torneo'],$name,$surname,$email,$replaceId]);
        $id=(int)$pdo->lastInsertId();
        $token=create_verification_token($pdo,'invito_giocatore',$capId,$id,null,168);
        $url=build_site_link('/iscrizione/giocatore.php',$token);
        registration_enqueue($pdo,$email,'Invito iscrizione giocatore',build_email_template('Invito iscrizione',"Ciao $name, completa personalmente i tuoi dati e l’iscrizione.",'Completa iscrizione',$url,'Il link scade tra 7 giorni.'));
        registration_invalidate_approval($pdo,$teamId);
        registration_refresh_team($pdo,$teamId);
        registration_audit($pdo,$replaceId ? 'giocatore_sostituito' : 'giocatore_invitato',$teamId,$id,null,['sostituisce_id'=>$replaceId]);
        return ['id'=>$id,'url'=>$url];
    });
}

function registration_withdraw_locked(PDO $pdo, array $team, int $id): void
{
    $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=? AND id_squadra=? AND stato_iscrizione<>"annullato" FOR UPDATE'); $stmt->execute([$id,$team['id']]); $p=$stmt->fetch();
    if (!$p || $p['id_capitano_account']) throw new RegistrationError('Giocatore non trovato oppure capitano non ritirabile.');
    $pdo->prepare('UPDATE giocatori SET stato_iscrizione="annullato",ritirato_at=NOW(),numero_maglia=NULL WHERE id=?')->execute([$id]);
    $pdo->prepare('UPDATE token_verifica SET invalidato_at=NOW() WHERE id_giocatore=? AND usato_at IS NULL AND invalidato_at IS NULL')->execute([$id]);
    $pdo->prepare("UPDATE autorizzazioni_cartacee SET stato='sostituita' WHERE id_giocatore=? AND stato IN ('generata','ricevuta','validata')")->execute([$id]);
    registration_invalidate_approval($pdo,(int)$team['id']);
    registration_audit($pdo,'giocatore_ritirato',(int)$team['id'],$id);
}

function registration_save_player(PDO $pdo, int $id, array $input, string $inviteToken = '', ?int $capId = null): void
{
    $v=registration_validate_person($input);
    if ($v['errors']) throw new RegistrationError(implode(' ',$v['errors']));
    $minor=$v['age']<18;
    if ($capId && $minor) throw new RegistrationError('Il capitano deve avere almeno 18 anni.');
    $values=$minor ? [] : registration_consent_values($input);
    registration_transaction($pdo,function () use($pdo,$id,$input,$inviteToken,$capId,$v,$minor,$values): void {
        $stmt=$pdo->prepare('SELECT id_squadra FROM giocatori WHERE id=?'); $stmt->execute([$id]); $teamId=(int)$stmt->fetchColumn();
        [$team,$t]=registration_lock_team($pdo,$teamId);
        registration_assert_open($t,$team);
        $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=? AND stato_iscrizione<>"annullato" FOR UPDATE'); $stmt->execute([$id]); $p=$stmt->fetch();
        if (!$p) throw new RegistrationError('Giocatore non disponibile.');
        if ($capId) {
            if ((int)$p['id_capitano_account']!==$capId || (int)$team['id_capitano']!==$capId) throw new RegistrationError('Partecipante non autorizzato.');
            $stmt=$pdo->prepare('SELECT email,email_verificata_at FROM capitani WHERE id=?'); $stmt->execute([$capId]); $cap=$stmt->fetch();
            if ($v['email']!==registration_normalize_email($cap['email'])) throw new RegistrationError('Per il capitano usa l’email del tuo account.');
        } else {
            $token=get_valid_token($pdo,$inviteToken);
            if (!$token || $token['tipo']!=='invito_giocatore' || (int)$token['id_giocatore']!==$id || $p['id_capitano_account']) throw new RegistrationError('Invito non valido o scaduto.');
            if ($v['email']!==registration_normalize_email($p['email'])) throw new RegistrationError('Usa l’indirizzo email a cui è stato inviato l’invito.');
        }
        registration_assert_identity($pdo,$team,$v['codice_fiscale'],$v['email'],$id);
        $verified=$capId ? $cap['email_verificata_at'] : null;
        $pdo->prepare('UPDATE giocatori SET nome=?,cognome=?,email=?,telefono=?,data_nascita=?,indirizzo=?,codice_fiscale=?,eta_iscrizione=?,id_torneo=?,email_verificata_at=?,identita_verificata_at=NULL,identita_verificata_da=NULL WHERE id=?')->execute([trim($input['nome']),trim($input['cognome']),$v['email'],trim($input['telefono']),$input['data_nascita'],trim($input['indirizzo']),$v['codice_fiscale'],$v['age'],$team['id_torneo'],$verified,$id]);
        if ($capId) $pdo->prepare('UPDATE capitani SET nome=?,cognome=?,telefono=?,data_nascita=?,indirizzo=? WHERE id=?')->execute([trim($input['nome']),trim($input['cognome']),trim($input['telefono']),$input['data_nascita'],trim($input['indirizzo']),$capId]);
        $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=?'); $stmt->execute([$id]); $p=$stmt->fetch();
        $docs=registration_documents($pdo); $paper=null;
        if ($minor) $paper=registration_make_paper($pdo,$p,$docs);
        else registration_record_consents($pdo,$id,$values,$docs);
        if (!$capId) {
            if (!consume_token($pdo,$inviteToken)) throw new RegistrationError('Invito già utilizzato.');
            invalidate_previous_tokens($pdo,'email_verifica',$id);
            $token=create_verification_token($pdo,'email_verifica',null,$id,null,72);
            registration_enqueue($pdo,$p['email'],'Verifica email giocatore',build_email_template('Verifica email','Conferma il tuo indirizzo per completare l’iscrizione.','Verifica email',build_site_link('/iscrizione/verifica-email.php',$token),'Il link scade tra 72 ore.'));
        }
        registration_receipt($pdo,$p,$paper['id'] ?? null);
        registration_invalidate_approval($pdo,$teamId);
        registration_refresh_team($pdo,$teamId);
        registration_audit($pdo,'dati_partecipante_salvati',$teamId,$id);
    });
}

function registration_verify_email(PDO $pdo, string $token): void
{
    registration_transaction($pdo,function () use($pdo,$token): void {
        $row=get_valid_token($pdo,$token);
        if (!$row || $row['tipo']!=='email_verifica') throw new RegistrationError('Link non valido, già usato o scaduto.');
        $id=(int)($row['id_giocatore'] ?? 0);
        if (!$id && $row['id_capitano']) {
            $stmt=$pdo->prepare('SELECT id FROM giocatori WHERE id_capitano_account=?'); $stmt->execute([$row['id_capitano']]); $id=(int)$stmt->fetchColumn();
        }
        $teamId=0;
        if ($id) {
            $stmt=$pdo->prepare('SELECT id_squadra FROM giocatori WHERE id=?'); $stmt->execute([$id]); $teamId=(int)$stmt->fetchColumn();
            registration_lock_team($pdo,$teamId);
        }
        if (!consume_token($pdo,$token)) throw new RegistrationError('Link già utilizzato.');
        if ($row['id_capitano']) $pdo->prepare('UPDATE capitani SET email_verificata_at=NOW() WHERE id=?')->execute([$row['id_capitano']]);
        if ($id) {
            $pdo->prepare('UPDATE giocatori SET email_verificata_at=NOW() WHERE id=? AND stato_iscrizione<>"annullato"')->execute([$id]);
            registration_refresh_team($pdo,$teamId);
            registration_audit($pdo,'email_verificata',$teamId,$id);
        }
    });
}

function registration_validate_paper(PDO $pdo, int $paperId, int $staffId, array $input): void
{
    registration_transaction($pdo,function () use($pdo,$paperId,$staffId,$input): void {
        $stmt=$pdo->prepare('SELECT a.*,g.id_squadra FROM autorizzazioni_cartacee a JOIN giocatori g ON g.id=a.id_giocatore WHERE a.id=?'); $stmt->execute([$paperId]); $paper=$stmt->fetch();
        if (!$paper) throw new RegistrationError('Modulo non trovato.');
        [$team,$t]=registration_lock_team($pdo,(int)$paper['id_squadra']);
        $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=?'); $stmt->execute([$paper['id_giocatore']]); $p=$stmt->fetch();
        if ($p['stato_iscrizione']==='annullato' || !in_array($paper['stato'],['generata','ricevuta','respinta'],true) || !$paper['dati_hash'] || !hash_equals($paper['dati_hash'],registration_player_hash($p))) throw new RegistrationError('Il modulo non è più valido per i dati correnti del giocatore.');
        if (!hash_equals($paper['riferimento'],trim((string)($input['riferimento'] ?? '')))) throw new RegistrationError('Il riferimento non coincide con il modulo ricevuto.');
        if (!in_array($input['canale'] ?? '',['consegna','whatsapp'],true)) throw new RegistrationError('Indica come è stato ricevuto il modulo.');
        if (empty($input['firma_verificata'])) throw new RegistrationError('Conferma di aver verificato la firma del genitore sul modulo.');
        $values=registration_consent_values($input);
        $snapshot=json_decode($paper['versioni_documenti'],true,512,JSON_THROW_ON_ERROR); $current=registration_documents($pdo);
        foreach ($current as $code=>$doc) if (($snapshot[$code]['sha256'] ?? '')!==$doc['sha256']) throw new RegistrationError('I documenti sono cambiati: rigenera il modulo prima della firma.');
        registration_record_consents($pdo,(int)$p['id'],$values,$snapshot,'cartaceo',$staffId);
        $pdo->prepare("UPDATE autorizzazioni_cartacee SET stato='validata',ricevuta_at=NOW(),validata_at=NOW(),validata_da=?,canale_ricezione=?,foto_consentita=?,note_staff=? WHERE id=?")->execute([$staffId,$input['canale'],$values['liberatoria_foto'] ? 1:0,substr(trim($input['note'] ?? ''),0,500),$paperId]);
        registration_invalidate_approval($pdo,(int)$team['id']);
        registration_refresh_team($pdo,(int)$team['id']);
        registration_receipt($pdo,$p);
        registration_audit($pdo,'modulo_genitore_validato',(int)$team['id'],(int)$p['id'],$staffId,['id_modulo'=>$paperId,'canale'=>$input['canale']]);
    });
}

function registration_revoke_photo(PDO $pdo, int $id): void
{
    $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=?'); $stmt->execute([$id]); $p=$stmt->fetch();
    registration_lock_team($pdo,(int)$p['id_squadra']);
    $event=registration_latest_consents($pdo,$id)['liberatoria_foto'] ?? null;
    if (!$event || $event['valore']!=='accettato') throw new RegistrationError('Non risulta un consenso foto attivo da revocare.');
    $pdo->prepare("INSERT INTO consensi_eventi (id_giocatore,codice_controllo,id_documento,valore,attore_tipo,canale,ip_address,user_agent) VALUES (?,'liberatoria_foto',?,'revocato','partecipante','web',?,?)")->execute([$id,$event['id_documento'],$_SERVER['REMOTE_ADDR'] ?? null,substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,255)]);
    registration_audit($pdo,'consenso_foto_revocato',(int)$p['id_squadra'],$id);
    registration_receipt($pdo,$p);
}
