/* Sanctum Docs - View (VISUAL-SPEC §5.1, §5.2, §5.9, §11.1, §14).
 * Hydrates Mermaid/KaTeX in the article, tracks the current Contents section (aria-current="location" + rail),
 * quote-on-select (`💬 Comment`, a popover that never touches the overlay state), Edit with the remembered mode,
 * Export PDF (window.print of View), the Share modal and the View shortcuts E / C / H. */
import { $, $$, api, isTyping, overlayOpen, relTime, toast } from './common.js';
import { hydrate } from './hydrate.js';
import { openDrawer, quoteIntoComposer } from './drawer.js';

const view = document.getElementById('doc-view');
const docId = view ? view.getAttribute('data-doc-id') : '';
const userId = view ? view.getAttribute('data-user-id') : '';
const body = document.getElementById('doc-view-body');

if (body) { hydrate(body); }

// ------------------------------------------------------------------ Edit with the remembered mode (§5.3 rule 2)
export function preferredMode() {
  const wide = window.matchMedia('(min-width: 1200px)').matches;
  let saved = null;
  try { saved = localStorage.getItem('doc.editMode'); } catch (e) { saved = null; }
  if (saved === 'write' || saved === 'preview' || (saved === 'split' && wide)) { return saved; }
  return wide ? 'split' : 'write';
}
function withMode(href) {
  return href.replace(/([?&]mode=)[a-z]+/, '$1' + preferredMode());
}
$$('[data-edit-link], [data-draft-restore]').forEach((a) => {
  a.addEventListener('click', (e) => {
    if (a.tagName === 'A' && a.getAttribute('href')) { e.preventDefault(); window.location.href = withMode(a.getAttribute('href')); }
  });
});

// ------------------------------------------------------------------ draft left behind in Edit (§5.6)
const draftKey = 'doc.draft.' + userId + '.' + docId;
const draftBanner = document.getElementById('doc-draft-banner');
if (draftBanner && view && view.getAttribute('data-trashed') !== '1') {
  let draft = null;
  try { draft = JSON.parse(localStorage.getItem(draftKey) || 'null'); } catch (e) { draft = null; }
  if (draft && typeof draft.body === 'string') {
    const t = $('[data-draft-time]', draftBanner);
    if (t) { t.textContent = relTime(draft.saved_at || Date.now()); }
    draftBanner.hidden = false;
    const discard = $('[data-draft-discard]', draftBanner);
    if (discard) { discard.addEventListener('click', () => { try { localStorage.removeItem(draftKey); } catch (e) {} draftBanner.hidden = true; }); }
  }
}

// ------------------------------------------------------------------ Contents: current section (§5.2)
const links = $$('#doc-contents a[data-heading-id], .doc-contents-menu a[data-heading-id]');
if (links.length && 'IntersectionObserver' in window) {
  const ids = Array.from(new Set(links.map((a) => a.getAttribute('data-heading-id'))));
  const heads = ids.map((id) => document.getElementById(id)).filter(Boolean);
  const mark = (id) => links.forEach((a) => {
    if (a.getAttribute('data-heading-id') === id) { a.setAttribute('aria-current', 'location'); } else { a.removeAttribute('aria-current'); }
  });
  const update = () => {
    let current = heads[0];
    heads.forEach((h) => { if (h.getBoundingClientRect().top < 120) { current = h; } });
    if (current) { mark(current.id); }
  };
  const io = new IntersectionObserver(update, { rootMargin: '0px 0px -60% 0px', threshold: [0, 1] });
  heads.forEach((h) => io.observe(h));
  window.addEventListener('scroll', update, { passive: true });
  update();
}

