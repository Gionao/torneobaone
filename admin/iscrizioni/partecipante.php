<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/registration_staff.php';
require_tournament_operations(); $pdo=db(); $errors=[]; $success='';
$id=(int)($_GET['id'] ?? 0);
if (!$id && !empty($_GET['r'])) { $stmt=$pdo->prepare('SELECT id_giocatore FROM autorizzazioni_cartacee WHERE riferimento=?'); $stmt->execute([(string)$_GET['r']]); $id=(int)$stmt->fetchColumn(); }
$stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=?'); $stmt->execute([$id]); $p=$stmt->fetch();
if (!$p) { http_response_code(404); exit('Partecipante non trovato.'); }
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        $action=$_POST['action'] ?? '';
        if ($action==='validate_paper') {
            $stmt=$pdo->prepare('SELECT id FROM autorizzazioni_cartacee WHERE id=? AND id_giocatore=?'); $stmt->execute([(int)($_POST['id_cartaceo'] ?? 0),$id]);
            if (!$paperId=$stmt->fetchColumn()) throw new RegistrationError('Modulo non associato al partecipante.');
            registration_validate_paper($pdo,(int)$paperId,staff_id(),$_POST);
        } elseif ($action==='resend') registration_resend_player($pdo,$id,null,staff_id());
        else registration_transaction($pdo,function () use($pdo,$id,$p,$action) {
            [$team]=registration_lock_team($pdo,(int)$p['id_squadra']);
            if ($action==='regenerate_paper') {
                if ($p['eta_iscrizione']===null || (int)$p['eta_iscrizione']>=18 || $p['stato_iscrizione']==='annullato') throw new RegistrationError('Modulo disponibile solo per un minorenne con dati completi.');
                $paper=registration_make_paper($pdo,$p,registration_documents($pdo)); registration_receipt($pdo,$p,$paper['id']); registration_invalidate_approval($pdo,(int)$team['id']);
            } elseif ($action==='check_in') {
                if (empty($_POST['identita_verificata'])) throw new RegistrationError('Conferma la verifica di persona, senza conservare copie del documento.');
                $pdo->prepare('UPDATE giocatori SET identita_verificata_at=NOW(),identita_verificata_da=? WHERE id=?')->execute([staff_id(),$id]);
            } elseif ($action==='withdraw') registration_withdraw_locked($pdo,$team,$id);
            elseif ($action==='link_captain') {
                $cap=$pdo->prepare('SELECT email FROM capitani WHERE id=?'); $cap->execute([$team['id_capitano']]); $email=$cap->fetchColumn();
                if (!$email || registration_normalize_email($email)!==registration_normalize_email($p['email'] ?? '') || empty($_POST['collegamento_verificato']) || $p['stato_iscrizione']==='annullato') throw new RegistrationError('Verifica che il giocatore sia il titolare dell’account capitano e abbia la stessa email.');
                $pdo->prepare('UPDATE giocatori SET id_capitano_account=?,ruolo_roster="capitano",ruolo="Capitano",numero_maglia=? WHERE id=?')->execute([$team['id_capitano'],$team['numero_maglia_capitano'],$id]);
            } else throw new RegistrationError('Azione non valida.');
            registration_refresh_team($pdo,(int)$team['id']); registration_audit($pdo,$action,(int)$team['id'],$id,staff_id());
        });
        registration_dispatch_outbox($pdo); $success='Operazione completata.';
    } catch (Throwable $e) { $errors[]=registration_error($e); }
}
$stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=?'); $stmt->execute([$id]); $p=$stmt->fetch();
$stmt=$pdo->prepare('SELECT * FROM autorizzazioni_cartacee WHERE id_giocatore=? ORDER BY id DESC'); $stmt->execute([$id]); $papers=$stmt->fetchAll();
$events=registration_latest_consents($pdo,$id);
$pageTitle='Iscrizione partecipante'; require __DIR__.'/../_header.php';
?>
<div class="admin-page-header"><h1><?= htmlspecialchars($p['nome'].' '.$p['cognome']) ?></h1><p><?= htmlspecialchars($p['email'] ?? '') ?> · <?= htmlspecialchars($p['stato_iscrizione']) ?></p><a href="../squadre/dettaglio.php?id=<?= (int)$p['id_squadra'] ?>">Torna alla squadra</a></div>
<?php foreach ($errors as $error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<div class="admin-form"><p>Codice fiscale: <?= htmlspecialchars($p['codice_fiscale'] ?? 'Da completare') ?></p><p>Data di nascita: <?= htmlspecialchars($p['data_nascita'] ?? '') ?></p><p>Identita al check-in: <?= htmlspecialchars($p['identita_verificata_at'] ?? 'Da verificare di persona') ?></p>
<?php foreach ($events as $code=>$event): ?><p><?= htmlspecialchars($code.': '.$event['valore'].' — documento #'.$event['id_documento']) ?></p><?php endforeach; ?></div>
<form method="post" class="admin-form"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><div class="form-actions"><button class="btn btn-gold" name="action" value="resend">Reinvia verifica e riepilogo</button><?php if ($p['eta_iscrizione']!==null && (int)$p['eta_iscrizione']<18): ?><button class="btn btn-outline" name="action" value="regenerate_paper">Rigenera e invia modulo genitore</button><?php endif; ?></div></form>
<form method="post" class="admin-form"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="check_in"><label class="registration-check"><input type="checkbox" name="identita_verificata" value="1" required> Ho verificato di persona l’identita del partecipante senza acquisire copie del documento.</label><button class="btn btn-outline">Registra check-in</button></form>
<?php if (!$p['id_capitano_account']): ?><form method="post" class="admin-form"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="link_captain"><label class="registration-check"><input type="checkbox" name="collegamento_verificato" value="1" required> Ho verificato che questo giocatore coincide con il capitano della squadra.</label><button class="btn btn-outline">Collega account capitano</button></form><?php endif; ?>
<?php foreach ($papers as $paper): ?>
<section class="admin-form"><h2>Modulo genitore #<?= (int)$paper['id'] ?></h2><p><?= htmlspecialchars($paper['stato']) ?> · Riferimento <?= htmlspecialchars($paper['riferimento']) ?></p>
<?php if ($paper['stato']!=='sostituita'): ?><p><a class="btn btn-outline" href="modulo.php?id=<?= (int)$paper['id'] ?>">Scarica modulo</a></p><?php endif; ?>
<?php if (in_array($paper['stato'],['generata','ricevuta','respinta'],true)): ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="validate_paper"><input type="hidden" name="id_cartaceo" value="<?= (int)$paper['id'] ?>">
<div class="form-group"><label for="ref-<?= (int)$paper['id'] ?>">Riferimento riportato sul modulo ricevuto</label><input id="ref-<?= (int)$paper['id'] ?>" name="riferimento" required maxlength="36"></div>
<div class="form-group"><label for="channel-<?= (int)$paper['id'] ?>">Ricevuto tramite</label><select id="channel-<?= (int)$paper['id'] ?>" name="canale" required><option value="">Seleziona</option><option value="whatsapp">WhatsApp</option><option value="consegna">Consegna diretta</option></select></div>
<label class="registration-check"><input type="checkbox" name="firma_verificata" value="1" required> Ho verificato la firma e le dichiarazioni del genitore sul modulo ricevuto.</label>
<?php $consentDocs=json_decode($paper['versioni_documenti'],true); require __DIR__.'/../../shared/registration_consents.php'; ?>
<div class="form-group"><label>Note staff<input name="note" maxlength="500"></label></div><button class="btn btn-gold">Valida autorizzazione cartacea</button></form>
<?php endif; ?></section><?php endforeach; ?>
<?php require __DIR__.'/../_footer.php'; ?>
