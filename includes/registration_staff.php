<?php
declare(strict_types=1);
require_once __DIR__.'/registration_actions.php';

function registration_update_settings(PDO $pdo, array $input, int $staffId): void
{
    $max=filter_var($input['max_squadre'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000]]);
    if (!$max) throw new RegistrationError('Il numero massimo di squadre deve essere tra 1 e 1000.');
    $dates=[];
    foreach (['scadenza_iscrizioni'=>'!Y-m-d\TH:i','data_inizio'=>'!Y-m-d','data_fine'=>'!Y-m-d'] as $name=>$format) {
        $value=trim((string)($input[$name] ?? '')); $date=$value!=='' ? DateTimeImmutable::createFromFormat($format,$value,new DateTimeZone('Europe/Rome')) : null;
        if ($value!=='' && (!$date || $date->format(substr($format,1))!==$value)) throw new RegistrationError('Inserisci date valide.');
        $dates[$name]=$date ? $date->format($name==='scadenza_iscrizioni' ? 'Y-m-d H:i:s' : 'Y-m-d') : null;
    }
    if ($dates['data_inizio'] && $dates['scadenza_iscrizioni'] && $dates['scadenza_iscrizioni']>$dates['data_inizio'].' 00:00:00') throw new RegistrationError('La scadenza deve precedere l’inizio del torneo.');
    if ($dates['data_inizio'] && $dates['data_fine'] && $dates['data_fine']<$dates['data_inizio']) throw new RegistrationError('La fine del torneo deve seguire l’inizio.');
    $action=$input['action'] ?? 'save';
    if ($action==='reopen' && (!$dates['scadenza_iscrizioni'] || $dates['scadenza_iscrizioni']<=date('Y-m-d H:i:s'))) throw new RegistrationError('Per riaprire imposta una nuova scadenza futura.');
    registration_transaction($pdo,function () use($pdo,$max,$dates,$staffId,$action) {
        $stmt=$pdo->query('SELECT id FROM tornei WHERE attivo=1 ORDER BY id DESC LIMIT 1 FOR UPDATE');
        if (!$stmt->fetchColumn()) $pdo->prepare('INSERT INTO tornei (nome,stagione,attivo) VALUES (?,?,1)')->execute(['Torneo Baone',date('Y')]);
        $t=registration_tournament($pdo,0,true);
        if ($action==='reopen' && $dates['data_inizio'] && $dates['data_inizio']<=date('Y-m-d')) throw new RegistrationError('Non puoi riaprire le iscrizioni dopo l’inizio del torneo.');
        $pdo->prepare('UPDATE tornei SET max_squadre=?,scadenza_iscrizioni=?,data_inizio=?,data_fine=?,iscrizioni_chiuse=?,iscrizioni_riaperte_at=IF(?="reopen",NOW(),iscrizioni_riaperte_at),iscrizioni_riaperte_da=IF(?="reopen",?,iscrizioni_riaperte_da) WHERE id=?')->execute([$max,$dates['scadenza_iscrizioni'],$dates['data_inizio'],$dates['data_fine'],$action==='close' ? 1 : ($action==='reopen' ? 0 : $t['iscrizioni_chiuse']),$action,$action,$staffId,$t['id']]);
        registration_audit($pdo,'configurazione_iscrizioni',null,null,$staffId,['torneo'=>$t['id'],'azione'=>$action,'valori'=>$dates+['max_squadre'=>$max]]);
    });
}

function registration_team_invitation(PDO $pdo, string $email, int $staffId): string
{
    $email=registration_normalize_email($email);
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190) throw new RegistrationError('Inserisci un indirizzo email valido.');
    return registration_transaction($pdo,function () use($pdo,$email,$staffId): string {
        $t=registration_tournament($pdo,0,true);
        if (!empty($t['data_inizio']) && date('Y-m-d')>=$t['data_inizio']) throw new RegistrationError('Il torneo è già iniziato.');
        $stmt=$pdo->prepare('SELECT COUNT(*) FROM squadre WHERE id_torneo=? OR id_torneo IS NULL'); $stmt->execute([$t['id']]);
        if ((int)$stmt->fetchColumn()>=(int)($t['max_squadre'] ?? MAX_SQUADRE)) throw new RegistrationError('Limite squadre raggiunto. L’invito non può superarlo.');
        $stmt=$pdo->prepare('SELECT id FROM capitani WHERE LOWER(TRIM(email))=?'); $stmt->execute([$email]);
        if ($stmt->fetchColumn()) throw new RegistrationError('Questa email ha già un account capitano.');
        $pdo->prepare('UPDATE inviti_squadra SET invalidato_at=NOW() WHERE id_torneo=? AND email=? AND usato_at IS NULL AND invalidato_at IS NULL')->execute([$t['id'],$email]);
        $token=generate_token(); $expiry=date('Y-m-d H:i:s',time()+7*86400);
        if (!empty($t['data_inizio'])) $expiry=min($expiry,$t['data_inizio'].' 00:00:00');
        $pdo->prepare('INSERT INTO inviti_squadra (id_torneo,email,token_hash,creato_da,scadenza) VALUES (?,?,?,?,?)')->execute([$t['id'],$email,hash_token($token),$staffId,$expiry]);
        $url=SITE_URL.'/capitano/registrati.php?invito='.rawurlencode($token);
        registration_enqueue($pdo,$email,'Invito iscrizione squadra',build_email_template('Iscrivi la tua squadra','L’organizzazione ti invita a iscrivere una squadra, anche se le iscrizioni pubbliche sono chiuse. L’invito non riserva un posto: resta valido il limite massimo di squadre.','Iscrivi squadra',$url,'Valido fino al '.$expiry.'. Entro lo stesso termine potrai completare la rosa.'));
        registration_audit($pdo,'invito_squadra_creato',null,null,$staffId,['torneo'=>$t['id'],'email_sha256'=>hash('sha256',$email),'scadenza'=>$expiry]);
        return $url;
    });
}

