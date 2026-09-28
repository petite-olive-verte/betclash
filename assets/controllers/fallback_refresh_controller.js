import { Controller } from '@hotwired/stimulus';

/*
 * Le filet de secours du temps réel (MVP-28, #29, doc/07-temps-reel.md §7).
 *
 * Quand le hub tombe, l'`EventSource` reconnecte en silence et l'écran ment
 * sans le dire : une cote périmée, un duel déjà réglé, une phase déjà fermée.
 * L'écran qui ne reçoit plus rien pour lui se recharge donc tout seul.
 *
 * Le silence se compte **par écran**, pas par document : le compteur ne repart
 * que sur un `<turbo-stream>` dont la cible existe dans la page. Une salle
 * vivante publie sans cesse des cotes et des classements que cet écran-là ne
 * porte pas ; un message qui ne change rien ici ne prouve rien sur la
 * fraîcheur de ce qu'il affiche.
 *
 * Le rechargement est un rechargement de document, pas une visite Turbo : un
 * filet de dernier recours n'a rien à devoir au mécanisme qu'il rattrape.
 */

/** 60 s de silence avant le premier rechargement, 30 s entre les suivants. */
const FIRST_SILENCE = 60_000;

const NEXT_SILENCE = 30_000;

/**
 * Tenir la cadence de 30 s à travers un rechargement demande de se souvenir
 * qu'on était hors ligne. La mémoire vit dans l'onglet, et elle s'efface au
 * premier message reçu.
 */
const OFFLINE = 'betclash:offline';

export default class extends Controller {
    static targets = ['offline'];

    connect() {
        // Une mise partie compte tant que le serveur n'a pas répondu : c'est
        // ce compteur qui empêche le filet d'avorter une requête déjà commise.
        this.inFlight = 0;

        this.onStream = (event) => this.received(event);
        this.onSubmitStart = () => (this.inFlight += 1);
        this.onSubmitEnd = () => (this.inFlight = Math.max(0, this.inFlight - 1));

        document.addEventListener('turbo:before-stream-render', this.onStream);
        document.addEventListener('turbo:submit-start', this.onSubmitStart);
        document.addEventListener('turbo:submit-end', this.onSubmitEnd);

        const offline = this.wasOffline();

        if (offline) {
            this.showDot();
        }

        this.wait(offline ? NEXT_SILENCE : FIRST_SILENCE);
    }

    disconnect() {
        clearTimeout(this.timer);
        document.removeEventListener('turbo:before-stream-render', this.onStream);
        document.removeEventListener('turbo:submit-start', this.onSubmitStart);
        document.removeEventListener('turbo:submit-end', this.onSubmitEnd);
    }

    /** Un message pour cet écran : on est vivant, le compteur repart de zéro. */
    received(event) {
        const stream = event.detail?.newStream ?? event.target;

        if (!this.concerns(stream)) {
            return;
        }

        this.forgetOffline();
        this.wait(FIRST_SILENCE);
    }

    /** Le silence a duré : on le dit à la salle, puis on recharge. */
    elapsed() {
        this.rememberOffline();
        this.showDot();

        // Deux garde-fous : quelqu'un saisit, ou une mise est en vol. Sans le
        // second, le minuteur avorterait une requête déjà commise côté serveur
        // et le joueur reposerait une mise que personne n'a voulue. On
        // réessaie au tour suivant.
        if (this.busy()) {
            this.wait(NEXT_SILENCE);

            return;
        }

        window.location.reload();
    }

    concerns(stream) {
        if (!(stream instanceof Element)) {
            return false;
        }

        const target = stream.getAttribute('target');

        if (target) {
            return null !== document.getElementById(target);
        }

        const selector = stream.getAttribute('targets');

        if (!selector) {
            return false;
        }

        try {
            return null !== document.querySelector(selector);
        } catch {
            return false;
        }
    }

    busy() {
        const field = document.activeElement;

        return (
            0 < this.inFlight ||
            (field instanceof Element && field.matches('input, textarea, select'))
        );
    }

    wait(delay) {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.elapsed(), delay);
    }

    /*
     * Le stockage de session peut être refusé (navigation privée de certains
     * navigateurs) : le filet perd alors sa mémoire et repart pour 60 s à
     * chaque tour, ce qui reste un filet.
     */
    wasOffline() {
        try {
            return null !== sessionStorage.getItem(OFFLINE);
        } catch {
            return false;
        }
    }

    rememberOffline() {
        try {
            sessionStorage.setItem(OFFLINE, '1');
        } catch {
            // Rien à faire : on recharge quand même.
        }
    }

    forgetOffline() {
        try {
            sessionStorage.removeItem(OFFLINE);
        } catch {
            // Idem : le point disparaît, c'est ce qui compte.
        }

        this.hideDot();
    }

    showDot() {
        if (this.hasOfflineTarget) {
            this.offlineTarget.hidden = false;
        }
    }

    hideDot() {
        if (this.hasOfflineTarget) {
            this.offlineTarget.hidden = true;
        }
    }
}
