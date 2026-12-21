/* Sanctum Docs - shared helpers for the admin ES modules (no build step).
 * api(): session cookie + X-CSRF-Token (from <meta name="csrf-token">) on writes, standard envelope.
 * fragment(): HTML fragments from doc.php?partial=… (server-rendered; the only renderer lives in PHP).
 * toast(): §10 Undo toast — bottom-left, 8s, one at a time, aria-live polite (the #doc-toasts stack). */

export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => Array.prototype.slice.call(root.querySelectorAll(sel));

export function csrfToken() {
  const m = document.querySelector('meta[name="csrf-token"]');
  return m ? m.getAttribute('content') || '' : '';
}

export function bs() {
  return window.bootstrap || null;
}

export function escapeHtml(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** JSON API call. Returns {ok, status, data, error, code}. Never throws. */
export async function api(path, opts = {}) {
  const method = (opts.method || 'GET').toUpperCase();
  const headers = { Accept: 'application/json' };
  let body;
  if (method !== 'GET') {
    headers['X-CSRF-Token'] = csrfToken();
  }
  if (opts.json !== undefined) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(opts.json);
  } else if (opts.form) {
    body = opts.form;
  }
  let res;
  try {
    res = await fetch(path, { method, headers, body, credentials: 'same-origin' });
  } catch (e) {
    return { ok: false, status: 0, data: null, error: 'Network error. Check your connection.', code: 'network' };
  }
  let data = null;
  try { data = await res.json(); } catch (e) { data = null; }
  const errObj = data && data.error_object ? data.error_object : null;
  return {
    ok: res.ok && !!data && data.success !== false,
    status: res.status,
    data,
    error: (errObj && errObj.message) || (data && data.error) || ('HTTP ' + res.status),
    code: errObj ? errObj.code : null,
  };
}

/** GET (or POST with fields) an HTML fragment. A lapsed session reloads the page (→ login). */
export async function fragment(url, fields) {
  const init = { credentials: 'same-origin', headers: { Accept: 'text/html' } };
  if (fields) {
    const p = new URLSearchParams();
    Object.keys(fields).forEach((k) => p.append(k, fields[k]));
    p.append('csrf_token', csrfToken());
    init.method = 'POST';
    init.body = p;
    init.headers['X-CSRF-Token'] = csrfToken();
  }
  let res;
  try { res = await fetch(url, init); } catch (e) { return null; }
  if (res.redirected && /\/admin\/login\.php/.test(res.url)) {
    window.location.reload();
    return null;
  }
  return res.ok ? res.text() : null;
}

let toastTimer = null;
/** One toast at a time. opts.undo = async fn → shows an `Undo` button. opts.note = {label, submit(text)} → an
 * optional one-line field (Reject's "Tell {agent} why", §6.3); focusing it keeps the toast open. */
export function toast(message, opts = {}) {
  const stack = $('#doc-toasts');
  if (!stack) { return; }
  clearTimeout(toastTimer);
  stack.textContent = '';
  const t = document.createElement('div');
  t.className = 'doc-toast';
  t.setAttribute('role', 'status');
  t.setAttribute('data-toast', '');
  const msg = document.createElement('span');
  msg.className = 'doc-toast__msg';
  msg.textContent = message;
  t.appendChild(msg);
  const close = () => { clearTimeout(toastTimer); if (t.parentNode) { t.parentNode.removeChild(t); } };
  if (typeof opts.undo === 'function') {
    const u = document.createElement('button');
    u.type = 'button';
    u.className = 'btn btn-link btn-sm doc-toast__undo';
    u.textContent = 'Undo';
    u.addEventListener('click', () => { close(); opts.undo(); });
    t.appendChild(u);
  }
  if (opts.note && typeof opts.note.submit === 'function') {
    const f = document.createElement('form');
    f.className = 'doc-toast__note';
    const inp = document.createElement('input');
    inp.type = 'text';
    inp.className = 'form-control form-control-sm';
    inp.maxLength = 280;
    inp.placeholder = opts.note.label;
    inp.setAttribute('aria-label', opts.note.label);
    inp.setAttribute('data-toast-note', '');
    const send = document.createElement('button');
    send.type = 'submit';
    send.className = 'btn btn-outline-secondary btn-sm';
    send.textContent = 'Send';
    f.appendChild(inp);
    f.appendChild(send);
    f.addEventListener('submit', (e) => {
      e.preventDefault();
      const text = inp.value.trim();
      if (!text) { inp.focus(); return; }
      close();
      opts.note.submit(text);
    });
    t.appendChild(f);
  }
  const x = document.createElement('button');
  x.type = 'button';
  x.className = 'btn-close btn-sm ms-1';
  x.setAttribute('aria-label', 'Dismiss');
  x.addEventListener('click', close);
  t.appendChild(x);
  stack.appendChild(t);
  toastTimer = setTimeout(close, 8000);
  t.addEventListener('focusin', () => clearTimeout(toastTimer));
}

/** Typing in a field (single-key shortcuts are ignored there, §14). */
export function isTyping(el) {
  return !!el && (/^(TEXTAREA|INPUT|SELECT)$/.test(el.tagName) || el.isContentEditable);
}

export function overlayOpen() {
  return document.body.getAttribute('data-doc-overlay') === 'open';
}

export function setContext(patch) {
  if (window.DocsShell && typeof window.DocsShell.setContext === 'function') {
    window.DocsShell.setContext(patch);
  }
}

export function relTime(ms) {
  const d = Math.max(0, Math.round((Date.now() - ms) / 1000));
  if (d < 60) { return 'just now'; }
  if (d < 3600) { return Math.floor(d / 60) + ' min ago'; }
  if (d < 86400) { return Math.floor(d / 3600) + ' h ago'; }
  return new Date(ms).toLocaleString();
}
