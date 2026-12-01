/**
 * Self-hosted Startpage — application principale.
 *
 * - état complet injecté par index.php (aucun appel réseau au chargement) ;
 * - onglets (pages), tableau de widgets en colonnes, mode édition ;
 * - chaque type de widget est un module ES dans ./widgets/<type>.js qui exporte par défaut :
 *
 *     export default {
 *       settingsFields(widget) { return [ ...champs de ui.form... ]; },  // optionnel
 *       configureOnCreate: false,          // ouvrir les réglages juste après la création
 *       render({ widget, body, app, save }) {                            // obligatoire
 *         // remplit `body` ; `save(patch)` enregistre des réglages du widget
 *         return { destroy() {}, onEditChange(editing) {} };            // optionnel
 *       },
 *     };
 */
import * as api from './api.js';
import { el, icon, iconButton, toast, saved, form, confirmDialog, colorPicker, hue } from './ui.js';
import { openSettings } from './settings.js';

const boot = JSON.parse(document.getElementById('initial-state').textContent);

export const app = {
  state: boot.state,
  types: boot.widgetTypes,
  pageId: boot.activePage,
  editing: false,
  modules: {},
  api,
  toast,
  saved,
};

const $board = document.getElementById('board');
const $tabs = document.getElementById('tabs');
const $editBtn = document.getElementById('edit-btn');
const $settingsBtn = document.getElementById('settings-btn');
const instances = new Map();   // widgetId -> { destroy, onEditChange }
let boardSortables = [];
let tabsSortable = null;

/* ====================================================================== */
/* Accès à l'état                                                          */
/* ====================================================================== */

app.page = (id = app.pageId) => app.state.pages.find((p) => p.id === id);
app.widget = (id) => app.state.widgets.find((w) => w.id === id);
app.widgetsOf = (pageId) => app.state.widgets
  .filter((w) => w.page_id === pageId)
  .sort((a, b) => a.col - b.col || a.position - b.position || a.id - b.id);
app.linksOf = (widgetId) => app.state.links
  .filter((l) => l.widget_id === widgetId)
  .sort((a, b) => a.position - b.position || a.id - b.id);
app.linkTarget = () => (app.state.settings.links_new_tab ? '_blank' : '_self');

function replaceWidgetsOfPage(pageId, widgets) {
  app.state.widgets = app.state.widgets.filter((w) => w.page_id !== pageId).concat(widgets);
}

function upsert(list, item) {
  const i = list.findIndex((x) => x.id === item.id);
  if (i >= 0) list[i] = item; else list.push(item);
}

/** Exécute une écriture API ; affiche l'erreur éventuelle. Retourne null en cas d'échec. */
app.call = async (action, body) => {
  try {
    return await api.post(action, body);
  } catch (e) {
    toast(e.message, 'error');
    return null;
  }
};

/* ====================================================================== */
/* Favicons                                                                */
/* ====================================================================== */

const favQueue = [];
const favPending = new Set();
let favActive = 0;

/** Élément favicon d'un domaine : image en cache, sinon lettre provisoire + récupération serveur. */
app.faviconEl = (domain, size = 16) => {
  const url = app.state.favicons[domain];
  if (url) {
    const img = el('img', { class: 'fav', src: url, width: size, height: size, alt: '', loading: 'lazy', decoding: 'async', dataset: { fav: domain } });
    img.addEventListener('error', () => img.replaceWith(letterAvatar(domain, size)), { once: true });
    return img;
  }
  queueFavicon(domain);
  return letterAvatar(domain, size);
};

function letterAvatar(domain, size) {
  const letter = (domain.replace(/^www\./, '')[0] || '?').toUpperCase();
  return el('span', {
    class: 'fav fav-letter', dataset: { fav: domain }, 'aria-hidden': 'true',
    style: { background: `hsl(${hue(domain)},55%,45%)`, width: `${size}px`, height: `${size}px`, fontSize: `${Math.round(size * 0.62)}px` },
  }, letter);
}

