<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth_capitano.php';
require_once __DIR__ . '/../includes/token_helper.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/iscrizione_helper.php';

require_once __DIR__ . '/../includes/team_settings.php';
require_once __DIR__ . '/../includes/registration_staff.php';

require_capitano();

$pdo = db();
$idCapitano = (int) ($_SESSION['capitano_id'] ?? 0);

$squadraRow = null;
if (table_has_column($pdo, 'squadre', 'id_capitano')) {
    $squadra = $pdo->prepare('SELECT * FROM squadre WHERE id_capitano = ? LIMIT 1');
    $squadra->execute([$idCapitano]);
    $squadraRow = $squadra->fetch();
}
if (!$squadraRow) {
    header('Location: ' . SITE_URL . '/capitano/dashboard.php');
    exit;
}

$numbersDisabled = !team_captain_can_edit($pdo, $squadraRow);
$errors = [];
$success = '';
$shareUrl = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!capitano_csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        $action=(string)($_POST['action'] ?? 'add'); $id=(int)($_POST['id_giocatore'] ?? 0);
        if ($action==='save_numbers') {
            registration_transaction($pdo,function () use($pdo,$squadraRow,$idCapitano) {
                [$team]=registration_lock_team($pdo,(int)$squadraRow['id']);
                if ((int)$team['id_capitano']!==$idCapitano || !team_captain_can_edit($pdo,$team)) throw new RegistrationError('Il torneo è iniziato: solo lo staff può modificare i numeri.');
                team_save_numbers($pdo,$team,(array)($_POST['numbers'] ?? []));
            });
            $success='Numeri di maglia aggiornati.';
        } elseif ($action==='delete') {
            registration_transaction($pdo,function () use($pdo,$squadraRow,$id) {
                [$team,$t]=registration_lock_team($pdo,(int)$squadraRow['id']); registration_assert_open($t,$team);
                registration_withdraw_locked($pdo,$team,$id); registration_refresh_team($pdo,(int)$team['id']);
            });
            $success='Giocatore ritirato. Lo storico e i consensi sono conservati.';
        } elseif (in_array($action,['copy_link','resend_parent','resend'],true)) {
            $shareUrl=registration_resend_player($pdo,$id,$idCapitano,null,$action==='copy_link') ?? '';
            $success='Invio richiesto. Per un minorenne il riepilogo include il modulo cartaceo.';
        } elseif ($action==='add') {
            $result=registration_invite_player($pdo,(int)$squadraRow['id'],$idCapitano,$_POST,(int)($_POST['sostituisce_id'] ?? 0) ?: null);
            $shareUrl=$result['url']; $success='Giocatore invitato. Il capitano è incluso nel limite di 10 partecipanti.';
        } else throw new RegistrationError('Azione non valida.');
        $delivery=registration_dispatch_outbox($pdo);
        if ($delivery['errori']) $errors[]='Alcune email non sono state inviate. Lo staff può riprovare dalla coda email.';
    } catch (Throwable $e) { $errors[]=registration_error($e); }
}

$giocatori = $pdo->prepare('SELECT * FROM giocatori WHERE id_squadra = ? AND stato_iscrizione<>"annullato" ORDER BY cognome, nome');
$giocatori->execute([$squadraRow['id']]);
$rows = $giocatori->fetchAll();

$pageTitle = 'Giocatori';
require_once __DIR__ . '/_header.php';
?>

<div class="admin-page-header">
  <h1>Giocatori</h1>
  <p>Rosa da 8 a 10 partecipanti, incluso il capitano. I ritiri conservano lo storico.</p><a class="btn btn-outline" href="profilo-giocatore.php">Completa la tua iscrizione come capitano</a>
</div>

<?php if ($errors): foreach ($errors as $error): ?>
  <div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div>
<?php endforeach; endif; ?>
<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>
<?php if ($shareUrl): ?><div class="share-link"><label for="share-link">Link da condividere</label><input id="share-link" readonly value="<?= htmlspecialchars($shareUrl) ?>"><button type="button" class="btn btn-outline" onclick="copyInviteLink(this)">Copia link</button></div><script>function copyInviteLink(button){const field=document.getElementById('share-link');field.select();if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(field.value).then(()=>button.textContent='Copiato');}else{document.execCommand('copy');button.textContent='Copiato';}}</script><?php endif; ?>

