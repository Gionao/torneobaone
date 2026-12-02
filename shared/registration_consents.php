<fieldset class="consent-fields" id="adult-consents">
  <legend>Documenti e consensi</legend>
  <?php foreach (['privacy'=>'Ho letto l’informativa privacy','regolamento'=>'Accetto il regolamento','responsabilita'=>'Ho letto e accetto la dichiarazione di partecipazione e responsabilità'] as $code=>$label): ?>
  <label class="check-item"><input type="checkbox" name="accetta_<?= $code ?>" value="1" required <?= ($_POST['accetta_'.$code] ?? '')==='1' ? 'checked' : '' ?>> <span><?= htmlspecialchars($label) ?>. <a href="<?= htmlspecialchars($consentDocs[$code]['url']) ?>" target="_blank" rel="noopener">Leggi il documento</a></span></label>
  <?php endforeach; ?>
  <p>Foto e video: la scelta non condiziona l’iscrizione. <a href="<?= htmlspecialchars($consentDocs['liberatoria_foto']['url']) ?>" target="_blank" rel="noopener">Leggi la liberatoria</a>.</p>
  <label class="check-item"><input type="radio" name="accetta_foto" value="1" required <?= ($_POST['accetta_foto'] ?? '')==='1' ? 'checked' : '' ?>> Acconsento</label>
  <label class="check-item"><input type="radio" name="accetta_foto" value="0" required <?= ($_POST['accetta_foto'] ?? '')==='0' ? 'checked' : '' ?>> Non acconsento</label>
</fieldset>