function queueFavicon(domain, force = false) {
  if (!domain || favPending.has(domain)) return;
  favPending.add(domain);
  favQueue.push({ domain, force });
  pumpFavicons();
}

function pumpFavicons() {
  while (favActive < 3 && favQueue.length) {
    const { domain, force } = favQueue.shift();
    favActive++;
    api.post('favicon_fetch', { domain, force })
      .then((r) => {
        app.state.favicons[domain] = r.url;
        document.querySelectorAll(`[data-fav="${CSS.escape(domain)}"]`).forEach((node) => {
          const size = Number(node.getAttribute('width')) || parseInt(node.style.width, 10) || 16;
          const fresh = el('img', { class: 'fav', src: r.url, width: size, height: size, alt: '', dataset: { fav: domain } });
          node.replaceWith(fresh);
        });
      })
      .catch(() => {})
      .finally(() => {
        favActive--;
        favPending.delete(domain);
        app.onFaviconProgress?.(favQueue.length + favActive);
        pumpFavicons();
      });
  }
}

/** Rafraîchit tous les favicons (bouton des réglages). */
app.refreshAllFavicons = async () => {
  const { domains } = await api.get('favicons_domains');
  domains.forEach((d) => queueFavicon(d, true));
  return domains.length;
};

/** Au clic sur un lien : demande de rafraîchissement en arrière-plan (une fois par domaine et par chargement). */
const beaconed = new Set();
function onLinkOpen(e) {
  const a = e.target.closest('a.link, a.rss-item');
  if (!a || app.editing || (e.type === 'auxclick' && e.button !== 1)) return;
  const domain = a.dataset.domain;
  if (domain && !beaconed.has(domain)) {
    beaconed.add(domain);
    api.beacon('favicon_refresh', { url: a.href });
  }
}
$board.addEventListener('click', onLinkOpen);
$board.addEventListener('auxclick', onLinkOpen);

/* ====================================================================== */
/* Apparence de la page                                                    */
/* ====================================================================== */

app.applyPage = () => {
  const p = app.page();
  const body = document.body;
  body.classList.toggle('theme-dark', p.theme === 'dark');
  body.classList.toggle('theme-light', p.theme === 'light');
  body.style.setProperty('--cols', p.columns);
  body.style.setProperty('--w-alpha', (p.widget_opacity / 100).toFixed(2));
  body.style.setProperty('--w-blur', `${p.widget_blur}px`);
  body.style.setProperty('--bg-dim', (p.bg_dim / 100).toFixed(2));
  const bg = document.getElementById('bg');
  bg.className = `bg bg-${p.bg_size}`;
  if (p.bg_type === 'image') {
    bg.style.backgroundColor = '';
    bg.style.backgroundImage = `url("${p.bg_url}")`;
  } else {
    bg.style.backgroundImage = 'none';
    bg.style.backgroundColor = p.bg_value;
  }
  $board.dataset.cols = p.columns;
  document.title = `${p.title} · Start`;
};

/** Met à jour une page (réglages) puis l'affichage. */
app.updatePage = async (patch) => {
  const res = await app.call('page_update', { id: app.pageId, ...patch });
  if (!res) return null;
  applyPagePayload(res);
  saved();
  return res.page;
};

function applyPagePayload(res) {
  const old = app.page(res.page.id);
  upsert(app.state.pages, res.page);
  replaceWidgetsOfPage(res.page.id, res.widgets);
  if (res.page.id === app.pageId) {
    app.applyPage();
    if (!old || old.columns !== res.page.columns) renderBoard();
    if (!old || old.title !== res.page.title || old.slug !== res.page.slug) {
      renderTabs();
      history.replaceState({ page: res.page.id }, '', `?page=${encodeURIComponent(res.page.slug)}`);
    }
  }
}
app.applyPagePayload = applyPagePayload;
app.renderBoard = () => renderBoard();

