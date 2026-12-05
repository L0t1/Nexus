/*!
 * Nexus website chat widget.
 *
 * Embed:  <script src="https://YOUR-NEXUS/widget/nexus-chat.js" data-nexus-key="KEY" defer></script>
 *
 * Self-contained (no dependencies). Renders inside a Shadow DOM so the host
 * page's CSS cannot break it and it cannot break the host page. Messages are
 * fetched by polling: every 4 seconds while the panel is open, every 30
 * seconds while it is closed.
 */
(function () {
  'use strict';

  var script = document.currentScript || document.querySelector('script[data-nexus-key]');
  if (!script || window.__nexusChatLoaded) return;
  window.__nexusChatLoaded = true;

  var KEY = script.getAttribute('data-nexus-key');
  var BASE = (script.getAttribute('data-nexus-api') || new URL(script.src, location.href).origin) + '/api/widget/' + encodeURIComponent(KEY);
  var STORE = 'nexus_chat_' + KEY;

  var state = { open: false, config: null, token: null, lastId: 0, messages: [], sending: false, timer: null, profile: {} };

  function load() {
    try { return JSON.parse(localStorage.getItem(STORE) || '{}'); } catch (e) { return {}; }
  }
  function save() {
    try { localStorage.setItem(STORE, JSON.stringify({ token: state.token, profile: state.profile })); } catch (e) { /* storage disabled */ }
  }

  function api(path, options) {
    options = options || {};
    var headers = { Accept: 'application/json' };
    if (state.token) headers['X-Visitor-Token'] = state.token;
    if (options.body) headers['Content-Type'] = 'application/json';
    return fetch(BASE + path, {
      method: options.method || 'GET',
      headers: headers,
      body: options.body ? JSON.stringify(options.body) : undefined,
      credentials: 'omit',
      mode: 'cors',
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) { var err = new Error(data.message || data.error || 'Request failed'); err.status = res.status; throw err; }
        return data;
      });
    });
  }

  function uid() {
    var a = new Uint8Array(12);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }

  // ── UI ───────────────────────────────────────────────────────────────
  var host = document.createElement('div');
  host.setAttribute('data-nexus-chat', '');
  var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') node.textContent = attrs[k];
      else if (k.indexOf('on') === 0) node.addEventListener(k.slice(2), attrs[k]);
      else node.setAttribute(k, attrs[k]);
    });
    (children || []).forEach(function (c) { if (c) node.appendChild(c); });
    return node;
  }

  var style = el('style', { text: [
    ':host{all:initial}',
    '*{box-sizing:border-box;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}',
    '.launcher{position:fixed;bottom:20px;width:56px;height:56px;border-radius:50%;border:0;cursor:pointer;color:#fff;box-shadow:0 8px 24px rgba(0,0,0,.2);display:flex;align-items:center;justify-content:center;z-index:2147483646}',
    '.launcher:focus-visible,.send:focus-visible,.close:focus-visible{outline:3px solid #fff;outline-offset:2px}',
    '.panel{position:fixed;bottom:88px;width:min(360px,calc(100vw - 24px));height:min(520px,calc(100vh - 120px));background:#fff;color:#1e293b;border-radius:16px;box-shadow:0 16px 48px rgba(0,0,0,.25);display:none;flex-direction:column;overflow:hidden;z-index:2147483647}',
    '.panel.open{display:flex}',
    '.head{padding:14px 16px;color:#fff;display:flex;align-items:center;justify-content:space-between;gap:8px}',
    '.head h2{margin:0;font-size:15px;font-weight:600}',
    '.close{background:transparent;border:0;color:#fff;cursor:pointer;font-size:20px;line-height:1;padding:4px;border-radius:6px}',
    '.list{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:8px;background:#f8fafc}',
    '.msg{max-width:85%;padding:8px 12px;border-radius:14px;font-size:14px;line-height:1.4;white-space:pre-wrap;word-wrap:break-word}',
    '.msg.business{background:#e2e8f0;align-self:flex-start;border-top-left-radius:4px}',
    '.msg.visitor{color:#fff;align-self:flex-end;border-top-right-radius:4px}',
    '.msg img{max-width:100%;border-radius:8px;display:block}',
    '.msg.pending{opacity:.6}',
    '.form{border-top:1px solid #e2e8f0;padding:10px;display:flex;flex-direction:column;gap:6px;background:#fff}',
    '.row{display:flex;gap:6px}',
    'input,textarea{width:100%;border:1px solid #cbd5e1;border-radius:10px;padding:8px 10px;font-size:14px;color:#1e293b;background:#fff}',
    'input:focus,textarea:focus{outline:2px solid #94a3b8;outline-offset:0}',
    'textarea{resize:none;height:40px}',
    '.send{border:0;border-radius:10px;color:#fff;padding:0 14px;cursor:pointer;font-weight:600;font-size:14px}',
    '.send[disabled]{opacity:.5;cursor:default}',
    '.err{color:#b91c1c;font-size:12px;min-height:0}',
    '.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}',
  ].join('') });

  var launcher = el('button', { class: 'launcher', type: 'button', 'aria-label': 'Open chat', 'aria-expanded': 'false', onclick: toggle });
  launcher.innerHTML = '<svg width="26" height="26" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>';

  var title = el('h2', { id: 'nexus-chat-title', text: 'Chat' });
  var head = el('div', { class: 'head' }, [title, el('button', { class: 'close', type: 'button', 'aria-label': 'Close chat', text: '×', onclick: toggle })]);
  var list = el('div', { class: 'list', role: 'log', 'aria-live': 'polite', 'aria-labelledby': 'nexus-chat-title' });
  var nameInput = el('input', { type: 'text', placeholder: 'Your name', autocomplete: 'name', maxlength: '100', 'aria-label': 'Your name' });
  var phoneInput = el('input', { type: 'tel', placeholder: 'Phone (optional)', autocomplete: 'tel', maxlength: '30', 'aria-label': 'Phone number' });
  var identity = el('div', { class: 'row' }, [nameInput, phoneInput]);
  var textarea = el('textarea', { placeholder: 'Write a message…', maxlength: '2000', 'aria-label': 'Message', onkeydown: function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); } } });
  var sendBtn = el('button', { class: 'send', type: 'submit', text: 'Send' });
  var error = el('div', { class: 'err', role: 'alert' });
  var form = el('form', { class: 'form', onsubmit: function (e) { e.preventDefault(); send(); } }, [identity, el('div', { class: 'row' }, [textarea, sendBtn]), error]);
  var panel = el('div', { class: 'panel', role: 'dialog', 'aria-labelledby': 'nexus-chat-title' }, [head, list, form]);

  root.appendChild(style);
  root.appendChild(panel);
  root.appendChild(launcher);

  function applyConfig(cfg) {
    var color = /^#[0-9a-f]{6}$/i.test(cfg.accent_color || '') ? cfg.accent_color : '#6366f1';
    var side = cfg.position === 'left' ? 'left' : 'right';
    launcher.style.background = color;
    launcher.style[side] = '20px';
    panel.style[side] = '12px';
    head.style.background = color;
    sendBtn.style.background = color;
    title.textContent = cfg.title || 'Chat';
    phoneInput.style.display = cfg.collect_phone ? '' : 'none';
  }

  function render() {
    list.innerHTML = '';
    if (state.config && state.config.greeting) {
      list.appendChild(el('div', { class: 'msg business', text: state.config.greeting }));
    }
    state.messages.forEach(function (m) {
      var bubble = el('div', { class: 'msg ' + m.from + (m.pending ? ' pending' : '') });
      if (m.from === 'visitor' && state.config) bubble.style.background = state.config.accent_color || '#6366f1';
      if (m.image_url) bubble.appendChild(el('img', { src: m.image_url, alt: 'Image' }));
      if (m.body) bubble.appendChild(document.createTextNode(m.body));
      list.appendChild(bubble);
    });
    list.scrollTop = list.scrollHeight;
    var known = !!(state.profile && state.profile.name);
    identity.style.display = known ? 'none' : 'flex';
  }

  function poll() {
    if (!state.token) return Promise.resolve();
    return api('/messages?after=' + state.lastId).then(function (data) {
      var fresh = (data.messages || []).filter(function (m) { return m.id > state.lastId; });
      if (!fresh.length) return;
      state.messages = state.messages.filter(function (m) { return !m.pending; }).concat(fresh);
      state.lastId = fresh[fresh.length - 1].id;
      if (!state.open && fresh.some(function (m) { return m.from === 'business'; })) {
        launcher.setAttribute('aria-label', 'Open chat (new message)');
      }
      render();
    }).catch(function () { /* keep polling */ });
  }

  function schedule() {
    clearTimeout(state.timer);
    state.timer = setTimeout(function () { poll().then(schedule); }, state.open ? 4000 : 30000);
  }

  function ensureSession() {
    if (state.token) return Promise.resolve();
    return api('/session', { method: 'POST', body: {} }).then(function (data) {
      state.token = data.visitor_token;
      save();
    });
  }

  function send() {
    var body = textarea.value.trim();
    if (!body || state.sending) return;
    if (!state.profile.name && !nameInput.value.trim()) {
      error.textContent = 'Please tell us your name.';
      nameInput.focus();
      return;
    }
    error.textContent = '';
    state.sending = true;
    sendBtn.disabled = true;

    if (!state.profile.name) {
      state.profile = { name: nameInput.value.trim(), phone: phoneInput.value.trim() || null };
    }
    var clientId = uid();
    state.messages.push({ id: 'p' + clientId, from: 'visitor', body: body, pending: true });
    textarea.value = '';
    render();

    ensureSession()
      .then(function () {
        return api('/messages', { method: 'POST', body: { body: body, client_id: clientId, name: state.profile.name, phone: state.profile.phone } });
      })
      .then(function () { save(); return poll(); })
      .catch(function (e) {
        state.messages = state.messages.filter(function (m) { return m.id !== 'p' + clientId; });
        textarea.value = body;
        error.textContent = e.status === 429 ? 'You are sending messages too quickly. Please wait a moment.' : 'Your message could not be sent. Please try again.';
        render();
      })
      .then(function () { state.sending = false; sendBtn.disabled = false; });
  }

  function toggle() {
    state.open = !state.open;
    panel.classList.toggle('open', state.open);
    launcher.setAttribute('aria-expanded', state.open ? 'true' : 'false');
    launcher.setAttribute('aria-label', state.open ? 'Close chat' : 'Open chat');
    if (state.open) {
      render();
      textarea.focus();
      poll();
    } else {
      launcher.focus();
    }
    schedule();
  }

  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && state.open) toggle(); });

  var saved = load();
  state.token = saved.token || null;
  state.profile = saved.profile || {};

  api('/config').then(function (cfg) {
    state.config = cfg;
    applyConfig(cfg);
    (document.body || document.documentElement).appendChild(host);
    render();
    if (state.token) poll().then(schedule);
  }).catch(function () {
    // Not allowed on this site, or chat switched off: show nothing.
  });
})();
