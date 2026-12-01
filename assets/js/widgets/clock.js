/**
 * Widget « Horloge / Date ».
 */
import { el } from '../ui.js';

function validZone(tz) {
  if (!tz) return undefined;
  try {
    new Intl.DateTimeFormat('fr-FR', { timeZone: tz });
    return tz;
  } catch {
    return undefined;
  }
}

export default {
  settingsFields(widget) {
    const s = widget.settings;
    return [
      { name: 'format24', label: 'Format 24 heures', type: 'checkbox', value: s.format24 },
      { name: 'seconds', label: 'Afficher les secondes', type: 'checkbox', value: s.seconds },
      { name: 'show_date', label: 'Afficher la date', type: 'checkbox', value: s.show_date },
      { name: 'timezone', label: 'Fuseau horaire', value: s.timezone, placeholder: 'Europe/Paris', help: 'Laisser vide pour l\'heure locale.' },
    ];
  },

  render({ widget, body }) {
    const s = widget.settings;
    const timeZone = validZone(s.timezone);
    const timeFmt = new Intl.DateTimeFormat('fr-FR', {
      hour: '2-digit', minute: '2-digit', second: s.seconds ? '2-digit' : undefined, hour12: !s.format24, timeZone,
    });
    const dateFmt = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone });

    const time = el('div', { class: 'clock-time' });
    const date = el('div', { class: 'clock-date', hidden: !s.show_date });
    const zone = timeZone ? el('div', { class: 'clock-zone' }, timeZone.replace(/_/g, ' ')) : null;
    body.append(el('div', { class: 'clock' }, time, date, zone));

    let timer;
    const tick = () => {
      const now = new Date();
      time.textContent = timeFmt.format(now);
      if (s.show_date) {
        const d = dateFmt.format(now);
        date.textContent = d.charAt(0).toUpperCase() + d.slice(1);
      }
      // Prochain déclenchement aligné sur la seconde (ou la minute)
      const delay = s.seconds ? 1000 - now.getMilliseconds() : 60000 - (now.getSeconds() * 1000 + now.getMilliseconds());
      timer = setTimeout(tick, delay + 5);
    };
    tick();
    return { destroy: () => clearTimeout(timer) };
  },
};
