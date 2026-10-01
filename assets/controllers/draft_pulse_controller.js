import { Controller } from '@hotwired/stimulus';

/*
 * Le signal du draft (#193) : une équipe a bougé, le cadre `#draft` se
 * recharge, rendu de nouveau pour ce téléphone — « c'est à toi » ou non.
 */
export default class extends Controller {
    connect() {
        const frame = document.getElementById('draft');

        if (!frame) {
            return;
        }

        // Le cadre arrive rempli, sans source : la poser suffit à le charger.
        if (frame.getAttribute('src')) {
            frame.reload();
        } else {
            frame.setAttribute('src', frame.dataset.src);
        }
    }
}
