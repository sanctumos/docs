/* Sanctum Docs - Edit (VISUAL-SPEC §5.2–§5.8, §14).
 * Modes Write | Split | Preview (Split only ≥ 1200px; ?mode=split → write below via history.replaceState; the last
 * explicit choice in localStorage['doc.editMode']; no length-based default). Split/Preview use the server renderer
 * (POST /api/render-markdown.php) after 600ms idle; Split stops auto-rendering above 200 KB (`Refresh preview`).
 * Caret-follows-heading only. Helper row = 7 insert-only buttons. Explicit Save (⌘/Ctrl+S) with expected_version;
 * 409 banner (Review changes / Keep mine & save as v{n+1}); local drafts 1s after typing; soft lease (acquire,
 * ~60s heartbeat while typing, release on Done and via sendBeacon on pagehide). Nothing here blocks Save.
 * Edit & Accept (§6.3): with form[data-proposal-id] the proposal is an unsaved draft; `Save & Accept` posts the
 * reviewed text to /api/accept-proposal.php (expected_version = the live version); `Discard` returns to Proposals. */
import { $, $$, api, csrfToken, fragment, relTime, setContext, toast } from './common.js';
import { hydrate } from './hydrate.js';
import { showConflict } from './drawer.js';

const form = document.getElementById('doc-editor');
if (form) { init(form); }

