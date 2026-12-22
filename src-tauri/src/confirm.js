(function () {
  if (window.top !== window) return;
  var yes = null; // the question just answered with OK, while its click or submit is repeated

  function button(text, cls) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = cls;
    b.textContent = text;
    return b;
  }

  // The page's CSP allows no inline styles, but setting them from here is fine; the classes are the admin's own.
  function show(message, repeat) {
    var d = document.createElement('dialog');
    var p = document.createElement('p');
    var row = document.createElement('div');
    var ok = button('OK', 'btn btn-primary');
    d.setAttribute('role', 'alertdialog');
    p.textContent = message;
    p.id = 'lou-desktop-question';
    d.setAttribute('aria-labelledby', p.id);
    p.style.margin = '0 0 1.25rem';
    p.style.whiteSpace = 'pre-line';
    row.style.display = 'flex';
    row.style.gap = '.5rem';
    row.style.justifyContent = 'flex-end';
    d.style.padding = '1.25rem';
    if (repeat) {
      var cancel = button('Cancel', 'btn');
      cancel.addEventListener('click', function () { d.close(); });
      row.append(cancel);
    }
    row.append(ok);
    d.append(p, row);
    d.addEventListener('close', function () { d.remove(); });
    ok.addEventListener('click', function () {
      d.close();
      d.remove();
      if (!repeat) return;
      yes = message;
      try { repeat(); } finally { yes = null; }
    });
    document.body.append(d);
    d.showModal();
    ok.focus();
  }

  function ask(message) {
    message = String(message);
    if (yes === message) return true;
    var e = window.event;
    var again = null;
    if (e && e.type === 'submit') {
      var form = e.target, submitter = e.submitter;
      again = function () { form.requestSubmit(submitter || undefined); };
    } else if (e && e.type === 'click') {
      var el = e.target.closest('button, a, input, summary, label') || e.target;
      again = function () { el.click(); };
    }
    show(message, again || function () {});
    return false;
  }

  function put(name, fn) {
    Object.defineProperty(window, name, { configurable: false, get: function () { return fn; }, set: function () {} });
  }
  put('confirm', ask);
  put('alert', function (message) { show(String(message), null); });
})();
