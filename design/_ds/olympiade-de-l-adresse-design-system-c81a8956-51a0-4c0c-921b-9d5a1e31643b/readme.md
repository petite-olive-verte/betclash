# BetClash Design System — thème "Olympiade de l'adresse"

## Contexte

**BetClash** est la plateforme : un produit générique qui héberge des évènements de paris entre amis. **"Olympiade de l'adresse"** (10–11 octobre 2026 pour l'édition 2) est le PREMIER évènement configuré sur BetClash — duels 1 contre 1 en système suisse le samedi, jeux en équipe le dimanche, paris mutuels à cotes variables en continu sur des jetons.

**Un seul design, pas un thème par évènement.** Un évènement n'apporte que du contenu — son nom, ses dates, ses jeux, ses joueurs — jamais une couleur ni une police. L'accent doré, l'Anton en display et tout le reste du système appartiennent à BetClash et s'appliquent tels quels à chaque évènement. `EventHeader` matérialise juste la hiérarchie de lecture (petit label "BetClash" au-dessus, nom de l'évènement en grand dans le display de l'app) — ce n'est pas un point d'injection de thème.

L'app est générique au-delà de la marque aussi : aucun nombre de joueurs, de tours, de duels ou d'équipes n'est en dur — voir la section Écrans plus bas, dessinée en deux configurations (6 et 24 joueurs) pour le prouver.

**Sources fournies**
- Règlement complet de l'Olympiade (langage visuel de départ de ce premier thème) : https://petite-olive-verte.github.io/jeux-de-l-adresse/
- Code source du règlement : https://github.com/petite-olive-verte/jeux-de-l-adresse (`index.html`, page statique sans dépendance)
- Captures de référence fournies par l'utilisateur (dossier `refs/`) : Winamax (desktop, football, mobile) pour le registre "marché" ; Kahoot (join, podium, desktop, mobile, réponses, résultats) pour le registre "moment"
- Aucun nom, logo ou charte n'a été fourni pour BetClash lui-même au moment de la rédaction — le wordmark (`thumbnail.html`, `EventHeader`, `CreateEventScreen`) est un texte neutre en attendant une charte réelle.

## La tension centrale

L'app superpose deux registres opposés sur les **mêmes tokens** :
- **Marché** — dense, informatif (liste de duels, cotes, solde, classements). Inspiré de Winamax : bloc de cote à 3 boutons blancs (libellé petit / cote grosse et colorée) adapté en 2 camps, panier de paris persistant, badge "X parieurs" accroché à la cote, live avec chrono, onglets pilules.
- **Moment** — spectaculaire, plein écran, une seule information. Inspiré de Kahoot : fond de marque saturé, podium à marches inégales, pastille de rang colorée. Réservé aux écrans de révélation — jamais pour l'écran de marché, qui doit tenir 70 duels à l'écran.

## Continuité visuelle

Repris tel quel du règlement : fond `#0b0d12`, surfaces `#141821` / `#1b2029`, bordures `#272e3c`, or `#f5c542` en accent, vert `#35d07f` pour les jetons, Anton en display capitales, Inter en texte, cartes à radius 14px. J'ai étendu cette base (voir `tokens/colors.css`) pour séparer des rôles de couleur que le règlement ne distinguait pas encore : vert "cote qui monte" ≠ vert "validé", rouge "cote qui baisse" ≠ rouge "erreur" — chacun son token, jamais partagés.

## Index du projet

- `styles.css` — point d'entrée, importe tout `tokens/`
- `tokens/` — `colors.css`, `typography.css`, `spacing.css`, `effects.css`
- `components/`
  - `core/` — Button, Badge, BalancePill, EventHeader
  - `betting/` — OddsButton, DuelCard, BetSlip
  - `leaderboard/` — LeaderboardTable, LeaderboardTabs
  - `moment/` — Podium, Countdown
  - `forms/` — ScoreEntry
  - `feedback/` — EmptyState
- `ui_kits/olympiade/` — `index.html` (kit interactif : page d'annonce en white mode + écran BetClash "créer un évènement" + 5 écrans de l'Olympiade × mobile/web × 2 configurations), `data.js`, `AnnounceScreen.jsx`, `CreateEventScreen.jsx`, `DuelsScreen.jsx`, `BetPanelScreen.jsx`, `LeaderboardsScreen.jsx`, `ScoreEntryScreen.jsx`, `RevealScreen.jsx`
- `guidelines/` — spécimens de fondations (couleurs, type, espacement)
- `refs/` — captures Winamax / Kahoot fournies en référence (non redistribuées comme actifs de marque)
- `SKILL.md` — version portable pour Claude Code

## Composants

Aucune source (codebase, Figma) ne définissait un inventaire de composants pour cette app — c'est un système construit de zéro à partir du règlement et des références. L'inventaire ci-dessus est dimensionné aux besoins réels de l'app (registre marché + registre moment), pas un set générique.

## Intentional additions

- `EmptyState` : nécessaire pour les états vides/transitoires explicitement demandés (avant le premier duel, avant un pari, égalité parfaite) — absent des références mais requis par le brief.
- `LeaderboardTabs` : les onglets pilules de Winamax appliqués à la navigation entre les 4 classements.
- `EventHeader` et `CreateEventScreen` : nécessaires pour montrer où et comment le nom de l'évènement s'insère dans le design fixe de BetClash — sans source à copier, dimensionnés au strict besoin de cette distinction contenu/design.

## CONTENT FUNDAMENTALS

- **Langue** : français, tutoiement systématique ("tu paries", "tu mises ce que tu veux"). Ton direct, oral, jamais corporate.
- **Registre** : phrases courtes et déclaratives dans les règles ("Ça ne vaut jamais le coup. C'est fait pour."), avec quelques pointes d'humour sec plutôt que de l'enthousiasme forcé — pas de "Félicitations !" ou de points d'exclamation en rafale.
- **Chiffres et unités** : toujours explicites et au singulier/pluriel correct — "10 jetons", "20 % de ta cagnotte", cotes en virgule française ("2,35", jamais "2.35").
- **Emoji** : utilisés, mais seulement comme glyphe fonctionnel devant un titre ou une ligne de format (🎯 👥 🎲 🏅 🏆 pour les 5 titres ; ⚙️ 📖 🏆 👥 ⏱️ pour le format "proposer un jeu") — jamais en décoration de phrase.
- **Pas de jargon produit** : "cagnotte", "cote", "jetons", "duel", "manche" — vocabulaire de jeu de société, pas de startup.

## VISUAL FOUNDATIONS

- **Couleurs** : fond quasi noir (#0b0d12), deux niveaux de surface légèrement plus clairs, un seul accent doré. Pas de dégradés criards, pas de violet/ambiance casino (explicitement écarté par le brief). Les seuls dégradés autorisés sont des lavis très subtils (`--gold-wash`, halos radiaux à 10-16% d'opacité) pour les cartes "règle" ou "moment" — jamais un dégradé multicolore.
- **Typographie** : Anton (capitales, poids unique) pour tout titre, cote héroïque, ou révélation ; Inter pour tout le reste. Deux échelles distinctes : une dense pour le marché (11–30px), une display pour le moment (32–140px, `clamp()`).
- **Chiffres qui bougent** : `font-variant-numeric: tabular-nums` obligatoire sur cotes, soldes, chronos (classe utilitaire `.tnum`) — règle non négociable du brief.
- **Espacement** : échelle 4/8/12/16/20/24/32/40/48/64/80px. Radius 8 (petit), 14 (carte standard, hérité du règlement), 20 (feuilles/panneaux plein écran), pill (boutons, badges).
- **Fonds** : pas d'imagerie photo, pas de motif répétitif, pas de texture grain. Le registre "moment" utilise un dégradé radial saturé (`--moment-bg` → `--moment-bg-2`) comme seul "décor" — pas d'illustration dessinée à la main.
- **White mode** : les pages publiques (annonce d'un évènement, accueil avant connexion) passent sur `[data-theme="light"]` — mêmes tokens sémantiques (accent doré, jetons verts, etc.), neutres inversés (fond blanc `#ffffff`, surfaces `#f7f6f2`/`#eeece4`, texte quasi noir). Le produit connecté (marché dense) reste sombre par défaut ; le white mode est réservé aux pages où l'on n'a pas encore de solde à afficher.
- **Cartes** : surface `--surface`, bordure 1px `--line`, radius 14px, ombre portée discrète vers l'intérieur en haut (liseré blanc à 3%) + ombre externe douce. Jamais de bordure colorée à gauche façon accent-bar.
- **Boutons** : forme pilule systématique. Primaire = plein or, texte quasi-noir. Pas de bouton "outline arc-en-ciel".
- **Survol / appui** : pas de survol distinct sur mobile ; sur desktop, les onglets et liens de nav passent en `--surface-2` avec bordure `--line`. À l'appui, `scale(.97)` sur les boutons — pas de changement de couleur brutal.
- **Ombres** : discrètes, jamais de glow coloré sauf `--shadow-gold-glow` réservé à un état de sélection fort (rare).
- **Transparence / flou** : `--backdrop-blur` (saturate+blur) réservé à une barre de nav sticky en haut d'écran dense — pas de glassmorphism généralisé.
- **Animation** : minimale — transitions `120–420ms`, easing `cubic-bezier(.16,1,.3,1)` (sortie franche, pas de bounce). Le badge "live" pulse doucement (opacité), rien d'autre ne rebondit.
- **Densité** : le registre marché est volontairement dense (cartes empilées, texte 12,5–16,5px) ; le registre moment est volontairement pauvre (une info, texte énorme).

## ICONOGRAPHIE

- Le règlement utilise l'**emoji natif** comme seul système d'icônes (🎯 pour "duels", 👥 pour "équipes", 🎲 pour "paris", 🏅/🏆 pour les titres, ⚙️ 📖 ⏱️ pour le format de jeu). Ce système est repris tel quel — pas de police d'icônes, pas de set SVG (Lucide/Heroicons) introduit par défaut.
- Aucun logo n'a été fourni pour "Olympiade de l'adresse" — l'identité actuelle est un **wordmark typographique** (Anton, capitales, sur deux lignes) tel qu'utilisé sur la page de règlement. Je n'ai pas dessiné de logo de substitution : partout où une marque serait attendue, c'est ce wordmark qui apparaît (voir `thumbnail.html`, en-têtes des écrans).
- Les captures Winamax/Kahoot dans `refs/` sont des références de composition, pas des actifs à réutiliser — aucune icône ni image n'en a été extraite.

## Polices

Anton et Inter sont chargées depuis Google Fonts (`tokens/typography.css`) — ce sont déjà les polices exactes utilisées par le règlement, pas une substitution. Aucun fichier `.ttf`/`.woff` n'a été fourni ; si vous voulez les auto-héberger, transmettez les fichiers et je les intégrerai en `@font-face` local.

## Caveats

- Pas de charte réelle fournie pour BetClash au-delà du nom : le chrome utilise le même doré/Anton que le reste du système. Si vous avez une charte BetClash distincte à venir, dites-le.
- Composants et écrans sont construits de zéro (aucun Figma/codebase produit fourni) — à faire relire vis-à-vis de vos préférences réelles d'utilisation (ex. faut-il des avatars/photos de joueurs ? un mode sombre est-il la seule option, ou faut-il un thème clair pour le vidéoprojecteur ?).
- Les écrans du kit sont des maquettes cliquables simplifiées (pas de backend, pas de vraie horloge de paris) — à valider avant tout développement.

**Prochaine étape utile** : dites-moi si la séparation BetClash/évènement vous convient (notamment : le sélecteur d'évènement doit-il vivre dans l'en-tête partout, ou seulement sur l'accueil ?) avant que je l'applique aux écrans restants (accueil équipes, page jeu/parrain, historique de mises).
