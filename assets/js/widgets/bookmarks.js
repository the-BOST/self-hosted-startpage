/**
 * Widget « Favoris » : liste de liens (favicon + titre), en liste ou en grille d'icônes.
 * Liens déplaçables par glisser-déposer, y compris vers un autre widget Favoris.
 */
import { el, icon, iconButton, form, confirmDialog } from '../ui.js';

function validateUrl(v) {
  const url = /^[a-z][a-z0-9+.-]*:\/\//i.test(v.url) ? v.url : `https://${v.url}`;
  try {
    const u = new URL(url);
    if (!['http:', 'https:'].includes(u.protocol) || !u.hostname) throw new Error();
  } catch {
    return 'Adresse invalide : seules les URL http(s) sont acceptées.';
  }
  return null;
}

function linkFields(link = {}) {
  return [
    { name: 'url', label: 'Adresse (URL)', type: 'url', value: link.url || '', placeholder: 'https://exemple.com', required: true },
    { name: 'title', label: 'Titre', value: link.title || '', placeholder: 'Laisser vide pour utiliser le titre de la page' },
  ];
}

export default {
  settingsFields(widget) {
    return [{
      name: 'display', label: 'Affichage', type: 'select', value: widget.settings.display,
      options: [['list', 'Liste'], ['grid', 'Grille d\'icônes']],
    }];
  },

  render({ widget, body, app }) {
    const grid = widget.settings.display === 'grid';
    const list = el('ul', { class: `links ${grid ? 'links-grid' : 'links-list'}`, dataset: { widget: widget.id } });
    const empty = el('p', { class: 'w-empty' }, 'Aucun lien pour l\'instant.');

    const itemFor = (link) => {
      const a = el('a', {
        class: 'link',
        href: link.url,
        target: app.linkTarget(),
        rel: 'noopener noreferrer',
        title: grid ? link.title : link.url,
        dataset: { domain: link.domain },
        onclick: (e) => {
          if (app.editing) {
            e.preventDefault();
            editLink(link.id);
          }
        },
      }, app.faviconEl(link.domain, grid ? 32 : 16), el('span', { class: 'link-title' }, link.title));
      return el('li', { class: 'link-item', dataset: { id: link.id } },
        a,
        el('span', { class: 'link-actions edit-only' },
          iconButton('edit', 'Modifier le lien', () => editLink(link.id)),
          iconButton('trash', 'Supprimer le lien', () => deleteLink(link.id), 'danger')));
    };

    const refreshEmpty = () => { empty.hidden = list.children.length > 0; };

    const draw = () => {
      list.replaceChildren(...app.linksOf(widget.id).map(itemFor));
      refreshEmpty();
    };

    const replaceItem = (link) => {
      const old = document.querySelector(`.link-item[data-id="${link.id}"]`);
      old?.replaceWith(itemFor(link));
    };

    async function editLink(id) {
      const link = app.state.links.find((l) => l.id === id);
      const v = await form('Modifier le lien', linkFields(link), { validate: validateUrl });
      if (!v) return;
      const res = await app.call('link_update', { id, url: v.url, title: v.title });
      if (!res) return;
      Object.assign(link, res.link);
      if (res.favicon) app.state.favicons[res.favicon.domain] = res.favicon.url;
      replaceItem(link);
      app.saved();
    }

    async function deleteLink(id) {
      const link = app.state.links.find((l) => l.id === id);
      if (!(await confirmDialog(`Supprimer le lien « ${link.title} » ?`))) return;
      if (!(await app.call('link_delete', { id }))) return;
      app.state.links = app.state.links.filter((l) => l.id !== id);
      const node = document.querySelector(`.link-item[data-id="${id}"]`);
      const parentList = node?.parentElement;
      node?.remove();
      parentList?.parentElement?.querySelector('.w-empty')?.toggleAttribute('hidden', parentList.children.length > 0);
      app.saved();
    }

    async function addLink() {
      const v = await form('Ajouter un lien', linkFields(), { submit: 'Ajouter', validate: validateUrl });
      if (!v) return;
      // Élément provisoire pendant que le serveur récupère favicon et titre
      const pending = el('li', { class: 'link-item pending' },
        el('span', { class: 'link' }, el('span', { class: 'spinner' }), el('span', { class: 'link-title' }, v.title || v.url)));
      list.append(pending);
      refreshEmpty();
      const res = await app.call('link_create', { widget_id: widget.id, url: v.url, title: v.title });
      pending.remove();
      if (res) {
        if (res.favicon) app.state.favicons[res.favicon.domain] = res.favicon.url;
        app.state.links.push(res.link);
        list.append(itemFor(res.link));
        app.saved();
      }
      refreshEmpty();
    }

    const addBtn = el('button', {
      type: 'button', class: 'add-link edit-only', onclick: addLink,
      html: `${icon('plus', 14)}<span>Ajouter un lien</span>`,
    });

    draw();
    body.append(list, empty, addBtn);

    // Ordre de liste d'après le DOM, puis enregistrement
    const persist = async (ul) => {
      const wid = Number(ul.dataset.widget);
      const ids = [...ul.querySelectorAll(':scope > .link-item')].map((n) => Number(n.dataset.id));
      ids.forEach((id, i) => Object.assign(app.state.links.find((l) => l.id === id), { widget_id: wid, position: i }));
      ul.parentElement?.querySelector('.w-empty')?.toggleAttribute('hidden', ids.length > 0);
      return app.call('links_reorder', { widget_id: wid, ids });
    };

    const sortable = Sortable.create(list, {
      group: 'links',
      animation: 160,
      forceFallback: true,   // glisser « souris » : plus fluide, et évite le glisser natif des liens
      fallbackTolerance: 4,
      draggable: '.link-item',
      filter: '.icon-btn, .pending',
      preventOnFilter: false,
      disabled: !app.editing,
      ghostClass: 'drag-ghost',
      onEnd: async (evt) => {
        if (evt.from === evt.to && evt.oldIndex === evt.newIndex) return;
        const jobs = [persist(evt.to)];
        if (evt.from !== evt.to) jobs.push(persist(evt.from));
        const results = await Promise.all(jobs);
        if (results.every(Boolean)) app.saved();
        if (evt.from !== evt.to) {
          // Ré-affiche les deux widgets (mode liste/grille et actions propres à chacun)
          app.rerenderWidget(Number(evt.to.dataset.widget));
          app.rerenderWidget(Number(evt.from.dataset.widget));
        }
      },
    });

    return {
      destroy: () => sortable.destroy(),
      onEditChange: (on) => sortable.option('disabled', !on),
    };
  },
};
