# 15 — Les maquettes : où elles vivent, comment les lire

Le [brief de design](14-design-brief.md) dit **ce qu'on veut dessiner**. Ce document dit
**où sont les dessins** et ce qu'il faut en respecter quand on les traduit en Twig.

## 1. La source

Les maquettes sont **dans le dépôt**, sous [`design/`](../design/) :

| Canvas | Contenu |
|---|---|
| `design/Écran Maître.dc.html` | 12 artboards 1920×1080 : lobby, grille du tour, duel + marché, classement, cérémonie |
| `design/Écran Joueur.dc.html` | 20 artboards 390×844 : entrée par code, lobby, ton duel, marché, ticket de pari, « Moi » |
| `design/Desk.dc.html` | 8 artboards 390×844 : greffier, commissaire — plus le draft d'équipes côté maître |

`design/README.md` dit comment lire un `.dc.html` et **quel artboard répond à quel
ticket**. Le design system importé par ces canvas est sous
`design/_ds/olympiade-de-l-adresse-design-system-c81a8956-51a0-4c0c-921b-9d5a1e31643b/`.

Elles y sont parce qu'**un agent sandcastle n'a pas le MCP Claude Design** : il tourne
dans un conteneur sans accès authentifié à claude.ai. Un canvas qui n'est pas commité
n'existe pas pour lui, et il dessinera de mémoire.

### Les tenir à jour

L'amont reste le projet Claude Design `cdcba241-a892-49f6-8909-1803e59127f8` —
*Formulaire de cadrage Betclash*
👉 https://claude.ai/design/p/cdcba241-a892-49f6-8909-1803e59127f8

Depuis Claude Code sur l'hôte, avec le MCP `claude_design` (auth : `/design-login`) :

```
DesignSync  list_files  projectId=cdcba241-a892-49f6-8909-1803e59127f8
DesignSync  get_file    projectId=…  path="Écran Maître.dc.html"
```

Puis ré-exporte dans `design/` et **committe** : c'est la seule voie par laquelle un
agent en conteneur verra la maquette changer.

## 2. Ce qui est déjà dans le dépôt

Les tokens sont rapatriés dans `assets/styles/` (emplacement AssetMapper prévu par MVP-01) :

```
assets/styles/app.css          point d'entrée, importe les quatre fichiers de tokens
assets/styles/tokens/colors.css      couleurs par rôle + white mode
assets/styles/tokens/typography.css  Anton / Inter, deux échelles, .tnum
assets/styles/tokens/spacing.css     échelle 4→80, radius, conteneurs
assets/styles/tokens/effects.css     ombres, easing, durées, reset
```

Ce sont les **mêmes** tokens que la page vitrine de l'Olympiade. Un écran ne définit pas
sa propre couleur ni sa propre taille : il pioche dedans.

## 3. Les règles non négociables du système

Reprises du `readme.md` du design system. Elles expliquent des choix qui, sans contexte,
ressemblent à des doublons inutiles.

### Des tokens délibérément séparés

| Ne pas confondre | Pourquoi |
|---|---|
| `--jeton` ≠ `--success` | Un solde n'est pas une validation. Le vert du solde et le vert du « pari placé » sont deux verts. |
| `--market-up` ≠ `--success` | Une cote qui monte n'est pas une réussite ; c'est un mouvement. |
| `--market-down` ≠ `--error` | Une cote qui baisse n'est pas une erreur. |
| `--ink-terrain` (points, duels, équipes) ≠ `--jeton` | Le terrain remplit la cagnotte ; la cagnotte ne remplit jamais le terrain. |

### Deux registres, jamais mélangés sur une même surface

- **« Marché »** — dense, informatif, 11 → 30 px. Écran joueur et desk. Doit tenir 70 duels.
- **« Moment »** — plein écran, une seule information, 32 → 140 px, fond saturé
  (`--moment-bg` → `--moment-bg-2`). Écran maître, plus le règlement d'un pari et la
  révélation d'un titre côté joueur — brièvement.

### Le reste

- `font-variant-numeric: tabular-nums` (classe `.tnum`) sur **toute** valeur qui bouge :
  cote, solde, chrono. Sinon les chiffres sautent.
- **Anton** en capitales pour tout titre, cote héroïque, révélation. **Inter** partout ailleurs.
- Boutons en **pilule**, primaire plein or, texte quasi noir `#181205` — dans les deux
  modes : l'or ne change pas en clair. Appui = `scale(.97)`.
- Cartes : `--surface`, bordure 1 px `--line`, radius 14 px, `--shadow-card`.
  **Jamais** de barre d'accent colorée à gauche.
- Icônes = **Lucide**, comme la page publique de l'évènement : trait de 1,75 en épaisseur
  absolue, `currentColor`, rendues inline par `icon('clé')` — une **clé sémantique** par
  notion (`duel` la cible, `team` le groupe, `match` les épées, `game` les dés, `medal`,
  `trophy`…), jamais le nom du dessin (#165, ADR-037). Pas de police d'icônes. Toujours une
  icône **fonctionnelle**, en tête d'un élément — titre, état, bouton qui agit, bloc vide ou
  refus — et suivie de son mot ; jamais en décoration au milieu d'une phrase (#149,
  ADR-031). Les **avatars** restent des emoji : ce sont des identités, pas des icônes.
- Animation minimale : 120 → 420 ms, easing `cubic-bezier(.16,1,.3,1)`. Seul le badge
  « live » pulse.
- Pas de photo, pas de motif, pas de grain, pas de dégradé multicolore.
- Le mode clair (`[data-theme="light"]`) est servi sur **tous** les écrans, le mur
  compris, pendant les heures claires de la partie ; le sombre le reste du temps (#139).
  Le joueur passe outre depuis « Moi ». La règle d'avant — mode clair réservé aux pages
  publiques, produit connecté toujours sombre — est remplacée par la décision de
  l'organisateur du 28 septembre 2026.

## 4. Le ton

Français, **tutoiement systématique** (« tu paries », « tu mises ce que tu veux »).
Phrases courtes et déclaratives, humour sec plutôt qu'enthousiasme. Pas de
« Félicitations ! », pas de rafale de points d'exclamation.

Chiffres explicites, accord correct : « 10 jetons », « 20 % de ta cagnotte ».
Cotes en **virgule française** : `2,35`, jamais `2.35`.

Vocabulaire de jeu de société — cagnotte, cote, jetons, duel, manche — jamais de jargon
produit. Voir [12-glossaire.md](12-glossaire.md).

## 5. Points laissés ouverts par le design system

À trancher avant d'implémenter les écrans concernés :

- Faut-il des avatars ou photos de joueurs ?
- ~~L'écran maître est-il sombre en toutes circonstances, ou faut-il une variante claire
  selon le vidéoprojecteur de la salle ?~~ **Tranché (#139)** : il suit l'heure de la
  partie comme les autres écrans, et le commissaire peut le forcer depuis « L'écran »
  quand la salle ou le vidéoprojecteur l'exigent. La maquette claire du mur reste à
  dessiner — le code en porte une proposition.
- Le sélecteur d'évènement vit-il dans l'en-tête partout, ou seulement sur l'accueil ?

Les écrans du kit sont des maquettes cliquables simplifiées : pas de backend, pas de
véritable horloge de paris.
