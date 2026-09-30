import { Controller } from '@hotwired/stimulus';

/*
 * Recharge un cadre Turbo à intervalle régulier : la salle de la vue
 * d'ensemble de l'organisateur (#175). Un abonnement Mercure réécrirait le
 * cookie d'abonnement du navigateur, que le desk partage (ADR-043).
 */
export default class extends Controller {
    static values = { every: Number };

    connect() {
        this.timer = setInterval(() => this.element.reload(), this.everyValue || 15000);
    }

    disconnect() {
        clearInterval(this.timer);
    }
}