/** Remplace tout l'état (après un import). */
app.replaceState = (state, pageId) => {
  app.state = state;
  app.pageId = state.pages.some((p) => p.id === pageId) ? pageId : state.pages[0].id;
  switchPage(app.pageId, true);
};

/* ====================================================================== */
/* Onglets (pages)                                                         */
/* ====================================================================== */

function renderTabs() {
  tabsSortable?.destroy();
  $tabs.replaceChildren();
  const pages = [...app.state.pages].sort((a, b) => a.position - b.position || a.id - b.id);
  for (const p of pages) {
    const tab = el('a', {
      class: `tab${p.id === app.pageId ? ' active' : ''}`,
      href: `?page=${encodeURIComponent(p.slug)}`,
      draggable: 'false', // sinon le glisser natif du lien annule celui de SortableJS
      dataset: { id: p.id },
      onclick: (e) => {
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        e.preventDefault();
        if (p.id !== app.pageId) switchPage(p.id);
      },
      ondblclick: (e) => { if (app.editing) { e.preventDefault(); renamePage(p.id); } },
    },
    el('span', { class: 'tab-title' }, p.title),
    el('span', { class: 'tab-actions edit-only' },
      iconButton('edit', 'Renommer la page', (e) => { e.preventDefault(); e.stopPropagation(); renamePage(p.id); }),
      iconButton('x', 'Supprimer la page', (e) => { e.preventDefault(); e.stopPropagation(); deletePage(p.id); })));
    $tabs.append(tab);
  }
  $tabs.append(el('button', {
    type: 'button', class: 'tab tab-add edit-only', title: 'Ajouter une page', 'aria-label': 'Ajouter une page',
    html: icon('plus'), onclick: addPage,
  }));

  tabsSortable = Sortable.create($tabs, {
    animation: 180,
    forceFallback: true,   // glisser « souris » : plus fluide, et évite le glisser natif des liens
    fallbackTolerance: 4,
    draggable: 'a.tab',
    filter: '.icon-btn',
    preventOnFilter: false,
    disabled: !app.editing,
    ghostClass: 'drag-ghost',
    onEnd: async () => {
      const ids = [...$tabs.querySelectorAll('a.tab')].map((t) => Number(t.dataset.id));
      ids.forEach((id, i) => { app.page(id).position = i; });
      if (await app.call('page_reorder', { ids })) saved();
    },
  });
}

function switchPage(id, replace = false) {
  app.pageId = id;
  app.applyPage();
  renderTabs();
  renderBoard();
  const p = app.page();
  const url = `?page=${encodeURIComponent(p.slug)}`;
  if (replace) history.replaceState({ page: id }, '', url);
  else history.pushState({ page: id }, '', url);
  api.beacon('page_visit', { id });
  document.dispatchEvent(new CustomEvent('pagechange'));
}

window.addEventListener('popstate', () => {
  const slug = new URLSearchParams(location.search).get('page');
  const p = app.state.pages.find((x) => x.slug === slug) || app.state.pages[0];
  if (p.id !== app.pageId) {
    app.pageId = p.id;
    app.applyPage();
    renderTabs();
    renderBoard();
    api.beacon('page_visit', { id: p.id });
    document.dispatchEvent(new CustomEvent('pagechange'));
  }
});

async function addPage() {
  const v = await form('Nouvelle page', [{ name: 'title', label: 'Nom de la page', required: true, placeholder: 'Travail, Loisirs…' }], { submit: 'Créer' });
  if (!v) return;
  const res = await app.call('page_create', { title: v.title });
  if (!res) return;
  app.state.pages.push(res.page);
  app.state.widgets.push(...res.widgets);
  switchPage(res.page.id);
  saved();
}

async function renamePage(id) {
  const p = app.page(id);
  const v = await form('Renommer la page', [{ name: 'title', label: 'Nom de la page', value: p.title, required: true }]);
  if (!v || v.title === p.title) return;
  const res = await app.call('page_update', { id, title: v.title });
  if (!res) return;
  upsert(app.state.pages, res.page);
  renderTabs();
  if (id === app.pageId) {
    history.replaceState({ page: id }, '', `?page=${encodeURIComponent(res.page.slug)}`);
    document.title = `${res.page.title} · Start`;
  }
  saved();
}

