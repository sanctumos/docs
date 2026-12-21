/* Sanctum Docs - signed-in page behaviour shared by every /admin/* page (loaded after the inline shell script):
 * - #cmdk-modal search (§5.10): FTS5 via GET /api/search.php, debounced 120ms; Documents then Actions
 *   (`New document "{query}"`, `Go to Proposals`, `Open folder…`); `This folder | All docs` chip (default All docs);
 *   ↑/↓ move, Enter opens, ⌘/Ctrl+Enter creates; listbox/option ARIA with aria-activedescendant.
 * - the shared drawer (drawer.js).
 * - global single-key shortcuts (§14, ignored while typing): `/` companion · `?` cheat-sheet · `N` new document here ·
 *   `G` then `D` Docs home · `G` then `P` Proposals. (⌘/Ctrl+K and `[` live in the inline shell script.) */
import { $, $$, api, bs, escapeHtml, isTyping, overlayOpen } from './common.js';
import { openDrawer, isEnabled } from './drawer.js';

// ------------------------------------------------------------------ search
const modal = document.getElementById('cmdk-modal');
const input = document.getElementById('cmdk-input');
const list = document.getElementById('cmdk-results');
let timer = null;
let seq = 0;
let options = [];
let active = -1;
let folderMode = false;
let foldersCache = null;

function newHref(q) {
  const base = (modal && modal.getAttribute('data-new-href')) || '/admin/doc.php?new=1';
  return base + (q ? (base.indexOf('?') >= 0 ? '&' : '?') + 'title=' + encodeURIComponent(q) : '');
}

function scopeFolder() {
  const r = document.getElementById('cmdk-scope-folder');
  return r && r.checked ? modal.getAttribute('data-scope-folder') : null;
}

function terms(q) {
  return q.split(/\s+/).map((t) => t.replace(/[^\p{L}\p{N}_-]+/gu, '')).filter((t) => t.length > 1);
}

/** Escaped title with the query terms wrapped in <mark>. */
function markTitle(title, q) {
  let html = escapeHtml(title || 'Untitled');
  terms(q).forEach((t) => {
    const re = new RegExp('(' + escapeHtml(t).replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'giu');
    html = html.replace(/(<[^>]*>)|([^<]+)/g, (m, tag, text) => tag || text.replace(re, '<mark>$1</mark>'));
  });
  return html;
}

function group(label) {
  const g = document.createElement('div');
  g.className = 'cmdk-group';
  g.setAttribute('role', 'presentation');
  g.textContent = label;
  list.appendChild(g);
}

function option(html, attrs) {
  const o = document.createElement('div');
  o.className = 'cmdk-option';
  o.setAttribute('role', 'option');
  o.id = 'cmdk-opt-' + options.length;
  o.setAttribute('aria-selected', 'false');
  Object.keys(attrs).forEach((k) => o.setAttribute(k, attrs[k]));
  o.innerHTML = html;
  list.appendChild(o);
  options.push(o);
  return o;
}

function setActive(i) {
  if (!options.length) { active = -1; input.removeAttribute('aria-activedescendant'); return; }
  active = (i + options.length) % options.length;
  options.forEach((o, k) => o.setAttribute('aria-selected', k === active ? 'true' : 'false'));
  input.setAttribute('aria-activedescendant', options[active].id);
  options[active].scrollIntoView({ block: 'nearest' });
}

function renderResults(q, docs) {
  list.textContent = '';
  options = [];
  folderMode = false;
  if (q && docs.length) {
    group('Documents');
    docs.forEach((d) => {
      option('<span class="cmdk-option__title">' + markTitle(d.title, q) + '</span>'
        + '<span class="cmdk-option__path">' + escapeHtml(d.folder_path || '') + '</span>'
        + (d.snippet ? '<span class="cmdk-option__snippet">' + d.snippet + '</span>' : ''), // server-escaped, <mark> only
        { 'data-doc-id': String(d.id), 'data-href': '/admin/doc.php?id=' + d.id });
    });
  } else if (q) {
    const p = document.createElement('p');
    p.className = 'doc-muted cmdk-empty';
    p.textContent = 'No documents match.';
    list.appendChild(p);
  }
  group('Actions');
  option(q ? 'New document “' + escapeHtml(q) + '”' : 'New document', { 'data-action': 'new', 'data-href': newHref(q), 'aria-keyshortcuts': 'Control+Enter Meta+Enter' });
  option('Go to Proposals', { 'data-action': 'proposals', 'data-href': '/admin/proposals.php' });
  option('Open folder…', { 'data-action': 'folders' });
  input.setAttribute('aria-expanded', 'true');
  setActive(0);
}

