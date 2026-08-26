import { Controller } from '@hotwired/stimulus';

/*
 * La cote qui bouge (MVP-11, artboard « Joueur · Marché ouvert »).
 *
 * Le serveur ne pousse qu'un état, jamais un mouvement : chaque fragment de
 * cotes arrive complet, sans dire s'il monte ou descend. Le sens, c'est
 * l'écran qui le connaît, en comparant à ce qu'il affichait à l'instant
 * d'avant — d'où cette mémoire de module, seule chose qui survive au
 * remplacement du fragment par Turbo.
 *
 * Elle est indexée par camp, donc partagée par les marchés d'une même session
 * sans qu'ils se marchent dessus : un identifiant de camp est unique.
 */
const derniere = new Map();

export default class extends Controller {
    static values = { key: String, decimal: Number };

    static targets = ['arrow'];

    connect() {
        const avant = derniere.get(this.keyValue);

        derniere.set(this.keyValue, this.decimalValue);

        // Premier rendu, ou cote inchangée : rien n'a bougé, on ne signale rien.
        if (undefined === avant || avant === this.decimalValue) {
            return;
        }

        const monte = this.decimalValue > avant;

        if (this.hasArrowTarget) {
            this.arrowTarget.textContent = monte ? '↑' : '↓';
        }

        this.element.classList.add(monte ? 'camp--up' : 'camp--down');
    }
}
