/**
 * Briques d'interface : création d'éléments, icônes, toasts, fenêtres modales,
 * confirmation, popovers. Tout le texte utilisateur passe par textContent (pas d'injection HTML).
 */

/** Crée un élément : el('div', { class: 'x', onclick: fn, dataset: {...} }, enfants...) */
export function el(tag, props = {}, ...children) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(props || {})) {
    if (v === undefined || v === null || v === false) continue;
    if (k === 'class') node.className = v;
    else if (k === 'dataset') Object.assign(node.dataset, v);
    else if (k === 'style' && typeof v === 'object') Object.assign(node.style, v);
    else if (k.startsWith('on') && typeof v === 'function') node.addEventListener(k.slice(2), v);
    else if (k === 'html') node.innerHTML = v; // réservé aux icônes internes
    else if (k in node && typeof v !== 'string') node[k] = v;
    else node.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children.flat()) {
    if (c === null || c === undefined || c === false) continue;
    node.append(c instanceof Node ? c : document.createTextNode(String(c)));
  }
  return node;
}

/* ---------------------------------------------------------------------- */
/* Icônes (tracés SVG internes, style « feather »)                         */
/* ---------------------------------------------------------------------- */

const PATHS = {
  edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
  trash: '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/>',
  palette: '<circle cx="12" cy="12" r="9"/><circle cx="7.5" cy="10.5" r="1.2"/><circle cx="12" cy="7.5" r="1.2"/><circle cx="16.5" cy="10.5" r="1.2"/><path d="M12 21a2 2 0 0 1 0-4h2a3 3 0 0 0 3-3"/>',
  chevron: '<path d="m6 9 6 6 6-6"/>',
  plus: '<path d="M12 5v14M5 12h14"/>',
  gear: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/>',
  sliders: '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/>',
  x: '<path d="M18 6 6 18M6 6l12 12"/>',
  grip: '<circle cx="9" cy="6" r="1"/><circle cx="15" cy="6" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="9" cy="18" r="1"/><circle cx="15" cy="18" r="1"/>',
  refresh: '<path d="M21 12a9 9 0 1 1-2.6-6.4L21 8"/><path d="M21 3v5h-5"/>',
  search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
  list: '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
  grid: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
  download: '<path d="M12 3v12M7 10l5 5 5-5M5 21h14"/>',
  upload: '<path d="M12 21V9M7 14l5-5 5 5M5 3h14"/>',
};

export function icon(name, size = 16) {
  return `<svg class="icon" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${PATHS[name] || ''}</svg>`;
}

/** Bouton icône accessible. */
export function iconButton(name, title, onclick, cls = '') {
  return el('button', { type: 'button', class: `icon-btn ${cls}`, title, 'aria-label': title, html: icon(name), onclick });
}

/* ---------------------------------------------------------------------- */
/* Toasts                                                                  */
/* ---------------------------------------------------------------------- */

export function toast(message, type = 'ok', duration = 1800) {
  const box = document.getElementById('toasts');
  const t = el('div', { class: `toast toast-${type}`, role: 'status' }, message);
  box.append(t);
  requestAnimationFrame(() => t.classList.add('show'));
  setTimeout(() => {
    t.classList.remove('show');
    t.addEventListener('transitionend', () => t.remove(), { once: true });
    setTimeout(() => t.remove(), 600);
  }, type === 'error' ? Math.max(duration, 4000) : duration);
}

/** Toast « Enregistré » regroupé (évite d'en afficher dix pendant un glisser-déposer). */
let savedTimer = null;
export function saved() {
  clearTimeout(savedTimer);
  savedTimer = setTimeout(() => toast('✓ Enregistré'), 150);
}

/* ---------------------------------------------------------------------- */
/* Fenêtres modales                                                        */
/* ---------------------------------------------------------------------- */

let openModal = null;

