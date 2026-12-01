(() => {
  document.querySelectorAll('input[type="password"]').forEach((input) => {
    if (input.parentElement.querySelector('[data-password-toggle]')) return;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-outline';
    button.textContent = 'Mostra password';
    button.setAttribute('aria-pressed', 'false');
    button.style.marginTop = '0.5rem';
    button.addEventListener('click', () => {
      const visible = input.type === 'password';
      input.type = visible ? 'text' : 'password';
      button.textContent = visible ? 'Nascondi password' : 'Mostra password';
      button.setAttribute('aria-pressed', String(visible));
    });
    input.insertAdjacentElement('afterend', button);
  });
})();