<form method="post" class="admin-form captain-panel" style="margin-bottom:2rem;">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>">
  <input type="hidden" name="action" value="save_numbers">
  <?php if ($numbersDisabled): ?><p role="status">Il torneo è iniziato: solo lo staff può modificare i numeri di maglia.</p><?php endif; ?>
  <?php $numberTeam = $squadraRow; require __DIR__ . '/../shared/team_numbers_fields.php'; ?>
  <button type="submit" class="btn btn-gold" <?= $numbersDisabled ? 'disabled' : '' ?>>Salva numeri di maglia</button>
</form>

<form method="post" class="admin-form player-add-form captain-panel" style="margin-bottom:2rem;">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['capitano_csrf_token'] ?? capitano_csrf_token()) ?>">
  <p class="required-note">Tutti i campi sono obbligatori.</p>
  <div class="form-group">
    <label for="player_nome">Nome <span class="required-mark" aria-hidden="true">*</span></label>
  <input id="player_nome" type="text" name="nome" value="<?= $success ? '' : htmlspecialchars($_POST['nome'] ?? '') ?>" required>
  </div>
  <div class="form-group">
    <label for="player_cognome">Cognome <span class="required-mark" aria-hidden="true">*</span></label>
  <input id="player_cognome" type="text" name="cognome" value="<?= $success ? '' : htmlspecialchars($_POST['cognome'] ?? '') ?>" required>
  </div>
  <div class="form-group">
    <label for="player_email">Email <span class="required-mark" aria-hidden="true">*</span></label>
  <input id="player_email" type="email" name="email" value="<?= $success ? '' : htmlspecialchars($_POST['email'] ?? '') ?>" required>
  </div>
  <div class="form-group" style="grid-column:1/-1;"><label for="replace-player">Sostituzione (facoltativa)</label><select name="sostituisce_id" id="replace-player"><option value="">Aggiungi senza sostituire</option><?php foreach ($rows as $old): if ($old['id_capitano_account']) continue; ?><option value="<?= (int)$old['id'] ?>"><?= htmlspecialchars($old['nome'].' '.$old['cognome']) ?></option><?php endforeach; ?></select></div>
  <button type="submit" class="btn btn-gold">Invita giocatore</button>
</form>

<div class="admin-form captain-panel">
  <h2 style="margin-bottom:1rem; font-family:'Barlow Condensed',sans-serif; text-transform:uppercase; letter-spacing:.08em; color:var(--gold);">Elenco</h2>
  <?php if (!$rows): ?>
    <p class="empty-msg">Nessun giocatore inserito.</p>
  <?php else: ?>
    <div class="admin-table-wrap player-table-wrap"><table class="admin-table player-table">
      <thead>
        <tr><th>Giocatore</th><th>Stato</th><th>Invito e azioni</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $row): ?>
          <tr>
            <td data-label="Giocatore"><?= htmlspecialchars(($row['nome'] ?? '') . ' ' . ($row['cognome'] ?? '')) ?></td>
            <td data-label="Stato"><span class="state-pill <?= ($row['stato_iscrizione'] ?? '') === 'completo' ? 'ok' : (($row['stato_iscrizione'] ?? '') === 'in_attesa_genitore' ? 'parent-wait' : '') ?>"><?= htmlspecialchars(etichetta_stato_iscrizione((string) ($row['stato_iscrizione'] ?? 'non_registrato'))) ?></span></td>
            <td data-label="Invito e azioni">
              <?php if (!empty($row['id_capitano_account'])): ?><a class="btn btn-outline" href="profilo-giocatore.php">La tua iscrizione</a><?php else: ?>
              <div class="row-actions">
                <form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['capitano_csrf_token'] ?? capitano_csrf_token()) ?>"><input type="hidden" name="action" value="copy_link"><input type="hidden" name="id_giocatore" value="<?= (int) $row['id'] ?>"><button class="btn btn-outline" type="submit">Copia link</button></form>
                <form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>"><input type="hidden" name="action" value="resend"><input type="hidden" name="id_giocatore" value="<?= (int)$row['id'] ?>"><button class="btn btn-outline">Reinvia verifica e riepilogo</button></form>
                <?php if ($row['eta_iscrizione']!==null && (int)$row['eta_iscrizione']<18): ?><a class="btn btn-outline" href="<?= SITE_URL ?>/iscrizione/modulo-genitore.php?id=<?= (int)$row['id'] ?>">Scarica modulo genitore</a><?php endif; ?>
                <form method="post" onsubmit="return confirm('Ritirare questo giocatore? Lo storico resta conservato.')"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id_giocatore" value="<?= (int)$row['id'] ?>"><button class="btn btn-danger">Ritira</button></form>
              </div>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/_footer.php'; ?>
