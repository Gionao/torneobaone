<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth_capitano.php';
require_once __DIR__.'/../includes/registration_actions.php';
capitano_session_start_secure(); $pdo=db(); $errors=[]; $success='';
$token=trim((string)($_POST['token'] ?? $_GET['token'] ?? '')); $valid=get_valid_token($pdo,$token);
try {
    if (!$valid || $valid['tipo']!=='email_verifica') throw new RegistrationError('Link non valido, gia utilizzato o scaduto.');
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!capitano_csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        registration_verify_email($pdo,$token); $success='Email verificata. Se sei minorenne, l’iscrizione resta in attesa del modulo firmato e dell’approvazione dello staff.'; $valid=null;
    }
} catch (Throwable $e) { $errors[]=registration_error($e); }
ob_start(); if ($valid && !$errors): ?>
<p>Conferma la verifica del tuo indirizzo email.</p><form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>"><input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>"><button class="btn btn-gold">Conferma email</button></form>
<?php endif; $content=ob_get_clean(); $pageTitle='Verifica email'; require __DIR__.'/../shared/registration_page.php';
