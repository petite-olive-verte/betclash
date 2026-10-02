import { Controller } from '@hotwired/stimulus';
import flatpickr from 'flatpickr';
import { French } from 'flatpickr/dist/l10n/fr.js';
import 'flatpickr/dist/flatpickr.min.css';

/* stimulusFetch: 'lazy' */

/*
 * Un champ de date et d'heure de l'assistant, en français : « sam 10 oct
 * 2026 · 19:30 » à lire, un calendrier qui commence le lundi, l'heure sur
 * 24 h par pas de cinq minutes.
 *
 * Le champ reste un `datetime-local` : sans JavaScript, et sur un téléphone
 * où le sélecteur du système fait mieux, c'est lui qui sert. Ce qui part au
 * serveur garde son format (`EventDetails::INPUT_FORMAT`).
 *
 * `open-at` : le jour où le calendrier s'ouvre tant que le champ est vide —
 * le début de l'évènement, plutôt qu'aujourd'hui. `min` : rien avant.
 * `until` : le champ de fin que ce début borne et entraîne avec lui.
 * `clearable` : une croix pour vider un champ facultatif.
 */
export default class extends Controller {
    static values = { openAt: String, min: String, until: String, clearable: Boolean };

    connect() {
        this.picker = flatpickr(this.element, {
            locale: French,
            enableTime: true,
            time_24hr: true,
            minuteIncrement: 5,
            dateFormat: 'Y-m-d\\TH:i',
            altInput: true,
            altFormat: 'D j M Y · H:i',
            allowInput: true,
            minDate: this.minValue || null,
            defaultHour: 10,
            onOpen: () => this.aim(),
            onChange: () => this.changed(),
        });

        if (this.picker.isMobile) {
            return;
        }

        // Le champ lisible porte l'obligation : celui d'origine est caché.
        this.picker.altInput.required = this.element.required;
        this.picker.altInput.placeholder = 'Choisir une date';

        if (this.clearableValue) {
            this.addCross();
        }
    }

    disconnect() {
        this.cross?.remove();
        this.picker?.destroy();
    }

    /* Vide, le calendrier s'ouvre sur le jour utile plutôt que sur aujourd'hui. */
    aim() {
        if (0 === this.picker.selectedDates.length && this.openAtValue) {
            this.picker.jumpToDate(this.openAtValue);
        }
    }

    changed() {
        if (this.cross) {
            this.cross.hidden = 0 === this.picker.selectedDates.length;
        }

        const until = this.untilValue ? this.element.form?.querySelector(this.untilValue)?._flatpickr : null;
        const start = this.picker.selectedDates[0];

        if (!until || !start) {
            return;
        }

        // La fin ne précède pas le début : elle le suit s'il la dépasse.
        until.set('minDate', start);

        if (0 === until.selectedDates.length) {
            until.jumpToDate(start);
        }
    }

    addCross() {
        this.cross = document.createElement('button');
        this.cross.type = 'button';
        this.cross.className = 'field__clear';
        this.cross.setAttribute('aria-label', 'Effacer la date');
        this.cross.textContent = '×';
        this.cross.hidden = 0 === this.picker.selectedDates.length;
        this.cross.addEventListener('click', (event) => {
            event.preventDefault();
            this.picker.clear();
        });
        this.picker.altInput.after(this.cross);
    }
}
