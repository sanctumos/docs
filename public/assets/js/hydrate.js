/* Sanctum Docs - client hydration for View and Preview (VISUAL-SPEC §5.3 rule 3, §5.5), the admin twin of share.js.
 * - .doc-math / .doc-math-display → KaTeX (vendored). Errors keep the TeX source in --doc-danger (.doc-math-error).
 * - .doc-mermaid → Mermaid (vendored; securityLevel "strict"; theme "neutral" for light skins, "dark" for obsidian,
 *   read from html[data-bs-theme]). Errors render "Diagram error: {message}" plus the source; never a blank box.
 * Vendor files load lazily from /assets/vendor (no CDN) only when a page has something to hydrate.
 * Comments are never hydrated (§7.2): callers pass the article root only. */

export const VENDOR = {
  katexCss: '/assets/vendor/katex/0.19.1/katex.min.css',
  katexJs: '/assets/vendor/katex/0.19.1/katex.min.js',
  mermaidJs: '/assets/vendor/mermaid/13.0.0/mermaid.min.js',
};

const pending = {};
function loadScript(src) {
  if (!pending[src]) {
    pending[src] = new Promise((resolve, reject) => {
      const s = document.createElement('script');
      s.src = src;
      s.async = true;
      s.onload = () => resolve();
      s.onerror = () => reject(new Error('Could not load ' + src));
      document.head.appendChild(s);
    });
  }
  return pending[src];
}

function loadCss(href) {
  if (!document.querySelector('link[href="' + href + '"]')) {
    const l = document.createElement('link');
    l.rel = 'stylesheet';
    l.href = href;
    document.head.appendChild(l);
  }
}

export function mermaidTheme() {
  return document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'neutral';
}

function errorMessage(err) {
  let msg = err && (err.message || err.str || String(err));
  msg = String(msg || 'Unknown error').split('\n')[0];
  return msg.length > 200 ? msg.slice(0, 200) + '…' : msg;
}

async function hydrateMath(root) {
  const els = Array.prototype.filter.call(root.querySelectorAll('.doc-math, .doc-math-display'), (el) => !el.getAttribute('data-rendered'));
  if (!els.length) { return; }
  loadCss(VENDOR.katexCss);
  try { await loadScript(VENDOR.katexJs); } catch (e) { return; } // source stays visible
  const katex = window.katex;
  if (!katex || typeof katex.render !== 'function') { return; }
  els.forEach((el) => {
    const tex = el.textContent || '';
    const display = el.classList.contains('doc-math-display') || el.getAttribute('data-display') === '1';
    try {
      katex.render(tex, el, { displayMode: display, throwOnError: true, output: 'htmlAndMathml', trust: false, strict: 'ignore' });
      el.setAttribute('data-rendered', '1');
    } catch (err) {
      el.textContent = tex;
      el.classList.add('doc-math-error');
      el.setAttribute('title', 'Math error: ' + errorMessage(err));
      el.setAttribute('data-rendered', 'error');
    }
  });
}

function diagramError(box, source, err) {
  box.textContent = '';
  const p = document.createElement('p');
  p.className = 'doc-diagram-error';
  p.textContent = 'Diagram error: ' + errorMessage(err);
  const pre = document.createElement('pre');
  pre.className = 'doc-mermaid-src';
  const code = document.createElement('code');
  code.textContent = source;
  pre.appendChild(code);
  box.appendChild(p);
  box.appendChild(pre);
  box.setAttribute('data-rendered', 'error');
}

let seq = 0;
let initialized = null;
async function hydrateMermaid(root) {
  const boxes = Array.prototype.filter.call(root.querySelectorAll('.doc-mermaid'), (b) => !b.getAttribute('data-rendered'));
  if (!boxes.length) { return; }
  try { await loadScript(VENDOR.mermaidJs); } catch (e) { return; }
  const mermaid = window.mermaid;
  if (!mermaid || typeof mermaid.render !== 'function') { return; }
  const theme = mermaidTheme();
  if (initialized !== theme) {
    try {
      mermaid.initialize({ startOnLoad: false, theme, securityLevel: 'strict' });
      initialized = theme;
    } catch (err) {
      boxes.forEach((box) => diagramError(box, box.textContent || '', err));
      return;
    }
  }
  // One at a time: Mermaid keeps global state while it lays out a diagram.
  for (const box of boxes) {
    if (!box.isConnected) { continue; }
    const source = box.textContent || '';
    const id = 'doc-mermaid-' + (++seq);
    try {
      const result = await mermaid.render(id, source);
      const svg = result && (result.svg || (typeof result === 'string' ? result : ''));
      if (!svg) { throw new Error('Empty diagram'); }
      box.innerHTML = svg; // sanitized SVG from Mermaid (securityLevel "strict")
      box.setAttribute('data-rendered', '1');
    } catch (err) {
      diagramError(box, source, err);
      const stray = document.getElementById(id) || document.getElementById('d' + id);
      if (stray && !box.contains(stray) && stray.parentNode) { stray.parentNode.removeChild(stray); }
    }
  }
}

/** Hydrate math then diagrams inside root; resolves when done (errors never reject). */
export async function hydrate(root) {
  if (!root) { return; }
  try { await hydrateMath(root); } catch (e) { /* keep source */ }
  try { await hydrateMermaid(root); } catch (e) { /* keep source */ }
  root.setAttribute('data-hydrated', '1');
}
