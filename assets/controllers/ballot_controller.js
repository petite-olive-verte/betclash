import { Controller } from '@hotwired/stimulus';

/*
 * Le bulletin 3 · 2 · 1 au toucher (#190, artboard « Joueur · Vote »).
 *
 * Les trois listes déroulantes restent la vérité du formulaire : ce contrôleur
 * ne fait que les remplir. Toucher un jeu du catalogue le pose dans le premier
 * emplacement libre ; toucher un emplacement rempli le vide. Sans JavaScript,
 * les listes restent visibles et le formulaire marche tel quel.
 *
 * Le glisser-déposer de la maquette devient un toucher : un pouce pressé tape
 * plus qu'il ne glisse, et rien ne s'ajoute aux dépendances.
 */
export default class extends Controller {
    static targets = ['select', 'slot', 'game'];

    connect() {
        this.element.classList.add('vote--enhanced');
        this.render();
    }

    pick({ params: { id } }) {
        const selects = this.selectTargets;

        if (selects.some((select) => select.value === id)) {
            return;
        }

        const free = selects.find((select) => '' === select.value);

        if (free) {
            free.value = id;
            this.render();
        }
    }

    clear({ params: { index } }) {
        const selects = this.selectTargets;

        // Vider un emplacement remonte les suivants : un bulletin n'a pas de
        // trou, la règle le refuserait (`Ballot`).
        for (let at = index; at < selects.length; at += 1) {
            selects[at].value = at + 1 < selects.length ? selects[at + 1].value : '';
        }

        this.render();
    }

    render() {
        const chosen = this.selectTargets.map((select) => select.value);
        const names = new Map(this.gameTargets.map((game) => [game.dataset.ballotIdParam, game.dataset.name]));

        this.slotTargets.forEach((slot, index) => {
            const id = chosen[index];
            const label = slot.querySelector('.vote__slot-name');

            slot.classList.toggle('vote__card--empty', '' === id);
            label.textContent = '' === id ? 'Touche un jeu du catalogue' : names.get(id) ?? '';
        });

        for (const game of this.gameTargets) {
            game.classList.toggle('vote__game--taken', chosen.includes(game.dataset.ballotIdParam));
        }
    }
}
