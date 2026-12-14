# Les maquettes, dans le dépôt

L'agent sandcastle tourne dans un conteneur sans MCP Claude Design : il ne peut pas aller
chercher les canvas sur claude.ai. Ils sont donc déposés ici, tels qu'exportés du projet
[*Formulaire de cadrage Betclash*](https://claude.ai/design/p/cdcba241-a892-49f6-8909-1803e59127f8).

**Avant d'écrire un écran, ouvre l'artboard correspondant.** Sinon tu dessineras de
mémoire, et ça ne ressemblera pas à la maquette.

Ce que ces fichiers ne disent pas — le pourquoi des tokens, les deux registres, le ton —
est dans [`doc/15-maquettes.md`](../doc/15-maquettes.md) et
[`doc/14-design-brief.md`](../doc/14-design-brief.md). Lis-les d'abord.

## Comment lire un `.dc.html`

C'est un **canvas Claude Design**, pas du HTML livrable :

- Un fichier = plusieurs écrans côte à côte. Chacun est un `<div data-screen-label="…">`
  aux dimensions de l'appareil (390×844 pour le téléphone, 1920×1080 pour le projecteur).
  Pour retrouver un écran : `grep -n 'data-screen-label' "design/Écran Joueur.dc.html"`.
- Les styles sont **en ligne**, écrits à la main pour la maquette. Ils te disent
  l'intention (hiérarchie, espacements, tailles, couleurs par rôle) — ils ne sont pas à
  recopier tels quels dans le Twig.
- Il reste des `{{ … }}` de gabarit (`{{ themeAttr }}`) et des données factices.
- `support.js` et `_ds/_ds_bundle.js` font vivre le canvas dans l'éditeur.
  **Ils n'ont rien à faire dans l'application.**

Ce que tu reprends fidèlement : la **structure**, la **hiérarchie de lecture**, les
**espacements**, les **libellés** (le ton est déjà juste), les **rôles de couleur**.
Ce que tu réécris : le balisage, en Twig, avec les tokens de `assets/styles/`.

## Les tokens

`_ds/…/tokens/` est la **source** ; `assets/styles/tokens/` en est la copie rapatriée dans
l'application, et c'est **celle-là** que le Twig utilise. Les deux sont identiques aux
annotations `/* @kind … */` près, que l'éditeur ajoute et dont l'app n'a que faire.

Un écran ne définit jamais sa propre couleur ni sa propre taille : il pioche dans les
tokens. Si un token te manque, dis-le en commentaire de l'issue — ne l'invente pas sur
place.

**Les deux diffèrent d'ajouts faits depuis #139**, à connaître avant de ré-exporter. Le
bloc `[data-theme="light"]` est celui de la source, à l'identique. Mais
`assets/styles/tokens/colors.css` porte en plus les encres `--ink-*` que les trois
canvas déclarent dans leur `<helmet>` (et que le brief §4 liste), et cinq tokens du
registre « moment » (`--moment-ink`, `--moment-ring`, `--moment-ring-strong`,
`--moment-rule`, `--moment-veil`), dont les valeurs étaient écrites en dur dans
`assets/styles/master.css`, et, depuis #283, les quatre couleurs d'équipe `--team-1` à
`--team-4` (ADR-056). **Un ré-export brut de `_ds/…/tokens/colors.css` les
écraserait** : les reporter en amont, dans le projet Claude Design, avant de recopier.
La palette claire du mur, faute d'artboard, vit dans `master.css` et non dans les tokens
([ADR-033](../doc/11-decisions.md)).

## Quel artboard pour quel ticket

| Ticket | Artboards |
|---|---|
| **MVP-04** (#5) — rejoindre par code | Joueur · Entrée · Entrée, pseudo pris · Moment code de reprise |
| **MVP-06** (#7) — lobby | Maître · Lobby nominal · Lobby vide · Lobby verrouillé — Joueur · Lobby |
| **MVP-11** (#12) — marché joueur | Joueur · Marché ouvert · Ticket déplié · Ticket erreur · Marché fermé · Marché réglé · Marché, mon duel · Moment +26 |
| **MVP-14** (#15) — desk greffier | Desk · Liste greffier · Saisie duel · Confirmation · Conflit |
| **MVP-16** (#17) — ton duel | Joueur · Ton duel annoncé · Ton duel en cours · Ton duel terminé |
| **MVP-17** (#18) — grille, classements, « Moi » | Joueur · Classements · Moi · Jeux |
| **MVP-18** (#19) — écran maître du tour | Maître · Grille du tour · Duel en cours, marché ouvert · Duel, paris fermés · Duel, verdict · Classement |
| **MVP-19** (#20) — desk commissaire | Desk · Direction · Générer le tour · Litiges — Maître · Paramètres de la partie — Joueur · Paramètres |
| **MVP-20** (#21) — équipes | Maître · Draft — Joueur · Draft capitaine |
| **MVP-21** (#22) — matchs d'équipe | Desk · Match d'équipe |
| **MVP-23** (#24) — votes 3·2·1 | Joueur · Vote |
| **MVP-24** (#25) — les cinq titres | Maître · Cérémonie, révélation · Cérémonie, attente · Cérémonie, champion absolu |
| **#227** — les écrans de victoire | Maître · Cérémonie, équipe championne · Cérémonie, meilleur créateur, et la célébration (rayons, confettis, trophée) de toute révélation. Le canvas de `design/` date d'avant : ces artboards ne sont que dans Claude Design |
| **#139** — clair le jour, sombre la nuit | Joueur · Paramètres, pour le seul contrôle « Thème ». **Le mur clair n'a pas d'artboard** : `Écran Maître.dc.html` ne dessine que le sombre, et la palette claire du registre « moment » a été proposée dans le code faute de maquette — à relire et à ré-exporter |
| **#169** — connexion de l'organisateur | Orga · Connexion · Lien envoyé |
| **#184** — lobby et « ton duel » repris | Joueur · Lobby · Ton duel annoncé · Ton duel en cours · Ton duel terminé |
| **#249** — un bug, une idée | Joueur · Entrée retours · Retour, saisie · Retour, envoyé, plus la ligne « Un bug, une idée ? » ajoutée à Joueur · Paramètres. Pas de capture d'écran ni de « Suivre sur GitHub » : le dépôt est privé (décision d'Oli, #249) |
| **#185** — « Je suis là » | Joueur · Ton duel annoncé (le bouton du bas) — Desk · Liste greffier |
| **#162** — le marché repris | Joueur · Marché ouvert · Ticket déplié · Ticket erreur · Marché fermé · Marché réglé · Marché, mon duel |
| **#186** — le moment « +26 » | Joueur · Moment +26 |
| **#187** — « Moi » en deux blocs | Joueur · Moi |
| **#188** — Paramètres | Joueur · Paramètres |
| **#189** — classements en onglets | Joueur · Classements |
| **#190** — le vote au toucher | Joueur · Vote |
| **#191** — l'onglet Jeux | Joueur · Jeux |
| **#192** — le code de reprise | Joueur · Entrée, pseudo pris · Moment code de reprise · Paramètres (ligne « Code de reprise ») |
| **#193** — le draft du capitaine | Joueur · Draft capitaine |
| **#194** — garder mon historique | Joueur · Moi (bouton du bas) · Paramètres (« Mon historique ») |
| **#212** — la première arrivée | Joueur · Info-bulle · Essentiel 1 · Essentiel 2 · Essentiel 3 |
| **#170** — mes évènements | Orga · Mes évènements vide · Mes évènements |
| **#172 à #175** — l'assistant et le tableau de bord | Orga · 1 Évènement · 2 Format · 3 Points et jetons · 4 Jeux · 5 Organisation · 6 Récap · Tableau de bord |
| **#211** — les e-mails | E-mail · Lien de connexion · Invitation (part en variante commissaire depuis #215 ; la variante greffier reste dans le gabarit) — E-mail · Invitation joueur, pas encore branchée |
| **#213** — le logo | `BetClash Logo.dc.html`, piste **1d** : « Le duel — BET contre CLASH, empilés » |

## Le contenu du dossier

| Fichier | Quoi |
|---|---|
| `Écran Maître.dc.html` | 12 artboards 1920×1080 — l'écran projeté |
| `Écran Joueur.dc.html` | 27 artboards 390×844 — le téléphone |
| `Desk.dc.html` | 8 artboards 390×844 (greffier, commissaire) + « Maître · Draft » en 1200×675. L'écran s'appelle « l'espace commissaire » depuis #247 : le mot « Desk » des artboards n'est plus un libellé à reprendre, ici comme dans `Organisateur Web.dc.html` (« le pilotage passe sur le Desk commissaire ») et les liens « Desk » des autres canvas. La table de #247 fait foi pour ces libellés |
| `Organisateur Web.dc.html` | 11 artboards 1280×800 : la connexion en clair, puis mes évènements, l'assistant en six étapes et le tableau de bord en sombre. Les emoji du canvas ne passent pas dans le Twig : l'appli dessine en Lucide (ADR-037) |
| `E-mails.dc.html` | 3 artboards 680 px, l'e-mail lui-même en 600 px, thème clair. Le gabarit est `templates/email/_layout.html.twig` : tableaux et styles en ligne, pas les tokens, qu'un client de messagerie ne lit pas |
| `BetClash Logo.dc.html` | les pistes de logo, d'un autre projet Claude Design ([*BetClash Logo*](https://claude.ai/design/p/46b6d1e3-4b3d-45e9-9f3f-305cbf07d980)). La retenue est la **1d** : `templates/_logo.html.twig` pour le mot, `public/favicon.svg` pour l'icône (B et C d'Anton vectorisés) |
| `_ds/olympiade-…/` | le design system importé : tokens, `styles.css`, son `readme.md` |
| `support.js` | le moteur de rendu du canvas, pour l'éditeur |
| `github.md` | marqueur de synchro Claude Design ↔ dépôt |
| `.thumbnail` | vignette du projet |

## Mettre à jour depuis Claude Design

Sur l'hôte, avec le MCP `claude_design` (auth : `/design-login`) :

```
DesignSync  list_files  projectId=cdcba241-a892-49f6-8909-1803e59127f8
DesignSync  get_file    projectId=…  path="Écran Maître.dc.html"
```

Ré-exporte le dossier ici et committe : c'est la seule voie par laquelle un agent en
conteneur verra un changement de maquette.