async function run() {
  if (!input) { return; }
  const q = input.value.trim();
  const my = ++seq;
  if (folderMode) { await showFolders(q, my); return; }
  let docs = [];
  if (q) {
    const p = new URLSearchParams({ q, limit: '8' });
    const f = scopeFolder();
    if (f) { p.set('folder_id', f); }
    const r = await api('/api/search.php?' + p.toString());
    if (my !== seq) { return; }
    docs = r.ok && r.data && r.data.items ? r.data.items : [];
  }
  renderResults(q, docs);
}

async function showFolders(q, my) {
  if (!foldersCache) {
    const r = await api('/api/list-folders.php');
    foldersCache = r.ok && r.data ? r.data.folders || [] : [];
  }
  if (my !== undefined && my !== seq) { return; }
  folderMode = true;
  list.textContent = '';
  options = [];
  group('Folders');
  const needle = q.toLowerCase();
  foldersCache
    .filter((f) => !needle || (f.name + ' ' + f.directory_path).toLowerCase().indexOf(needle) >= 0)
    .slice(0, 30)
    .forEach((f) => option('<span class="cmdk-option__title">' + escapeHtml(f.name) + '</span><span class="cmdk-option__path">' + escapeHtml(f.directory_path) + '</span>',
      { 'data-action': 'open-folder', 'data-href': '/admin/index.php?folder=' + f.id }));
  if (!options.length) {
    const p = document.createElement('p');
    p.className = 'doc-muted cmdk-empty';
    p.textContent = 'No folders match.';
    list.appendChild(p);
  }
  setActive(0);
}

function activate(o) {
  if (!o) { return; }
  if (o.getAttribute('data-action') === 'folders') { input.focus(); showFolders(input.value.trim()); return; }
  const href = o.getAttribute('data-href');
  if (href) { window.location.href = href; }
}

if (modal && input && list) {
  input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 120); });
  $$('input[name="cmdk-scope"]', modal).forEach((r) => r.addEventListener('change', () => { folderMode = false; run(); input.focus(); }));
  modal.addEventListener('shown.bs.modal', () => { folderMode = false; input.select(); run(); });
  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); setActive(active + 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
    else if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); window.location.href = newHref(input.value.trim()); }
    else if (e.key === 'Enter') { e.preventDefault(); activate(options[active] || options[0]); }
  });
  list.addEventListener('click', (e) => { const o = e.target.closest('[role="option"]'); if (o) { activate(o); } });
  list.addEventListener('mousemove', (e) => { const o = e.target.closest('[role="option"]'); if (o && options.indexOf(o) !== active) { setActive(options.indexOf(o)); } });
}

// ------------------------------------------------------------------ global single-key shortcuts (§14)
let gPending = 0;
document.addEventListener('keydown', (e) => {
  if (e.metaKey || e.ctrlKey || e.altKey || e.defaultPrevented || isTyping(document.activeElement) || overlayOpen()) { return; }
  const k = e.key;
  if (gPending && Date.now() - gPending < 1200) {
    gPending = 0;
    if (k === 'd' || k === 'D') { e.preventDefault(); window.location.href = '/admin/index.php'; return; }
    if (k === 'p' || k === 'P') { e.preventDefault(); window.location.href = '/admin/proposals.php'; return; }
  }
  if (k === 'g' || k === 'G') { gPending = Date.now(); return; }
  if (k === '?') {
    const m = document.getElementById('doc-keys-modal');
    if (m && bs()) { e.preventDefault(); bs().Modal.getOrCreateInstance(m).show(); }
    return;
  }
  if (k === '/' && isEnabled('companion')) { e.preventDefault(); openDrawer('companion'); return; }
  if ((k === 'n' || k === 'N') && document.body.getAttribute('data-doc-mode') !== 'edit') {
    e.preventDefault();
    window.location.href = newHref('');
  }
});
