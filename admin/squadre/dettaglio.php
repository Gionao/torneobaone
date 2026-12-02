<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/registration_staff.php';
require_tournament_operations(); $pdo=db(); $id=(int)($_GET['id'] ?? 0); $errors=[]; $success='';
try {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        if (($_POST['action'] ?? '')==='enable_account') {
            registration_transaction($pdo,function () use($pdo,$id) { registration_lock_team($pdo,$id); $pdo->prepare('UPDATE squadre SET attiva=1 WHERE id=?')->execute([$id]); registration_audit($pdo,'accesso_capitano_abilitato',$id,null,staff_id()); });
        } else registration_staff_approve($pdo,$id,staff_id(),($_POST['action'] ?? '')==='approve');
        registration_dispatch_outbox($pdo); $success='Squadra aggiornata.';
    }
    registration_transaction($pdo,function () use($pdo,$id) { registration_lock_team($pdo,$id); registration_refresh_team($pdo,$id); });
} catch (Throwable $e) { $errors[]=registration_error($e); }
$stmt=$pdo->prepare('SELECT s.*,c.nome AS capitano_nome,c.cognome AS capitano_cognome,c.email AS capitano_email FROM squadre s LEFT JOIN capitani c ON c.id=s.id_capitano WHERE s.id=?'); $stmt->execute([$id]); $team=$stmt->fetch();
if (!$team) { http_response_code(404); exit('Squadra non trovata.'); }
$stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id_squadra=? ORDER BY stato_iscrizione="annullato",id_capitano_account IS NULL,cognome,nome'); $stmt->execute([$id]); $players=$stmt->fetchAll();
$problems=registration_team_requirements($pdo,$team); $pageTitle='Verifica squadra'; require __DIR__.'/../_header.php';
?>
<div class="admin-page-header"><h1><?= htmlspecialchars($team['nome']) ?></h1><p>Capitano: <?= htmlspecialchars($team['capitano_nome'].' '.$team['capitano_cognome'].' — '.$team['capitano_email']) ?></p></div>
<?php foreach ($errors as $error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<div class="admin-form"><h2>Approvazione staff</h2><p>Stato: <?= htmlspecialchars($team['stato_iscrizione'].' · '.$team['stato_approvazione']) ?>. Quota: €<?= number_format((float)$team['quota_iscrizione'],2,',','.') ?>.</p>
<?php foreach ($problems as $problem): ?><p><?= htmlspecialchars($problem) ?></p><?php endforeach; ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><div class="form-actions"><button class="btn btn-gold" name="action" value="approve" <?= $problems?'disabled':'' ?>>Approva squadra</button><button class="btn btn-outline" name="action" value="revoke">Revoca approvazione</button><?php if (!$team['attiva']): ?><button class="btn btn-outline" name="action" value="enable_account">Abilita accesso capitano</button><?php endif; ?></div></form><p>L’abilitazione dell’accesso del capitano permette di completare i dati; l’approvazione della squadra richiede rosa completa, autorizzazioni e quota pagata.</p></div>
<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Partecipante</th><th>Email</th><th>Numero</th><th>Iscrizione</th><th>Azioni</th></tr></thead><tbody>
<?php foreach ($players as $p): ?><tr><td><?= htmlspecialchars($p['nome'].' '.$p['cognome']) ?><?= $p['id_capitano_account']?' (capitano)':'' ?></td><td><?= htmlspecialchars($p['email'] ?? '') ?></td><td><?= htmlspecialchars((string)($p['numero_maglia'] ?? '—')) ?></td><td><?= htmlspecialchars($p['stato_iscrizione']) ?></td><td><a class="btn btn-outline" href="../iscrizioni/partecipante.php?id=<?= (int)$p['id'] ?>">Verifica iscrizione</a></td></tr><?php endforeach; ?>
</tbody></table></div><p><a href="../iscrizioni/index.php">Tutte le iscrizioni</a> · <a href="../iscrizioni/email.php">Coda email</a></p>
<?php require __DIR__.'/../_footer.php'; ?>
