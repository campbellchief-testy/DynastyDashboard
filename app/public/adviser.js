// Keep the browser's normal POST and redirect, including the clicked button's
// name and value. Disabling the submitter here would drop player and draft IDs.
(() => {
  let pending;
  document.addEventListener('submit', event => {
    const form = event.target;
    if (!form.matches('form[data-adviser]') || event.defaultPrevented) return;
    if (pending) {
      event.preventDefault();
      return;
    }
    if (event.submitter?.name === 'clear') return;

    const button = event.submitter || form.querySelector('button');
    const status = document.createElement('span');
    status.className = 'adviser-status';
    status.setAttribute('role', 'status');
    button.after(status);
    pending = { form, status };
    form.setAttribute('aria-busy', 'true');
    for (const control of form.querySelectorAll('button')) control.setAttribute('aria-disabled', 'true');
    const input = form.querySelector('textarea');
    if (input) input.readOnly = true;
    status.textContent = form.dataset.adviser;
    const dots = document.createElement('span');
    dots.setAttribute('aria-hidden', 'true');
    dots.className = 'adviser-dots';
    dots.append(document.createElement('i'), document.createElement('i'), document.createElement('i'));
    status.append(dots);
    status.scrollIntoView({ block: 'nearest' });
  });

  // Restore controls when returning to a page from the back/forward cache.
  window.addEventListener('pageshow', () => {
    if (!pending) return;
    const {form, status} = pending;
    status.remove();
    form.removeAttribute('aria-busy');
    for (const control of form.querySelectorAll('button')) control.removeAttribute('aria-disabled');
    const input = form.querySelector('textarea');
    if (input) input.readOnly = false;
    pending = null;
  });
})();
