import { Controller } from '@hotwired/stimulus';

/*
 * « Copier le lien d'invitation », au récap de l'assistant (#175). Sans
 * presse-papiers disponible, le champ se sélectionne : un Ctrl-C suffit.
 */
export default class extends Controller {
    static targets = ['source', 'label'];

    async copy() {
        try {
            await navigator.clipboard.writeText(this.sourceTarget.value);
            this.labelTarget.textContent = 'Lien copié';
        } catch {
            this.sourceTarget.select();
        }
    }
}
