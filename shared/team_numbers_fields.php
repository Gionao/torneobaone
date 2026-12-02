<?php
$numberPlayers = $pdo->prepare('SELECT id, nome, cognome, numero_maglia FROM giocatori WHERE id_squadra = ? AND id_capitano_account IS NULL AND stato_iscrizione<>"annullato" ORDER BY cognome, nome');
$numberPlayers->execute([$numberTeam['id']]);
?>
<fieldset <?= !empty($numbersDisabled) ? 'disabled' : '' ?>>
  <legend>Numeri di maglia</legend>
  <p>Facoltativi, da 1 a 99. Ogni numero deve essere unico nella squadra. Lascia vuoto per rimuoverlo.</p>
  <?php if (!empty($numberTeam['id_capitano'])): ?>
  <div class="form-group"><label for="number-captain">Capitano</label><input id="number-captain" type="number" min="1" max="99" name="numbers[capitano]" value="<?= htmlspecialchars((string) ($_POST['numbers']['capitano'] ?? $numberTeam['numero_maglia_capitano'] ?? '')) ?>"></div>
  <?php endif; ?>
  <?php foreach ($numberPlayers->fetchAll() as $player): ?>
  <div class="form-group"><label for="number-<?= (int) $player['id'] ?>"><?= htmlspecialchars($player['nome'] . ' ' . $player['cognome']) ?></label><input id="number-<?= (int) $player['id'] ?>" type="number" min="1" max="99" name="numbers[<?= (int) $player['id'] ?>]" value="<?= htmlspecialchars((string) ($_POST['numbers'][$player['id']] ?? $player['numero_maglia'] ?? '')) ?>"></div>
  <?php endforeach; ?>
</fieldset>
