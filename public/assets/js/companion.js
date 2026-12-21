/* Sanctum Docs - companion chat (VISUAL-SPEC §12). Boots in the drawer's companion tab and on /admin/companion.php.
 * Talks to /companion-bridge/api/v1/{threads,messages}.php with the browser session (+ CSRF); it never sees a key.
 * The context sent with a message is exactly #doc-main[data-companion-context] (§2.3) - never document content.
 * The display name comes from the server (data-companion-name); nothing here hard-codes it. */
import { createMessageView, escapeText } from '/assets/vendor/sanctum-companion-shell/js/chat/message-view.js';
import { csrfToken } from './common.js';
import { openDrawer } from './drawer.js';

const API = '/companion-bridge/api/v1/';
const POLL_MS = 2500;
const MAX_BYTES = 16384;
const CONTEXT_KEYS = ['page', 'doc_id', 'doc_version', 'folder_path', 'mode', 'focused_proposal_id'];

async function api(path, { method = 'GET', body = null, params = null } = {}) {
  let url = API + path;
  if (params) { url += '?' + new URLSearchParams(params).toString(); }
  const headers = { Accept: 'application/json' };
  if (body) { headers['Content-Type'] = 'application/json'; }
  if (method !== 'GET') { headers['X-CSRF-Token'] = csrfToken(); }
  const res = await fetch(url, { method, headers, credentials: 'same-origin', body: body ? JSON.stringify(body) : null });
  let data = null;
  try { data = await res.json(); } catch (e) { data = null; }
  if (!res.ok || !data || data.success === false) {
    const err = new Error((data && data.error) || ('HTTP ' + res.status));
    err.status = res.status;
    throw err;
  }
  return data.data || {};
}

/** The §2.3 context from the page (only the six locked keys, so nothing else can ride along). */
export function currentContext() {
  let raw = {};
  try { raw = JSON.parse((document.getElementById('doc-main') || {}).getAttribute('data-companion-context') || '{}') || {}; } catch (e) { raw = {}; }
  const out = {};
  CONTEXT_KEYS.forEach((k) => { out[k] = raw[k] === undefined ? null : raw[k]; });
  return out;
}

