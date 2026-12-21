/* Sanctum Docs - the shared right drawer (VISUAL-SPEC §7): exactly one #doc-drawer, exactly 3 tabs
 * (Comments · History · {DOCS_COMPANION_NAME}). Tabs that are aria-disabled never open. Panels are server-rendered
 * fragments from doc.php?partial=…; writes go through the JSON API.
 *   Comments (§7.2): composer (⌘/Ctrl+Enter posts), Resolve / Reopen, author-only Delete with an Undo toast.
 *   History (§7.3): versions newest first; selecting one shows `.doc-diff` (that version → current) and, on View,
 *   `Restore as v{n+1}` (a form post; no confirm). In Edit, History is read-only. */
import { $, $$, api, bs, fragment, toast } from './common.js';

const el = document.getElementById('doc-drawer');
const LAST_KEY = 'doc.drawer.last';
let pendingVersion = null;

function docId() { return el ? el.getAttribute('data-doc-id') || '' : ''; }
function inEdit() { return !!el && el.getAttribute('data-drawer-edit') === '1'; }
function tabEl(name) { return el ? el.querySelector('[role="tab"][data-tab="' + name + '"]') : null; }
function panelEl(name) { return el ? el.querySelector('[data-panel="' + name + '"]') : null; }
function partialUrl(name, extra) {
  return '/admin/doc.php?id=' + encodeURIComponent(docId()) + '&partial=' + name + (inEdit() ? '&edit=1' : '') + (extra || '');
}

export function isEnabled(name) {
  const t = tabEl(name);
  return !!t && t.getAttribute('aria-disabled') !== 'true';
}

export function selectTab(name) {
  if (!el || !isEnabled(name)) { return false; }
  $$('[role="tab"]', el).forEach((t) => {
    const on = t.getAttribute('data-tab') === name;
    t.setAttribute('aria-selected', on ? 'true' : 'false');
    t.setAttribute('tabindex', on ? '0' : '-1');
  });
  $$('[role="tabpanel"]', el).forEach((p) => { p.hidden = p.getAttribute('data-panel') !== name; });
  el.setAttribute('data-drawer-tab', name);
  if (name !== 'companion') {
    try { localStorage.setItem(LAST_KEY, name); } catch (e) { /* private mode */ }
  }
  if (name === 'history' && docId()) { refreshHistory(); }
  return true;
}

function show() {
  if (el && bs() && !el.classList.contains('show')) { bs().Offcanvas.getOrCreateInstance(el).show(); }
}

/** Open on a tab: 'comments' | 'history' | 'companion' | 'last' (⧉: last-used, default Comments). */
export function openDrawer(name) {
  if (!el) { return null; }
  let tab = name;
  if (tab === 'last') {
    try { tab = localStorage.getItem(LAST_KEY) || 'comments'; } catch (e) { tab = 'comments'; }
  }
  if (!isEnabled(tab)) { tab = docId() ? 'comments' : 'companion'; }
  if (!isEnabled(tab)) { return null; }
  selectTab(tab);
  show();
  return panelEl(tab);
}

// ------------------------------------------------------------------ Comments

function updateCount(root) {
  const box = root && root.querySelector('[data-open-count]');
  const btn = document.getElementById('doc-comments-btn');
  if (!box || !btn) { return; }
  const n = parseInt(box.getAttribute('data-open-count'), 10) || 0;
  btn.hidden = n === 0;
  const c = btn.querySelector('[data-comment-count]');
  if (c) { c.textContent = String(n); }
  btn.setAttribute('aria-label', n + ' open comment' + (n === 1 ? '' : 's'));
}

export async function refreshComments(keepDraft) {
  const panel = panelEl('comments');
  if (!panel || !docId()) { return; }
  const draft = keepDraft ? ($('#doc-comment-body', panel) || {}).value : '';
  const html = await fragment(partialUrl('comments'));
  if (html === null) { return; }
  panel.innerHTML = html;
  if (draft) { const ta = $('#doc-comment-body', panel); if (ta) { ta.value = draft; } }
  updateCount(panel);
}

/** Quote-on-select (§5.1): open Comments with `> {text}` + blank line in the composer. */
export function quoteIntoComposer(text) {
  const panel = openDrawer('comments');
  const ta = panel && $('#doc-comment-body', panel);
  if (!ta) { return; }
  const quoted = text.split('\n').map((l) => '> ' + l).join('\n') + '\n\n';
  ta.value = quoted + (ta.value || '');
  const place = () => { ta.focus(); ta.setSelectionRange(quoted.length, quoted.length); };
  if (el.classList.contains('show')) { place(); } else { el.addEventListener('shown.bs.offcanvas', function once() { el.removeEventListener('shown.bs.offcanvas', once); place(); }); }
}

