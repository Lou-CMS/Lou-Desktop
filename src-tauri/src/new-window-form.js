(function () {
  if (window.top !== window) return;

  // A form that answers in a new window (Preview on Review). The app turns new windows into the person's own browser and
  // only gets their address, so what the form sends would be lost. The page sends it, and the browser opens the answer.
  document.addEventListener('submit', function (e) {
    var form = e.target, button = e.submitter;
    if (e.defaultPrevented || form.target !== '_blank' || form.method !== 'post') return;
    e.preventDefault();
    if (form.getAttribute('aria-busy') === 'true') return;
    var data = new FormData(form);
    if (button && button.name) data.append(button.name, button.value);
    form.setAttribute('aria-busy', 'true');
    if (button) button.disabled = true;
    fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin' }).then(function (r) {
      if (!r.ok || !r.redirected) throw new Error('This couldn\'t be opened (' + r.status + ').');
      var u = new URL(r.url);
      // no window.open: the browser part only allows it right after a click, and a build can take longer
      location.assign('/_lou-desktop-open' + u.pathname + u.search);
    }).catch(function (err) {
      window.alert(err.message);
    }).then(function () {
      form.removeAttribute('aria-busy');
      if (button) button.disabled = false;
    });
  });
})();