export function createCompanionChat(mount, { name = 'Companion', mode = 'page' } = {}) {
  mount.innerHTML = `
    <div class="companion-shell companion-shell--${mode}">
      <div class="companion-toolbar"><span class="companion-brand">${escapeText(name)}</span>
        <button type="button" data-companion-new>New conversation</button></div>
      <div class="companion-status" role="status" aria-live="polite"></div>
      <div class="companion-messages" role="log" aria-relevant="additions" aria-label="Conversation with ${escapeText(name)}"></div>
      <form class="companion-composer">
        <div class="companion-context sanctum-hidden"><label><input type="checkbox" checked data-companion-ctx>
          <span data-companion-ctx-label></span></label></div>
        <label class="visually-hidden" for="companion-input-${mode}">Message</label>
        <textarea id="companion-input-${mode}" rows="1" maxlength="${MAX_BYTES}" placeholder="Message ${escapeText(name)}…"></textarea>
        <button type="submit" disabled>Send</button>
      </form>
    </div>`;
  const statusEl = mount.querySelector('.companion-status');
  const messagesEl = mount.querySelector('.companion-messages');
  const form = mount.querySelector('form');
  const input = form.querySelector('textarea');
  const send = form.querySelector('button[type="submit"]');
  const ctxBox = mount.querySelector('.companion-context');
  const ctxCheck = mount.querySelector('[data-companion-ctx]');
  const view = createMessageView({ messagesEl, useMarkdown: true });
  const state = { threadId: null, lastId: 0, timer: null, waiting: false, seen: new Set(), failures: 0 };

  function status(text, cls) { statusEl.textContent = text || ''; statusEl.className = 'companion-status' + (cls ? ' ' + cls : ''); }

  function refreshContext() {
    const c = currentContext();
    const label = ctxBox.querySelector('[data-companion-ctx-label]');
    if (c.doc_id) {
      label.textContent = 'Include open document' + (c.doc_version ? ' (v' + c.doc_version + ')' : '');
      ctxBox.classList.remove('sanctum-hidden');
    } else {
      ctxBox.classList.add('sanctum-hidden');
    }
    return c;
  }

  function chip(el, text, href) {
    const c = document.createElement(href ? 'a' : 'span');
    c.className = 'companion-msg-chip';
    c.textContent = text;
    if (href) { c.href = href; }
    el.appendChild(c);
  }

  function render(m) {
    if (state.seen.has(m.id)) { return; }
    state.seen.add(m.id);
    state.lastId = Math.max(state.lastId, m.id);
    const el = view.append({ role: m.direction === 'in' ? 'user' : 'assistant', text: m.body, id: m.id });
    if (m.direction === 'in' && m.doc) { chip(el, '◆ ' + (m.doc.title || ('Document #' + m.doc.id)), null); }
    if (m.direction === 'out' && m.proposal) { chip(el, '± Patch sent to Proposals → Review', '/admin/proposals.php'); }
    if (m.direction === 'out') {
      state.waiting = false;
      status('');
      const bubble = document.querySelector('.doc-companion-bubble');
      if (bubble && !document.getElementById('doc-drawer')?.classList.contains('show') && mode !== 'page') { bubble.setAttribute('data-attention', '1'); }
    }
  }

  async function poll() {
    clearTimeout(state.timer);
    state.timer = null;
    if (!state.threadId || document.hidden) { schedule(); return; }
    try {
      const d = await api('messages.php', { params: { thread_id: state.threadId, after_id: String(state.lastId) } });
      state.failures = 0;
      (d.messages || []).forEach(render);
      if (state.waiting) { status(name + ' is thinking…', 'is-busy'); }
    } catch (e) {
      state.failures++;
      status('Connection problem — retrying…', 'is-offline');
    }
    schedule();
  }
  function schedule() {
    const base = state.waiting ? POLL_MS : 8000;
    state.timer = setTimeout(poll, Math.min(30000, base * (1 + state.failures)));
  }

  async function load() {
    try {
      const t = await api('threads.php');
      if ((t.threads || []).length) {
        state.threadId = t.threads[0].id;
        const d = await api('messages.php', { params: { thread_id: state.threadId } });
        (d.messages || []).forEach(render);
      } else {
        view.append({ role: 'system', text: 'Ask ' + name + ' about this document, or anything in your docs.' });
      }
      send.disabled = input.value.trim() === '';
      refreshContext();
      schedule();
    } catch (e) {
      status(e.status === 503 ? name + ' is not enabled yet.' : 'Could not reach ' + name + '.', 'is-offline');
    }
  }

  input.addEventListener('input', () => { send.disabled = input.value.trim() === ''; });
  input.addEventListener('focus', refreshContext);
  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); form.requestSubmit(); }
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = input.value.trim();
    if (!text) { return; }
    if (new Blob([text]).size > MAX_BYTES) { status('Message is too long (max 16 KB).', 'is-offline'); return; }
    send.disabled = true;
    const body = { body: text };
    if (state.threadId) { body.thread_id = state.threadId; }
    const ctx = refreshContext();
    if (!ctxCheck.checked) { ctx.doc_id = null; ctx.doc_version = null; ctx.focused_proposal_id = null; }
    body.context = ctx;
    try {
      const d = await api('messages.php', { method: 'POST', body });
      state.threadId = d.thread_id;
      input.value = '';
      state.waiting = true;
      render(d.message);
      status(name + ' is thinking…', 'is-busy');
      schedule();
    } catch (err) {
      status(err.message || 'Send failed.', 'is-offline');
      send.disabled = false;
    }
  });
  mount.querySelector('[data-companion-new]').addEventListener('click', async () => {
    try {
      const d = await api('threads.php', { method: 'POST', body: {} });
      state.threadId = d.thread.id; state.lastId = 0; state.seen.clear(); state.waiting = false;
      view.clear(); status('');
    } catch (err) { status(err.message, 'is-offline'); }
  });
  document.addEventListener('visibilitychange', () => { if (!document.hidden && state.threadId) { poll(); } });
  load();
  return { state, poll };
}

function boot() {
  const mounts = document.querySelectorAll('[data-companion-mount]');
  mounts.forEach((el) => {
    if (el.dataset.companionBooted === '1') { return; }
    el.dataset.companionBooted = '1';
    createCompanionChat(el, { name: el.getAttribute('data-companion-name') || 'Companion', mode: el.getAttribute('data-companion-mode') || 'drawer' });
  });
  const bubble = document.querySelector('.doc-companion-bubble');
  if (bubble) {
    bubble.addEventListener('click', (e) => {
      if (document.getElementById('doc-drawer')) { e.preventDefault(); bubble.setAttribute('data-attention', '0'); openDrawer('companion'); }
    });
  }
  const drawer = document.getElementById('doc-drawer');
  if (drawer) {
    drawer.addEventListener('shown.bs.offcanvas', () => { if (drawer.getAttribute('data-drawer-tab') === 'companion' && bubble) { bubble.setAttribute('data-attention', '0'); } });
  }
}

if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
