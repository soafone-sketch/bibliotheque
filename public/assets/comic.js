/* Bandes dessinées, au moment de l'ajout : lecture des CBZ, conversion des CBR (RAR) en CBZ.
   Les images ne sont pas recompressées : le CBZ contient exactement les fichiers du CBR. */
window.Comic = (() => {
  const IMG = /\.(jpe?g|png|gif|webp|avif|bmp)$/i, HIDDEN = /(^|\/)(\.|__MACOSX\/)/, MAX_PAGE = 80 * 1048576;
  const isPage = n => IMG.test(n) && !HIDDEN.test(n);
  // tri naturel : page 2 avant page 10. Même règle que comic_sort_key() dans src/comic.php.
  const sortKey = n => n.replace(/[A-Z]/g, c => c.toLowerCase()).replace(/\d+/g, d => d.replace(/^0+/, '').padStart(12, '0'));
  const byKey = (a, b) => { const x = sortKey(a), y = sortKey(b); return x < y ? -1 : x > y ? 1 : 0; };

  /* ---------- écriture d'un ZIP sans compression ---------- */
  const TABLE = Uint32Array.from({ length: 256 }, (_, n) => { for (let k = 0; k < 8; k++) n = n & 1 ? 0xEDB88320 ^ (n >>> 1) : n >>> 1; return n >>> 0; });
  const crc32 = d => { let c = ~0; for (let i = 0; i < d.length; i++) c = TABLE[(c ^ d[i]) & 255] ^ (c >>> 8); return ~c >>> 0; };
  // Entrées triées et date fixe : la même BD donne toujours le même CBZ, ce qui permet de repérer les doublons
  function zipWriter() {
    const files = [], DATE = 0x5821;
    return {
      add(name, data) { files.push({ name, crc: crc32(data), size: data.length, data: new Blob([data]) }); },   // un Blob par page : le navigateur peut le garder hors de la mémoire
      blob() {
        const parts = [], central = []; let offset = 0, len = 0;
        for (const f of files.sort((a, b) => byKey(a.name, b.name))) {
          const nm = new TextEncoder().encode(f.name), h = new DataView(new ArrayBuffer(30)), c = new DataView(new ArrayBuffer(46));
          h.setUint32(0, 0x04034b50, true); h.setUint16(4, 20, true); h.setUint16(6, 0x800, true); h.setUint16(12, DATE, true);
          h.setUint32(14, f.crc, true); h.setUint32(18, f.size, true); h.setUint32(22, f.size, true); h.setUint16(26, nm.length, true);
          c.setUint32(0, 0x02014b50, true); c.setUint16(4, 20, true); c.setUint16(6, 20, true); c.setUint16(8, 0x800, true); c.setUint16(14, DATE, true);
          c.setUint32(16, f.crc, true); c.setUint32(20, f.size, true); c.setUint32(24, f.size, true); c.setUint16(28, nm.length, true); c.setUint32(42, offset, true);
          parts.push(h.buffer, nm, f.data); central.push(c.buffer, nm);
          offset += 30 + nm.length + f.size; len += 46 + nm.length;
        }
        const e = new DataView(new ArrayBuffer(22)), n = files.length;
        e.setUint32(0, 0x06054b50, true); e.setUint16(8, n, true); e.setUint16(10, n, true); e.setUint32(12, len, true); e.setUint32(16, offset, true);
        return new Blob([...parts, ...central, e.buffer], { type: 'application/vnd.comicbook+zip' });
      }
    };
  }

  /* ---------- CBR ---------- */
  let engine = null;   // chargé seulement au premier CBR
  function loadUnrar() {
    return engine ||= (async () => {
      const js = new Promise((ok, ko) => {
        const s = document.createElement('script'); s.src = '/assets/vendor/unrar.min.js';
        s.onload = ok; s.onerror = () => ko(new Error('le module CBR n’a pas pu se charger')); document.head.append(s);
      });
      const [wasm] = await Promise.all([fetch('/assets/vendor/unrar.wasm').then(r => { if (!r.ok) throw new Error('le module CBR n’a pas pu se charger'); return r.arrayBuffer(); }), js]);
      return wasm;
    })().catch(e => { engine = null; throw e; });
  }
  const REASONS = {
    ERAR_MISSING_PASSWORD: 'Cette BD est protégée par un mot de passe', ERAR_BAD_PASSWORD: 'Cette BD est protégée par un mot de passe',
    ERAR_EOPEN: 'Archive en plusieurs parties : réunissez-les d’abord en un seul fichier', ERAR_NO_MEMORY: 'Pas assez de mémoire pour ouvrir cette BD sur cet appareil',
  };
  async function rarToCbz(file, progress) {
    const wasmBinary = await loadUnrar();
    const wanted = h => !h.flags.directory && h.unpSize <= MAX_PAGE && (isPage(h.name.replace(/\\/g, '/')) || /(^|[\\/])ComicInfo\.xml$/i.test(h.name));
    try {
      const x = await Unrar.createExtractorFromData({ wasmBinary, data: await file.arrayBuffer() });
      const list = x.getFileList();
      if (list.arcHeader.flags.volume) throw { reason: 'ERAR_EOPEN' };
      const heads = [...list.fileHeaders].filter(wanted);
      if (heads.some(h => h.flags.encrypted)) throw { reason: 'ERAR_MISSING_PASSWORD' };
      const zip = zipWriter(); let i = 0;
      for (const f of x.extract({ files: wanted }).files) {
        zip.add(f.fileHeader.name.replace(/\\/g, '/'), f.extraction);
        f.extraction = null; delete x.dataFiles[x.getExtractedFileName(f.fileHeader.name)];   // libère la mémoire page après page
        if (++i % 4 === 0) { progress(`Conversion du CBR… ${i} / ${heads.length}`); await new Promise(r => setTimeout(r)); }
      }
      return zip.blob();
    } catch (e) { throw new Error(REASONS[e.reason] || 'CBR illisible : l’archive semble abîmée'); }
  }

  /** Fichier à envoyer au serveur, toujours un CBZ. L'extension ne compte pas : beaucoup de « .cbr » sont en fait des ZIP, et l'inverse. */
  async function prepare(file, progress = () => {}) {
    const b = new Uint8Array(await file.slice(0, 4).arrayBuffer()), magic = String.fromCharCode(...b);
    const name = file.name.replace(/\.cb[rz]$/i, '') + '.cbz';
    if (magic === 'PK\x03\x04') return /\.cbz$/i.test(file.name) ? file : new File([file], name);
    if (magic === 'Rar!') { progress('Conversion du CBR…'); return new File([await rarToCbz(file, progress)], name); }
    throw new Error('Ce fichier n’est pas une archive CBZ ou CBR');
  }

  /** Titre, auteur, résumé (ComicInfo.xml, s'il existe), nombre de pages et couverture d'un CBZ. */
  async function inspect(file) {
    const zip = await JSZip.loadAsync(file), out = { title: '', author: '', desc: '', pages: 0, cover: '' };
    const names = Object.keys(zip.files).filter(n => !zip.files[n].dir);
    const pages = names.filter(isPage).sort(byKey);
    out.pages = pages.length;
    const info = names.find(n => /(^|\/)ComicInfo\.xml$/i.test(n));
    if (info) {
      const x = new DOMParser().parseFromString(await zip.files[info].async('string'), 'application/xml');
      const t = k => (x.querySelector('ComicInfo > ' + k)?.textContent || '').trim();
      out.title = [[t('Series'), t('Number') && 'tome ' + t('Number')].filter(Boolean).join(', '), t('Title')].filter((v, i, a) => v && v !== a[i - 1]).join(' : ');
      if (!t('Series')) out.title = t('Title');
      out.author = t('Writer') || t('Penciller'); out.desc = t('Summary');
    }
    if (pages.length) {
      const url = URL.createObjectURL(await zip.files[pages[0]].async('blob'));
      try {
        const im = new Image(); im.src = url; await im.decode();
        const c = document.createElement('canvas'); c.width = 320; c.height = Math.round(320 * im.naturalHeight / im.naturalWidth);
        const ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); ctx.drawImage(im, 0, 0, c.width, c.height);
        out.cover = c.toDataURL('image/jpeg', 0.82);
      } catch (e) { /* première page illisible : pas de couverture */ } finally { URL.revokeObjectURL(url); }
    }
    return out;
  }
  return { prepare, inspect };
})();
