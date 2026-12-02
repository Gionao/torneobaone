<p>I campi sono obbligatori. Per partecipare devi avere almeno <?= !empty($isCaptain) ? '18' : '16' ?> anni alla data di invio.</p>
<div class="registration-person-grid">
<?php foreach (['nome'=>['Nome','text',100],'cognome'=>['Cognome','text',100],'email'=>['Email','email',190],'telefono'=>['Telefono','tel',30],'data_nascita'=>['Data di nascita','date',10],'codice_fiscale'=>['Codice fiscale','text',16],'indirizzo'=>['Indirizzo completo','text',255]] as $key=>[$label,$type,$length]): ?>
  <div class="form-group"><label for="person-<?= $key ?>"><?= $label ?> *</label><input id="person-<?= $key ?>" name="<?= $key ?>" type="<?= $type ?>" maxlength="<?= $length ?>" value="<?= htmlspecialchars((string)($_POST[$key] ?? $person[$key] ?? ''),ENT_QUOTES) ?>" required <?= $key==='email' ? 'readonly' : '' ?>></div>
<?php endforeach; ?>
</div>
<?php $consentDocs=registration_documents($pdo); require __DIR__ . '/registration_consents.php'; ?>
<?php if (empty($isCaptain)): ?>
<div id="minor-paper-note" hidden><h2>Autorizzazione del genitore</h2><p>Inserisci personalmente i tuoi dati. Riceverai via email il modulo da far compilare e firmare al genitore, disponibile anche nella tua pagina iscrizione. Consegna il modulo all’organizzazione, anche tramite WhatsApp: lo staff dovrà approvarlo.</p></div>
<script>
(() => {
  const field=document.getElementById('person-data_nascita'), adult=document.getElementById('adult-consents'), note=document.getElementById('minor-paper-note');
  function update() {
    const now=new Date(), parts=field.value.split('-').map(Number);
    let age=parts.length===3 ? now.getFullYear()-parts[0] : 99;
    if (now.getMonth()+1<parts[1] || (now.getMonth()+1===parts[1] && now.getDate()<parts[2])) age--;
    adult.hidden=age<18; adult.disabled=age<18; note.hidden=age>=18;
  }
  field.addEventListener('change',update); update();
})();
</script>
<?php endif; ?>
