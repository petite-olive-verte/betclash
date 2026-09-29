import { Controller } from '@hotwired/stimulus';

/*
 * La bascule du jour à la nuit, sans rechargement (#139).
 *
 * Le serveur a déjà fait tout le travail d'horloge : il rend les prochains
 * instants de bascule, calculés dans le fuseau de la partie. Cet écran n'a plus
 * qu'à armer un minuteur. C'est ce qui fait que trente téléphones et le mur
 * changent au même moment — aucun ne consulte sa propre pendule.
 *
 * Rien ne transite par Mercure pour ça. Le canal `state` s'interdit un
 * `refresh`, qui emporterait les téléphones abonnés et détruirait une mise en
 * cours de saisie ; un minuteur local ne dérange personne.
 *
 * Le contrôleur vit sur `<body>` pour le téléphone et le desk, et **dans** le
 * fragment que le mur remplace : quand le commissaire force le mode depuis
 * « L'écran », le fragment arrive, le contrôleur se reconnecte et repose
 * l'attribut.
 */

/*
 * Le programme est **unique par document**, et non par instance.
 *
 * Le mur porte deux instances : celle du `<body>`, posée au chargement, et
 * celle du fragment, refaite à chaque publication. Sans ce partage, un mur
 * chargé en automatique garderait le minuteur de son `<body>` après un
 * forçage, et rebasculerait tout seul à la borne du soir — défaisant le choix
 * du commissaire sans que personne y touche. La dernière instance à se
 * connecter dit le programme, et c'est le fragment qui parle en dernier.
 */
let planned = [];

let timer = null;

function apply(theme) {
    document.body.dataset.theme = theme;
}

/*
 * Le premier instant encore à venir. Ceux qui sont déjà passés — un onglet
 * réveillé après une mise en veille, par exemple — sont appliqués tout de
 * suite plutôt qu'attendus.
 */
function arm() {
    clearTimeout(timer);
    timer = null;

    let due = null;

    while (planned.length && planned[0].at <= Date.now()) {
        due = planned.shift();
    }

    if (due) {
        apply(due.brings);
    }

    if (planned.length) {
        timer = setTimeout(arm, planned[0].at - Date.now());
    }
}

export default class extends Controller {
    static values = {
        switches: { type: Array, default: [] },
        mode: { type: String, default: '' },
    };

    connect() {
        // Un écran forcé n'a pas de bascule à venir : sa liste est vide, et
        // elle désarme ce qu'une instance précédente avait programmé.
        planned = [...this.switchesValue];

        if (this.modeValue) {
            apply(this.modeValue);
        }

        arm();
    }
}
