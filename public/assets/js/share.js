/* Sanctum Docs - public share page hydration (VISUAL-SPEC §5.5, §11.2).
 * - .doc-math / .doc-math-display -> KaTeX (vendored). Errors leave the TeX source, marked .doc-math-error.
 * - .doc-mermaid -> Mermaid (vendored; theme "neutral", securityLevel "strict"). Errors show
 *   "Diagram error: {message}" above the monospace source, never a blank box.
 * The server already emits readable source for both, so the page stays usable if this file (or a vendor
 * library) fails to load. No inline scripts, no network access beyond same-origin assets. */
(function () {
  'use strict';

  function each(selector, fn) {
    Array.prototype.forEach.call(document.querySelectorAll(selector), fn);
  }

  function errorMessage(err) {
    var msg = err && (err.message || err.str || String(err));
    msg = String(msg || 'Unknown error').split('\n')[0];
    return msg.length > 200 ? msg.slice(0, 200) + '…' : msg;
  }

  function hydrateMath() {
    var katex = window.katex;
    each('.share-prose .doc-math, .share-prose .doc-math-display', function (el) {
      if (el.getAttribute('data-rendered')) {
        return;
      }
      var tex = el.textContent || '';
      var display = el.classList.contains('doc-math-display') || el.getAttribute('data-display') === '1';
      if (!katex || typeof katex.render !== 'function') {
        return; // source stays visible
      }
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
    var p = document.createElement('p');
    p.className = 'doc-diagram-error';
    p.textContent = 'Diagram error: ' + errorMessage(err);
    var pre = document.createElement('pre');
    pre.className = 'doc-mermaid-src';
    var code = document.createElement('code');
    code.textContent = source;
    pre.appendChild(code);
    box.appendChild(p);
    box.appendChild(pre);
    box.setAttribute('data-rendered', 'error');
  }

  function hydrateMermaid() {
    var boxes = document.querySelectorAll('.share-prose .doc-mermaid');
    if (!boxes.length) {
      return;
    }
    var mermaid = window.mermaid;
    if (!mermaid || typeof mermaid.render !== 'function') {
      return; // source stays visible
    }
    try {
      mermaid.initialize({ startOnLoad: false, theme: 'neutral', securityLevel: 'strict' });
    } catch (err) {
      Array.prototype.forEach.call(boxes, function (box) {
        diagramError(box, box.textContent || '', err);
      });
      return;
    }
    var seq = 0;
    // Render one at a time: Mermaid keeps global state while it lays out a diagram.
    return Array.prototype.reduce.call(boxes, function (chain, box) {
      return chain.then(function () {
        var source = box.textContent || '';
        var id = 'share-mermaid-' + (++seq);
        return Promise.resolve()
          .then(function () { return mermaid.render(id, source); })
          .then(function (result) {
            var svg = result && (result.svg || (typeof result === 'string' ? result : ''));
            if (!svg) {
              throw new Error('Empty diagram');
            }
            box.innerHTML = svg; // produced by Mermaid with securityLevel "strict" (sanitized SVG)
            box.setAttribute('data-rendered', '1');
          })
          .catch(function (err) {
            diagramError(box, source, err);
            var stray = document.getElementById(id) || document.getElementById('d' + id);
            if (stray && !box.contains(stray)) {
              stray.parentNode.removeChild(stray);
            }
          });
      });
    }, Promise.resolve());
  }

  function init() {
    try {
      hydrateMath();
    } catch (e) { /* keep source */ }
    var done = function () { document.documentElement.setAttribute('data-share-hydrated', '1'); };
    try {
      Promise.resolve(hydrateMermaid()).then(done, done);
    } catch (e) {
      done(); // keep source
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
