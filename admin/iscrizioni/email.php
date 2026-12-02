<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/registration_actions.php';
require_tournament_operations(); $pdo=db(); $errors=[]; $success='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        $id=(int)($_POST['id'] ?? 0);
        if ($id) {
            $pdo->prepare("UPDATE iscrizioni_outbox SET stato='in_attesa' WHERE id=? AND (stato='errore' OR (stato='invio' AND created_at<DATE_SUB(NOW(),INTERVAL 1 HOUR)))")->execute([$id]);
            registration_audit($pdo,'email_retry',null,null,staff_id(),['id_email'=>$id]);
        }
        $result=registration_dispatch_outbox($pdo,20); $success='Inviate: '.$result['inviate'].'. Errori: '.$result['errori'].'.';
    } catch (Throwable $e) { $errors[]=registration_error($e); }
}
$jobs=$pdo->query('SELECT id,destinatario,oggetto,stato,tentativi,ultimo_errore,created_at FROM iscrizioni_outbox ORDER BY id DESC LIMIT 100')->fetchAll();
$pageTitle='Email iscrizioni'; require __DIR__.'/../_header.php';
?>
<div class="admin-page-header"><h1>Email iscrizioni</h1><p>Invii effettuati dopo il salvataggio dei dati. I messaggi non inviati possono essere ritentati.</p></div>
<?php foreach ($errors as $error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><button class="btn btn-gold">Invia messaggi in attesa</button></form>
<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Destinatario</th><th>Oggetto</th><th>Stato</th><th>Tentativi</th><th>Azione</th></tr></thead><tbody>
<?php foreach ($jobs as $job): ?><tr><td><?= htmlspecialchars($job['destinatario']) ?></td><td><?= htmlspecialchars($job['oggetto']) ?></td><td><?= htmlspecialchars($job['stato']) ?> <?= htmlspecialchars($job['ultimo_errore'] ?? '') ?></td><td><?= (int)$job['tentativi'] ?></td><td><?php if (in_array($job['stato'],['errore','invio'],true)): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"><input type="hidden" name="id" value="<?= (int)$job['id'] ?>"><button class="btn btn-outline">Riprova invio</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php require __DIR__.'/../_footer.php'; ?>