export function closeModal() {
  if (!openModal) return;
  const m = openModal;
  openModal = null;
  m.classList.remove('show');
  setTimeout(() => m.remove(), 180);
  document.removeEventListener('keydown', onModalKey);
}

function onModalKey(e) {
  if (e.key === 'Escape') {
    e.preventDefault();
    openModal?._cancel?.();
  }
}

/** Ouvre une fenêtre modale contenant `content`. */
export function modal(title, content, { wide = false, onCancel } = {}) {
  closeModal();
  const cancel = () => { closeModal(); onCancel?.(); };
  const box = el('div', { class: `modal${wide ? ' modal-wide' : ''}`, role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
    el('div', { class: 'modal-head' },
      el('h2', {}, title),
      iconButton('x', 'Fermer', cancel)),
    el('div', { class: 'modal-body' }, content));
  const overlay = el('div', { class: 'modal-overlay', onmousedown: (e) => { if (e.target === overlay) cancel(); } }, box);
  overlay._cancel = cancel;
  document.body.append(overlay);
  openModal = overlay;
  document.addEventListener('keydown', onModalKey);
  requestAnimationFrame(() => overlay.classList.add('show'));
  return overlay;
}

/**
 * Formulaire générique dans une modale. Résout avec les valeurs saisies, ou null si annulé.
 * fields : [{ name, label, type: text|url|number|textarea|select|checkbox|color, value, options:[[v,l]], placeholder, required, min, max, help }]
 */
export function form(title, fields, { submit = 'Enregistrer', validate } = {}) {
  return new Promise((resolve) => {
    let done = false;
    const finish = (v) => { if (!done) { done = true; resolve(v); } };
    const inputs = {};
    const error = el('p', { class: 'form-error', hidden: true });

    const rows = fields.map((f) => {
      const id = `f-${f.name}-${Math.random().toString(36).slice(2, 7)}`;
      let input;
      if (f.type === 'select') {
        input = el('select', { id, name: f.name },
          f.options.map(([v, l]) => el('option', { value: v, selected: String(v) === String(f.value) }, l)));
      } else if (f.type === 'textarea') {
        input = el('textarea', { id, name: f.name, rows: f.rows || 5, placeholder: f.placeholder || '' });
        input.value = f.value ?? '';
      } else if (f.type === 'checkbox') {
        input = el('input', { id, name: f.name, type: 'checkbox', checked: !!f.value });
        inputs[f.name] = input;
        return el('label', { class: 'form-check', for: id }, input, el('span', {}, f.label));
      } else {
        input = el('input', {
          id, name: f.name, type: f.type || 'text', placeholder: f.placeholder || '',
          min: f.min, max: f.max, required: !!f.required, autocomplete: 'off', spellcheck: 'false',
        });
        input.value = f.value ?? '';
      }
      inputs[f.name] = input;
      return el('div', { class: 'form-row' },
        el('label', { for: id }, f.label),
        input,
        f.help ? el('small', { class: 'form-help' }, f.help) : null);
    });

    const formEl = el('form', { class: 'form', novalidate: true }, rows, error,
      el('div', { class: 'form-actions' },
        el('button', { type: 'button', class: 'btn', onclick: () => { closeModal(); finish(null); } }, 'Annuler'),
        el('button', { type: 'submit', class: 'btn btn-primary' }, submit)));

    formEl.addEventListener('submit', (e) => {
      e.preventDefault();
      const values = {};
      for (const f of fields) {
        const i = inputs[f.name];
        values[f.name] = f.type === 'checkbox' ? i.checked : f.type === 'number' ? Number(i.value) : i.value.trim();
      }
      const missing = fields.find((f) => f.required && !values[f.name]);
      const msg = missing ? `Le champ « ${missing.label} » est obligatoire.` : validate?.(values);
      if (msg) {
        error.textContent = msg;
        error.hidden = false;
        return;
      }
      closeModal();
      finish(values);
    });

    modal(title, formEl, { onCancel: () => finish(null) });
    setTimeout(() => formEl.querySelector('input:not([type=checkbox]),textarea,select')?.focus(), 50);
  });
}

/** Confirmation (remplace window.confirm, qui bloquerait la page). */
export function confirmDialog(message, { ok = 'Supprimer', danger = true } = {}) {
  return new Promise((resolve) => {
    let done = false;
    const finish = (v) => { if (!done) { done = true; closeModal(); resolve(v); } };
    const okBtn = el('button', { type: 'button', class: `btn ${danger ? 'btn-danger' : 'btn-primary'}`, onclick: () => finish(true) }, ok);
    modal('Confirmation', el('div', {},
      el('p', { class: 'confirm-msg' }, message),
      el('div', { class: 'form-actions' },
        el('button', { type: 'button', class: 'btn', onclick: () => finish(false) }, 'Annuler'),
        okBtn)), { onCancel: () => finish(false) });
    setTimeout(() => okBtn.focus(), 50);
  });
}

/* ---------------------------------------------------------------------- */
/* Popover (choix de couleur…)                                             */
/* ---------------------------------------------------------------------- */

let openPop = null;

export function closePopover() {
  openPop?.remove();
  openPop = null;
}

export function popover(anchor, content) {
  closePopover();
  const pop = el('div', { class: 'popover' }, content);
  document.body.append(pop);
  const r = anchor.getBoundingClientRect();
  const w = pop.offsetWidth;
  pop.style.top = `${r.bottom + window.scrollY + 6}px`;
  pop.style.left = `${Math.max(8, Math.min(window.innerWidth - w - 8, r.left + window.scrollX - w / 2 + r.width / 2))}px`;
  openPop = pop;
  setTimeout(() => {
    const away = (e) => {
      if (!pop.contains(e.target)) {
        closePopover();
        document.removeEventListener('mousedown', away);
      }
    };
    document.addEventListener('mousedown', away);
  });
  return pop;
}

export const SWATCHES = [
  '#4a6fa5', '#2f6f8f', '#3a8f8f', '#5b8a72', '#6b8e23', '#c89b3c', '#d9822b',
  '#c0504d', '#b03a6f', '#6b5b95', '#5a5a6e', '#2b2b2b',
];

/** Sélecteur de couleur : nuancier + couleur libre. */
export function colorPicker(anchor, current, onPick) {
  const custom = el('input', { type: 'color', value: current, title: 'Couleur personnalisée' });
  custom.addEventListener('change', () => { onPick(custom.value); closePopover(); });
  popover(anchor, el('div', { class: 'swatches' },
    SWATCHES.map((c) => el('button', {
      type: 'button', class: `swatch${c === current ? ' active' : ''}`, style: { background: c }, title: c,
      onclick: () => { onPick(c); closePopover(); },
    })),
    el('label', { class: 'swatch swatch-custom', title: 'Couleur personnalisée' }, custom)));
}

/* ---------------------------------------------------------------------- */
/* Divers                                                                  */
/* ---------------------------------------------------------------------- */

export function debounce(fn, wait = 400) {
  let t;
  const d = (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), wait); };
  d.flush = (...args) => { clearTimeout(t); fn(...args); };
  return d;
}

/** Hash simple et déterministe (couleur des avatars provisoires). */
export function hue(str) {
  let h = 0;
  for (let i = 0; i < str.length; i++) h = (h * 31 + str.charCodeAt(i)) >>> 0;
  return h % 360;
}

/** Date relative courte : « il y a 5 min », « hier »… */
export function relativeTime(ts) {
  const diff = Date.now() / 1000 - ts;
  if (diff < 60) return 'à l\'instant';
  if (diff < 3600) return `il y a ${Math.floor(diff / 60)} min`;
  if (diff < 86400) return `il y a ${Math.floor(diff / 3600)} h`;
  if (diff < 172800) return 'hier';
  return new Date(ts * 1000).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' });
}
