import { Controller } from '@hotwired/stimulus';

/*
 * « il y a 40 s », « 2 min » : l'âge d'une mise dans le fil « Sur ce duel »
 * (#162). Le serveur rend le premier texte (`ago()` de `AgoExtension`), ce
 * contrôleur le fait vieillir sans recharger. Les deux formats doivent rester
 * les mêmes.
 */
export default class extends Controller {
    connect() {
        this.tick();
        this.timer = setInterval(() => this.tick(), 15000);
    }

    disconnect() {
        clearInterval(this.timer);
    }

    tick() {
        const seconds = Math.max(0, Math.floor((Date.now() - Date.parse(this.element.getAttribute('datetime'))) / 1000));

        this.element.textContent = ago(seconds);
    }
}

function ago(seconds) {
    if (seconds < 60) {
        return `il y a ${seconds} s`;
    }

    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)} min`;
    }

    return `${Math.floor(seconds / 3600)} h`;
}
