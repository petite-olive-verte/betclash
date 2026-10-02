import { Controller } from '@hotwired/stimulus';

/*
 * La première arrivée du joueur (#212) : l'info-bulle du bouton « ? », et
 * « l'essentiel » en quelques cartes, dans une feuille en bas d'écran.
 *
 * L'info-bulle ne se mémorise pas ici : le serveur ne la rend qu'une fois
 * par téléphone. Ce contrôleur n'a qu'à l'ôter de l'écran.
 */
export default class extends Controller {
    static targets = ['hint', 'sheet', 'card'];

    later() {
        if (this.hasHintTarget) {
            this.hintTarget.remove();
        }
    }

    open() {
        this.later();
        this.show(0);
        this.sheetTarget.showModal();
    }

    close() {
        this.sheetTarget.close();
    }

    next() {
        this.show(this.current + 1);
    }

    back() {
        this.show(this.current - 1);
    }

    // Un toucher sur le voile, hors de la feuille, la ferme. Le voile
    // appartient au `<dialog>` : c'est lui la cible, et non une carte.
    outside(event) {
        if (event.target === this.sheetTarget) {
            this.close();
        }
    }

    show(index) {
        this.current = Math.min(Math.max(index, 0), this.cardTargets.length - 1);
        this.cardTargets.forEach((card, at) => { card.hidden = at !== this.current; });
    }
}
