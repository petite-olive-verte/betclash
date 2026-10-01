import { Controller } from '@hotwired/stimulus';

/*
 * Le moment plein écran du téléphone (#186) : un toucher n'importe où le
 * ferme, Échap aussi. Il ne revient pas : le résultat reste lisible sur la
 * page du marché et sur « Moi ».
 */
export default class extends Controller {
    connect() {
        this.onKey = (event) => {
            if ('Escape' === event.key) {
                this.close();
            }
        };
        document.addEventListener('keydown', this.onKey);
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKey);
    }

    close() {
        this.element.remove();
    }
}
