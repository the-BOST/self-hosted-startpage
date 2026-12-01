/**
 * Panneau latéral de réglages : page active, réglages généraux, import/export.
 * Les curseurs s'appliquent en direct puis sont enregistrés automatiquement.
 */
import { el, icon, iconButton, toast, confirmDialog, debounce } from './ui.js';

let drawer = null;

export function openSettings(app) {
  if (!drawer) {
    drawer = el('aside', { class: 'drawer', 'aria-label': 'Réglages' });
    document.body.append(drawer);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && drawer.classList.contains('open') && !document.querySelector('.modal-overlay')) close();
    });
    // Le contenu suit la page active
    document.addEventListener('pagechange', () => drawer.classList.contains('open') && build(app));
    document.addEventListener('editmode', (e) => { if (!e.detail) close(); });
  }
  build(app);
  requestAnimationFrame(() => drawer.classList.add('open'));
}

function close() {
  drawer?.classList.remove('open');
}

/* ---------------------------------------------------------------------- */

function section(title, ...children) {
  return el('section', { class: 'drawer-section' }, el('h3', {}, title), ...children);
}

function row(label, control, extra) {
  return el('div', { class: 'set-row' }, el('label', {}, label), control, extra || null);
}

/** Curseur : aperçu en direct (onInput) puis enregistrement différé (onSave). */
function slider({ min, max, step = 1, value, unit = '', onInput, onSave }) {
  const out = el('output', {}, `${value}${unit}`);
  const input = el('input', { type: 'range', min, max, step });
  input.value = value;
  const save = debounce((v) => onSave(v), 350);
  input.addEventListener('input', () => {
    out.textContent = `${input.value}${unit}`;
    onInput?.(Number(input.value));
    save(Number(input.value));
  });
  return el('div', { class: 'slider' }, input, out);
}

function segmented(options, value, onPick) {
  const wrap = el('div', { class: 'segmented', role: 'group' });
  for (const [v, label] of options) {
    wrap.append(el('button', {
      type: 'button', class: v === value ? 'active' : '', 'aria-pressed': String(v === value),
      onclick: () => {
        wrap.querySelectorAll('button').forEach((b) => { b.classList.remove('active'); b.setAttribute('aria-pressed', 'false'); });
        const btn = [...wrap.children].find((b) => b.textContent === label);
        btn.classList.add('active');
        btn.setAttribute('aria-pressed', 'true');
        onPick(v);
      },
    }, label));
  }
  return wrap;
}

/* ---------------------------------------------------------------------- */