function registration_staff_approve(PDO $pdo, int $teamId, int $staffId, bool $approved): void
{
    registration_transaction($pdo,function () use($pdo,$teamId,$staffId,$approved) {
        [$team]=registration_lock_team($pdo,$teamId);
        registration_refresh_team($pdo,$teamId);
        if ($approved && ($problems=registration_team_requirements($pdo,$team))) throw new RegistrationError(implode(' ',$problems));
        $pdo->prepare('UPDATE squadre SET stato_approvazione=?,autorizzata=?,approvata_da=?,approvata_at=?,approvazione_note=? WHERE id=?')->execute([$approved?'approvata':'in_attesa',$approved?1:0,$approved?$staffId:null,$approved?date('Y-m-d H:i:s'):null,$approved?'Verificata rosa, autorizzazioni e quota.':null,$teamId]);
        registration_refresh_team($pdo,$teamId);
        registration_audit($pdo,$approved?'squadra_approvata':'approvazione_revocata',$teamId,null,$staffId);
        if ($approved) {
            $stmt=$pdo->prepare('SELECT email,nome FROM capitani WHERE id=?'); $stmt->execute([$team['id_capitano']]); $cap=$stmt->fetch();
            registration_enqueue($pdo,$cap['email'],'Iscrizione squadra confermata',build_email_template('Squadra approvata','La squadra '.$team['nome'].' è stata approvata dallo staff.','Area capitano',SITE_URL.'/capitano/dashboard.php'));
        }
    });
}

function registration_resend_player(PDO $pdo, int $id, ?int $capId = null, ?int $staffId = null, bool $inviteOnly = false): ?string
{
    registration_rate_limit($pdo,'resend:'.$id,3,300);
    return registration_transaction($pdo,function () use($pdo,$id,$capId,$staffId,$inviteOnly): ?string {
        $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=? AND stato_iscrizione<>"annullato"'); $stmt->execute([$id]); $p=$stmt->fetch();
        if (!$p) throw new RegistrationError('Partecipante non disponibile.');
        [$team,$t]=registration_lock_team($pdo,(int)$p['id_squadra']);
        if ($capId && (int)$team['id_capitano']!==$capId) throw new RegistrationError('Giocatore non autorizzato.');
        if ($p['id_capitano_account'] && $inviteOnly) throw new RegistrationError('Il capitano completa l’iscrizione dal proprio profilo.');
        if ($inviteOnly || !$p['codice_fiscale'] || $p['eta_iscrizione']===null) {
            registration_assert_open($t,$team);
            invalidate_previous_tokens($pdo,'invito_giocatore',$id);
            $token=create_verification_token($pdo,'invito_giocatore',(int)$team['id_capitano'],$id,null,168);
            $url=build_site_link('/iscrizione/giocatore.php',$token);
            registration_enqueue($pdo,$p['email'],'Completa iscrizione',build_email_template('Completa iscrizione','Completa personalmente i dati richiesti e i consensi.','Completa iscrizione',$url));
        } else {
            $url=null;
            if (!$p['email_verificata_at']) {
                invalidate_previous_tokens($pdo,'email_verifica',$id);
                $token=create_verification_token($pdo,'email_verifica',$p['id_capitano_account'] ? (int)$p['id_capitano_account'] : null,$id,null,72);
                registration_enqueue($pdo,$p['email'],'Verifica email',build_email_template('Verifica email','Conferma l’indirizzo email.','Conferma',build_site_link('/iscrizione/verifica-email.php',$token)));
            }
            $stmt=$pdo->prepare("SELECT id FROM autorizzazioni_cartacee WHERE id_giocatore=? AND stato IN ('generata','ricevuta','respinta') ORDER BY id DESC LIMIT 1"); $stmt->execute([$id]); $paper=(int)$stmt->fetchColumn();
            registration_receipt($pdo,$p,$paper ?: null);
        }
        registration_audit($pdo,'email_partecipante_richiesta',(int)$team['id'],$id,$staffId);
        return $url;
    });
}
