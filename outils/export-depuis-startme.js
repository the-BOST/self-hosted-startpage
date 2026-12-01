/*
 * Export d'une page start.me vers Self-hosted Startpage.
 *
 * Mode d'emploi :
 *   1. Ouvrir sa page start.me (connecté), DÉPLIER les widgets et dossiers repliés.
 *   2. Ouvrir la console du navigateur (F12 → onglet « Console »).
 *      Chrome peut demander de taper d'abord « allow pasting » (ou « autoriser le collage »).
 *   3. Coller tout ce fichier, appuyer sur Entrée.
 *   4. Un fichier « startme-<page>.json » est téléchargé : dans Self-hosted Startpage,
 *      Edit → roue dentée → « Importer un JSON… » (mode « Ajouter les pages »).
 *
 * Le script ne fait que LIRE la page affichée : il ne modifie rien sur start.me.
 * Refaire l'opération sur chaque page start.me à récupérer.
 */
(async () => {
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

  // 1. start.me charge les widgets au fil du défilement : on descend jusqu'en bas
  let lastHeight = -1;
  for (let i = 0; i < 40 && document.documentElement.scrollHeight !== lastHeight; i++) {
    lastHeight = document.documentElement.scrollHeight;
    window.scrollTo(0, lastHeight);
    await sleep(700);
  }
  window.scrollTo(0, 0);
  await sleep(300);

  // Couleur CSS → #rrggbb (null si transparente ou trop claire/neutre pour un en-tête)
  const toHex = (css) => {
    const m = String(css).match(/[\d.]+/g);
    if (!m || m.length < 3 || (m[3] !== undefined && Number(m[3]) < 0.5)) return null;
    const [r, g, b] = m.slice(0, 3).map(Number);
    const lum = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
    const sat = Math.max(r, g, b) - Math.min(r, g, b);
    if (lum > 0.85 || (sat < 12 && lum > 0.15)) return null;
    return '#' + [r, g, b].map((x) => Math.round(x).toString(16).padStart(2, '0')).join('');
  };
  const text = (el) => (el?.textContent || '').replace(/\s+/g, ' ').trim();

  // 2. Widgets visibles (pas les widgets imbriqués)
  const nodes = [...document.querySelectorAll('.widget')]
    .filter((w) => !w.parentElement.closest('.widget'))
    .filter((w) => w.getBoundingClientRect().width > 0);

  const found = [];
  const skipped = [];
  const collapsed = [];
  for (const w of nodes) {
    const rect = w.getBoundingClientRect();
    const title = text(w.querySelector('.widget-header__title, .widget-header__text, .widget-header__label')) || 'Favoris';
    if (w.querySelector('.widget-header_collapsed, .bookmark-folder--collapsed, .bookmark-widget__folder_collapsed')) collapsed.push(title);

    let color = null;
    for (let el = w.querySelector('.widget-header, .widget__header'); el && !color; el = el === w ? null : el.parentElement) {
      color = toHex(getComputedStyle(el).backgroundColor);
    }

    if (!w.querySelector('.bookmark-widget, .bookmark-item')) {
      skipped.push(title);
      continue;
    }

    // Liens, regroupés par dossier
    const groups = new Map([['', []]]);
    const seen = new Set();
    for (const a of w.querySelectorAll('a.bookmark-item__link, .bookmark-item a[href]')) {
      if (seen.has(a) || !/^https?:/i.test(a.href)) continue;
      seen.add(a);
      const folder = text(a.closest('.bookmark-folder')?.querySelector('.bookmark-folder__name, .bookmark-folder__title'));
      const linkTitle = text(a.querySelector('.bookmark-item__title')) || a.title || text(a) || a.hostname;
      if (!groups.has(folder)) groups.set(folder, []);
      groups.get(folder).push({ title: linkTitle, url: a.href });
    }
    const grid = !!w.querySelector('[class*="grid"], [class*="tiles"], [class*="icons-view"]');
    for (const [folder, links] of groups) {
      if (!links.length && folder) continue;
      found.push({
        left: rect.left, top: rect.top + (folder ? 0.01 * found.length : 0),
        widget: {
          type: 'bookmarks',
          title: folder ? `${title} › ${folder}` : title,
          color,
          collapsed: false,
          settings: { display: grid ? 'grid' : 'list' },
          links,
        },
      });
    }
  }

  if (!found.length) {
    console.error('Aucun widget de favoris trouvé. La page est-elle bien affichée et connectée ?');
    return;
  }

  // 3. Colonnes : on regroupe les widgets par position horizontale
  const lefts = [];
  for (const l of found.map((f) => f.left).sort((a, b) => a - b)) {
    if (!lefts.length || l - lefts[lefts.length - 1] > 40) lefts.push(l);
  }
  const columns = Math.min(6, lefts.length);
  const colOf = (left) => Math.min(columns - 1, lefts.findIndex((l, i) => left < (lefts[i + 1] ?? Infinity) - 20));
  const byCol = Array.from({ length: columns }, () => []);
  found.forEach((f) => byCol[Math.max(0, colOf(f.left))].push(f));
  const widgets = [];
  byCol.forEach((list, col) => list
    .sort((a, b) => a.top - b.top)
    .forEach((f, position) => widgets.push({ ...f.widget, col, position })));

  // 4. Fond d'écran et thème
  let bgUrl = null;
  for (const el of document.querySelectorAll('body, body *')) {
    const m = getComputedStyle(el).backgroundImage.match(/url\("?(https?:[^")]+)"?\)/);
    if (m && /backgrounds?\//.test(m[1])) { bgUrl = m[1]; break; }
  }
  let dark = true;
  try { dark = !!JSON.parse(localStorage.getItem('session') || 'null')?.user?.dark; } catch { /* défaut */ }

  const pageTitle = document.title.replace(/\s*-\s*Start\.me\s*$/i, '') || 'start.me';
  const data = {
    format: 'startme-local',
    version: 1,
    exported_at: new Date().toISOString(),
    settings: {},
    pages: [{
      title: pageTitle,
      columns,
      theme: dark ? 'dark' : 'light',
      bg_type: 'color',
      bg_value: '#2b3a4a',
      bg_size: 'cover',
      bg_dim: 20,
      widget_opacity: 80,
      widget_blur: 10,
      widgets,
    }],
    backgrounds: {},
  };

  const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
  const a = Object.assign(document.createElement('a'), {
    href: URL.createObjectURL(blob),
    download: `startme-${pageTitle.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.json`,
  });
  document.body.append(a);
  a.click();
  a.remove();

  const nLinks = widgets.reduce((n, w) => n + w.links.length, 0);
  console.log(`✓ ${widgets.length} widget(s), ${nLinks} lien(s), ${columns} colonne(s) exportés.`);
  if (collapsed.length) console.warn('Widgets ou dossiers repliés (leurs liens peuvent manquer, dépliez-les puis relancez) :', collapsed);
  if (skipped.length) console.warn('Widgets non exportés (pas des favoris) :', skipped);
  if (bgUrl) console.log('Image de fond à coller dans Réglages → Fond d\'écran → Image (URL) :\n' + bgUrl);
})();
