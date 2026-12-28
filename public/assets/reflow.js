/* Remise en forme du texte d'un PDF (pdf.js getTextContent) en paragraphes.
   Utilisable dans le navigateur et dans Node. */
(function (root) {
  const LIG = { '\uFB00': 'ff', '\uFB01': 'fi', '\uFB02': 'fl', '\uFB03': 'ffi', '\uFB04': 'ffl', '\uFB05': 'st', '\uFB06': 'st' };
  const clean = s => s.replace(/[\uFB00-\uFB06]/g, c => LIG[c]).replace(/\u00AD/g, '').replace(/[\u0000-\u0008\u000B-\u001F]/g, '');

  // 1. Items -> lignes, pour une page
  function pageLines(tc, vp) {
    const lines = [];
    let cur = null;
    const push = () => { if (cur && cur.t.trim()) { cur.t = cur.t.replace(/\s*\.{4,}\s*/g, ' … ').replace(/\s+/g, ' ').trim(); lines.push(cur); } cur = null; };
    for (const it of tc.items) {
      if (it.str === undefined) continue;
      const tr = it.transform;
      const size = Math.hypot(tr[2], tr[3]) || Math.abs(tr[3]) || 10;
      const x = tr[4], y = tr[5], w = it.width || 0;
      const str = clean(it.str);
      if (cur) {
        const dy = Math.abs(y - cur.y), ref = Math.max(size, cur.s);
        if (dy > ref * 0.6 || (str.trim() && x < cur.x2 - ref * 3)) push();
      }
      if (str.trim()) {
        if (!cur) cur = { t: '', x, y, x2: x, s: size, n: 0 };
        const gap = x - cur.x2;
        if (cur.t && gap > size * 2.5) cur.tab = true;               // colonnes de sommaire, tableaux
        if (cur.t && gap > size * 0.15 && !/\s$/.test(cur.t) && !/^\s/.test(str)) cur.t += ' ';
        cur.t += str;
        cur.x2 = Math.max(cur.x2, x + w);
        // taille dominante de la ligne = celle qui porte le plus de caractères
        const n = str.trim().length;
        if (n > cur.n) { cur.s = size; cur.y = y; cur.n = n; }
      } else if (cur && str.length) {
        cur.t += ' ';
      }
      if (it.hasEOL) push();
    }
    push();
    return { w: vp.width, h: vp.height, lines };
  }

  const median = a => { if (!a.length) return 0; const s = [...a].sort((p, q) => p - q); return s[Math.floor(s.length / 2)]; };
  const mode = (a, step) => {
    const m = new Map(); let best = null, bc = 0;
    for (const [v, wt] of a) { const k = Math.round(v / step) * step; const c = (m.get(k) || 0) + wt; m.set(k, c); if (c > bc) { bc = c; best = k; } }
    return best;
  };

  const END = /[.!?…:;»"”)\]]$/;
  const PAGE_NUM = /^[\s\-–—_.|]*(page\s*)?\d{1,4}([\s\/]+\d{1,4})?[\s\-–—_.|]*$/i;
  const KEEP_HYPHEN = /^(t-)?(il|ils|elle|elles|on|je|tu|nous|vous|ce|là|ci|même|mêmes|moi|toi|lui|leur|y|en|midi|être|uns|unes|dessus|dessous|dedans|dehors|delà)(?![a-zà-ÿ])/i;
  const W = /[A-Za-zÀ-ÖØ-öø-ÿ]+/g;
  let lex = null; // mots rencontrés dans le livre, pour trancher les césures

  function joinText(a, b) {
    if (/[A-Za-zÀ-ÖØ-öø-ÿ]-$/.test(a) && /^[a-zà-öø-ÿ]/.test(b)) {
      const w1 = (a.slice(0, -1).match(/[A-Za-zÀ-ÖØ-öø-ÿ]+$/) || [''])[0].toLowerCase();
      const w2 = (b.match(/^[a-zà-öø-ÿ]+/) || [''])[0];
      if (lex && lex.has(w1 + '-' + w2)) return a + b;
      if (lex && lex.has(w1 + w2)) return a.slice(0, -1) + b;
      if (!KEEP_HYPHEN.test(b)) return a.slice(0, -1) + b;
    }
    if (/-$/.test(a) && /^[A-Za-zÀ-ÖØ-öø-ÿ]/.test(b)) return a + b;
    return a + ' ' + b;
  }

  // 2. Pages -> blocs (titres et paragraphes)
  function buildBlocks(pages) {
    const all = pages.flatMap(p => p.lines);
    if (!all.length) return pages.map((p, i) => p.img ? { type: 'fig', text: '', page: i } : null).filter(Boolean);
    lex = new Set();
    all.forEach(l => {
      const t = l.t.replace(/-$/, '');
      for (const m of t.toLowerCase().matchAll(/[a-zà-öø-ÿ]+(?:-[a-zà-öø-ÿ]+)*/g)) {
        lex.add(m[0]); if (m[0].includes('-')) m[0].split('-').reduce((x, y) => (lex.add(x + '-' + y), y));
      }
    });
    const body = mode(all.map(l => [l.s, l.t.length]), 0.5) || 10;

    // en-têtes / pieds de page répétés
    const band = (p, l) => l.y > p.h * 0.9 || l.y < p.h * 0.1;
    const key = t => t.toLowerCase().replace(/\d+/g, '#').replace(/\s+/g, ' ').trim();
    const counts = new Map();
    pages.forEach(p => {
      const seen = new Set();
      p.lines.forEach(l => { if (band(p, l)) { const k = key(l.t); if (!seen.has(k)) { seen.add(k); counts.set(k, (counts.get(k) || 0) + 1); } } });
    });
    const rep = Math.max(3, pages.length * 0.25);

    pages.forEach(p => {
      p.lines = p.lines.filter(l => {
        if (l.s < body * 0.45) return false;                       // texte minuscule / invisible
        if (l.s < body * 0.85 && /^[\d*†‡]{1,3}$/.test(l.t)) return false; // appels de note isolés
        if (band(p, l) && PAGE_NUM.test(l.t) && l.s <= body * 1.1) return false;
        if (band(p, l) && counts.get(key(l.t)) >= rep && l.t.length < 90) return false;
        return true;
      });
    });

    // interligne typique et marges
    const gaps = [];
    pages.forEach(p => {
      for (let i = 1; i < p.lines.length; i++) {
        const a = p.lines[i - 1], b = p.lines[i];
        const dy = a.y - b.y;
        if (dy > 0 && Math.abs(a.s - body) < 0.6 && Math.abs(b.s - body) < 0.6 && dy < body * 3) gaps.push(dy);
      }
    });
    const L = median(gaps) || body * 1.25;

    const blocks = [];
    let cur = null, prev = null;
    const close = () => { if (cur) { cur.text = cur.text.replace(/\s+/g, ' ').trim(); if (cur.text) blocks.push(cur); } cur = null; };

    pages.forEach((p, pi) => {
      const bl = p.lines.filter(l => Math.abs(l.s - body) < body * 0.12);
      const left = bl.length ? mode(bl.map(l => [l.x, 1]), 2) : 0;
      const right = bl.length ? median(bl.map(l => l.x2).sort((a, b) => b - a).slice(0, Math.max(1, Math.ceil(bl.length * 0.3)))) : p.w;
      p.left = left; p.right = right;
      if (!p.lines.length) { close(); prev = null; if (p.img) blocks.push({ type: 'fig', text: '', page: pi }); return; }

      p.lines.forEach((l, li) => {
        const big = l.s > body * 1.15;
        let brk = true;
        if (cur && prev) {
          const sameSize = Math.abs(l.s - prev.s) <= body * 0.15;
          const indented = l.x > left + body * 0.7 && l.x < left + body * 8;
          const newIndent = l.x > prev.x + body * 0.7 && l.x < left + body * 8;
          if (li === 0) {
            // changement de page : on continue le paragraphe si rien ne s'y oppose
            const pp = pages[pi - 1];
            const prevFull = pp && prev.x2 >= (pp.right || p.w) - body * 2.5;
            const ppr = (pp && pp.right) || p.w, ppl = (pp && pp.left) || 0;
            const prevVeryShort = prev.x2 < ppr - (ppr - ppl) * 0.4;
            brk = !(cur.type === 'p' && sameSize && !indented && !prev.tab && !l.tab
              && (prevFull || (!END.test(prev.t) && !prevVeryShort)));
          } else {
            const dy = prev.y - l.y;
            const Ls = L * Math.max(1, l.s / body);       // les titres ont un interligne plus grand
            const prevShort = prev.x2 < right - body * 2.5;
            brk = !sameSize || prev.tab || l.tab
              || dy > Ls * 1.4
              || (dy < -L * 0.5 && END.test(prev.t))
              || (newIndent && (END.test(prev.t) || prevShort))
              || (prevShort && (END.test(prev.t) || /^[A-ZÀ-ÖØ-Þ«"“—–-]/.test(l.t)))
              || (cur.type === 'h' && !big);
          }
        }
        if (brk) {
          close();
          cur = { type: big ? 'h' : l.s < body * 0.88 ? 'note' : 'p', text: l.t, page: pi, s: l.s };
          if (l.tab) cur.tab = 1;
        } else {
          cur.text = joinText(cur.text, l.t);
        }
        prev = l;
      });
    });
    close();

    // niveaux de titre, et titres courts isolés en capitales / chiffres romains
    blocks.forEach(b => {
      if (b.type === 'fig') return;
      if (b.type === 'h') { b.level = b.s > body * 1.6 ? 1 : 2; if (b.text.length > 160) b.type = 'p'; }
      else if (b.text.length < 60 && (/^[IVXLC]+\.?$/.test(b.text) || (b.text === b.text.toUpperCase() && /[A-ZÀ-Þ]{3}/.test(b.text)))) { b.type = 'h'; b.level = 2; }
      delete b.s;
    });
    return blocks;
  }

  root.Reflow = { pageLines, buildBlocks, version: 4 };
})(typeof window !== 'undefined' ? window : globalThis);
