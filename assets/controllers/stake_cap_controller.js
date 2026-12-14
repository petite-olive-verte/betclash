import { Controller } from '@hotwired/stimulus';

/*
 * Le plafond de mise, à l'étape 3 de l'assistant (#172) : la glissière dit
 * ce qu'elle vaut en jetons pour une cagnotte de départ pleine, et suit la
 * cagnotte qu'on est en train de taper juste au-dessus.
 */
export default class extends Controller {
    static targets = ['range', 'value', 'phrase', 'tokens'];

    // Ce sur quoi on mise : un duel, ou un match d'équipe sans duels (#298).
    static values = { subject: { type: String, default: 'un duel' } };

    update() {
        const percent = Number(this.rangeTarget.value);
        const tokens = Math.max(0, parseInt(this.tokensTarget.value, 10) || 0);
        const max = Math.floor(tokens * percent / 100);
        this.valueTarget.textContent = `${percent} %`;
        this.phraseTarget.textContent = `de la cagnotte du parieur · avec ${tokens} jetons, ${max} max sur ${this.subjectValue}`;
    }
}
