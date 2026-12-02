<?php
// admin/giocatori/form.php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db.php';
require_tournament_capability('torneo.players');
require_once __DIR__ . '/../../includes/team_settings.php';
require_once __DIR__ . '/../../includes/registration_workflow.php';

$pdo = db();
$id  = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: null;

if (!$id) { $_SESSION['flash']=['type'=>'error','text'=>'I nuovi partecipanti devono essere invitati dal capitano.']; header('Location: index.php'); exit; }

// Pre-seleziona squadra se arriva dalla pagina rosa
$sqDefault = filter_input(INPUT_GET, 'squadra', FILTER_VALIDATE_INT) ?: null;

$giocatore = null;
if ($id) {
    $s = $pdo->prepare('SELECT * FROM giocatori WHERE id = ?');
    $s->execute([$id]);
    $giocatore = $s->fetch();
    if (!$giocatore) { header('Location: index.php'); exit; }
}

$squadre = $pdo->query('SELECT id, nome FROM squadre ORDER BY nome')->fetchAll();
$errors  = [];

$ruoliDisponibili = ['Giocatore', 'Portiere', 'Capitano'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) { $errors[] = 'CSRF non valido.'; goto render; }

    $id_squadra    = filter_input(INPUT_POST, 'id_squadra',     FILTER_VALIDATE_INT);
    $nome          = trim($_POST['nome']     ?? '');
    $cognome       = trim($_POST['cognome']  ?? '');
    $numero_maglia = null;
    try { $numero_maglia = team_jersey_number($_POST['numero_maglia'] ?? ''); }
    catch (RuntimeException $e) { $errors[] = $e->getMessage(); }
    $ruolo         = $_POST['ruolo'] ?? 'Giocatore';

    if (!in_array($ruolo, $ruoliDisponibili, true)) $ruolo = 'Giocatore';

    if (!$id_squadra) $errors[] = 'Seleziona la squadra.';
    if ($nome === '')    $errors[] = 'Il nome è obbligatorio.';
    if ($cognome === '') $errors[] = 'Il cognome è obbligatorio.';

    if (empty($errors)) {
        try {
            registration_begin($pdo);

          [$lockedTeam]=registration_lock_team($pdo,(int)$id_squadra);
          if ((int)$id_squadra!==(int)$giocatore['id_squadra']) throw new RegistrationError('I trasferimenti tra squadre non sono consentiti. Usa il ritiro e un nuovo partecipante.');
          team_check_number($pdo, (int) $id_squadra, $numero_maglia, (int) $id);

          $countSql = 'SELECT COUNT(*) FROM giocatori WHERE id_squadra = ? AND stato_iscrizione<>"annullato"';
          $countParams = [$id_squadra];
          if ($id) {
            $countSql .= ' AND id <> ?';
            $countParams[] = $id;
          }
          $playerCount = $pdo->prepare($countSql);
          $playerCount->execute($countParams);
          if ((int) $playerCount->fetchColumn() >= 10) {
            throw new RuntimeException('Una squadra può avere al massimo 10 partecipanti, incluso il capitano.');
          }

            if ($id) {
                $pdo->prepare("
                    UPDATE giocatori SET id_squadra=?, nome=?, cognome=?, numero_maglia=?, ruolo=?
                    WHERE id=?
                ")->execute([$id_squadra, $nome, $cognome, $numero_maglia, $ruolo, $id]);
            } else {
                $pdo->prepare("
                    INSERT INTO giocatori (id_squadra, nome, cognome, numero_maglia, ruolo)
                    VALUES (?,?,?,?,?)
                ")->execute([$id_squadra, $nome, $cognome, $numero_maglia, $ruolo]);
            }

            if ($giocatore['id_capitano_account']) {
                $pdo->prepare('UPDATE squadre SET numero_maglia_capitano=? WHERE id=?')->execute([$numero_maglia,$id_squadra]);
                $pdo->prepare('UPDATE capitani SET nome=?,cognome=? WHERE id=?')->execute([$nome,$cognome,$giocatore['id_capitano_account']]);
            }
            if ($nome!==$giocatore['nome'] || $cognome!==$giocatore['cognome']) {
                $pdo->prepare('UPDATE giocatori SET eta_iscrizione=NULL,identita_verificata_at=NULL WHERE id=?')->execute([$id]);
                registration_invalidate_approval($pdo,(int)$id_squadra);
            }
            registration_refresh_team($pdo,(int)$id_squadra);
            registration_audit($pdo,'giocatore_modificato_staff',(int)$id_squadra,(int)$id,staff_id());
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            $errors[] = registration_error($e);
            goto render;
        }

        $_SESSION['flash'] = ['type' => 'success', 'text' => $id ? 'Giocatore aggiornato.' : 'Giocatore aggiunto.'];
        $backSquadra = $_POST['id_squadra'] ?? '';
        header('Location: index.php' . ($backSquadra ? '?squadra='.$backSquadra : ''));
        exit;
    }
}

render:
$pageTitle = $id ? 'Modifica Giocatore' : 'Nuovo Giocatore';
require_once __DIR__ . '/../_header.php';

$selRuolo = $giocatore['ruolo'] ?? ($_POST['ruolo'] ?? 'Giocatore');
?>

<div class="admin-page-header">
  <h1><?= $id ? '✏️ Modifica Giocatore' : '➕ Nuovo Giocatore' ?></h1>
  <p><a href="index.php" style="color:var(--muted);font-size:.85rem;">← Torna ai giocatori</a></p>
</div>

<?php foreach ($errors as $e): ?>
  <div class="alert alert-error"><?= htmlspecialchars($e) ?></div>
<?php endforeach; ?>

<form method="post" class="admin-form">
  <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">

  <div class="form-group">
    <label for="id_squadra">Squadra *</label>
    <select id="id_squadra" name="id_squadra" required>
      <option value="">— Seleziona —</option>
      <?php
        $selSq = $giocatore['id_squadra'] ?? ($_POST['id_squadra'] ?? $sqDefault);
        foreach ($squadre as $s):
      ?>
        <option value="<?= $s['id'] ?>" <?= $selSq == $s['id'] ? 'selected' : '' ?>>
          <?= htmlspecialchars($s['nome']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>

  <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
    <div class="form-group">
      <label for="nome">Nome *</label>
      <input type="text" id="nome" name="nome" maxlength="100" required
             placeholder="es. Mario"
             value="<?= htmlspecialchars($giocatore['nome'] ?? ($_POST['nome'] ?? '')) ?>">
    </div>

    <div class="form-group">
      <label for="cognome">Cognome *</label>
      <input type="text" id="cognome" name="cognome" maxlength="100" required
             placeholder="es. Rossi"
             value="<?= htmlspecialchars($giocatore['cognome'] ?? ($_POST['cognome'] ?? '')) ?>">
    </div>
  </div>

  <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
    <div class="form-group">
      <label for="numero_maglia">Numero Maglia</label>
      <input type="number" id="numero_maglia" name="numero_maglia" min="1" max="99"
             value="<?= htmlspecialchars((string)($giocatore['numero_maglia'] ?? ($_POST['numero_maglia'] ?? ''))) ?>">
    </div>

    <div class="form-group">
      <label for="ruolo">Ruolo *</label>
      <select id="ruolo" name="ruolo" required>
        <?php foreach ($ruoliDisponibili as $r): ?>
          <option value="<?= $r ?>" <?= $selRuolo === $r ? 'selected' : '' ?>>
            <?= $r === 'Portiere' ? '🧤 ' : ($r === 'Capitano' ? '👑 ' : '') ?><?= $r ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <?php if ($selRuolo === 'Capitano' || ($giocatore['ruolo'] ?? null) === 'Capitano'): ?>
  <p style="color:var(--muted);font-size:.85rem;">
    👑 Questa opzione è mantenuta per compatibilità con la rosa legacy: il capitano ufficiale del sistema
    è l'account registrato in <strong>capitani</strong>, mentre il ruolo "Capitano" su <strong>giocatori</strong> è solo un dato di squadra.
  </p>
  <?php endif; ?>

  <div class="form-actions">
    <button type="submit" class="btn btn-gold">
      <?= $id ? '💾 Salva Modifiche' : '➕ Aggiungi Giocatore' ?>
    </button>
    <a href="index.php" class="btn btn-outline">Annulla</a>
  </div>
</form>

<?php require_once __DIR__ . '/../_footer.php'; ?>
