import { Controller } from '@hotwired/stimulus';

/*
 * Les trois raccourcis de mise — 5, 10, max (MVP-11, artboard « Joueur ·
 * Ticket déplié »).
 *
 * Ils remplissent le champ, ils ne postent rien : le pari part par le
 * formulaire, en POST-redirection-GET, et reste donc entier sans JavaScript.
 * On ne donne pas le focus au champ : sur un téléphone, le clavier surgirait
 * par-dessus le montant qu'on vient de choisir.
 */
export default class extends Controller {
    static targets = ['amount'];

    fill({ params: { value } }) {
        this.amountTarget.value = value;
    }
}
