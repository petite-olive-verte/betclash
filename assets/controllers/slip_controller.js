import { Controller } from '@hotwired/stimulus';

/*
 * Le ticket de pari (#162, artboards « Joueur · Marché ouvert », « Ticket
 * déplié », « Ticket erreur »).
 *
 * Ce qui est propre au lecteur, et que le serveur ne peut pas poser dans le
 * fragment des cotes, partagé par toute la salle :
 *
 * - la tuile choisie, en or, et les tuiles d'un camp verrouillé ;
 * - les chiffres du ticket, refaits à chaque chiffre tapé : gain potentiel,
 *   perte, solde après mise, et le libellé « Miser N » ;
 * - un montant hors du plafond ou du solde, dit avant l'envoi.
 *
 * Il ne poste rien : le pari part par le formulaire, en POST-redirection-GET,
 * et la page reste entière sans JavaScript — la tuile est le `<label>` de son
 * camp, le tiroir un `<details>`. Le serveur garde le dernier mot sur chaque
 * refus.
 *
 * Le gain potentiel est celui du serveur, `Odds::potentialPayout()` : la mise
 * entre dans la cagnotte de son camp avant qu'on la paie,
 * `ceil(mise × total / cagnotte)` en entiers. Cagnottes et total sont relus
 * dans le fragment à chaque calcul, donc une cote poussée par Mercure pendant
 * la saisie est prise en compte au chiffre suivant.
 */
export default class extends Controller {
    static values = { wallet: Number, cap: Number, subject: String };

    static targets = ['camp', 'sheet', 'amount', 'pickLabel', 'pickOdds', 'loss', 'potential', 'after', 'submit', 'problem'];

    connect() {
        this.refresh();
    }

    // Le fragment des cotes vient d'être remplacé : la tuile choisie perdrait
    // son or. Les tuiles se reconnectent une à une ; un seul rafraîchissement
    // par lot suffit.
    campTargetConnected() {
        if (this.pending) {
            return;
        }

        this.pending = true;
        queueMicrotask(() => {
            this.pending = false;
            this.refresh();
        });
    }

    fill({ params: { value } }) {
        if (!this.hasAmountTarget) {
            return;
        }

        this.amountTarget.value = value;
        this.refresh();
    }

    refresh() {
        const radios = [...this.element.querySelectorAll('input[name="outcome"]')];
        const picked = radios.find((radio) => radio.checked)?.value ?? null;

        for (const camp of this.campTargets) {
            const radio = radios.find((candidate) => candidate.value === camp.dataset.outcome);

            camp.classList.toggle('camp--picked', undefined !== radio && radio.value === picked);
            camp.classList.toggle('camp--locked', undefined !== radio && radio.disabled);
        }

        if (!this.hasAmountTarget) {
            return;
        }

        const tile = this.campTargets.find((camp) => camp.dataset.outcome === picked);
        const stake = Number.parseInt(this.amountTarget.value, 10);
        const valid = Number.isInteger(stake) && stake > 0;

        if (tile) {
            const odds = Number(tile.dataset.pool) > 0 ? this.decimal(Number(tile.dataset.decimal)) : '—';

            this.pickLabelTargets.forEach((target) => { target.textContent = tile.dataset.label; });
            this.pickOddsTargets.forEach((target) => { target.textContent = odds; });
        }

        if (this.hasPotentialTarget) {
            this.potentialTarget.textContent = tile && valid ? String(this.payout(tile, stake)) : '—';
        }

        if (this.hasLossTarget) {
            this.lossTarget.textContent = tile && valid ? `Si ${tile.dataset.label} perd : −${stake} jetons` : '';
        }

        if (this.hasAfterTarget) {
            this.afterTarget.textContent = String(this.walletValue - (valid ? stake : 0));
        }

        if (this.hasSubmitTarget) {
            this.submitTarget.textContent = valid ? `Miser ${stake}` : 'Miser';
        }

        // Le raccourci qui correspond au montant tapé porte le bord or.
        for (const quick of this.element.querySelectorAll('[data-slip-value-param]')) {
            quick.classList.toggle('slip__quick--on', valid && Number(quick.dataset.slipValueParam) === stake);
        }

        this.warn(valid ? this.problemWith(stake) : null);
    }

    problemWith(stake) {
        if (stake > this.capValue) {
            return `Plafond dépassé — ${this.capValue} jeton${this.capValue > 1 ? 's' : ''} max sur ce ${this.subjectValue}.`;
        }

        if (stake > this.walletValue) {
            return `Solde insuffisant — il te reste ${this.walletValue} jeton${this.walletValue > 1 ? 's' : ''}.`;
        }

        return null;
    }

    warn(problem) {
        if (this.hasProblemTarget) {
            this.problemTarget.textContent = problem ?? '';
            this.problemTarget.hidden = null === problem;
        }

        this.amountTarget.classList.toggle('slip__input--error', null !== problem);

        if (this.hasSubmitTarget) {
            this.submitTarget.disabled = null !== problem;
        }
    }

    // `Odds::potentialPayout()` : la mise rejoint la cagnotte de son camp.
    payout(tile, stake) {
        const board = tile.closest('[data-total]');
        const total = Number(board?.dataset.total ?? 0) + stake;
        const pool = Number(tile.dataset.pool) + stake;

        return Math.floor((stake * total - 1) / pool) + 1;
    }

    decimal(value) {
        return value.toFixed(2).replace('.', ',');
    }
}
