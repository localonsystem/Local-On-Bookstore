/* localon.js — toasts, scroll preservation and live refresh for the iframe pages. */
(function () {
  var KEY = 'lo_scroll:' + location.pathname;
  function safeGet() { try { return sessionStorage.getItem(KEY); } catch (e) { return null; } }
  function safeSet(v) { try { sessionStorage.setItem(KEY, v); } catch (e) {} }
  function safeDel() { try { sessionStorage.removeItem(KEY); } catch (e) {} }

  function readSaved() {
    var raw = safeGet(); if (raw === null) return null;
    safeDel();
    var p = raw.split('|'), y = parseInt(p[0], 10) || 0, t = parseInt(p[1], 10) || 0;
    if (t && Date.now() - t > 10000) return null;
    return { y: y, focusId: p[2] || '', caret: parseInt(p[3], 10) || 0 };
  }
  function saveNow() {
    var a = document.activeElement, fid = '', caret = 0;
    if (a && a.id && /^(INPUT|TEXTAREA)$/.test(a.tagName) && a.type !== 'password') { fid = a.id; try { caret = a.selectionStart || 0; } catch (e) {} }
    safeSet((window.pageYOffset || document.documentElement.scrollTop || 0) + '|' + Date.now() + '|' + fid + '|' + caret);
  }
  var saved = readSaved();
  if (saved) {
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
    var restore = function () {
      window.scrollTo(0, saved.y);
      if (saved.focusId) {
        var el = document.getElementById(saved.focusId);
        if (el && !document.activeElement.id) { try { el.focus({ preventScroll: true }); el.setSelectionRange(saved.caret, saved.caret); } catch (e) {} }
      }
    };
    document.addEventListener('DOMContentLoaded', restore);
    window.addEventListener('load', restore);
  }
  window.addEventListener('pagehide', saveNow);
  window.addEventListener('beforeunload', saveNow);

  document.addEventListener('DOMContentLoaded', function () {
    if (document.body.classList.contains('lo-auth')) return;
    var box = document.createElement('div');
    box.className = 'lo-toast-stack';
    document.body.appendChild(box);
    var items = document.querySelectorAll('.message, .alert');
    items.forEach(function (el, i) {
      el.classList.add('lo-toast');
      box.appendChild(el);
      var close = document.createElement('button');
      close.type = 'button'; close.className = 'lo-toast-x'; close.setAttribute('aria-label', 'Dismiss');
      close.innerHTML = '&times;';
      close.onclick = function () { el.classList.add('lo-toast-out'); setTimeout(function () { el.remove(); }, 250); };
      el.appendChild(close);
      setTimeout(function () { close.onclick(); }, 6000 + i * 1000);
    });
  });

  // Opt in per page with <script>window.LO_LIVE = 'users,books';</script>. The page reloads when live_state.php reports a change,
  // but waits while the person is typing or a form/modal is open.
  var tables = window.LO_LIVE;
  if (tables) {
    var base = null, dirty = false, pending = false;
    document.addEventListener('input', function (e) { if (e.target.closest('form')) dirty = true; }, true);
    document.addEventListener('change', function (e) { if (e.target.closest('form')) dirty = true; }, true);
    document.addEventListener('submit', function () { dirty = true; }, true);

    function busy() {
      if (dirty) return true;
      var a = document.activeElement;
      if (a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && a.type !== 'button' && a.type !== 'submit') return true;
      if (document.querySelector('.lo-modal.show')) return true;
      if (typeof window.LO_BUSY === 'function' && window.LO_BUSY()) return true;
      return false;
    }
    function tick() {
      fetch('live_state.php?t=' + encodeURIComponent(tables), { cache: 'no-store', credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j || !j.v) return;
          if (base === null) { base = j.v; return; }
          if (j.v !== base) pending = true;
          if (pending && !busy()) {
            saveNow();
            // replace() reloads via GET, so a page that was shown after a POST never re-submits
            location.replace(location.href);
          }
        })
        .catch(function () {});
    }
    setTimeout(tick, 500);
    setInterval(tick, 5000);
  }

  // Limits mirror validation_helper.php, which is authoritative on the server.
  var RULES = {
    username:   { max: 20, min: 3, allow: /[A-Za-z0-9_]/,                      hint: 'Letters, numbers and underscores only' },
    name:       { max: 40, allow: /[\p{L} .'\-]/u,                              hint: 'Letters, spaces, hyphens, apostrophes and periods' },
    word:       { max: 30, allow: /[\p{L} '\-]/u,                               hint: 'Words only — letters, spaces, hyphens, apostrophes' },
    author:     { max: 60, allow: /[\p{L} .'\-]/u,                              hint: 'Words only — letters, spaces, periods, hyphens, apostrophes' },
    title:      { max: 120, allow: /[\p{L}\p{N} .,:;'"!?&()\-]/u,               hint: 'Letters, numbers and basic punctuation' },
    email:      { max: 100, allow: /[A-Za-z0-9._%+@\-]/,                         hint: 'A valid email address' },
    password:   { max: 64 },
    synopsis:   { max: 1000 },
    message:    { max: 500 },
    search:     { max: 60 },
    text:       { max: 100 }
  };
  function ruleFor(el) {
    var n = (el.name || '').toLowerCase(), id = (el.id || '').toLowerCase(), t = el.type;
    if (t === 'password') return RULES.password;
    if (t === 'email' || n === 'email') return RULES.email;
    if (n === 'username' || n === 'new_username' || id === 'loginusername') return RULES.username;
    if (n === 'surname' || n === 'middle_name' || n === 'last_name') return RULES.name;
    if (n === 'category_name' || n === 'mood_name') return RULES.word;
    if (n === 'author') return RULES.author;
    if (n === 'title') return RULES.title;
    if (n === 'synopsis') return RULES.synopsis;
    if (n === 'refund_reason' || n === 'confirm_message' || n === 'reject_reason') return RULES.message;
    if (n === 'token') return null;
    if (el.tagName === 'TEXTAREA') return RULES.message;
    if (t === 'search' || /search/.test(n + id) || (!n && !id)) return RULES.search;
    return RULES.text;
  }
  function stripDisallowed(el, rule) {
    if (!rule.allow) return;
    var out = '', chars = Array.from(el.value);
    for (var i = 0; i < chars.length; i++) if (rule.allow.test(chars[i])) out += chars[i];
    if (out !== el.value) {
      var pos = el.selectionStart; el.value = out;
      try { el.setSelectionRange(pos - 1, pos - 1); } catch (e) {}
    }
  }
  function guardInput(el) {
    if (el.dataset.guarded) return;
    var tag = el.tagName;
    if (el.type === 'number') {
      el.dataset.guarded = '1';
      el.addEventListener('keydown', function (e) { if (['e', 'E', '+', '-'].indexOf(e.key) > -1) e.preventDefault(); });
      el.addEventListener('input', function () {
        var max = parseFloat(el.max), min = parseFloat(el.min);
        if (el.value !== '' && !isNaN(max) && parseFloat(el.value) > max) el.value = max;
        if (el.step && el.step !== 'any' && parseFloat(el.step) >= 1 === false) {
          var m = el.value.match(/^(\d*\.\d{0,2})/); if (m && el.value.length > m[1].length) el.value = m[1];
        }
      });
      el.addEventListener('blur', function () {
        var min = parseFloat(el.min);
        if (el.value !== '' && !isNaN(min) && parseFloat(el.value) < min) el.value = min;
      });
      return;
    }
    if (!(tag === 'TEXTAREA' || (tag === 'INPUT' && /^(text|search|email|password|tel|url)?$/.test(el.type)))) return;
    var rule = ruleFor(el); if (!rule) return;
    el.dataset.guarded = '1';
    if (!el.hasAttribute('maxlength')) el.maxLength = rule.max;
    if (rule.min && !el.hasAttribute('minlength')) el.minLength = rule.min;
    if (rule.hint && !el.title) el.title = rule.hint;
    el.addEventListener('input', function () { stripDisallowed(el, rule); });
    stripDisallowed(el, rule);
  }
  function guardAll(root) { (root || document).querySelectorAll('input, textarea').forEach(guardInput); }
  document.addEventListener('DOMContentLoaded', function () {
    guardAll();
    new MutationObserver(function (muts) {
      muts.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType === 1) { if (/^(INPUT|TEXTAREA)$/.test(n.tagName)) guardInput(n); else guardAll(n); } }); });
    }).observe(document.body, { childList: true, subtree: true });
    var today = new Date(); today = today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');
    document.querySelectorAll('input[type="date"]').forEach(function (d) {
      var n = (d.name + ' ' + d.id).toLowerCase();
      if (/date_from|date_to|f_date|^date |\bdate\b/.test(n) && !/birth/.test(n) && !d.max) d.max = today;
    });
  });
})();

/* Edit modal: each row's existing form is moved into the modal and put back on close, so field names, handlers and validation are unchanged. */
(function () {
  var box, current = null;
  function build() {
    if (box) return;
    box = document.createElement('div');
    box.id = 'loEditModal';
    box.innerHTML =
      '<div class="lo-edit-box" role="dialog" aria-modal="true">' +
        '<div class="lo-edit-head">' +
          '<div class="lo-edit-kicker"></div>' +
          '<h3><i class="fa"></i><span class="lo-edit-title"></span></h3>' +
          '<p class="lo-edit-sub"></p>' +
          '<button type="button" class="lo-edit-x" aria-label="Close">&times;</button>' +
        '</div>' +
        '<div class="lo-edit-body"></div>' +
      '</div>';
    document.body.appendChild(box);
    box.addEventListener('mousedown', function (e) { if (e.target === box) window.loEditClose(); });
    box.querySelector('.lo-edit-x').addEventListener('click', function () { window.loEditClose(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && current) window.loEditClose(); });
  }
  window.loEditIsOpen = function () { return !!current; };
  window.loEditClose = function () {
    if (!current) return;
    current.home.insertBefore(current.node, current.next);
    box.classList.remove('show');
    current = null;
  };
  // row: the (hidden) table row holding the edit form; meta: {kicker, title, sub, icon}
  window.loEditToggle = function (row, meta) {
    if (current && current.row === row) { window.loEditClose(); return; }
    if (current) window.loEditClose();
    var node = row && row.querySelector('.edit-form, .edit-panel');
    if (!node) return;
    build();
    meta = meta || {};
    box.querySelector('.lo-edit-kicker').textContent = meta.kicker || 'Edit';
    box.querySelector('.lo-edit-title').textContent = meta.title || '';
    box.querySelector('.lo-edit-head i').className = 'fa ' + (meta.icon || 'fa-pen');
    var sub = box.querySelector('.lo-edit-sub');
    sub.textContent = meta.sub || ''; sub.style.display = meta.sub ? '' : 'none';
    var bx = box.querySelector('.lo-edit-box'); bx.classList.toggle('wide', !!meta.wide); bx.classList.toggle('tall', !!meta.wide); bx.classList.toggle('xl', !!meta.xl); box.classList.toggle('center', !meta.wide);
    current = { row: row, node: node, home: node.parentNode, next: node.nextSibling };
    box.querySelector('.lo-edit-body').appendChild(node);
    box.classList.add('show');
    var first = node.querySelector('input:not([type=hidden]):not([type=checkbox]), select, textarea');
    if (first) setTimeout(function () { try { first.focus(); } catch (e) {} }, 30);
  };
})();