function build(app) {
  const page = app.page();
  const body = document.body;

  /* --- Page --------------------------------------------------------- */
  const title = el('input', { type: 'text', maxlength: 60 });
  title.value = page.title;
  title.addEventListener('change', () => title.value.trim() && app.updatePage({ title: title.value.trim() }));

  const columns = slider({
    min: 1, max: 6, value: page.columns,
    onSave: (v) => app.updatePage({ columns: v }),
  });

  const theme = segmented([['light', 'Clair'], ['dark', 'Sombre']], page.theme, (v) => app.updatePage({ theme: v }));

  /* --- Fond ----------------------------------------------------------- */
  const bgColor = el('input', { type: 'color' });
  bgColor.value = page.bg_type === 'color' ? page.bg_value : '#2b3a4a';
  bgColor.addEventListener('input', () => {
    const bg = document.getElementById('bg');
    bg.style.backgroundImage = 'none';
    bg.style.backgroundColor = bgColor.value;
  });
  bgColor.addEventListener('change', () => app.updatePage({ bg_color: bgColor.value }));

  const fileInput = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', hidden: true });
  const uploadBtn = el('button', { type: 'button', class: 'btn', html: `${icon('upload', 14)}<span>Envoyer une image…</span>`, onclick: () => fileInput.click() });
  fileInput.addEventListener('change', async () => {
    const file = fileInput.files[0];
    fileInput.value = '';
    if (!file) return;
    if (file.size > 10 * 1024 * 1024) {
      toast('Image trop volumineuse (10 Mo maximum)', 'error');
      return;
    }
    await withBusy(uploadBtn, async () => {
      const res = await app.api.upload('page_bg_upload', { id: app.pageId, file });
      app.applyPagePayload(res);
      app.saved();
    });
  });

  const urlInput = el('input', { type: 'url', placeholder: 'https://exemple.com/image.jpg' });
  const urlBtn = el('button', { type: 'button', class: 'btn', title: 'Télécharger et utiliser cette image' }, 'OK');
  urlBtn.addEventListener('click', async () => {
    if (!urlInput.value.trim()) return;
    await withBusy(urlBtn, async () => {
      const res = await app.api.post('page_bg_url', { id: app.pageId, url: urlInput.value.trim() });
      urlInput.value = '';
      app.applyPagePayload(res);
      app.saved();
    });
  });

  const bgSize = el('select', {},
    [['cover', 'Couvrir'], ['center', 'Centrer'], ['repeat', 'Mosaïque']].map(([v, l]) => el('option', { value: v, selected: v === page.bg_size }, l)));
  bgSize.addEventListener('change', () => app.updatePage({ bg_size: bgSize.value }));

  const dim = slider({
    min: 0, max: 90, value: page.bg_dim, unit: ' %',
    onInput: (v) => body.style.setProperty('--bg-dim', (v / 100).toFixed(2)),
    onSave: (v) => app.updatePage({ bg_dim: v }),
  });

  /* --- Widgets -------------------------------------------------------- */
  const opacity = slider({
    min: 0, max: 100, value: page.widget_opacity, unit: ' %',
    onInput: (v) => body.style.setProperty('--w-alpha', (v / 100).toFixed(2)),
    onSave: (v) => app.updatePage({ widget_opacity: v }),
  });
  const blur = slider({
    min: 0, max: 30, value: page.widget_blur, unit: ' px',
    onInput: (v) => body.style.setProperty('--w-blur', `${v}px`),
    onSave: (v) => app.updatePage({ widget_blur: v }),
  });

  /* --- Général -------------------------------------------------------- */
  const check = (key, label) => {
    const input = el('input', { type: 'checkbox', checked: !!app.state.settings[key] });
    input.addEventListener('change', async () => {
      const res = await app.call('settings_update', { [key]: input.checked });
      if (!res) return;
      app.state.settings = res.settings;
      if (key === 'links_new_tab') app.renderBoard();
      app.saved();
    });
    return el('label', { class: 'form-check' }, input, el('span', {}, label));
  };

  /* --- Données -------------------------------------------------------- */
  const withBg = el('input', { type: 'checkbox', checked: true });
  const exportBtn = el('button', {
    type: 'button', class: 'btn', html: `${icon('download', 14)}<span>Exporter (JSON)</span>`,
    onclick: () => { location.href = `index.php?action=export&backgrounds=${withBg.checked ? 1 : 0}`; },
  });

  const jsonFile = el('input', { type: 'file', accept: 'application/json,.json', hidden: true });
  const importMode = el('select', {}, el('option', { value: 'append' }, 'Ajouter les pages'), el('option', { value: 'replace' }, 'Tout remplacer'));
  const importJsonBtn = el('button', { type: 'button', class: 'btn', html: `${icon('upload', 14)}<span>Importer un JSON…</span>`, onclick: () => jsonFile.click() });
  jsonFile.addEventListener('change', async () => {
    const file = jsonFile.files[0];
    jsonFile.value = '';
    if (!file) return;
    if (importMode.value === 'replace' && !(await confirmDialog('Remplacer TOUTES les pages actuelles par le contenu du fichier ?', { ok: 'Remplacer' }))) return;
    await withBusy(importJsonBtn, async () => {
      const res = await app.api.upload('import_json', { file, mode: importMode.value });
      app.replaceState(res.state, res.stats.page_id);
      toast(`Import terminé : ${res.stats.pages} page(s), ${res.stats.widgets} widget(s), ${res.stats.links} lien(s)`, 'ok', 4000);
      build(app);
    });
  });

  const htmlFile = el('input', { type: 'file', accept: 'text/html,.html,.htm', hidden: true });
  const importHtmlBtn = el('button', { type: 'button', class: 'btn', html: `${icon('upload', 14)}<span>Importer des favoris HTML…</span>`, onclick: () => htmlFile.click() });
  htmlFile.addEventListener('change', async () => {
    const file = htmlFile.files[0];
    htmlFile.value = '';
    if (!file) return;
    await withBusy(importHtmlBtn, async () => {
      const res = await app.api.upload('import_bookmarks', { file });
      app.replaceState(res.state, res.stats.page_id);
      const skipped = res.stats.skipped ? `, ${res.stats.skipped} ignoré(s)` : '';
      toast(`Nouvelle page créée : ${res.stats.widgets} widget(s), ${res.stats.links} lien(s)${skipped}. Récupération des favicons en cours…`, 'ok', 5000);
      build(app);
    });
  });

  const favStatus = el('small', { class: 'form-help' });
  const favBtn = el('button', { type: 'button', class: 'btn', html: `${icon('refresh', 14)}<span>Rafraîchir tous les favicons</span>` });
  favBtn.addEventListener('click', async () => {
    favBtn.disabled = true;
    try {
      const n = await app.refreshAllFavicons();
      favStatus.textContent = n ? `${n} domaine(s) à traiter…` : 'Aucun favicon à rafraîchir.';
      app.onFaviconProgress = (left) => {
        favStatus.textContent = left ? `Encore ${left} favicon(s)…` : 'Tous les favicons sont à jour ✓';
        if (!left) { favBtn.disabled = false; app.onFaviconProgress = null; }
      };
      if (!n) favBtn.disabled = false;
    } catch (e) {
      toast(e.message, 'error');
      favBtn.disabled = false;
    }
  });
  const purgeBtn = el('button', {
    type: 'button', class: 'btn btn-ghost',
    onclick: async () => {
      const res = await app.call('favicons_purge', {});
      if (res) toast(`${res.purged} favicon(s) inutilisé(s) supprimé(s)`);
    },
  }, 'Nettoyer le cache');

  drawer.replaceChildren(
    el('div', { class: 'drawer-head' },
      el('h2', {}, 'Réglages'),
      iconButton('x', 'Fermer', close)),
    el('div', { class: 'drawer-body' },
      section(`Page « ${page.title} »`,
        row('Nom', title),
        row('Colonnes', columns),
        row('Thème', theme)),
      section('Fond d\'écran',
        row('Couleur unie', bgColor),
        row('Image', el('div', { class: 'stack' }, uploadBtn, fileInput,
          el('div', { class: 'inline' }, urlInput, urlBtn),
          el('small', { class: 'form-help' }, 'JPG, PNG, WebP ou GIF, 10 Mo max. Une image depuis une URL est téléchargée et stockée localement.'))),
        row('Disposition', bgSize),
        row('Assombrissement', dim)),
      section('Widgets',
        row('Opacité', opacity),
        row('Flou', blur)),
      section('Général',
        check('links_new_tab', 'Ouvrir les liens dans un nouvel onglet'),
        check('search_new_tab', 'Ouvrir la recherche dans un nouvel onglet')),
      section('Import / export',
        el('div', { class: 'stack' },
          exportBtn,
          el('label', { class: 'form-check' }, withBg, el('span', {}, 'Inclure les images de fond')),
          el('div', { class: 'inline' }, importJsonBtn, importMode), jsonFile,
          importHtmlBtn, htmlFile,
          el('small', { class: 'form-help' }, 'Fichier de favoris Chrome, Firefox, Edge ou start.me : chaque dossier devient un widget sur une nouvelle page.'))),
      section('Favicons',
        el('div', { class: 'stack' },
          el('div', { class: 'inline' }, favBtn, purgeBtn),
          favStatus))));
}

/** Désactive un bouton pendant une opération asynchrone et affiche l'erreur éventuelle. */
async function withBusy(btn, fn) {
  btn.disabled = true;
  btn.classList.add('busy');
  try {
    await fn();
  } catch (e) {
    toast(e.message, 'error');
  } finally {
    btn.disabled = false;
    btn.classList.remove('busy');
  }
}
