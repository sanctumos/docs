/* Sanctum Docs - Agents (VISUAL-SPEC §8, L9).
 * The sentence under the level control restates the selected level verbatim. Choosing `Full control` the first time
 * for an agent opens the shared confirm modal (#doc-confirm-modal) with the §8 copy; Cancel puts the previous level
 * back, Confirm keeps it and marks the row's form (confirm_full=1). Saving stays explicit: `Save policy`. */
import { $, $$, bs } from './common.js';

const page = document.getElementById('doc-agents');
if (page) { init(page); }

function init(page) {
  const copy = page.getAttribute('data-full-confirm') || '';
  const modal = document.getElementById('doc-confirm-modal');
  const go = document.getElementById('doc-confirm-go');
  let pending = null; // {row, form, prev}

  function sentence(row) {
    const checked = $('input[name="level"]:checked', row);
    const out = $('[data-policy-sentence]', row);
    if (checked && out) { out.textContent = checked.getAttribute('data-sentence') || ''; }
    if (checked) { row.setAttribute('data-level', checked.value); }
  }

  function askFull(row, form, prev) {
    if (!modal || !bs()) { $('[data-confirm-full]', form).value = '1'; return; }
    pending = { row, form, prev, ok: false };
    document.getElementById('doc-confirm-title').textContent = 'Give Full control?';
    document.getElementById('doc-confirm-text').textContent = copy;
    go.textContent = 'Give Full control';
    bs().Modal.getOrCreateInstance(modal).show();
  }
  if (go) {
    go.addEventListener('click', () => {
      if (!pending) { return; }
      pending.ok = true;
      $('[data-confirm-full]', pending.form).value = '1';
      pending.row.setAttribute('data-ever-full', '1');
      bs().Modal.getOrCreateInstance(modal).hide();
    });
  }
  if (modal) {
    modal.addEventListener('hide.bs.modal', () => {
      if (!pending) { return; }
      const p = pending;
      pending = null;
      document.getElementById('doc-confirm-title').textContent = 'Are you sure?';
      if (go) { go.textContent = 'Confirm'; }
      if (!p.ok) {
        const back = $('input[name="level"][value="' + p.prev + '"]', p.row);
        if (back) { back.checked = true; }
        sentence(p.row);
        const f = $('input[name="level"]:checked', p.row);
        if (f) { f.focus(); }
      }
    });
  }

  $$('article.doc-agent', page).forEach((row) => {
    const form = $('form[data-agent-form]', row);
    let prev = row.getAttribute('data-level') || 'propose';
    $$('input[name="level"]', row).forEach((r) => {
      r.addEventListener('change', () => {
        if (!r.checked) { return; }
        const was = prev;
        prev = r.value;
        sentence(row);
        if (r.value === 'full_manage' && row.getAttribute('data-ever-full') !== '1' && $('[data-confirm-full]', form).value !== '1') {
          askFull(row, form, was);
          // Cancel restores `was`; keep `prev` in sync with what is checked after the modal closes.
          if (modal) { modal.addEventListener('hide.bs.modal', function once() {
            modal.removeEventListener('hide.bs.modal', once);
            const c = $('input[name="level"]:checked', row);
            prev = c ? c.value : was;
          }); }
        }
      });
    });
  });
}
