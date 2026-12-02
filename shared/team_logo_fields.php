<?php
// Expects $teamLogo; usable in signup, captain and staff forms.
if ($teamLogo && !preg_match('~^(?:https?:)?//~i', $teamLogo)) {
    $teamLogo = SITE_URL . '/' . ltrim($teamLogo, '/');
}
?>
<div class="form-group team-logo-field">
  <label for="team-logo">Logo squadra</label>
  <input id="team-logo" type="file" name="team_logo" accept="image/png,image/jpeg,image/webp" aria-describedby="team-logo-hint">
  <small id="team-logo-hint">PNG, JPG o WebP, massimo 2 MB.</small>
  <img id="team-logo-preview" src="<?= htmlspecialchars($teamLogo ?: '', ENT_QUOTES) ?>" alt="Anteprima logo squadra" style="display:<?= $teamLogo ? 'block' : 'none' ?>;max-width:120px;max-height:120px;margin-top:1rem;object-fit:contain;">
  <?php if ($teamLogo): ?><label class="team-logo-remove"><input type="checkbox" name="remove_logo" value="1"> <span>Rimuovi logo attuale</span></label><?php endif; ?>
</div>
<script>
document.getElementById('team-logo').addEventListener('change', function () {
  const preview = document.getElementById('team-logo-preview');
  const file = this.files[0];
  if (!file) return;
  if (file.size > 2 * 1024 * 1024 || !['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
    this.value = ''; alert('Scegli un logo PNG, JPG o WebP di massimo 2 MB.'); return;
  }
  const url = URL.createObjectURL(file);
  preview.onload = () => URL.revokeObjectURL(url);
  preview.src = url; preview.style.display = 'block';
});
</script>