async function postComment(form) {
  const ta = $('#doc-comment-body', form);
  const body = ta ? ta.value : '';
  if (!body.trim()) { if (ta) { ta.focus(); } return; }
  const btn = form.querySelector('button[type="submit"]');
  if (btn) { btn.disabled = true; }
  const r = await api('/api/create-document-comment.php', { method: 'POST', json: { document_id: Number(docId()), body_md: body } });
  if (btn) { btn.disabled = false; }
  if (!r.ok) { toast('Comment not posted: ' + r.error); return; }
  await refreshComments(false);
}

async function commentAction(article, action) {
  const id = Number(article.getAttribute('data-comment-id'));
  if (action === 'delete') {
    const bodyMd = await fetchCommentBody(id);
    const r = await api('/api/delete-document-comment.php', { method: 'POST', json: { id } });
    if (!r.ok) { toast(r.error); return; }
    await refreshComments(true);
    toast('Comment deleted.', {
      undo: async () => {
        if (bodyMd !== null) { await api('/api/create-document-comment.php', { method: 'POST', json: { document_id: Number(docId()), body_md: bodyMd } }); }
        await refreshComments(true);
      },
    });
    return;
  }
  const path = action === 'resolve' ? '/api/resolve-document-comment.php' : '/api/reopen-document-comment.php';
  const r = await api(path, { method: 'POST', json: { id } });
  if (!r.ok) { toast(r.error); return; }
  await refreshComments(true);
}

async function fetchCommentBody(id) {
  const r = await api('/api/list-document-comments.php?document_id=' + encodeURIComponent(docId()) + '&include_resolved=1&include_trashed=1');
  if (!r.ok) { return null; }
  const c = (r.data.comments || []).find((x) => x.id === id);
  return c ? c.body_md : null;
}

// ------------------------------------------------------------------ History

export async function refreshHistory() {
  const panel = panelEl('history');
  if (!panel || !docId()) { return; }
  const html = await fragment(partialUrl('history'));
  if (html === null) { return; }
  panel.innerHTML = html;
  if (pendingVersion !== null) {
    const v = pendingVersion;
    pendingVersion = null;
    if (v === 'conflict') { return; }
    await showVersion(v);
  }
}

export async function showVersion(v) {
  const panel = panelEl('history');
  const detail = panel && $('#doc-history-detail', panel);
  if (!detail) { return; }
  $$('.doc-history__item', panel).forEach((b) => b.setAttribute('aria-pressed', b.getAttribute('data-version') === String(v) ? 'true' : 'false'));
  const html = await fragment(partialUrl('history-diff', '&v=' + encodeURIComponent(v)));
  if (html !== null) { detail.innerHTML = html; }
}

/** 409 `Review changes`: History with the diff of the live version → the unsaved text (§5.8). */
export async function showConflict(title, body) {
  pendingVersion = 'conflict';
  const panel = openDrawer('history');
  const html = await fragment(partialUrl('conflict-diff'), { title, body_md: body });
  const detail = panel && $('#doc-history-detail', panel);
  if (detail && html !== null) { detail.innerHTML = html; }
}

// ------------------------------------------------------------------ wiring

if (el) {
  // Tabs: click + arrow keys (roving tabindex); disabled tabs never activate.
  el.addEventListener('click', (e) => {
    const tab = e.target.closest('[role="tab"]');
    if (tab && el.contains(tab)) { selectTab(tab.getAttribute('data-tab')); return; }
    const item = e.target.closest('.doc-history__item');
    if (item) { showVersion(item.getAttribute('data-version')); return; }
    const act = e.target.closest('[data-comment-action]');
    if (act) { commentAction(act.closest('.doc-comment'), act.getAttribute('data-comment-action')); }
  });
  el.addEventListener('keydown', (e) => {
    const tab = e.target.closest('[role="tab"]');
    if (tab && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
      const tabs = $$('[role="tab"]', el).filter((t) => t.getAttribute('aria-disabled') !== 'true');
      const i = tabs.indexOf(tab);
      const next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      if (next) { selectTab(next.getAttribute('data-tab')); next.focus(); }
      e.preventDefault();
    }
    if (e.target.id === 'doc-comment-body' && e.key === 'Enter' && (e.metaKey || e.ctrlKey)) {
      e.preventDefault();
      postComment(e.target.form);
    }
  });
  el.addEventListener('submit', (e) => {
    if (e.target.matches('[data-comment-form]')) { e.preventDefault(); postComment(e.target); }
  });
  document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-drawer-open]');
    if (opener) { e.preventDefault(); openDrawer(opener.getAttribute('data-drawer-open')); }
  });
}
