<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/registration_staff.php';
require_admin(); $pdo=db(); $errors=[]; $success=''; $inviteUrl='';
try {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        if (($_POST['action'] ?? '')==='invite_team') {
            registration_rate_limit($pdo,'team-invite:'.staff_id(),10,600);
            $inviteUrl=registration_team_invitation($pdo,(string)($_POST['email'] ?? ''),staff_id()); $success='Invito squadra creato. Il limite di squadre resta valido.';
        } else { registration_update_settings($pdo,$_POST,staff_id()); $success='Configurazione aggiornata.'; }
        $delivery=registration_dispatch_outbox($pdo);
        if ($delivery['errori']) $errors[]='Alcune email non sono state inviate: puoi riprovare dalla coda email.';
    }
} catch (Throwable $e) { $errors[]=registration_error($e); }
try { $t=registration_tournament($pdo); } catch (RegistrationError $e) { $t=['max_squadre'=>MAX_SQUADRE,'scadenza_iscrizioni'=>null,'data_inizio'=>null,'data_fine'=>null]; }
$pageTitle='Configurazione iscrizioni'; require __DIR__.'/../_header.php';
?>
<div class="admin-page-header"><h1>Configurazione iscrizioni</h1><p>Orari nel fuso Europe/Rome. Il torneo chiude le modifiche dei capitani dalla mezzanotte del giorno di inizio.</p></div>
<?php foreach ($errors as $error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<form method="post" class="admin-form"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
<div class="form-group"><label for="max-teams">Numero massimo di squadre</label><input id="max-teams" type="number" name="max_squadre" min="1" max="1000" required value="<?= (int)($t['max_squadre'] ?? MAX_SQUADRE) ?>"></div>
<div class="form-group"><label for="deadline">Scadenza iscrizioni</label><input id="deadline" type="datetime-local" name="scadenza_iscrizioni" value="<?= !empty($t['scadenza_iscrizioni']) ? htmlspecialchars(date('Y-m-d\TH:i',strtotime($t['scadenza_iscrizioni']))) : '' ?>"></div>
<div class="form-group"><label for="start-date">Inizio torneo</label><input id="start-date" type="date" name="data_inizio" value="<?= htmlspecialchars($t['data_inizio'] ?? '') ?>"></div>
<div class="form-group"><label for="end-date">Fine torneo</label><input id="end-date" type="date" name="data_fine" value="<?= htmlspecialchars($t['data_fine'] ?? '') ?>"></div>
<p>Stato: <strong><?= registration_open($t) ? 'Iscrizioni aperte' : 'Iscrizioni chiuse' ?></strong>. Nessuna cancellazione automatica dei dati.</p>
<div class="form-actions"><button class="btn btn-gold" name="action" value="save">Salva configurazione</button><button class="btn btn-outline" name="action" value="close">Chiudi iscrizioni</button><button class="btn btn-outline" name="action" value="reopen">Riapri con la nuova scadenza</button></div></form>
<form method="post" class="admin-form"><h2>Invita una squadra</h2><p>Valido anche dopo la chiusura pubblica, per 7 giorni e comunque prima dell’inizio del torneo. L’invito è personale, utilizzabile una sola volta e non riserva un posto.</p><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="invite_team"><div class="form-group"><label for="invite-email">Email del capitano</label><input id="invite-email" name="email" type="email" maxlength="190" required></div><button class="btn btn-gold">Invia invito squadra</button></form>
<?php if ($inviteUrl): ?><div class="admin-form"><label for="team-invite-link">Link invito</label><input id="team-invite-link" type="text" readonly value="<?= htmlspecialchars($inviteUrl) ?>"></div><?php endif; ?>
<p><a href="index.php">Iscrizioni</a> · <a href="email.php">Coda email</a></p>
<?php require __DIR__.'/../_footer.php'; ?>