async function deletePage(id) {
  if (app.state.pages.length <= 1) {
    toast('Impossible de supprimer la dernière page.', 'error');
    return;
  }
  const p = app.page(id);
  if (!(await confirmDialog(`Supprimer la page « ${p.title} » et tous ses widgets ?`))) return;
  if (!(await app.call('page_delete', { id }))) return;
  const widgetIds = new Set(app.state.widgets.filter((w) => w.page_id === id).map((w) => w.id));
  app.state.pages = app.state.pages.filter((x) => x.id !== id);
  app.state.widgets = app.state.widgets.filter((w) => w.page_id !== id);
  app.state.links = app.state.links.filter((l) => !widgetIds.has(l.widget_id));
  if (id === app.pageId) switchPage(app.state.pages[0].id, true);
  else renderTabs();
  saved();
}

/* ====================================================================== */
/* Tableau de widgets                                                      */
/* ====================================================================== */

function destroyBoard() {
  for (const inst of instances.values()) inst.destroy?.();
  instances.clear();
  boardSortables.forEach((s) => s.destroy());
  boardSortables = [];
}

function renderBoard() {
  destroyBoard();
  const page = app.page();
  // Chaque colonne : une liste triable de widgets + le bouton « Ajouter un widget »
  const lists = Array.from({ length: page.columns }, (_, i) => el('div', { class: 'col-list', dataset: { col: i } }));
  for (const w of app.widgetsOf(page.id)) {
    lists[Math.min(w.col, page.columns - 1)].append(renderWidget(w));
  }
  $board.replaceChildren(...lists.map((list, i) => el('div', { class: 'column' },
    list,
    el('button', {
      type: 'button', class: 'add-widget edit-only', onclick: () => addWidget(i),
      html: `${icon('plus')}<span>Ajouter un widget</span>`,
    }))));

  for (const list of lists) {
    boardSortables.push(Sortable.create(list, {
      group: 'widgets',
      animation: 200,
      forceFallback: true,   // glisser « souris » : plus fluide, et évite le glisser natif des liens
      fallbackTolerance: 4,
      handle: '.w-head',
      draggable: '.widget',
      filter: '.icon-btn, [contenteditable="true"]',
      preventOnFilter: false,
      disabled: !app.editing,
      ghostClass: 'drag-ghost',
      chosenClass: 'drag-chosen',
      onEnd: saveLayout,
    }));
  }
}

/** Enregistre la disposition (colonne + ordre) de tous les widgets de la page. */
async function saveLayout() {
  const layout = [...$board.querySelectorAll('.col-list')].map((list) =>
    [...list.querySelectorAll(':scope > .widget')].map((n) => Number(n.dataset.id)));
  layout.forEach((ids, c) => ids.forEach((id, p) => Object.assign(app.widget(id), { col: c, position: p })));
  if (await app.call('widget_layout', { page_id: app.pageId, columns: layout })) saved();
}

function renderWidget(w) {
  const mod = app.modules[w.type];
  const title = el('h3', { class: 'w-title', title: w.title }, w.title);
  const head = el('header', { class: 'w-head' },
    el('span', { class: 'w-grip edit-only', html: icon('grip', 14), 'aria-hidden': 'true' }),
    title,
    el('div', { class: 'w-actions edit-only' },
      mod?.settingsFields ? iconButton('sliders', 'Réglages du widget', () => configureWidget(w.id)) : null,
      iconButton('edit', 'Renommer', () => renameWidget(w.id, title)),
      iconButton('palette', 'Couleur de l\'en-tête', (e) => colorPicker(e.currentTarget, w.color, (c) => updateWidget(w.id, { color: c }))),
      iconButton('chevron', 'Replier / déplier', () => toggleCollapse(w.id), 'w-collapse'),
      iconButton('trash', 'Supprimer le widget', () => deleteWidget(w.id), 'danger')));

  // Hors mode édition, un clic sur l'en-tête replie/déplie le widget (comme start.me)
  head.addEventListener('click', (e) => {
    if (!app.editing && !e.target.closest('button')) toggleCollapse(w.id);
  });
  title.addEventListener('dblclick', () => { if (app.editing) renameWidget(w.id, title); });

  const body = el('div', { class: 'w-body' });
  const section = el('section', {
    class: `widget widget-${w.type}${w.collapsed ? ' collapsed' : ''}`,
    dataset: { id: w.id, type: w.type },
  }, head, el('div', { class: 'w-body-wrap' }, body));
  section.style.setProperty('--wcolor', w.color);

  mountWidgetBody(w, body);
  return section;
}

