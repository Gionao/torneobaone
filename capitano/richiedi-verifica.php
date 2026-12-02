<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_capitano.php';
require_once __DIR__ . '/../includes/registration_actions.php';
capitano_session_start_secure();
$errors = [];
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!capitano_csrf_verify()) throw new RegistrationError('La sessione del modulo è scaduta. Ricarica la pagina e riprova.');
        $pdo = db();
        registration_request_captain_verification($pdo, (string) ($_POST['email'] ?? ''));
        $delivery = registration_dispatch_outbox($pdo);
        $success = 'Se esiste un account da verificare per questo indirizzo, l’invio del nuovo link è stato richiesto. La squadra già creata rimane conservata.';
        if ($delivery['errori']) $errors[] = 'Invio email non riuscito. La richiesta è conservata: contatta l’organizzazione per verificare la configurazione email o ritentare dalla coda email.';
    } catch (Throwable $e) { $errors[] = registration_error($e); }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
  <link rel="icon" type="image/x-icon" href="<?= SITE_URL ?>/assets/brand/02_favicon/favicon.ico">
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Richiedi verifica — <?= htmlspecialchars(SITE_NAME) ?></title>
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css">
  <style>
    body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: var(--navy); }
    .card { width: min(100%, 500px); background: var(--navy-mid); border: 1px solid rgba(201,168,76,.18); border-radius: 12px; padding: 2rem; }
    h1 { font-family: 'Barlow Condensed', sans-serif; letter-spacing: .08em; color: var(--gold); text-transform: uppercase; }
  </style>
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/captain-portal.css?v=phase05">
</head>
<body class="captain-auth-flow">
  <main class="card">
    <h1>Richiedi verifica</h1>
    <?php if ($errors): foreach ($errors as $error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endforeach; endif; ?>
    <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>
    <form method="post" class="admin-form" style="margin-top: 1rem;">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>">
      <p class="required-note">Inserisci l’indirizzo email usato per registrare l’account.</p>
      <div class="form-group">
        <label for="email">Email <span class="required-mark" aria-hidden="true">*</span></label>
        <input type="email" id="email" name="email" required>
      </div>
      <button type="submit" class="btn btn-gold" style="width:100%; justify-content:center;">Invia nuovo link</button>
    </form>
    <div style="margin-top:1rem; text-align:center;"><a href="<?= SITE_URL ?>/capitano/login.php">Torna al login</a></div>
  </main>
</body>
</html>
