import { Controller } from '@hotwired/stimulus';

/*
 * Glisser une phase à sa place, à l'étape 2 de l'assistant. Le déplacement
 * n'est qu'un geste de plus du formulaire : au lâcher, `move:de:vers` part
 * avec le reste de la saisie, et c'est le serveur qui réordonne — comme pour
 * « Monter » et « Descendre », qui restent pour le clavier et le tactile.
 *
 * La poignée seule arme le glisser : une carte entière « draggable »
 * empêcherait de sélectionner le texte de ses champs.
 */
export default class extends Controller {
    static targets = ['item', 'handle'];

    connect() {
        this.handleTargets.forEach((handle) => { handle.hidden = false; });
    }

    arm(event) {
        event.currentTarget.closest('[data-reorder-target="item"]').draggable = true;
    }

    disarm(event) {
        event.currentTarget.closest('[data-reorder-target="item"]').draggable = false;
    }

    start(event) {
        this.dragged = event.currentTarget;
        this.dragged.classList.add('is-dragged');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', this.dragged.dataset.index);
    }

    over(event) {
        if (!this.dragged) {
            return;
        }

        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        this.mark(event.currentTarget, this.isAfter(event));
    }

    drop(event) {
        if (!this.dragged) {
            return;
        }

        event.preventDefault();

        const from = Number(this.dragged.dataset.index);
        let to = Number(event.currentTarget.dataset.index) + (this.isAfter(event) ? 1 : 0);

        // La carte retirée, tout ce qui la suivait remonte d'un rang.
        if (from < to) {
            to -= 1;
        }

        this.end();

        if (from === to) {
            return;
        }

        const gesture = document.createElement('input');
        gesture.type = 'hidden';
        gesture.name = 'action';
        gesture.value = `move:${from}:${to}`;

        const form = this.element.closest('form');
        form.append(gesture);
        form.requestSubmit();
    }

    end() {
        this.mark(null, false);

        if (this.dragged) {
            this.dragged.classList.remove('is-dragged');
            this.dragged.draggable = false;
            this.dragged = null;
        }
    }

    isAfter(event) {
        const box = event.currentTarget.getBoundingClientRect();

        return event.clientY > box.top + box.height / 2;
    }

    mark(target, after) {
        this.itemTargets.forEach((item) => {
            item.classList.toggle('is-drop-before', item === target && !after);
            item.classList.toggle('is-drop-after', item === target && after);
        });
    }
}
