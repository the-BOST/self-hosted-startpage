/**
 * Widget « Flux RSS » : derniers articles d'un flux, récupéré et mis en cache
 * côté serveur (30 min). Le navigateur ne contacte jamais le site du flux.
 */
import { el, relativeTime } from '../ui.js';

const REFRESH_MS = 30 * 60 * 1000;

export default {
  configureOnCreate: true,

  settingsFields(widget) {
    const s = widget.settings;
    return [
      { name: 'url', label: 'Adresse du flux (RSS ou Atom)', type: 'url', value: s.url, placeholder: 'https://exemple.com/feed.xml', required: true },
      { name: 'count', label: 'Nombre d\'articles', type: 'number', value: s.count, min: 1, max: 30 },
      { name: 'show_date', label: 'Afficher la date', type: 'checkbox', value: s.show_date },
    ];
  },

  render({ widget, body, app }) {
    const list = el('ul', { class: 'rss-list' });
    const status = el('p', { class: 'w-empty' }, 'Chargement…');
    body.append(status, list);

    if (!widget.settings.url) {
      status.textContent = 'Aucun flux configuré : passez en mode édition puis ouvrez les réglages du widget.';
      return {};
    }

    let domain = '';
    try { domain = new URL(widget.settings.url).hostname.replace(/^www\./, ''); } catch { /* ignoré */ }

    const load = async () => {
      try {
        const { feed } = await app.api.get('rss', { widget_id: widget.id });
        list.replaceChildren(...feed.items.map((item) => el('li', {},
          el('a', {
            class: 'rss-item', href: item.url, target: app.linkTarget(), rel: 'noopener noreferrer',
            title: item.title, dataset: { domain },
          },
          el('span', { class: 'rss-title' }, item.title),
          widget.settings.show_date && item.date ? el('time', { class: 'rss-date', datetime: new Date(item.date * 1000).toISOString() }, relativeTime(item.date)) : null))));
        if (feed.items.length) {
          status.hidden = true;
        } else {
          status.hidden = false;
          status.textContent = feed.error ? `Flux indisponible : ${feed.error}` : 'Aucun article.';
        }
      } catch (e) {
        status.hidden = false;
        status.textContent = `Erreur : ${e.message}`;
      }
    };

    load();
    const timer = setInterval(load, REFRESH_MS);
    return { destroy: () => clearInterval(timer) };
  },
};
