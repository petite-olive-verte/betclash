import { Controller } from '@hotwired/stimulus';

/*
 * Le mur passe d'un classement à l'autre tout seul (#235) : il n'a pas de
 * bouton, et la maquette n'en montre qu'un à la fois. Le serveur rend tous les
 * panneaux, le premier visible ; ce contrôleur fait tourner les autres et
 * allume la pilule de celui qu'on lit. Sans lui, le mur reste sur le premier.
 */
export default class extends Controller {
    static targets = ['panel', 'pill'];

    static values = { every: { type: Number, default: 12000 } };

    connect() {
        this.index = 0;

        if (this.panelTargets.length > 1) {
            this.timer = setInterval(() => this.show(this.index + 1), this.everyValue);
        }
    }

    disconnect() {
        clearInterval(this.timer);
    }

    show(index) {
        this.index = index % this.panelTargets.length;

        this.panelTargets.forEach((panel, at) => {
            panel.hidden = at !== this.index;
        });
        this.pillTargets.forEach((pill, at) => {
            pill.classList.toggle('master-pill--on', at === this.index);
            pill.toggleAttribute('aria-current', at === this.index);
        });
    }
}
