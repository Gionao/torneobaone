<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);

$testDb='tb_registration_'.bin2hex(random_bytes(5));
$host=getenv('DB_HOST') ?: 'localhost'; $user=getenv('DB_USER') ?: 'root'; $password=getenv('DB_PASS') ?: '';
$root=new PDO('mysql:host='.$host.';charset=utf8mb4',$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$root->exec('CREATE DATABASE `'.$testDb.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
putenv('DB_NAME='.$testDb); putenv('APP_ENV=local');
require_once dirname(__DIR__,2).'/includes/registration_staff.php';
require_once dirname(__DIR__,2).'/includes/registration_pdf.php';
$pdo=db(); $checks=0;
function check(bool $ok,string $label): void { global $checks; if (!$ok) throw new RuntimeException($label); ++$checks; echo "PASS $label\n"; }
function rejects(callable $fn,string $label): void { try { $fn(); } catch (RegistrationError $e) { check(true,$label); return; } check(false,$label); }
function cf(int $n): string {
    $base=sprintf('ZZZZZZ00A00Z%03d',$n);
    foreach (range('A','Z') as $letter) if (registration_valid_codice_fiscale($base.$letter)) return $base.$letter;
    throw new RuntimeException('CF sintetico non generato');
}
function person(int $n,bool $minor=false): array {
    return ['nome'=>'Nome test '.$n,'cognome'=>'Cognome test','email'=>'person'.$n.'@example.invalid','telefono'=>'0000000000','data_nascita'=>$minor ? date('Y-m-d',strtotime('-17 years')) : '2000-01-01','indirizzo'=>'Indirizzo sintetico','codice_fiscale'=>cf($n),'accetta_privacy'=>'1','accetta_regolamento'=>'1','accetta_responsabilita'=>'1','accetta_foto'=>'0'];
}
function queued_token(PDO $pdo,string $email,string $subject): string {
    $s=$pdo->prepare('SELECT corpo FROM iscrizioni_outbox WHERE destinatario=? AND oggetto=? ORDER BY id DESC LIMIT 1'); $s->execute([$email,$subject]);
    if (!preg_match('/token=([a-f0-9]{64})/',$s->fetchColumn(),$m)) throw new RuntimeException('Token email non trovato: '.$subject);
    return $m[1];
}
function import_sql(PDO $pdo,string $sql): void {
    $delimiter=';'; $buffer='';
    foreach (explode("\n",$sql) as $line) {
        if (preg_match('/^DELIMITER\s+(\S+)/',trim($line),$m)) { $delimiter=$m[1]; continue; }
        $buffer.=$line."\n";
        if (str_ends_with(trim($line),$delimiter)) { $statement=substr(rtrim($buffer),0,-strlen($delimiter)); $pdo->exec($statement); $buffer=''; }
    }
}
$keep=getenv('TB_REGISTRATION_KEEP')==='1';
try {
    import_sql($pdo,file_get_contents(dirname(__DIR__,2).'/database/schema_complete.sql'));
    check((int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()>=45,'Schema completo importato su database isolato');
    $pdo->prepare('INSERT INTO admin (username,password_hash,is_super_admin) VALUES (?,?,1)')->execute(['registration_admin',password_hash('Test-only-password-123!',PASSWORD_BCRYPT)]); $staffId=(int)$pdo->lastInsertId();
    foreach (['segreteria'=>['torneo','segreteria'],'bar'=>['pos','bar']] as $name=>[$area,$role]) {
        $pdo->prepare('INSERT INTO admin (username,password_hash) VALUES (?,?)')->execute(['registration_'.$name,password_hash('Test-only-password-123!',PASSWORD_BCRYPT)]);
        $pdo->prepare('INSERT INTO staff_assegnazioni (id_admin,area,ruolo) VALUES (?,?,?)')->execute([$pdo->lastInsertId(),$area,$role]);
    }
    $settings=['max_squadre'=>'3','scadenza_iscrizioni'=>'2998-01-01T12:00','data_inizio'=>'2999-01-01','data_fine'=>'2999-01-30'];
    registration_update_settings($pdo,$settings,$staffId);
    check(registration_open(registration_tournament($pdo)),'Configurazione amministrativa crea torneo e apre iscrizioni');
    rejects(fn()=>registration_update_settings($pdo,array_replace($settings,['max_squadre'=>'0']),$staffId),'Limite squadre non valido respinto');
    $signup=person(1)+['nome_squadra'=>'Squadra test A','colore_squadra'=>'#174A7E','numero_giocatori_previsto'=>'9','password'=>'Test-only-password-123!'];
    $signup['accetta_foto']='1';
    rejects(fn()=>registration_create_team($pdo,array_replace($signup,['data_nascita'=>date('Y-m-d',strtotime('-17 years'))])),'Capitano minorenne respinto');
    rejects(fn()=>registration_create_team($pdo,array_replace($signup,['accetta_foto'=>''])),'Scelta foto esplicita obbligatoria');
    $teamId=registration_create_team($pdo,$signup);
    $capId=(int)$pdo->query('SELECT id_capitano FROM squadre WHERE id='.$teamId)->fetchColumn();
    check((int)$pdo->query('SELECT COUNT(*) FROM giocatori WHERE id_squadra='.$teamId)->fetchColumn()===1,'Capitano incluso nella rosa senza auto-invito');
    $capPlayer=(int)$pdo->query('SELECT id FROM giocatori WHERE id_capitano_account='.$capId)->fetchColumn();
    $pendingEmail=false;
    try { registration_create_team($pdo,$signup); }
    catch (RegistrationPendingVerification $e) { $pendingEmail=str_contains($e->getMessage(),'non è ancora verificato'); }
    check($pendingEmail,'Secondo signup con stessa email indica recupero della verifica pendente');
    $pendingCf=false;
    try { registration_create_team($pdo,array_replace($signup,['email'=>'different@example.invalid'])); }
    catch (RegistrationPendingVerification $e) { $pendingCf=str_contains($e->getMessage(),'codice fiscale'); }
    check($pendingCf,'Secondo signup con stesso CF e altra email riconosce la prima richiesta pendente');
    check((int)$pdo->query('SELECT COUNT(*) FROM squadre')->fetchColumn()===1,'Tentativi ripetuti non duplicano la squadra esistente');
    $capToken=queued_token($pdo,$signup['email'],'Verifica account capitano');
    registration_verify_email($pdo,$capToken);
    check($pdo->query('SELECT stato_iscrizione FROM giocatori WHERE id='.$capPlayer)->fetchColumn()==='completo','Capitano completo dopo verifica email');
    rejects(fn()=>registration_verify_email($pdo,$capToken),'Replay token email respinto');
    rejects(fn()=>registration_invite_player($pdo,$teamId,$capId,$signup),'Auto-invito capitano respinto');
    $tokens=[]; $players=[];
    foreach (range(2,8) as $n) {
        $data=person($n,$n===3);
        $inv=registration_invite_player($pdo,$teamId,$capId,$data); $players[$n]=$inv['id'];
        parse_str(parse_url($inv['url'],PHP_URL_QUERY),$query); $tokens[$n]=$query['token'];
        if ($n===2) {
            rejects(fn()=>registration_save_player($pdo,$inv['id'],array_replace($data,['codice_fiscale'=>cf(1)]),$tokens[$n]),'Duplicato codice fiscale respinto');
            check(get_valid_token($pdo,$tokens[$n])!==null,'Invito conservato dopo errore di validazione');
            rejects(fn()=>registration_save_player($pdo,$inv['id'],array_replace($data,['email'=>'changed@example.invalid']),$tokens[$n]),'Email invito vincolata al destinatario');
        }
        registration_save_player($pdo,$inv['id'],$data,$tokens[$n]);
        rejects(fn()=>registration_save_player($pdo,$inv['id'],$data,$tokens[$n]),'Invito single-use #'.$n);
        registration_verify_email($pdo,queued_token($pdo,$data['email'],'Verifica email giocatore'));
    }
    check($pdo->query('SELECT stato_iscrizione FROM giocatori WHERE id='.$players[2])->fetchColumn()==='completo','Adulto senza consenso foto completa iscrizione');
    check($pdo->query('SELECT stato_iscrizione FROM giocatori WHERE id='.$players[3])->fetchColumn()==='in_attesa_genitore','Minorenne richiede modulo validato');
    $paper=$pdo->query('SELECT * FROM autorizzazioni_cartacee WHERE id_giocatore='.$players[3].' ORDER BY id DESC LIMIT 1')->fetch();
    $pdf=registration_paper_pdf($pdo,(int)$paper['id']);
    check(str_starts_with($pdf,'%PDF-'),'Modulo PDF generato');
    $paperInput=['riferimento'=>$paper['riferimento'],'canale'=>'whatsapp','firma_verificata'=>'1','accetta_privacy'=>'1','accetta_regolamento'=>'1','accetta_responsabilita'=>'1','accetta_foto'=>'0'];
    rejects(fn()=>registration_validate_paper($pdo,(int)$paper['id'],$staffId,array_replace($paperInput,['riferimento'=>'wrong'])),'Riferimento modulo errato respinto');
    rejects(fn()=>registration_validate_paper($pdo,(int)$paper['id'],$staffId,array_replace($paperInput,['firma_verificata'=>''])),'Firma genitore richiesta');
    registration_validate_paper($pdo,(int)$paper['id'],$staffId,$paperInput);
    check($pdo->query('SELECT stato_iscrizione FROM giocatori WHERE id='.$players[3])->fetchColumn()==='completo','Autorizzazione WhatsApp validata dallo staff');
    rejects(fn()=>registration_validate_paper($pdo,(int)$paper['id'],$staffId,$paperInput),'Modulo gia validato non riutilizzabile');
    rejects(fn()=>registration_staff_approve($pdo,$teamId,$staffId,true),'Approvazione senza pagamento respinta');
    $pdo->exec("INSERT INTO metodi_pagamento (nome) VALUES ('Pagamento sintetico test')"); $methodId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO transazioni (id_squadra,importo,id_metodo_pagamento,data_pagamento,id_organizzatore) VALUES (?,200,?,CURDATE(),?)')->execute([$teamId,$methodId,$staffId]);
    registration_refresh_team($pdo,$teamId);
    check($pdo->query('SELECT stato_iscrizione FROM squadre WHERE id='.$teamId)->fetchColumn()!=='completa','Pagamento non approva automaticamente');
    registration_staff_approve($pdo,$teamId,$staffId,true);
    check($pdo->query('SELECT stato_iscrizione FROM squadre WHERE id='.$teamId)->fetchColumn()==='completa','8 persone complete, quota e approvazione confermano squadra');
    registration_transaction($pdo,fn()=>registration_revoke_photo($pdo,$capPlayer));
    check(registration_latest_consents($pdo,$capPlayer)['liberatoria_foto']['valore']==='revocato','Revoca foto append-only');
    $pdo->prepare("INSERT INTO consensi_eventi (id_giocatore,codice_controllo,id_documento,valore,attore_tipo,canale) VALUES (?,'liberatoria_foto',?,'accettato','partecipante','web')")->execute([$capPlayer,registration_documents($pdo)['liberatoria_foto']['id']]);
    registration_transaction($pdo,fn()=>registration_revoke_photo($pdo,$capPlayer));
    check(registration_latest_consents($pdo,$capPlayer)['liberatoria_foto']['valore']==='revocato','Revoca consenso foto registrata senza sovrascrivere storico');
    registration_refresh_team($pdo,$teamId);
    check($pdo->query('SELECT stato_iscrizione FROM squadre WHERE id='.$teamId)->fetchColumn()==='completa','Revoca foto non annulla iscrizione');
    foreach ([9,10] as $n) registration_invite_player($pdo,$teamId,$capId,person($n));
    rejects(fn()=>registration_invite_player($pdo,$teamId,$capId,person(11)),'Massimo 10 partecipanti attivi incluso capitano');
    $replacement=registration_invite_player($pdo,$teamId,$capId,person(12),$players[2]);
    check((int)$pdo->query('SELECT COUNT(*) FROM giocatori WHERE id_squadra='.$teamId)->fetchColumn()===11,'Sostituzione conserva il giocatore ritirato oltre le 10 righe storiche');
    check($pdo->query('SELECT stato_iscrizione FROM giocatori WHERE id='.$players[2])->fetchColumn()==='annullato','Ritiro conserva evidenze');
    check((int)$pdo->query('SELECT sostituisce_id FROM giocatori WHERE id='.$replacement['id'])->fetchColumn()===$players[2],'Sostituto collegato al precedente');
    check($pdo->query('SELECT stato_iscrizione FROM squadre WHERE id='.$teamId)->fetchColumn()!=='completa','Sostituzione richiede nuova approvazione');
    $closed=array_replace($settings,['action'=>'close','max_squadre'=>'2']); registration_update_settings($pdo,$closed,$staffId);
    check(!registration_open(registration_tournament($pdo)),'Chiusura amministrativa applicata');
    rejects(fn()=>registration_invite_player($pdo,$teamId,$capId,person(13)),'Invito giocatore bloccato dopo chiusura');
    rejects(fn()=>registration_create_team($pdo,array_replace($signup,person(20),['nome_squadra'=>'Bloccata'])),'Signup pubblico bloccato dopo chiusura');
    $url=registration_team_invitation($pdo,'person21@example.invalid',$staffId); parse_str(parse_url($url,PHP_URL_QUERY),$q); $teamToken=$q['invito'];
    $special=array_replace($signup,person(21),['nome_squadra'=>'Squadra speciale']);
    rejects(fn()=>registration_create_team($pdo,array_replace($special,['email'=>'other@example.invalid']),$teamToken),'Invito squadra vincolato alla email');
    $specialTeam=registration_create_team($pdo,$special,$teamToken);
    check($specialTeam>$teamId,'Invito speciale consente iscrizione dopo chiusura');
    rejects(fn()=>registration_create_team($pdo,$special,$teamToken),'Invito squadra monouso');
    rejects(fn()=>registration_team_invitation($pdo,'person22@example.invalid',$staffId),'Invito speciale rispetta limite squadre');
    $specialCap=(int)$pdo->query('SELECT id_capitano FROM squadre WHERE id='.$specialTeam)->fetchColumn();
    registration_invite_player($pdo,$specialTeam,$specialCap,person(22)); check(true,'Squadra invitata completa rosa entro scadenza speciale');
    registration_update_settings($pdo,$settings+['action'=>'reopen'],$staffId);
    check(registration_open(registration_tournament($pdo)),'Riapertura con nuova scadenza');
    rejects(fn()=>registration_update_settings($pdo,array_replace($settings,['action'=>'reopen','scadenza_iscrizioni'=>'2000-01-01T12:00']),$staffId),'Riapertura con data passata respinta');
    foreach (range(1,3) as $n) registration_rate_limit($pdo,'unit-rate',3,60);
    rejects(fn()=>registration_rate_limit($pdo,'unit-rate',3,60),'Rate limit verificato');
    $result=registration_dispatch_outbox($pdo,100,fn()=>false);
    check($result['errori']>0 && $result['inviate']===0,'Errore SMTP non perde registrazioni e resta ritentabile');
    $pdo->exec("UPDATE iscrizioni_outbox SET stato='in_attesa' WHERE stato='errore'");
    $attachmentCount=0;
    $result=registration_dispatch_outbox($pdo,100,function ($job,$attachments) use(&$attachmentCount) { foreach ($attachments as $a) if (!str_starts_with($a['data'],'%PDF-')) throw new RuntimeException('Allegato non PDF'); $attachmentCount+=count($attachments); return true; });
    check($result['inviate']>0 && $result['errori']===0,'Retry email senza messaggi duplicati o perdita dati');
    check($attachmentCount>=5,'Modulo e documenti allegati alla email del minorenne');
    $dir=dirname(__DIR__,2).'/storage/registration-test'; if (!is_dir($dir)) mkdir($dir,0750,true);
    file_put_contents($dir.'/modulo-test.pdf',$pdf);
    if ($keep) file_put_contents($dir.'/fixture.json',json_encode(['database'=>$testDb,'team'=>$teamId,'capitano'=>$capId,'giocatore'=>$players[3],'staff'=>$staffId,'password'=>'Test-only-password-123!'],JSON_PRETTY_PRINT));
    echo "SUCCESS: $checks verifiche; database $testDb; nessuna email reale inviata.\n";
} finally {
    if (!$keep) $root->exec('DROP DATABASE `'.$testDb.'`');
}
