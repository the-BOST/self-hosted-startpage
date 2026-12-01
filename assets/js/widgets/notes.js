/**
 * Widget « Notes » : texte libre, éditable à tout moment, enregistré automatiquement.
 */
import { el, debounce } from '../ui.js';

export default {
  render({ widget, body, save }) {
    const area = el('textarea', {
      class: 'notes', placeholder: 'Écrivez ici…', spellcheck: 'true', 'aria-label': widget.title || 'Notes',
    });
    area.value = widget.settings.text || '';

    // Hauteur automatique selon le contenu
    const autosize = () => {
      area.style.height = 'auto';
      area.style.height = `${Math.min(600, Math.max(80, area.scrollHeight + 2))}px`;
    };
    let last = area.value;
    const persist = debounce(() => {
      if (area.value === last) return;
      last = area.value;
      save({ text: area.value });
    }, 800);

    area.addEventListener('input', () => { autosize(); persist(); });
    area.addEventListener('blur', () => persist.flush());
    body.append(area);
    requestAnimationFrame(autosize);

    return { destroy: () => persist.flush() };
  },
};
