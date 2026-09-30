import { Controller } from '@hotwired/stimulus';

/*
 * « Lancement dans 2 h 14 » (#184, artboard « Joueur · Lobby »).
 *
 * Le serveur rend déjà le texte juste au chargement : ce contrôleur ne fait que
 * le tenir à jour, une fois par seconde. L'instant visé vient du serveur, en
 * ISO 8601 avec son décalage, pour que chaque téléphone compte vers le même.
 *
 * Passé l'heure, il écrit « C'est l'heure » et s'arrête : c'est le commissaire
 * qui lance la partie, pas la pendule.
 */
export default class extends Controller {
    static values = { target: String };
    static targets = ['text'];

    connect() {
        this.tick();
        this.timer = setInterval(() => this.tick(), 1000);
    }

    disconnect() {
        clearInterval(this.timer);
    }

    tick() {
        const left = Math.floor((Date.parse(this.targetValue) - Date.now()) / 1000);

        if (left <= 0) {
            this.textTarget.textContent = "C'est l'heure";
            clearInterval(this.timer);

            return;
        }

        this.textTarget.textContent = format(left);
    }
}

/*
 * Les heures et les minutes loin du départ, les secondes dans la dernière
 * heure : personne ne veut voir défiler des secondes à deux jours du début.
 */
function format(seconds) {
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const rest = seconds % 60;

    if (days > 0) {
        return `${days} j ${hours} h`;
    }

    if (hours > 0) {
        return `${hours} h ${String(minutes).padStart(2, '0')}`;
    }

    return `${minutes} min ${String(rest).padStart(2, '0')} s`;
}
