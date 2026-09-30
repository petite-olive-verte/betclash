import { Controller } from '@hotwired/stimulus';

/*
 * L'aperçu de l'en-tête joueur, à l'étape 1 de l'assistant (#172) : il suit
 * le nom et le sous-titre pendant qu'on les tape. Sans JavaScript, il montre
 * ce qui est enregistré, et rien ne se perd.
 */
export default class extends Controller {
    static targets = ['name', 'subtitle', 'title', 'meta'];

    update() {
        this.titleTarget.textContent = this.nameTarget.value.trim() || 'Ton évènement';
        this.metaTarget.textContent = this.subtitleTarget.value.trim();
    }
}
