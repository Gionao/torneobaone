<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth_capitano.php';
require_once __DIR__ . '/../includes/registration_actions.php';
require_capitano(); $pdo=db(); $errors=[]; $success=''; $person=null; $isCaptain=true;
try {
    $stmt=$pdo->prepare('SELECT id FROM squadre WHERE id_capitano=?'); $stmt->execute([$_SESSION['capitano_id']]); $teamId=(int)$stmt->fetchColumn();
    $person=registration_transaction($pdo,function () use($pdo,$teamId) { [$team]=registration_lock_team($pdo,$teamId); return registration_captain_player($pdo,$team); });
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!capitano_csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        if (($_POST['action'] ?? '')==='revoke_photo') registration_transaction($pdo,fn()=>registration_revoke_photo($pdo,(int)$person['id']));
        else registration_save_player($pdo,(int)$person['id'],$_POST,'',(int)$_SESSION['capitano_id']);
        registration_dispatch_outbox($pdo); $success='Iscrizione aggiornata.';
    }
} catch (Throwable $e) { $errors[]=registration_error($e); }
$pageTitle='La tua iscrizione come capitano'; require __DIR__ . '/_header.php';
?>
<div class="admin-page-header"><h1>La tua iscrizione</h1><p>Il capitano è uno dei partecipanti della squadra. Completa i dati e i consensi.</p></div>
<?php foreach ($errors as $error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<?php if ($person): ?><form method="post" class="admin-form captain-panel"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>"><?php require __DIR__ . '/../shared/registration_person_fields.php'; ?><button class="btn btn-gold">Salva iscrizione</button></form>
<form method="post" class="admin-form captain-panel"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>"><input type="hidden" name="action" value="revoke_photo"><button class="btn btn-outline">Revoca consenso foto e video</button></form><?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
