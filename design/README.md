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

**Les deux ont divergé depuis #139**, et il faut le savoir avant de ré-exporter. Servir
le mode clair pour de bon a demandé deux choses que la source n'a pas : des valeurs
d'encre sous `[data-theme="light"]` pour les douze tokens de rôle qui portent du texte —
la source n'y redéfinit que les neutres et quatre voiles, ce qui laissait l'or à 1,6:1 sur
blanc — et cinq tokens neufs pour le registre « moment » (`--moment-ink`,
`--moment-ring`, `--moment-ring-strong`, `--moment-rule`, `--moment-veil`), dont les valeurs étaient écrites en
dur dans `assets/styles/master.css` et qu'un fond clair rendait invisibles. C'est déclaré
dans l'issue #139 et dans [ADR-033](../doc/11-decisions.md). **Un ré-export brut de
`_ds/…/tokens/colors.css` écraserait tout ça** : reporter les deux ajouts en amont, dans
le projet Claude Design, avant de recopier.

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
| **#139** — clair le jour, sombre la nuit | Joueur · Paramètres, pour le seul contrôle « Thème ». **Le mur clair n'a pas d'artboard** : `Écran Maître.dc.html` ne dessine que le sombre, et la palette claire du registre « moment » a été proposée dans le code faute de maquette — à relire et à ré-exporter |

## Le contenu du dossier

| Fichier | Quoi |
|---|---|
| `Écran Maître.dc.html` | 12 artboards 1920×1080 — l'écran projeté |
| `Écran Joueur.dc.html` | 20 artboards 390×844 — le téléphone |
| `Desk.dc.html` | 8 artboards 390×844 (greffier, commissaire) + « Maître · Draft » en 1200×675 |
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
