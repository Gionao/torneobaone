<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth_capitano.php';
require_once __DIR__ . '/../includes/registration_actions.php';
require_once __DIR__ . '/../includes/team_settings.php';
capitano_session_start_secure();
if (is_capitano_logged()) { header('Location: ' . SITE_URL . '/capitano/dashboard.php'); exit; }
$pdo=db(); $errors=[]; $success=''; $needsVerification=false;
$invitationToken=trim((string)($_POST['invito_squadra'] ?? $_GET['invito'] ?? ''));
$iscrizioniAperte=false; $maxSquadre=MAX_SQUADRE;
try {
    $inv=registration_invitation($pdo,$invitationToken);
    if ($invitationToken!=='' && !$inv) throw new RegistrationError('Invito squadra non valido o scaduto.');
    $t=registration_tournament($pdo,(int)($inv['id_torneo'] ?? 0));
    $maxSquadre=(int)($t['max_squadre'] ?? MAX_SQUADRE);
    $count=$pdo->prepare('SELECT COUNT(*) FROM squadre WHERE id_torneo=? OR id_torneo IS NULL'); $count->execute([$t['id']]);
    $iscrizioniAperte=registration_open($t,null,$inv) && (int)$count->fetchColumn()<$maxSquadre;
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!capitano_csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        registration_rate_limit($pdo,'signup:' . ($_SERVER['REMOTE_ADDR'] ?? 'cli'),10,600);
        $logo=team_logo_upload($_FILES['team_logo'] ?? []);
        registration_create_team($pdo,$_POST,$invitationToken,$logo);
        $delivery=registration_dispatch_outbox($pdo);
        $success='Account e squadra creati. Verifica la tua email per accedere. Il capitano è incluso nella rosa.';
        if ($delivery['errori']) $success.=' Invio email non riuscito: puoi richiedere un nuovo link dalla pagina Verifica account.';
        $iscrizioniAperte=false;
    }
} catch (Throwable $e) { $errors[]=registration_error($e); $needsVerification=$e instanceof RegistrationPendingVerification; }
?>
<!DOCTYPE html>
<html lang="it">
<head>
  <link rel="icon" type="image/x-icon" href="<?= SITE_URL ?>/assets/brand/02_favicon/favicon.ico">
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Registrazione capitano — <?= htmlspecialchars(SITE_NAME) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css">
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/admin.css">
  <style>
    body { background: var(--navy); }
    .auth-card { max-width: 760px; margin: 2rem auto; background: var(--navy-mid); border:1px solid rgba(201,168,76,.18); border-radius: var(--radius); padding: 2rem; }
    .brand { text-align:center; margin-bottom: 1.2rem; }
    .brand img { width: 52px; margin:0 auto 0.7rem; }
    .brand h1 { font-family:'Barlow Condensed',sans-serif; text-transform:uppercase; letter-spacing:.08em; color:var(--gold); }
    .grid2 { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap: 1rem; }
    @media (max-width: 640px) { .grid2 { grid-template-columns:1fr; } }
  </style>
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/captain-portal.css?v=phase05">
</head>
<body class="captain-auth-flow captain-signup-flow">
<div class="auth-card">
  <div class="brand">
    <img src="<?= SITE_URL ?>/assets/brand/01_loghi/png/logo_scudetto_compatto.png" alt="">
    <h1>Registrazione Capitano</h1>
  </div>

  <?php if ($errors): foreach ($errors as $error): ?>
    <div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div>
  <?php endforeach; endif; ?>
  <?php if ($needsVerification): ?>
    <p>La prima richiesta è conservata: non occorre creare una seconda squadra.</p>
    <p><a class="btn btn-gold" href="<?= SITE_URL ?>/capitano/richiedi-verifica.php">Richiedi un nuovo link di verifica</a></p>
  <?php endif; ?>
  <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>
  <?php if ($success): ?><p><a href="<?= SITE_URL ?>/capitano/richiedi-verifica.php">Non hai ricevuto la mail? Richiedi un nuovo link di verifica</a></p><?php endif; ?>
  <?php if (!$iscrizioniAperte && !$success): ?>
    <div class="alert alert-error" role="alert">Le iscrizioni sono chiuse oppure è stato raggiunto il limite di <?= $maxSquadre ?> squadre.</div>
  <?php endif; ?>

  <?php if ($iscrizioniAperte): ?><form method="post" enctype="multipart/form-data" class="admin-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>">

    <input type="hidden" name="invito_squadra" value="<?= htmlspecialchars($invitationToken) ?>">
    <p class="required-note">I campi contrassegnati con <span aria-hidden="true">*</span> sono obbligatori. Il consenso a foto e video è facoltativo.</p>
    <fieldset class="captain-step-fieldset">
      <legend style="padding: 0 .5rem; color: var(--gold); font-weight: 700;">Passaggio 1 — Dati della squadra</legend>
      <div class="grid2">
        <div class="form-group">
          <label for="nome_squadra">Nome squadra <span class="required-mark" aria-hidden="true">*</span></label>
          <input id="nome_squadra" type="text" name="nome_squadra" value="<?= htmlspecialchars($_POST['nome_squadra'] ?? '') ?>" required>
        </div>
        <div class="form-group">
          <label for="colore_squadra">Colore squadra</label>
          <input id="colore_squadra" type="color" name="colore_squadra" value="<?= htmlspecialchars($_POST['colore_squadra'] ?? '#1a3a5c') ?>" style="min-height:44px; width:100%; padding:0.2rem;">
        </div>
      </div>

      <div class="grid2">
        <div class="form-group">
          <label for="numero_giocatori_previsto">Numero giocatori previsti (escluso il capitano) <span class="required-mark" aria-hidden="true">*</span></label>
          <input id="numero_giocatori_previsto" type="number" name="numero_giocatori_previsto" min="7" max="9" value="<?= htmlspecialchars((string) ($_POST['numero_giocatori_previsto'] ?? 9)) ?>" required>
        </div>
        <?php $teamLogo = null; require __DIR__ . '/../shared/team_logo_fields.php'; ?>
      </div>
    </fieldset>

    <fieldset class="captain-step-fieldset">
      <legend style="padding: 0 .5rem; color: var(--gold); font-weight: 700;">Passaggio 2 — Dati del capitano</legend>
      <div class="grid2">
        <div class="form-group">
          <label for="capitano_nome">Nome <span class="required-mark" aria-hidden="true">*</span></label>
          <input id="capitano_nome" type="text" name="nome" value="<?= htmlspecialchars($_POST['nome'] ?? '') ?>" required>
        </div>
        <div class="form-group">
          <label for="capitano_cognome">Cognome <span class="required-mark" aria-hidden="true">*</span></label>
          <input id="capitano_cognome" type="text" name="cognome" value="<?= htmlspecialchars($_POST['cognome'] ?? '') ?>" required>
        </div>
      </div>

      <div class="grid2">
        <div class="form-group">
          <label for="capitano_data_nascita">Data di nascita <span class="required-mark" aria-hidden="true">*</span></label>
          <input id="capitano_data_nascita" type="date" name="data_nascita" value="<?= htmlspecialchars($_POST['data_nascita'] ?? '') ?>" required>
        </div>
        <div class="form-group">
          <label for="capitano_telefono">Telefono</label>
          <input id="capitano_telefono" type="text" name="telefono" value="<?= htmlspecialchars($_POST['telefono'] ?? '') ?>">
        </div>
      </div>

      <div class="form-group">
        <label for="capitano_indirizzo">Indirizzo <span class="required-mark" aria-hidden="true">*</span></label>
        <input id="capitano_indirizzo" type="text" name="indirizzo" value="<?= htmlspecialchars($_POST['indirizzo'] ?? '') ?>" required>
      </div>

      <div class="grid2">
        <div class="form-group">
          <label for="capitano_email">Email <span class="required-mark" aria-hidden="true">*</span></label>
          <input id="capitano_email" type="email" name="email" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
        </div>
        <div class="form-group">
          <label for="capitano_password">Password <span class="required-mark" aria-hidden="true">*</span></label>
          <input id="capitano_password" type="password" name="password" minlength="8" required>
        </div>
      </div>

      <div class="form-group"><label for="capitano_cf">Codice fiscale *</label><input id="capitano_cf" name="codice_fiscale" maxlength="16" required value="<?= htmlspecialchars($_POST['codice_fiscale'] ?? '') ?>"></div>
      <?php $consentDocs=registration_documents($pdo); require __DIR__ . '/../shared/registration_consents.php'; ?>
    </fieldset>

    <div class="form-actions">
      <button type="submit" class="btn btn-gold">Crea account</button>
      <a href="<?= SITE_URL ?>/capitano/login.php" class="btn btn-outline">Ho già un account</a>
    </div>
  </form>
  <?php endif; ?>
</div>
<script src="<?= htmlspecialchars(SITE_URL) ?>/assets/js/password-toggle.js" defer></script>
</body>
</html>
