/* Lecture des EPUB et des fichiers Markdown dans le navigateur.
   Le contenu est nettoyé (DOMPurify) avant affichage : les livres sont partagés entre comptes.
   Dépend de JSZip, marked et DOMPurify (assets/vendor). */
window.Ebook = (() => {
  const XLINK = 'http://www.w3.org/1999/xlink';

  // chemin relatif -> chemin dans l'archive
  function resolve(base, rel) {
    if (!rel) return '';
    if (/^[a-z][a-z0-9+.-]*:/i.test(rel)) return rel;
    const [p, frag] = rel.split('#');
    const parts = p.startsWith('/') ? [] : base.split('/').slice(0, -1);
    for (const seg of p.split('/')) {
      if (seg === '..') parts.pop(); else if (seg && seg !== '.') { try { parts.push(decodeURIComponent(seg)); } catch (e) { parts.push(seg); } }
    }
    const out = p ? parts.join('/') : base;
    return frag !== undefined ? out + '#' + frag : out;
  }
  const byLocal = (root, name) => [...root.getElementsByTagName('*')].filter(e => e.localName === name);
  const parseXml = s => new DOMParser().parseFromString(s, 'application/xml');
  function parseXhtml(s) {
    let d = new DOMParser().parseFromString(s, 'application/xhtml+xml');
    if (d.getElementsByTagName('parsererror').length) d = new DOMParser().parseFromString(s, 'text/html');
    return d;
  }

  /* ---------- EPUB ---------- */
  async function openEpub(buf) {
    if (!window.JSZip) throw new Error('JSZip manquant');
    const zip = await JSZip.loadAsync(buf);
    const names = Object.keys(zip.files);
    const file = p => zip.file(p) || zip.file(names.find(k => k.toLowerCase() === String(p).toLowerCase()) || '\u0000');
    const text = async p => { const f = file(p); if (!f) throw new Error('fichier absent de l’EPUB : ' + p); return f.async('string'); };

    const container = parseXml(await text('META-INF/container.xml'));
    const opfPath = byLocal(container, 'rootfile')[0]?.getAttribute('full-path');
    if (!opfPath) throw new Error('EPUB invalide (pas de fichier OPF)');
    const opf = parseXml(await text(opfPath));
    const meta = n => byLocal(opf, n)[0]?.textContent.trim() || '';

    const manifest = {};
    byLocal(opf, 'item').forEach(it => {
      manifest[it.getAttribute('id')] = { id: it.getAttribute('id'), href: resolve(opfPath, it.getAttribute('href')), type: it.getAttribute('media-type') || '', props: it.getAttribute('properties') || '' };
    });
    const spine = byLocal(opf, 'itemref')
      .filter(r => r.getAttribute('linear') !== 'no')
      .map(r => manifest[r.getAttribute('idref')])
      .filter(m => m && /x?html|xml/.test(m.type));

    // couverture
    let cover = Object.values(manifest).find(m => /\bcover-image\b/.test(m.props));
    if (!cover) { const id = byLocal(opf, 'meta').find(m => m.getAttribute('name') === 'cover')?.getAttribute('content'); if (id && manifest[id]) cover = manifest[id]; }
    if (!cover) cover = Object.values(manifest).find(m => /^image\//.test(m.type) && /cover|couv/i.test(m.href));

    // table des matières (EPUB 3 : nav ; EPUB 2 : NCX)
    const toc = [];
    const nav = Object.values(manifest).find(m => /\bnav\b/.test(m.props));
    try {
      if (nav) {
        const d = parseXhtml(await text(nav.href));
        const navs = byLocal(d, 'nav');
        const el = navs.find(n => /toc/.test(n.getAttribute('epub:type') || n.getAttributeNS('http://www.idpf.org/2007/ops', 'type') || '')) || navs[0];
        const walk = (ol, lvl) => byLocal(ol, 'li').filter(li => li.parentNode === ol).forEach(li => {
          const a = [...li.children].find(c => c.localName === 'a' || c.localName === 'span');
          if (a && a.getAttribute('href')) toc.push({ title: a.textContent.replace(/\s+/g, ' ').trim(), href: resolve(nav.href, a.getAttribute('href')), level: lvl });
          const sub = [...li.children].find(c => c.localName === 'ol' || c.localName === 'ul');
          if (sub) walk(sub, lvl + 1);
        });
        const top = el && [...el.getElementsByTagName('*')].find(c => c.localName === 'ol' || c.localName === 'ul');
        if (top) walk(top, 0);
      }
      if (!toc.length) {
        const ncx = Object.values(manifest).find(m => /dtbncx/.test(m.type));
        if (ncx) {
          const d = parseXml(await text(ncx.href));
          const walk = (parent, lvl) => [...parent.children].filter(c => c.localName === 'navPoint').forEach(np => {
            const label = byLocal(np, 'text')[0]?.textContent.trim();
            const src = byLocal(np, 'content')[0]?.getAttribute('src');
            if (label && src) toc.push({ title: label.replace(/\s+/g, ' '), href: resolve(ncx.href, src), level: lvl });
            walk(np, lvl + 1);
          });
          const map = byLocal(d, 'navMap')[0]; if (map) walk(map, 0);
        }
      }
    } catch (e) { /* sommaire illisible : on se rabattra sur les titres du texte */ }

    return {
      title: meta('title'),
      author: byLocal(opf, 'creator').map(e => e.textContent.trim()).filter(Boolean).join(', '),
      lang: meta('language'), spine, toc, cover, manifest, file, text,
      description: (() => { const d = meta('description'); if (!d) return ''; const x = document.createElement('div'); x.innerHTML = DOMPurify.sanitize(d); return x.textContent.replace(/\s+/g, ' ').trim(); })()
    };
  }

  async function blobUrl(book, path, cache) {
    if (cache && cache.has(path)) return cache.get(path);
    const f = book.file(path); if (!f) return '';
    const type = Object.values(book.manifest || {}).find(m => m.href === path)?.type || (/\.png$/i.test(path) ? 'image/png' : /\.gif$/i.test(path) ? 'image/gif' : /\.svg$/i.test(path) ? 'image/svg+xml' : /\.webp$/i.test(path) ? 'image/webp' : 'image/jpeg');
    const url = URL.createObjectURL(new Blob([await f.async('arraybuffer')], { type }));
    cache && cache.set(path, url);
    return url;
  }

  // couverture en JPEG (data URL), pour la bibliothèque
  async function coverJpeg(book, width = 320) {
    let src = '';
    if (book.cover) src = await blobUrl(book, book.cover.href);
    if (!src) return '';
    try {
      const img = new Image(); img.src = src; await img.decode();
      const c = document.createElement('canvas'); c.width = width; c.height = Math.round(width * img.naturalHeight / img.naturalWidth) || Math.round(width * 1.5);
      const ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); ctx.drawImage(img, 0, 0, c.width, c.height);
      return c.toDataURL('image/jpeg', 0.82);
    } catch (e) { return ''; } finally { URL.revokeObjectURL(src); }
  }

  /* ---------- nettoyage et découpage en blocs ---------- */
  const ALLOWED_TAGS = ['p', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav', 'span', 'a', 'em', 'strong', 'i', 'b', 'u', 's', 'sub', 'sup', 'small', 'big', 'br', 'hr',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 'kbd', 'samp', 'var', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
    'figure', 'figcaption', 'img', 'abbr', 'cite', 'q', 'mark', 'ruby', 'rt', 'rp', 'del', 'ins', 'center', 'input'];
  const ALLOWED_ATTR = ['href', 'src', 'alt', 'title', 'id', 'colspan', 'rowspan', 'lang', 'start', 'type', 'checked', 'disabled'];
  const BLOCK = new Set(['P', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'BLOCKQUOTE', 'PRE', 'UL', 'OL', 'DL', 'TABLE', 'FIGURE', 'HR', 'IMG', 'CENTER']);
  const CONTAINER = new Set(['DIV', 'SECTION', 'ARTICLE', 'MAIN', 'HEADER', 'FOOTER', 'ASIDE', 'NAV', 'BODY', 'SPAN']);
  const hasBlock = el => [...el.querySelectorAll('*')].some(c => BLOCK.has(c.tagName) || (c.tagName === 'DIV' && c.textContent.trim()));

  function sanitize(html) {
    return DOMPurify.sanitize(html, {
      ALLOWED_TAGS, ALLOWED_ATTR, ALLOW_DATA_ATTR: false, RETURN_DOM_FRAGMENT: true,
      ALLOWED_URI_REGEXP: /^(?:(?:https?|mailto):|[^a-z]|[a-z+.-]+(?:[^a-z+.\-:]|$))/i
    });
  }

  /* Transforme un fragment nettoyé en blocs : { type:'html', html, text, page, anchors, head } */
  async function toBlocks(frag, ctx) {
    const { path, page, book, cache } = ctx;
    // images
    for (const img of [...frag.querySelectorAll('img')]) {
      const src = img.getAttribute('src') || '';
      let url = '';
      if (/^(https?:|data:image\/)/i.test(src)) url = src;
      else if (book && src) url = await blobUrl(book, resolve(path, src).split('#')[0], cache);
      if (!url) { img.remove(); continue; }
      img.setAttribute('src', url);
      if (url.startsWith('blob:')) {
        // dimensions connues d'avance : la reprise de lecture ne bouge pas quand les images s'affichent
        try { const im = new Image(); im.src = url; await im.decode(); img.setAttribute('width', im.naturalWidth); img.setAttribute('height', im.naturalHeight); } catch (e) {}
      } else img.setAttribute('loading', 'lazy');
      if (!img.hasAttribute('alt')) img.setAttribute('alt', '');
    }
    // liens et ancres
    frag.querySelectorAll('a[href]').forEach(a => {
      const h = a.getAttribute('href');
      if (/^(https?:|mailto:)/i.test(h)) { a.target = '_blank'; a.rel = 'noopener noreferrer'; }
      else { a.dataset.href = h.startsWith('#') ? path + h : resolve(path, h); a.setAttribute('href', '#'); }
    });
    frag.querySelectorAll('[id]').forEach(el => { el.dataset.anchor = path + '#' + el.id; el.removeAttribute('id'); });
    frag.querySelectorAll('input:not([type=checkbox])').forEach(el => el.remove());
    frag.querySelectorAll('input').forEach(el => el.setAttribute('disabled', ''));

    const out = [];
    let pending = [];   // ancres portées par des éléments vides : rattachées au bloc suivant
    const push = el => {
      if (el.tagName !== 'IMG' && el.tagName !== 'HR' && !el.textContent.trim() && !el.querySelector('img')) {
        pending.push(...[el.dataset.anchor, ...[...el.querySelectorAll('[data-anchor]')].map(x => x.dataset.anchor)].filter(Boolean));
        return;
      }
      if (CONTAINER.has(el.tagName) || el.tagName === 'CENTER') { // bloc sans sous-blocs : devient un paragraphe
        const p = document.createElement('p'); while (el.firstChild) p.appendChild(el.firstChild);
        if (el.dataset.anchor) p.dataset.anchor = el.dataset.anchor;
        el = p;
      }
      if (el.tagName === 'IMG') { const f = document.createElement('figure'); f.appendChild(el); el = f; }
      const anchors = [...pending, el.dataset.anchor, ...[...el.querySelectorAll('[data-anchor]')].map(x => x.dataset.anchor)].filter(Boolean);
      pending = [];
      out.push({ type: 'html', html: el.outerHTML, text: el.textContent.replace(/\s+/g, ' ').trim(), page, anchors, head: /^H[1-3]$/.test(el.tagName) ? +el.tagName[1] : 0 });
    };
    const collect = parent => {
      let inline = null;
      const flush = () => { if (inline) { push(inline); inline = null; } };
      for (const n of [...parent.childNodes]) {
        if (n.nodeType === 3) { if (n.textContent.trim()) { inline ||= document.createElement('p'); inline.appendChild(n); } continue; }
        if (n.nodeType !== 1) continue;
        if (CONTAINER.has(n.tagName) && hasBlock(n)) {
          flush();
          if (n.dataset.anchor) { const mark = document.createElement('span'); mark.dataset.anchor = n.dataset.anchor; n.prepend(mark); }
          collect(n);
        } else if (BLOCK.has(n.tagName) || CONTAINER.has(n.tagName)) { flush(); push(n); }
        else { inline ||= document.createElement('p'); inline.appendChild(n); }
      }
      flush();
    };
    collect(frag);
    if (pending.length && out.length) out[out.length - 1].anchors.push(...pending);
    // une ancre de début de chapitre sur le premier bloc
    if (out.length) out[0].anchors.unshift(path);
    return out;
  }

  // blocs de tout le livre EPUB
  async function epubBlocks(book, onProgress) {
    const blocks = [], cache = new Map();
    for (let i = 0; i < book.spine.length; i++) {
      const item = book.spine[i];
      let raw; try { raw = await book.text(item.href); } catch (e) { continue; }
      const d = parseXhtml(raw);
      const body = d.body || d.getElementsByTagNameNS('*', 'body')[0];
      if (!body) continue;
      // couvertures en SVG (<svg><image xlink:href>) -> <img>
      byLocal(body, 'svg').forEach(svg => {
        const im = byLocal(svg, 'image')[0];
        const href = im && (im.getAttributeNS(XLINK, 'href') || im.getAttribute('xlink:href') || im.getAttribute('href'));
        if (href) { const img = d.createElementNS('http://www.w3.org/1999/xhtml', 'img'); img.setAttribute('src', href); svg.replaceWith(img); } else svg.remove();
      });
      const frag = sanitize(body.innerHTML);
      const bl = await toBlocks(frag, { path: item.href, page: i, book, cache });
      if (!bl.length) blocks.push({ type: 'html', html: '<p class="nt"></p>', text: '', page: i, anchors: [item.href], head: 0 });
      else blocks.push(...bl);
      if (onProgress && (i % 5 === 0)) { onProgress(i + 1, book.spine.length); await new Promise(r => setTimeout(r)); }
    }
    return { blocks, urls: cache };
  }

  /* ---------- Markdown ---------- */
  function parseMarkdown(src) {
    let body = src.replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
    let title = '', author = '';
    const fm = body.match(/^---\n([\s\S]*?)\n(?:---|\.\.\.)\n/);
    if (fm) {
      body = body.slice(fm[0].length);
      for (const line of fm[1].split('\n')) {
        const m = line.match(/^(title|titre|author|auteur)\s*:\s*["']?(.*?)["']?\s*$/i);
        if (m) /^t/i.test(m[1]) ? (title = m[2]) : (author = m[2]);
      }
    }
    if (!title) title = (body.match(/^#\s+(.+?)\s*#*\s*$/m) || [])[1] || '';
    return { title: title.trim(), author: author.trim(), body };
  }
  async function markdownBlocks(src) {
    const { body } = parseMarkdown(src);
    const html = marked.parse(body, { gfm: true, breaks: false });
    const blocks = await toBlocks(sanitize(html), { path: 'md', page: 0 });
    // « page » = numéro de section (titres de niveau 1 et 2), pour le repérage
    let sec = 0; blocks.forEach((b, i) => { if (b.head && b.head <= 2 && i > 0) sec++; b.page = sec; });
    return { blocks, sections: sec + 1 };
  }

  return { openEpub, coverJpeg, epubBlocks, parseMarkdown, markdownBlocks, resolve };
})();
