<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth_capitano.php';
require_once __DIR__.'/../includes/registration_actions.php';
capitano_session_start_secure(); $pdo=db(); $errors=[]; $success=''; $person=null;
$token=trim((string)($_POST['token'] ?? $_GET['token'] ?? ''));
try {
    $valid=get_valid_token($pdo,$token);
    if (!$valid || $valid['tipo']!=='invito_giocatore') throw new RegistrationError('Invito non valido, gia utilizzato o scaduto. Chiedi al capitano un nuovo link.');
    $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=? AND stato_iscrizione<>"annullato"'); $stmt->execute([$valid['id_giocatore']]); $person=$stmt->fetch();
    if (!$person) throw new RegistrationError('Partecipante non disponibile.');
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!capitano_csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        registration_save_player($pdo,(int)$person['id'],$_POST,$token);
        $delivery=registration_dispatch_outbox($pdo);
        $success='Dati salvati. Controlla la tua email per verificare l’indirizzo e accedere alla pagina della tua iscrizione.';
        if ($delivery['errori']) $success.=' Alcune email non sono state inviate: il capitano o lo staff possono riprovare l’invio.';
        $person=null;
    }
} catch (Throwable $e) { $errors[]=registration_error($e); }
ob_start();
if ($person): ?>
<form method="post" class="player-form admin-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>"><input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
<?php require __DIR__.'/../shared/registration_person_fields.php'; ?>
<button class="btn btn-gold">Salva iscrizione</button></form>
<?php endif;
$content=ob_get_clean(); $pageTitle='Completa iscrizione giocatore'; require __DIR__.'/../shared/registration_page.php';