function mountWidgetBody(w, body) {
  instances.get(w.id)?.destroy?.();
  body.replaceChildren();
  const mod = app.modules[w.type];
  if (!mod) {
    body.append(el('p', { class: 'w-empty' }, `Type de widget inconnu : ${w.type}`));
    return;
  }
  const save = async (settings) => {
    const res = await app.call('widget_update', { id: w.id, settings });
    if (res) {
      Object.assign(app.widget(w.id), res.widget);
      saved();
    }
    return res?.widget || null;
  };
  try {
    instances.set(w.id, mod.render({ widget: app.widget(w.id), body, app, save }) || {});
  } catch (e) {
    console.error(e);
    body.append(el('p', { class: 'w-empty' }, 'Erreur d\'affichage du widget.'));
  }
}

/** Ré-affiche le contenu d'un widget (après changement de réglages). */
app.rerenderWidget = (id) => {
  const body = $board.querySelector(`.widget[data-id="${id}"] .w-body`);
  if (body) mountWidgetBody(app.widget(id), body);
};

async function addWidget(col) {
  const v = await form('Ajouter un widget', [
    { name: 'type', label: 'Type', type: 'select', value: 'bookmarks', options: app.types.map((t) => [t.type, t.label]) },
    { name: 'title', label: 'Titre', placeholder: 'Laisser vide pour le titre par défaut' },
  ], { submit: 'Ajouter' });
  if (!v) return;
  const res = await app.call('widget_create', { page_id: app.pageId, type: v.type, title: v.title, col });
  if (!res) return;
  app.state.widgets.push(res.widget);
  const node = renderWidget(res.widget);
  node.classList.add('appear');
  $board.querySelector(`.col-list[data-col="${res.widget.col}"]`).append(node);
  saved();
  if (app.modules[v.type]?.configureOnCreate) configureWidget(res.widget.id);
}

async function updateWidget(id, patch) {
  const res = await app.call('widget_update', { id, ...patch });
  if (!res) return null;
  Object.assign(app.widget(id), res.widget);
  const node = $board.querySelector(`.widget[data-id="${id}"]`);
  if (node) {
    node.style.setProperty('--wcolor', res.widget.color);
    node.classList.toggle('collapsed', res.widget.collapsed);
    const t = node.querySelector('.w-title');
    t.textContent = res.widget.title;
    t.title = res.widget.title;
  }
  saved();
  return res.widget;
}

function toggleCollapse(id) {
  const w = app.widget(id);
  const node = $board.querySelector(`.widget[data-id="${id}"]`);
  node?.classList.toggle('collapsed', !w.collapsed); // réponse visuelle immédiate
  updateWidget(id, { collapsed: !w.collapsed });
}

function renameWidget(id, titleEl) {
  const w = app.widget(id);
  titleEl.contentEditable = 'true';
  titleEl.focus();
  document.getSelection().selectAllChildren(titleEl);
  const finish = (commit) => {
    titleEl.contentEditable = 'false';
    titleEl.removeEventListener('keydown', onKey);
    const value = titleEl.textContent.replace(/\s+/g, ' ').trim();
    if (commit && value !== w.title) updateWidget(id, { title: value });
    else titleEl.textContent = w.title;
  };
  const onKey = (e) => {
    if (e.key === 'Enter') { e.preventDefault(); titleEl.blur(); }
    if (e.key === 'Escape') { e.preventDefault(); finish(false); titleEl.blur(); }
  };
  titleEl.addEventListener('keydown', onKey);
  titleEl.addEventListener('blur', () => { if (titleEl.isContentEditable) finish(true); }, { once: true });
}

