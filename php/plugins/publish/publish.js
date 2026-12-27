/* The page of a running publish (views/status.php): reads itself again every second and changes only what moved, so
   nothing flashes and Cancel stays put under the mouse. Once the publish is over, its result takes the place of the bar. */
(function () {
  'use strict';
  var box = document.getElementById('publish-status');
  var parts = ['.job-percent', '.job-step', '.pub-file code'];
  if (!box) return;

  function show(next) {
    var now = box.querySelector('.job'), then = next.querySelector('.job');
    // over, or Cancel was pressed elsewhere ("Stopping…" instead of the button): the new contents as a whole
    if (!now || !then || !now.querySelector('form') !== !then.querySelector('form')) {
      box.replaceChildren.apply(box, Array.from(document.importNode(next, true).childNodes));
      return !!then;
    }
    now.querySelector('progress').value = then.querySelector('progress').value;
    parts.forEach(function (part) {
      var a = now.querySelector(part), b = then.querySelector(part);
      if (a.textContent !== b.textContent) a.textContent = b.textContent;
    });
    return true;
  }

  function look() {
    fetch(location.href, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.text(); })
      .then(function (html) {
        var next = new DOMParser().parseFromString(html, 'text/html').getElementById('publish-status');
        if (!next) throw new Error('not the publish page');
        if (show(next)) setTimeout(look, 1000);
      })
      .catch(function () { setTimeout(look, 2000); });
  }
  setTimeout(look, 500);
})();

/* The Publish page (views/places.php): the button and the line under it follow the ticks. */
(function () {
  'use strict';
  var go = document.querySelector('.pub-go');
  var ticks = Array.from(document.querySelectorAll('.pub-place > input'));
  if (!go || !ticks.length) return;

  function follow() {
    var on = ticks.filter(function (t) { return t.checked; });
    // without changes there is only something to do for a ticked place that is behind
    var something = go.dataset.changes !== '0' || on.some(function (t) { return 'behind' in t.dataset; });
    go.disabled = 'off' in go.dataset || !something;
    go.textContent = something ? go.dataset.label : go.dataset.nothing;
    document.querySelector('.pub-ticked').hidden = !on.length;
    document.querySelector('.pub-unticked').hidden = !!on.length;
  }
  ticks.forEach(function (t) { t.addEventListener('change', follow); });
  follow();   // the browser may bring back ticks of its own (Back)
})();