// ------------------------------------------------------------------ quote-on-select (§5.1, L8)
const quoteBtn = document.getElementById('doc-quote-btn');
let quoteText = '';
export function quoteFrom(text) {
  let t = String(text || '').replace(/\r\n?/g, '\n').trim();
  t = t.split(/\n\s*\n/)[0].trim();                 // one paragraph
  if (t.length > 280) { t = t.slice(0, 279).trimEnd() + '…'; }
  return t;
}
function hideQuote() { if (quoteBtn) { quoteBtn.hidden = true; } }
function placeQuote() {
  if (!quoteBtn || !body || view.getAttribute('data-trashed') === '1') { return; }
  const sel = window.getSelection();
  if (!sel || sel.isCollapsed || !sel.rangeCount) { hideQuote(); return; }
  const range = sel.getRangeAt(0);
  if (!body.contains(range.commonAncestorContainer)) { hideQuote(); return; }
  quoteText = quoteFrom(sel.toString());
  if (!quoteText) { hideQuote(); return; }
  const rect = range.getBoundingClientRect();
  quoteBtn.hidden = false;
  const w = quoteBtn.offsetWidth || 110;
  const left = Math.max(8, Math.min(window.innerWidth - w - 8, rect.left + rect.width / 2 - w / 2));
  const top = rect.bottom + 8 + quoteBtn.offsetHeight > window.innerHeight ? rect.top - quoteBtn.offsetHeight - 8 : rect.bottom + 8;
  quoteBtn.style.left = left + 'px';
  quoteBtn.style.top = Math.max(8, top) + 'px';
}
if (quoteBtn && body) {
  document.addEventListener('mouseup', () => setTimeout(placeQuote, 0));
  document.addEventListener('keyup', (e) => { if (e.shiftKey || e.key === 'Shift') { placeQuote(); } });
  document.addEventListener('selectionchange', () => { const s = window.getSelection(); if (!s || s.isCollapsed) { hideQuote(); } });
  window.addEventListener('scroll', hideQuote, { passive: true });
  quoteBtn.addEventListener('mousedown', (e) => e.preventDefault()); // keep the selection
  quoteBtn.addEventListener('click', () => {
    const t = quoteText;
    hideQuote();
    if (t) { quoteIntoComposer(t); }
  });
}

// ------------------------------------------------------------------ ⋯ Export PDF (§5.9): print CSS of View
$$('[data-menu="pdf"]').forEach((b) => b.addEventListener('click', () => window.print()));

// ------------------------------------------------------------------ Share modal (§11.1)
const share = document.getElementById('doc-share-modal');
if (share) {
  const live = $('[data-share-live]', share);
  const create = $('[data-share-create]', share);
  const url = $('#doc-share-url', share);
  const expiry = $('[data-share-expiry]', share);
  const confirmBox = $('[data-share-confirm]', share);
  const err = $('[data-share-error]', share);
  const abs = (p) => (p ? window.location.origin + p : '');
  if (url && url.getAttribute('data-share-path')) { url.value = abs(url.getAttribute('data-share-path')); }
  const setError = (m) => { err.textContent = m || ''; err.hidden = !m; };
  const showLive = (s) => {
    url.setAttribute('data-share-path', s.share_url);
    url.value = abs(s.share_url);
    expiry.textContent = s.share_expires_at ? 'Expires ' + new Date(s.share_expires_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : 'Never expires';
    create.hidden = true;
    live.hidden = false;
    confirmBox.hidden = true;
    share.setAttribute('data-shared', '1');
  };
  share.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-share-action]');
    if (!b) { return; }
    const act = b.getAttribute('data-share-action');
    setError('');
    if (act === 'create') {
      const picked = $('input[name="share_expiry"]:checked', share);
      const payload = { document_id: Number(docId) };
      if (picked && picked.value) { payload.expires_in_hours = Number(picked.value); }
      b.disabled = true;
      const r = await api('/api/share-document.php', { method: 'POST', json: payload });
      b.disabled = false;
      if (!r.ok) { setError(r.error); return; }
      showLive(r.data);
    } else if (act === 'copy') {
      const done = () => { const l = b.textContent; b.textContent = 'Copied'; setTimeout(() => { b.textContent = l; }, 1500); };
      try { await navigator.clipboard.writeText(url.value); done(); } catch (e2) { url.select(); document.execCommand('copy'); done(); }
    } else if (act === 'off') {
      confirmBox.hidden = false;
    } else if (act === 'off-cancel') {
      confirmBox.hidden = true;
    } else if (act === 'off-confirm') {
      const r = await api('/api/revoke-share.php', { method: 'POST', json: { document_id: Number(docId) } });
      if (!r.ok) { setError(r.error); return; }
      live.hidden = true;
      create.hidden = false;
      confirmBox.hidden = true;
      share.setAttribute('data-shared', '0');
      toast('Link turned off.');
    }
  });
}

// ------------------------------------------------------------------ View shortcuts (§14)
document.addEventListener('keydown', (e) => {
  if (e.metaKey || e.ctrlKey || e.altKey || e.defaultPrevented || isTyping(document.activeElement) || overlayOpen()) { return; }
  if (e.key === 'e' || e.key === 'E') {
    const a = document.getElementById('doc-edit-btn');
    if (a) { e.preventDefault(); window.location.href = withMode(a.getAttribute('href')); }
  } else if (e.key === 'c' || e.key === 'C') {
    e.preventDefault(); openDrawer('comments');
  } else if (e.key === 'h' || e.key === 'H') {
    e.preventDefault(); openDrawer('history');
  }
});