async function configureWidget(id) {
  const w = app.widget(id);
  const mod = app.modules[w.type];
  const fields = mod.settingsFields(w);
  const v = await form(`Réglages — ${w.title || 'widget'}`, fields);
  if (!v) return;
  const res = await app.call('widget_update', { id, settings: v });
  if (!res) return;
  Object.assign(w, res.widget);
  app.rerenderWidget(id);
  saved();
}

async function deleteWidget(id) {
  const w = app.widget(id);
  const n = app.linksOf(id).length;
  const msg = `Supprimer le widget « ${w.title || 'sans titre'} »${n ? ` et ses ${n} lien${n > 1 ? 's' : ''}` : ''} ?`;
  if (!(await confirmDialog(msg))) return;
  if (!(await app.call('widget_delete', { id }))) return;
  instances.get(id)?.destroy?.();
  instances.delete(id);
  app.state.widgets = app.state.widgets.filter((x) => x.id !== id);
  app.state.links = app.state.links.filter((l) => l.widget_id !== id);
  const node = $board.querySelector(`.widget[data-id="${id}"]`);
  node?.classList.add('removing');
  setTimeout(() => node?.remove(), 200);
  saved();
}

/* ====================================================================== */
/* Mode édition                                                            */
/* ====================================================================== */

function setEditing(on) {
  app.editing = on;
  document.body.classList.toggle('editing', on);
  $editBtn.textContent = on ? 'Terminé' : 'Edit';
  $editBtn.setAttribute('aria-pressed', String(on));
  tabsSortable?.option('disabled', !on);
  boardSortables.forEach((s) => s.option('disabled', !on));
  for (const inst of instances.values()) inst.onEditChange?.(on);
  document.dispatchEvent(new CustomEvent('editmode', { detail: on }));
}
app.setEditing = setEditing;

$editBtn.addEventListener('click', () => setEditing(!app.editing));
$settingsBtn.innerHTML = icon('gear', 18);
$settingsBtn.addEventListener('click', () => openSettings(app));
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && app.editing && !document.querySelector('.modal-overlay, .drawer.open, [contenteditable="true"]')) {
    setEditing(false);
  }
});

/* ====================================================================== */
/* Recherche Brave                                                         */
/* ====================================================================== */

const $search = document.getElementById('search');
document.querySelector('.search-icon').innerHTML = icon('search', 18);
document.getElementById('search-form').addEventListener('submit', (e) => {
  e.preventDefault();
  const q = $search.value.trim();
  if (!q) return;
  const url = `https://search.brave.com/search?q=${encodeURIComponent(q)}`;
  if (app.state.settings.search_new_tab) {
    window.open(url, '_blank', 'noopener');
    $search.value = '';
  } else {
    location.href = url;
  }
});

/* ====================================================================== */
/* Démarrage                                                               */
/* ====================================================================== */

async function start() {
  // Chargement des modules de widgets (fichiers locaux, en parallèle)
  await Promise.all(app.types.map(async (t) => {
    try {
      app.modules[t.type] = (await import(`./widgets/${t.type}.js`)).default;
    } catch (e) {
      console.error(`Widget « ${t.type} » introuvable`, e);
    }
  }));
  app.applyPage();
  renderTabs();
  renderBoard();
  history.replaceState({ page: app.pageId }, '', `?page=${encodeURIComponent(app.page().slug)}`);
  if (app.state.settings.last_page !== app.pageId) {
    api.beacon('page_visit', { id: app.pageId });
  }
  if (document.activeElement === document.body) $search.focus();
}

start();
