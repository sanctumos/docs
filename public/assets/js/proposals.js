/* Sanctum Docs - Proposals inbox (VISUAL-SPEC §6, §10, §14).
 * One card at a time: Accept (POST /api/accept-proposal.php) collapses the card and offers Undo (restores the prior
 * version as a new version); Reject (POST /api/reject-proposal.php) is immediate, and its Undo toast offers Undo and
 * an optional "Tell {agent} why" line (POST proposals.php action=undo_reject|note). A 409 re-renders the card in place
 * (stale → Accept disabled). `Show full diff` unclamps long replace diffs. Keyboard: J/K between cards; A/E/R on the
 * focused card only. No bulk anything (§6.4). */
import { $, $$, api, csrfToken, isTyping, overlayOpen, setContext, toast } from './common.js';

const queue = document.getElementById('doc-proposal-queue');
if (queue) { init(queue); }

function init(queue) {
  const countEl = document.querySelector('[data-proposals-count]');
  const empty = document.querySelector('[data-empty="proposals"]');

  // ---------------------------------------------------------------- count, badge, empty state
  function cards() { return $$('article.doc-proposal', queue); }
  function refreshCount() {
    const n = cards().length;
    if (countEl) { countEl.textContent = n + ' waiting'; }
    if (empty) { empty.hidden = n > 0; }
    document.querySelectorAll('[data-proposals-badge]').forEach((b) => {
      b.textContent = n > 0 ? String(n) : '';
      b.hidden = n === 0;
      if (n > 0) { b.setAttribute('aria-label', n + ' pending'); } else { b.removeAttribute('aria-label'); }
    });
    document.querySelectorAll('[data-bb="menu"]').forEach((m) => m.setAttribute('data-pending-dot', n > 0 ? '1' : '0'));
  }

  // ---------------------------------------------------------------- `Show full diff` (replace cards, 24 lines)
  function clamp(card) {
    $$('.doc-proposal__diff[data-clamp]', card).forEach((wrap) => {
      const max = parseInt(wrap.getAttribute('data-clamp'), 10) || 24;
      const btn = $('[data-show-full-diff]', wrap);
      const items = $$('.doc-diff > *', wrap);
      let lines = 0;
      items.forEach((el) => {
        if (el.classList.contains('doc-diff__line')) { lines++; }
        if (lines > max || (lines === max && !el.classList.contains('doc-diff__line'))) { el.setAttribute('data-clamped', '1'); }
      });
      wrap.setAttribute('data-clamped', '1');
      if (btn) {
        btn.addEventListener('click', () => {
          const open = wrap.getAttribute('data-clamped') === '1';
          wrap.setAttribute('data-clamped', open ? '0' : '1');
          btn.setAttribute('aria-expanded', open ? 'true' : 'false');
          btn.textContent = open ? 'Show less' : 'Show full diff';
        });
      }
    });
  }

  // ---------------------------------------------------------------- stale (§6.3): Accept disabled, Edit & Accept stays
  function markStale(card, live) {
    const base = card.getAttribute('data-base-version');
    const why = 'Document changed since this proposal (v' + base + ' → v' + live + ')';
    card.setAttribute('data-stale', '1');
    card.setAttribute('data-live-version', String(live));
    const line = $('[data-stale-line]', card);
    if (line) { $('[data-stale-text]', line).textContent = why; line.hidden = false; }
    const accept = $('[data-proposal-action="accept"]', card);
    if (accept) { accept.disabled = true; accept.title = why + '. Use Edit & Accept to review it against the current version.'; }
  }
  async function refreshCard(card) {
    const id = card.getAttribute('data-proposal-id');
    let html = null;
    try {
      const res = await fetch('/admin/proposals.php?partial=card&id=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { Accept: 'text/html' } });
      html = res.ok ? await res.text() : null;
    } catch (e) { html = null; }
    if (html === null) { collapse(card); return null; }
    const tpl = document.createElement('template');
    tpl.innerHTML = html.trim();
    const fresh = tpl.content.firstElementChild;
    if (!fresh) { return null; }
    card.replaceWith(fresh);
    wire(fresh);
    return fresh;
  }

  // ---------------------------------------------------------------- collapse
  function collapse(card, then) {
    const next = card.nextElementSibling || card.previousElementSibling;
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const done = () => {
      card.remove();
      refreshCount();
      if (next && next.matches('article.doc-proposal') && document.activeElement === document.body) { next.focus(); }
      if (then) { then(); }
    };
    if (reduce) { done(); return; }
    card.style.maxHeight = card.offsetHeight + 'px';
    card.setAttribute('data-collapsing', '1');
    requestAnimationFrame(() => { card.style.maxHeight = '0px'; });
    setTimeout(done, 220);
  }
  function showError(card, msg) {
    const el = $('[data-proposal-error]', card);
    if (el) { el.textContent = msg; el.hidden = !msg; }
  }
  function busy(card, on) {
    card.setAttribute('aria-busy', on ? 'true' : 'false');
    $$('[data-proposal-action]', card).forEach((b) => { if (b.tagName === 'BUTTON') { b.toggleAttribute('data-busy', on); } });
  }

  // ---------------------------------------------------------------- Accept
  async function accept(card) {
    const btn = $('[data-proposal-action="accept"]', card);
    if (!btn || btn.disabled || card.getAttribute('aria-busy') === 'true') { return; }
    const id = Number(card.getAttribute('data-proposal-id'));
    const docId = Number(card.getAttribute('data-doc-id'));
    const prior = Number(card.getAttribute('data-base-version'));
    busy(card, true);
    showError(card, '');
    const r = await api('/api/accept-proposal.php', { method: 'POST', json: { id, change_summary: card.getAttribute('data-accept-summary') || '' } });
    busy(card, false);
    if (!r.ok) {
      if (r.status === 409) {
        const d = r.data && r.data.error_object && r.data.error_object.details ? r.data.error_object.details : {};
        const live = (r.data && r.data.current_version) || d.current_version;
        const fresh = await refreshCard(card);
        if (fresh && live && fresh.getAttribute('data-stale') !== '1') { markStale(fresh, live); }
        if (fresh) { showError(fresh, r.code === 'proposal.stale' ? '' : r.error); fresh.focus(); }
        return;
      }
      showError(card, r.error);
      return;
    }
    const doc = r.data.document;
    // Other cards on this document are now stale.
    cards().forEach((c) => { if (c !== card && Number(c.getAttribute('data-doc-id')) === docId) { markStale(c, doc.version); } });
    collapse(card);
    toast((card.getAttribute('data-accept-summary') || 'Accepted') + ' as v' + doc.version + '.', {
      undo: async () => {
        const u = await api('/api/restore-document-revision.php', { method: 'POST', json: { id: docId, version: prior, expected_version: doc.version } });
        toast(u.ok ? 'Restored v' + prior + ' as v' + u.data.document.version + '.' : 'Not undone: ' + u.error);
      },
    });
  }

  // ---------------------------------------------------------------- Reject (+ Undo, "Tell {agent} why")
  async function reject(card) {
    if (card.getAttribute('aria-busy') === 'true') { return; }
    const id = card.getAttribute('data-proposal-id');
    const agent = card.getAttribute('data-agent') || 'the agent';
    const noun = card.getAttribute('data-type-noun') || 'proposal';
    busy(card, true);
    showError(card, '');
    const r = await api('/api/reject-proposal.php', { method: 'POST', json: { id: Number(id) } });
    busy(card, false);
    if (!r.ok) {
      if (r.status === 409) { await refreshCard(card); return; }
      showError(card, r.error);
      return;
    }
    const placeholder = document.createComment('proposal-' + id);
    card.parentNode.insertBefore(placeholder, card);
    collapse(card);
    toast('Rejected ' + agent + '’s ' + noun + '.', {
      note: {
        label: 'Tell ' + agent + ' why',
        submit: async (text) => {
          const n = await pagePost({ action: 'note', id, review_note: text });
          toast(n.ok ? 'Sent to ' + agent + '.' : 'Not sent: ' + n.error);
        },
      },
      undo: async () => {
        const u = await pagePost({ action: 'undo_reject', id });
        if (!u.ok || !u.data.html) { toast('Not undone: ' + u.error); placeholder.remove(); return; }
        const tpl = document.createElement('template');
        tpl.innerHTML = u.data.html.trim();
        const fresh = tpl.content.firstElementChild;
        if (placeholder.parentNode && fresh) { placeholder.replaceWith(fresh); wire(fresh); fresh.focus(); } else { placeholder.remove(); }
        refreshCount();
      },
    });
  }
  async function pagePost(fields) {
    const body = new URLSearchParams(fields);
    body.append('csrf_token', csrfToken());
    let res;
    try {
      res = await fetch('/admin/proposals.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken() }, body });
    } catch (e) { return { ok: false, error: 'Network error. Check your connection.', data: null }; }
    let data = null;
    try { data = await res.json(); } catch (e) { data = null; }
    return { ok: res.ok && !!data && data.success === true, data, error: (data && data.error) || ('HTTP ' + res.status) };
  }

  // ---------------------------------------------------------------- wiring + keyboard (§14)
  function wire(card) {
    clamp(card);
    card.addEventListener('focusin', () => setContext({ focused_proposal_id: Number(card.getAttribute('data-proposal-id')), doc_id: Number(card.getAttribute('data-doc-id')) }));
  }
  queue.addEventListener('click', (e) => {
    const b = e.target.closest('[data-proposal-action]');
    if (!b) { return; }
    const card = b.closest('article.doc-proposal');
    const what = b.getAttribute('data-proposal-action');
    if (what === 'accept') { e.preventDefault(); accept(card); }
    if (what === 'reject') { e.preventDefault(); reject(card); }
  });
  document.addEventListener('keydown', (e) => {
    if (e.metaKey || e.ctrlKey || e.altKey || e.defaultPrevented || isTyping(document.activeElement) || overlayOpen()) { return; }
    const k = e.key.toLowerCase();
    const all = cards();
    if (!all.length) { return; }
    const current = document.activeElement ? document.activeElement.closest('article.doc-proposal') : null;
    if (k === 'j' || k === 'k') {
      e.preventDefault();
      const i = current ? all.indexOf(current) : -1;
      const next = k === 'j' ? Math.min(all.length - 1, i + 1) : Math.max(0, i < 0 ? 0 : i - 1);
      all[next].focus();
      all[next].scrollIntoView({ block: 'nearest' });
      return;
    }
    if (!current) { return; }
    if (k === 'a') { e.preventDefault(); accept(current); }
    else if (k === 'r') { e.preventDefault(); reject(current); }
    else if (k === 'e') {
      const link = $('[data-proposal-action="edit"]', current);
      if (link) { e.preventDefault(); window.location.href = link.href; }
    }
  });
  cards().forEach(wire);
}