function init(form) {
  const ta = $('#doc-body', form);
  const titleIn = $('#doc-title-input', form);
  const note = $('#doc-change-note', form);
  const saveState = $('#doc-save-state', form);
  const statusEl = $('#doc-status', form);
  const preview = $('#doc-preview', form);
  const previewPane = $('.doc-editor__preview', form);
  const refreshBtn = $('[data-refresh-preview]', form);
  const helperRow = $('#doc-helper-row', form);
  const contentsWrap = $('.doc-contents-popover', form);
  const contentsMenu = $('.doc-contents-menu', form);
  const contentsCol = $('#doc-contents', form);
  const conflict = document.getElementById('doc-conflict-banner');
  const draftBanner = document.getElementById('doc-draft-banner');
  const fileInput = $('[data-image-input]', form);
  const drawer = document.getElementById('doc-drawer');

  const WIDE = window.matchMedia('(min-width: 1200px)');
  const SPLIT_MAX = parseInt(form.getAttribute('data-split-max'), 10) || 204800;
  const userId = form.getAttribute('data-user-id');
  const folderId = form.getAttribute('data-folder-id');
  let docId = form.getAttribute('data-doc-id') || '';
  let version = parseInt(form.getAttribute('data-version'), 10) || 0;
  let draftKey = form.getAttribute('data-draft-key');
  let mode = form.getAttribute('data-mode') || 'split';
  let savedTitle = titleIn.value;
  let savedBody = ta.value;
  let dirty = false;
  let saving = null;
  let liveVersion = null;
  let lastInput = 0;
  let renderTimer = null;
  let draftTimer = null;
  let renderSeq = 0;
  let lastRendered = ta.value;
  let lastFollowed = -1;
  let headings = [];
  let reviewId = form.getAttribute('data-proposal-id') || '';
  const reviewBanner = document.getElementById('doc-review-banner');
  const saveBtn = $('[data-editor-action="save"]', form);

  // ---------------------------------------------------------------- save state
  function setState(text, reason) {
    saveState.textContent = text;
    saveState.classList.toggle('doc-save-state--warn', text.indexOf('⚠') === 0);
    if (reason) { saveState.setAttribute('title', reason); } else { saveState.removeAttribute('title'); }
  }
  function computeDirty() {
    dirty = !!reviewId || titleIn.value !== savedTitle || ta.value !== savedBody;
    if (!saving) {
      if (dirty) { setState('Unsaved changes'); } else if (docId) { setState('Saved'); }
    }
    return dirty;
  }

  // ---------------------------------------------------------------- modes (§5.3)
  function available() { return WIDE.matches ? ['write', 'split', 'preview'] : ['write', 'preview']; }
  function setMode(next, explicit) {
    if (available().indexOf(next) < 0) { next = 'write'; }
    mode = next;
    form.setAttribute('data-mode', mode);
    $$('.doc-mode', form).forEach((b) => {
      b.setAttribute('aria-pressed', b.getAttribute('data-mode') === mode ? 'true' : 'false');
      if (b.getAttribute('data-mode') === 'split') { b.hidden = !WIDE.matches; }
    });
    helperRow.hidden = mode === 'preview';
    if (explicit) { try { localStorage.setItem('doc.editMode', mode); } catch (e) { /* ignore */ } }
    const url = new URL(window.location.href);
    if (url.searchParams.get('mode') !== mode) {
      url.searchParams.set('mode', mode);
      history.replaceState(history.state, '', url.pathname + url.search + url.hash);
    }
    setContext({ mode });
    refreshBtn.hidden = !(mode === 'split' && byteLength(ta.value) > SPLIT_MAX);
    if (mode !== 'write') { renderPreview(mode === 'preview'); }
    updateStatus();
    updateContents();
    autosize();
  }
  function cycleMode() {
    const modes = available();
    setMode(modes[(modes.indexOf(mode) + 1) % modes.length], true);
  }
  $$('.doc-mode', form).forEach((b) => b.addEventListener('click', () => setMode(b.getAttribute('data-mode'), true)));
  WIDE.addEventListener('change', () => { if (!WIDE.matches && mode === 'split') { setMode('write', false); } else { setMode(mode, false); } });

  // ---------------------------------------------------------------- preview (one server renderer, 600ms idle)
  function byteLength(s) { return new TextEncoder().encode(s).length; }
  async function renderPreview(force) {
    if (mode === 'write') { return; }
    const src = ta.value;
    const big = byteLength(src) > SPLIT_MAX;
    refreshBtn.hidden = !(mode === 'split' && big);
    if (mode === 'split' && big && !force) { return; }
    if (src === lastRendered && preview.getAttribute('data-hydrated') === '1' && !force) { followCaret(true); return; }
    const my = ++renderSeq;
    const r = await api('/api/render-markdown.php', { method: 'POST', json: { body_md: src, collect_toc: true } });
    if (my !== renderSeq) { return; }
    if (!r.ok) { preview.setAttribute('data-render-error', r.error); return; }
    preview.removeAttribute('data-render-error');
    preview.removeAttribute('data-hydrated');
    preview.innerHTML = r.data.html;
    lastRendered = src;
    updateContents();
    followCaret(true);
    await hydrate(preview);
  }
  function scheduleRender() {
    clearTimeout(renderTimer);
    if (mode === 'write') { return; }
    renderTimer = setTimeout(() => renderPreview(false), 600);
  }
  refreshBtn.addEventListener('click', () => renderPreview(true));

  // ---------------------------------------------------------------- headings, Contents, caret-follows-heading
  /** ATX headings outside fences: [{level, text, line}] (positions only; rendering stays on the server). */
  function scanHeadings(src) {
    const out = [];
    let fence = null;
    src.split('\n').forEach((line, i) => {
      const f = line.match(/^ {0,3}(`{3,}|~{3,})/);
      if (f) {
        if (!fence) { fence = f[1]; } else if (f[1][0] === fence[0] && f[1].length >= fence.length && /^ {0,3}(`{3,}|~{3,})\s*$/.test(line)) { fence = null; }
        return;
      }
      if (fence) { return; }
      const m = line.match(/^ {0,3}(#{1,6})(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/);
      if (m) {
        const text = (m[2] || '').replace(/[*_`~]|\[([^\]]*)\]\([^)]*\)/g, (s, label) => (label !== undefined ? label : '')).trim();
        out.push({ level: m[1].length, text: text || 'Section', line: i });
      }
    });
    return out;
  }
  function updateContents() {
    headings = scanHeadings(ta.value);
    const entries = headings.map((h, i) => Object.assign({ index: i }, h)).filter((h) => h.level <= 3);
    const show = entries.length >= 3;
    const previewHeads = $$('h1, h2, h3, h4, h5, h6', preview);
    const build = () => {
      const ol = document.createElement('ol');
      ol.className = 'doc-contents__list';
      entries.forEach((h) => {
        const li = document.createElement('li');
        li.className = 'doc-contents__l' + h.level;
        const a = document.createElement('a');
        const target = previewHeads[h.index];
        a.href = target && target.id ? '#' + target.id : '#';
        a.setAttribute('data-heading-id', target && target.id ? target.id : '');
        a.setAttribute('data-heading-index', String(h.index));
        a.textContent = h.text;
        li.appendChild(a);
        ol.appendChild(li);
      });
      return ol;
    };
    if (contentsMenu) { contentsMenu.textContent = ''; contentsMenu.appendChild(build()); }
    if (contentsCol) {
      $$('ol', contentsCol).forEach((o) => o.remove());
      contentsCol.appendChild(build());
      contentsCol.hidden = !show;
    }
    if (contentsWrap) { contentsWrap.hidden = !show; }
  }
  function caretLine() { return ta.value.slice(0, ta.selectionStart).split('\n').length - 1; }
  function followCaret(forceScroll) {
    if (mode !== 'split') { return; }
    const line = caretLine();
    let k = -1;
    headings.forEach((h, i) => { if (h.line <= line) { k = i; } });
    if (k === lastFollowed && !forceScroll) { return; }
    lastFollowed = k;
    const target = k >= 0 ? $$('h1, h2, h3, h4, h5, h6', preview)[k] : null;
    if (!previewPane) { return; }
    const top = target ? target.getBoundingClientRect().top - previewPane.getBoundingClientRect().top + previewPane.scrollTop - 8 : 0;
    previewPane.scrollTo({ top: Math.max(0, top) });
  }
  form.addEventListener('click', (e) => {
    const a = e.target.closest('.doc-contents__list a');
    if (!a) { return; }
    e.preventDefault();
    const idx = parseInt(a.getAttribute('data-heading-index'), 10);
    const h = headings[idx];
    if (mode === 'preview') {
      const t = $$('h1, h2, h3, h4, h5, h6', preview)[idx];
      if (t) { t.scrollIntoView({ block: 'start' }); }
      return;
    }
    if (!h) { return; }
    const lines = ta.value.split('\n');
    let pos = 0;
    for (let i = 0; i < h.line; i++) { pos += lines[i].length + 1; }
    ta.focus();
    ta.setSelectionRange(pos, pos);
    const lh = parseFloat(getComputedStyle(ta).lineHeight) || 24;
    const y = ta.getBoundingClientRect().top + window.scrollY + h.line * lh - 120;
    window.scrollTo({ top: Math.max(0, y) });
    updateStatus();
    followCaret(true);
  });

  // ---------------------------------------------------------------- status line (§5.3)
  function words() { const m = ta.value.match(/\S+/g); return (m ? m.length : 0).toLocaleString('en-US'); }
  function updateStatus() {
    if (mode === 'preview') { statusEl.textContent = words() + ' words'; return; }
    const before = ta.value.slice(0, ta.selectionStart);
    const ln = before.split('\n').length;
    const col = before.length - before.lastIndexOf('\n');
    statusEl.textContent = 'Ln ' + ln.toLocaleString('en-US') + ', Col ' + col.toLocaleString('en-US') + ' · ' + words() + ' words';
  }
  function autosize() {
    if (mode === 'preview') { return; }
    ta.style.height = 'auto';
    ta.style.height = Math.max(ta.scrollHeight + 2, Math.round(window.innerHeight * 0.55)) + 'px';
  }

  // ---------------------------------------------------------------- input → dirty, draft, preview, lease activity
  function onEdit() {
    lastInput = Date.now();
    computeDirty();
    updateStatus();
    autosize();
    clearTimeout(draftTimer);
    draftTimer = setTimeout(writeDraft, 1000);
    updateContents();
    scheduleRender();
  }
  ta.addEventListener('input', onEdit);
  titleIn.addEventListener('input', onEdit);
  ['keyup', 'click', 'select', 'focus'].forEach((ev) => ta.addEventListener(ev, () => { updateStatus(); followCaret(false); }));

  // ---------------------------------------------------------------- helper row: insert only (§5.4)
  function insertText(text, selStart, selEnd) {
    ta.focus();
    const start = ta.selectionStart;
    let ok = false;
    try { ok = document.execCommand('insertText', false, text); } catch (e) { ok = false; }
    if (!ok) {
      ta.setRangeText(text, ta.selectionStart, ta.selectionEnd, 'end');
      ta.dispatchEvent(new Event('input', { bubbles: true }));
    }
    if (selStart !== undefined) { ta.setSelectionRange(start + selStart, start + (selEnd === undefined ? selStart : selEnd)); }
    updateStatus();
  }
  function atLineStart(pos) { return pos === 0 || ta.value[pos - 1] === '\n'; }
  function wrap(mark, word) {
    const s = ta.selectionStart;
    const sel = ta.value.slice(s, ta.selectionEnd);
    const inner = sel || word;
    insertText(mark + inner + mark, mark.length, mark.length + inner.length);
  }
  const inserts = {
    heading() {
      const s = ta.selectionStart;
      const e = ta.selectionEnd;
      const ls = ta.value.lastIndexOf('\n', s - 1) + 1;
      ta.focus();
      ta.setSelectionRange(ls, ls);
      insertText('## ');
      ta.setSelectionRange(s + 3, e + 3);
    },
    bold() { wrap('**', 'bold'); },
    italic() { wrap('_', 'italic'); },
    link() {
      const sel = ta.value.slice(ta.selectionStart, ta.selectionEnd) || 'link text';
      insertText('[' + sel + '](url)', sel.length + 3, sel.length + 6);
    },
    image() { fileInput.click(); },
    code() {
      const s = ta.selectionStart;
      const sel = ta.value.slice(s, ta.selectionEnd);
      if (sel && sel.indexOf('\n') < 0) { insertText('`' + sel + '`', 1, 1 + sel.length); return; }
      const lead = atLineStart(s) ? '' : '\n';
      insertText(lead + '```\n' + sel + '\n```\n', lead.length + 4, lead.length + 4 + sel.length);
    },
    table() {
      const s = ta.selectionStart;
      const lead = s === 0 ? '' : (ta.value.slice(Math.max(0, s - 2), s) === '\n\n' ? '' : (atLineStart(s) ? '\n' : '\n\n'));
      const t = '| Column | Column |\n| --- | --- |\n| Cell | Cell |\n| Cell | Cell |\n';
      insertText(ta.value.slice(s, ta.selectionEnd) + lead + t, ta.selectionEnd - s + lead.length + 2, ta.selectionEnd - s + lead.length + 8);
    },
  };
  helperRow.addEventListener('click', (e) => {
    const b = e.target.closest('[data-insert]');
    if (b && inserts[b.getAttribute('data-insert')]) { inserts[b.getAttribute('data-insert')](); }
  });

  // ---------------------------------------------------------------- images: picker, paste, drop (§5.4 row 5)
  async function uploadImages(files) {
    const imgs = Array.prototype.filter.call(files || [], (f) => /^image\//.test(f.type));
    if (!imgs.length) { return; }
    if (!docId) {
      const ok = await save();
      if (!ok) { return; }
    }
    for (const f of imgs) {
      setState('Uploading…');
      const fd = new FormData();
      fd.append('file', f, f.name || 'image.png');
      fd.append('document_id', docId);
      const r = await api('/api/upload-attachment.php', { method: 'POST', form: fd });
      computeDirty();
      if (!r.ok) { toast('Image not uploaded: ' + r.error); continue; }
      insertText(r.data.attachment.markdown);
    }
  }
  fileInput.addEventListener('change', () => { uploadImages(fileInput.files); fileInput.value = ''; });
  ta.addEventListener('paste', (e) => {
    const files = e.clipboardData ? e.clipboardData.files : null;
    if (files && files.length && Array.prototype.some.call(files, (f) => /^image\//.test(f.type))) { e.preventDefault(); uploadImages(files); }
  });
  ta.addEventListener('dragover', (e) => { if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') >= 0) { e.preventDefault(); } });
  ta.addEventListener('drop', (e) => {
    const files = e.dataTransfer ? e.dataTransfer.files : null;
    if (files && files.length) { e.preventDefault(); uploadImages(files); }
  });

  // ---------------------------------------------------------------- keyboard (§14)
  ta.addEventListener('keydown', (e) => {
    const mod = e.metaKey || e.ctrlKey;
    if (e.key === 'Tab' && !e.shiftKey && !mod && !e.altKey) { e.preventDefault(); insertText('  '); return; }
    if (e.key === 'Escape') { e.preventDefault(); ta.blur(); return; }
    if (mod && !e.shiftKey && !e.altKey && (e.key === 'b' || e.key === 'B')) { e.preventDefault(); inserts.bold(); return; }
    if (mod && !e.shiftKey && !e.altKey && (e.key === 'i' || e.key === 'I')) { e.preventDefault(); inserts.italic(); }
  });
  document.addEventListener('keydown', (e) => {
    const mod = e.metaKey || e.ctrlKey;
    if (mod && !e.altKey && (e.key === 's' || e.key === 'S')) { e.preventDefault(); save(); return; }
    if (mod && !e.altKey && !e.shiftKey && (e.key === 'e' || e.key === 'E')) { e.preventDefault(); cycleMode(); }
  });

  // ---------------------------------------------------------------- local drafts (§5.6)
  function writeDraft() {
    if (!computeDirty()) { return; }
    try { localStorage.setItem(draftKey, JSON.stringify({ title: titleIn.value, body: ta.value, base_version: version, saved_at: Date.now() })); } catch (e) { /* full or private */ }
  }
  function clearDraft(key) { try { localStorage.removeItem(key || draftKey); } catch (e) { /* ignore */ } }
  function restoreDraft(d) {
    titleIn.value = typeof d.title === 'string' ? d.title : titleIn.value;
    ta.value = d.body;
    draftBanner.hidden = true;
    onEdit();
  }
  (function offerDraft() {
    let d = null;
    try { d = JSON.parse(localStorage.getItem(draftKey) || 'null'); } catch (e) { d = null; }
    if (!d || typeof d.body !== 'string') { return; }
    if (d.body === ta.value && (d.title || '') === titleIn.value) { clearDraft(); return; }
    const params = new URLSearchParams(window.location.search);
    if (params.get('draft') === '1') {
      params.delete('draft');
      history.replaceState(history.state, '', window.location.pathname + '?' + params.toString());
      restoreDraft(d);
      return;
    }
    $('[data-draft-time]', draftBanner).textContent = relTime(d.saved_at || Date.now());
    draftBanner.hidden = false;
    $('[data-draft-restore]', draftBanner).addEventListener('click', () => restoreDraft(d));
    $('[data-draft-discard]', draftBanner).addEventListener('click', () => { clearDraft(); draftBanner.hidden = true; });
  })();

  // ---------------------------------------------------------------- soft lease (§5.7): never blocks anything
  async function acquire(force) {
    if (!docId) { return; }
    await api('/api/acquire-document-lease.php', { method: 'POST', json: { id: Number(docId), force: force ? 1 : 0 } });
  }
  async function heartbeat() {
    if (!docId || Date.now() - lastInput > 60000) { return; }
    const r = await api('/api/renew-document-lease.php', { method: 'POST', json: { id: Number(docId) } });
    if (!r.ok && r.code === 'lease.not_held') { await acquire(false); } // lapsed: retake quietly; if held by someone else, stay silent
  }
  function releaseBeacon() {
    if (!docId || !navigator.sendBeacon) { return; }
    const fd = new FormData();
    fd.append('id', docId);
    fd.append('csrf_token', csrfToken());
    navigator.sendBeacon('/api/release-document-lease.php', fd);
  }
  setInterval(heartbeat, 60000);
  window.addEventListener('pagehide', releaseBeacon);
  acquire(form.getAttribute('data-force-lease') === '1');
  if (form.getAttribute('data-force-lease') === '1') {
    const u = new URL(window.location.href);
    u.searchParams.delete('force');
    history.replaceState(history.state, '', u.pathname + u.search);
  }

  // ---------------------------------------------------------------- Save (§5.6) and 409 (§5.8)
  async function showConflictBanner(n) {
    liveVersion = n;
    $('[data-conflict-next]', conflict).textContent = String(n + 1);
    const text = $('[data-conflict-text]', conflict);
    text.textContent = 'v' + n + ' was saved.';
    conflict.hidden = false;
    const html = await fragment('/admin/doc.php?id=' + encodeURIComponent(docId) + '&partial=conflict-banner');
    if (html !== null) { text.innerHTML = html; } // server-escaped sentence
  }
  async function doSave(expected) {
    const title = titleIn.value;
    const body = ta.value;
    const change = (note.value || '').slice(0, 200);
    setState('Saving…');
    let r;
    if (reviewId) {
      r = await api('/api/accept-proposal.php', { method: 'POST', json: {
        id: Number(reviewId), title, body_md: body, expected_version: expected,
        change_summary: change || form.getAttribute('data-proposal-summary') || '',
      } });
    } else if (!docId) {
      const payload = { title, body_md: body, folder_id: Number(folderId) };
      if (change) { payload.change_summary = change; }
      r = await api('/api/create-document.php', { method: 'POST', json: payload });
    } else {
      r = await api('/api/update-document.php', { method: 'POST', json: { id: Number(docId), title, body_md: body, expected_version: expected, change_summary: change } });
    }
    if (!r.ok) {
      if (r.status === 409 && r.code === 'document.version_conflict') {
        const d = r.data || {};
        const n = d.current_version || (d.error_object && d.error_object.details && d.error_object.details.current_version) || version;
        setState('⚠ Not saved', 'This document changed while you were editing.');
        await showConflictBanner(Number(n));
      } else {
        setState('⚠ Not saved', r.code === 'proposal.not_pending' ? 'This proposal was already decided. Your text is still here.' : r.error);
      }
      return false;
    }
    const doc = r.data.document;
    if (reviewId) { finishReview(doc); }
    if (!docId) {
      const oldKey = draftKey;
      docId = String(doc.id);
      draftKey = 'doc.draft.' + userId + '.' + docId;
      form.setAttribute('data-doc-id', docId);
      form.setAttribute('data-draft-key', draftKey);
      clearDraft(oldKey);
      history.replaceState(history.state, '', '/admin/doc.php?id=' + docId + '&mode=' + mode);
      setContext({ doc_id: doc.id });
      acquire(false);
    }
    version = doc.version;
    form.setAttribute('data-version', String(version));
    if (drawer && drawer.getAttribute('data-doc-id') === docId) { drawer.setAttribute('data-doc-version', String(version)); }
    setContext({ doc_version: version });
    savedTitle = title;
    savedBody = body;
    note.value = '';
    conflict.hidden = true;
    liveVersion = null;
    if (!computeDirty()) { clearDraft(); setState('Saved'); } else { writeDraft(); }
    return true;
  }
  function save(opts) {
    if (saving) { return saving; }
    const expected = opts && opts.expected !== undefined ? opts.expected : version;
    saving = doSave(expected).finally(() => { saving = null; });
    return saving;
  }
  form.addEventListener('submit', (e) => { e.preventDefault(); save(); });

  // ---------------------------------------------------------------- Edit & Accept (§6.3)
  function finishReview(doc) {
    const msg = (form.getAttribute('data-proposal-summary') || 'Accepted') + ' as v' + doc.version + '.';
    const oldKey = draftKey;
    reviewId = '';
    form.removeAttribute('data-proposal-id');
    draftKey = 'doc.draft.' + userId + '.' + docId;
    form.setAttribute('data-draft-key', draftKey);
    clearDraft(oldKey);
    if (reviewBanner) { reviewBanner.hidden = true; }
    if (saveBtn) { saveBtn.textContent = 'Save'; }
    const u = new URL(window.location.href);
    u.searchParams.delete('proposal');
    history.replaceState(history.state, '', u.pathname + u.search);
    setContext({ focused_proposal_id: null });
    toast(msg);
  }
  if (reviewBanner) {
    const discard = $('[data-review-discard]', reviewBanner);
    if (discard) {
      discard.addEventListener('click', async () => {
        clearDraft();
        reviewId = '';
        dirty = false;
        savedTitle = titleIn.value;
        savedBody = ta.value;
        await api('/api/release-document-lease.php', { method: 'POST', json: { id: Number(docId) } });
        window.location.href = '/admin/proposals.php';
      });
    }
  }
  $('[data-conflict-keep]', conflict).addEventListener('click', () => { if (liveVersion !== null) { save({ expected: liveVersion }); } });
  $('[data-conflict-review]', conflict).addEventListener('click', () => showConflict(titleIn.value, ta.value));

  // Done: save if dirty, release the lease, return to View (§5.6).
  $('[data-editor-action="done"]', form).addEventListener('click', async () => {
    if (computeDirty() || (!docId && (titleIn.value.trim() || ta.value.trim()))) {
      const ok = await save();
      if (!ok) { return; }
    }
    dirty = false;
    if (!docId) { window.location.href = '/admin/index.php?folder=' + encodeURIComponent(folderId); return; }
    await api('/api/release-document-lease.php', { method: 'POST', json: { id: Number(docId) } });
    window.location.href = '/admin/doc.php?id=' + encodeURIComponent(docId);
  });

  window.addEventListener('beforeunload', (e) => {
    if (computeDirty()) { e.preventDefault(); e.returnValue = ''; }
  });

  // ---------------------------------------------------------------- start
  hydrate(preview);
  setMode(mode, false);
  updateStatus();
  if (!docId) { setState('Unsaved changes'); }
  if (form.hasAttribute('data-focus-title') || !docId) { titleIn.focus(); }
  window.DocsEditor = { save, setMode, mode: () => mode, version: () => version, docId: () => docId };
}
