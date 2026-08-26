import { Controller } from '@hotwired/stimulus';

/*
 * Contrôleur témoin : il confirme dans la page que Stimulus est bien chargé
 * par AssetMapper. Il disparaîtra dès que les vrais écrans arriveront.
 */
export default class extends Controller {
    static targets = ['state'];

    connect() {
        this.stateTarget.textContent = 'Le socle répond, Stimulus est branché.';
    }
}
