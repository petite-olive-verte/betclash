# BetClash — Brief de design (à donner à Claude Design)

> Ce document est autonome : il contient tout ce qu'il faut pour dessiner les écrans de BetClash sans lire le reste de la doc. Il prolonge le design system déjà utilisé sur la page vitrine de l'Olympiade de l'adresse (même tokens, mêmes registres).

---

## 1. Le produit en trois phrases

BetClash transforme une rencontre entre amis en tournoi : duels, équipes, classements en direct. Ceux qui ne jouent pas **parient** avec des jetons virtuels sur les duels des autres ; personne ne fixe les cotes, **ce sont les mises qui les font**. Règle d'or : le terrain remplit la cagnotte, la cagnotte ne remplit jamais le terrain.

Premier évènement : Olympiade de l'adresse, 10 & 11 octobre 2026, ~30 participants, deux jours (samedi duels, dimanche équipes), une salle, un projecteur.

## 2. Ce qu'on attend de Claude Design

Les écrans, **dans cet ordre d'importance** :

1. **L'écran maître** (projeté) — 5 vues : lobby, grille du tour, duel en cours + marché, classement, cérémonie.
2. **Le marché d'un duel côté joueur** + **le ticket de pari** — l'UX signature.
3. **Le lobby côté joueur** et l'entrée par code.
4. **La saisie de score du greffier**.

Puis, si le temps le permet : « ton duel », le draft (maître + capitaine), la fiche joueur « Moi », les classements, le vote 3·2·1, l'onglet direction du commissaire.

Livrables : un canvas par écran avec ses états (vide / nominal / erreur / succès), en clair **et** en sombre pour **tous** les écrans, l'écran maître compris (#139) — sa version claire reste à dessiner. Composants réutilisables identifiés (voir §7).

## 3. Trois surfaces, deux registres

| Surface | Appareil | Distance de lecture | Registre | Rôle |
|---|---|---|---|---|
| **Écran maître** | Projecteur / TV 16:9, 1920×1080 | 3 à 8 mètres | **« moment »** | Spectacle. Zéro interaction. Doit se lire depuis le fond de la salle en 2 secondes. |
| **Écran joueur** | Téléphone, portrait, 390×844 de référence | 30 cm | **« marché »** | Toutes les actions. Une main, dehors, parfois au soleil. |
| **Desk** (greffier / commissaire) | Téléphone ou tablette | 30 cm | « marché », variante dense | Saisie et arbitrage. Gros boutons, peu de texte. |

Les deux registres viennent du design system :

- **« Moment »** : `--moment-bg`, `--moment-bg-2`, `--moment-ink`, `--moment-gold`, `--display-xl` … `--display-sm`, `--shadow-gold-glow`. Fonds saturés pleine largeur, texte « lu à 3 mètres », or pour ce qui compte. Le champ est violet sombre dans les deux modes, comme dans les maquettes : une vue du registre porte `data-theme="dark"` et reprend la palette sombre sous un écran clair (#158).
- **« Marché »** : `--surface`, `--surface-2`, `--surface-3`, `--text-*`, `--line`, cartes et listes, `--shadow-card`. Dense, clair, tabulaire.

Une surface ne mélange pas les deux registres — sauf un **moment** sur l'écran joueur : le règlement d'un pari (« +26 ») et la révélation d'un titre passent brièvement en registre « moment » plein écran.

## 4. Tokens (existants — ne pas en inventer)

### Couleur, par rôle

| Token | Rôle | Règle |
|---|---|---|
| `--jeton`, `--jeton-wash`, `--ink-jeton` | Tout ce qui est **jetons / paris / marché** | Vert-jeton. **N'est pas** `--success`. Un solde n'est pas une validation. |
| `--ink-terrain` | Tout ce qui est **points / duels / équipes** (le sportif) | Duels et équipes partagent une encre : ils alimentent le même classement. |
| `--market-up`, `--market-down` | Mouvement d'une cote | ↑ / ↓. `--market-down` **n'est pas** `--error`. |
| `--ink-loss` | Une mise perdue | Ajoutée pour ça. |
| `--gold`, `--gold-strong`, `--gold-line`, `--gold-wash`, `--moment-gold` | Ce qui compte : titres, vainqueur, la règle d'or | Réservé. Si tout est doré, rien ne l'est. |
| `--rank-1`, `--rank-2`, `--rank-3`, `--ink-rank-1`, `--ink-rank-3` | Podium | |
| `--team-1`, `--team-2`, `--team-3`, `--team-4` | Couleur d'une équipe, par rang (#283, ADR-056) | Pastille ou filet, jamais un texte ; hors des teintes de l'or, du jeton, des cotes et des rangs |
| `--success`, `--error`, `--info` + `-wash` | États d'interface (formulaire validé, erreur de saisie) | Jamais pour de l'argent ni du sport. |
| `--ink-brand`, `--ink-info`, `--ink-meta` | Icônes par rôle | |
| `--text`, `--text-muted`, `--text-faint` | Hiérarchie du texte | |
| `--moment-bg`, `--moment-bg-2`, `--moment-ink`, `--moment-ring`, `--moment-ring-strong`, `--moment-rule`, `--moment-veil` | Le registre « moment » : son champ, et ce qui se pose dessus | Les cinq derniers sont nés avec #139 : la feuille du mur écrivait ces couleurs en dur, et un champ clair les rendait invisibles |

Contraintes de contraste connues : les encres claires sont calibrées pour des **icônes** (3,2:1). `--ink-jeton` ne tient pas 4,5:1 en petit texte sur fond teinté — **l'anneau ou la puce porte la couleur, le mot porte le contraste** (texte en `--text`).

En mode clair, le bloc `[data-theme="light"]` est **celui du design system**, sans ajout : il ne redéfinit que les neutres et les voiles. L'or, le jeton, les cotes, les rangs, les ombres et `--focus-ring` gardent leur valeur — le bouton primaire reste or vif, texte quasi noir. Ce qui doit se lire sur une carte claire passe par une encre `--ink-*`, dont les maquettes donnent la valeur claire (`--ink-jeton` #17855a, `--ink-terrain` #2f6fb8, `--ink-loss` #c04848, `--ink-rank-1` #a67c00, `--ink-rank-3` #a8642a) : un solde, un gain, des points, une perte. #139 avait d'abord assombri les tokens de rôle eux-mêmes — l'or était devenu un ambre brun et les boutons portaient du blanc — ce qui sortait tous les écrans du design system ; c'est défait. Sur le **mur**, le registre « moment » (lobby, duel, match, vote, cérémonie) reste violet sombre dans les deux modes, comme dans les maquettes : sa vue porte `data-theme="dark"`. Seules ses vues denses (grille, draft, classement), qui n'ont pas d'artboard clair, gardent cette palette calculée, cantonnée à `[data-theme="light"] .master--dense` dans `assets/styles/master.css`, en attendant leur maquette (#158).

### Typographie

`--font-display` (titres, chiffres géants du maître), `--font-body`, `--font-mono` (codes de partie, identifiants). Échelles `--display-xl/lg/md/sm` pour le maître, `--text-xl … --text-micro` pour le joueur. Interlignes `--lh-tight … --lh-loose`, `--tracking-wide/widest` pour les libellés en capitales.

**Tout chiffre qui bouge est en `tabular-nums`** (classe `.tnum`) : cotes, soldes, scores, compte à rebours. Sans ça, l'interface tremble à chaque tick.

### Espacement, formes, effets

`--sp-1 … --sp-7`, `--gutter-mobile`, `--gutter-web`, `--container-mobile`, `--container-web`. Rayons `--radius-sm/md/lg/pill`. Ombres `--shadow-card`, `--shadow-float`, `--shadow-gold-glow`. Durées `--dur-fast/base/slow`, `--ease-out`. `--backdrop-blur` pour le ticket flottant.

Icônes : **Lucide**, encrées par rôle (`dice` → jeton, `target` et `team` → terrain, `trophy`/`medal` → or, `book`, `gear`, `clock`).

## 5. Principes d'interface

1. **La couleur redit la règle.** Vert-jeton = marché, encre terrain = sport, or = ce qu'on gagne. Un écran où l'on voit les deux économies côte à côte (fiche joueur) doit les rendre visiblement distinctes.
2. **Le maître annonce, le joueur agit.** Jamais de bouton sur le maître ; jamais de spectacle sur le joueur sauf les moments (§3).
3. **Honnêteté sur les cotes.** En pari mutuel la cote finale est celle de la fermeture. On écrit « cote actuelle », « gain potentiel », jamais « ta cote ». L'exemple doit toujours montrer le gain **et** la perte.
4. **Lisible d'un pouce, dehors.** Cibles ≥ 48 px, contraste fort, pas d'info portée par la couleur seule, pas de geste caché (swipe) pour une action importante.
5. **Rien ne saute sans raison.** Une cote qui change pulse 600 ms avec sa flèche ; un participant qui entre glisse ; un règlement célèbre. Le reste ne bouge pas. `prefers-reduced-motion` respecté.
6. **Deux modes, une seule règle pour tous les écrans.** Téléphone, desk, mur et pages d'avant l'entrée sont **clairs le jour et sombres la nuit**, à deux bornes réglées dans `config/betclash.yaml` et lues dans le fuseau de la partie : toute la salle bascule au même moment, et ni le réglage de l'appareil ni l'heure du soleil n'entrent en compte. Le mode est posé par le serveur sur `<body>`, en `data-theme`. Le **joueur** passe outre depuis sa page « Moi » — clair, sombre, ou l'heure de la partie — et son choix tient d'une page à l'autre et le lendemain. Le **mur** n'a pas de réglage joueur ; le commissaire seul peut le forcer, depuis « L'écran » du desk, pour rattraper une salle tamisée ou un vidéoprojecteur faible. Décision de l'organisateur du 28 septembre 2026 (#139), qui remplace « écran joueur clair par défaut, maître toujours sombre ».

## 6. Les écrans, un par un

### 6.1 Écran maître — lobby

- Le **code de partie** en `--display-xl`, `--font-mono`, au centre (6 caractères, ex. `K7PM3X`), le QR à côté, l'URL courte en dessous (`betclash.app/j/K7PM3X`).
- Grille d'avatars + pseudos qui se remplit ; compteur « 23 dans la partie ». Un nouvel arrivant entre avec une animation d'apparition et se place en dernière position.
- Pied : nom de l'évènement, édition, compte à rebours jusqu'au lancement.
- États : vide (0 participant), plein (40, la grille densifie), lobby verrouillé (le code disparaît, « lobby fermé »).

### 6.2 Écran maître — grille du tour

- Titre : « Tour 3 · Palet breton » — le jeu est celui du tour, annoncé une fois (ADR-018). Une carte par duel : les deux pseudos + avatars, le rang de passage (« Passage 2 »), l'état (à venir / en cours avec score / terminé avec vainqueur en or).
- Chaque carte porte la **cote actuelle** de chaque camp en `.tnum` et une mini barre de répartition (« 78 % »).
- 12 à 20 cartes doivent tenir sur un 1080p sans défiler : trois colonnes, cartes compactes.

### 6.3 Écran maître — duel en cours + marché

La vue phare. Plein écran sur **un** duel :
- Les deux joueurs face à face (avatar grand, pseudo, rang actuel), le score en manches au centre en `--display-xl`, le jeu et le rang de passage en petit.
- Sous chaque joueur : sa cote en grand, la part des jetons en barre pleine largeur (Alice 78 % | Bob 22 %), le total de la cagnotte.
- Bandeau bas : le **feed** — « Bob vient de lâcher 20 jetons sur l'outsider », « +26 pour Zoé » — défilant, trois items visibles.
- Quand le marché ferme : les cotes se figent, un tampon « paris fermés ». Au verdict : le vainqueur passe en or, les gagnants du marché apparaissent (« 4 parieurs, +112 jetons distribués »), célébration si gros gain.

### 6.4 Écran maître — classement

- Individuel : rang, avatar, pseudo, points (`.tnum`), tendance (↑2). Podium en `--rank-*`. Passage animé quand un rang change.
- Variantes : par équipe, parieurs (net des paris en jetons, encre jeton), créateurs (votes).
- Le bandeau des **décisions du commissaire** (annulation, pénalité, boost) apparaît ici, sobre, pour la transparence.

### 6.5 Écran maître — cérémonie

- Un titre à la fois : nom du titre en or, révélation 3e → 2e → 1er, `--shadow-gold-glow`, puis le champion absolu avec les quatre classements qui convergent (reprendre le schéma « convergence » de la page vitrine).
- Entre deux titres : écran d'attente sobre avec le nom du prochain titre.

### 6.6 Écran joueur — entrer et lobby

- `/j/K7PM3X` : un seul champ « pseudo » (autofocus), un choix d'avatar (grille de ~24), un choix « je joue / je regarde », un bouton. Le code est pré-rempli et modifiable. Erreurs : pseudo pris → « c'est toi ? » avec le code de reprise à 4 chiffres ou « demander au commissaire ».
- Après l'entrée, **une fois, en grand** : « Ton code de reprise : 4821 — note-le ». Puis le lobby : mon avatar, **ma cagnotte : 100 jetons** (première chose visible, en vert-jeton), la liste des autres, le programme, le compte à rebours.

### 6.7 Écran joueur — le marché d'un duel

- En-tête : les deux joueurs, jeu, rang de passage, statut (paris ouverts · en cours · terminé), face-à-face passé s'il existe.
- Deux **grandes tuiles de camp** côte à côte : pseudo, cote actuelle en `.tnum` avec flèche ↑↓ et pulsation, part en % et barre. Toucher une tuile = l'ajouter au ticket.
- Cagnotte totale, « les plus pariés », derniers coups du feed pour ce duel.
- États : ouvert · fermé (tuiles grisées, « dernières cotes ») · réglé (camp gagnant en or, mon résultat en +/−) · remboursé (bandeau motif) · c'est mon duel (tuiles désactivées : « tu ne paries pas sur ton propre duel »).

### 6.8 Écran joueur — le ticket de pari

Le composant signature. **Persistant en bas de l'écran**, `--backdrop-blur`, `--shadow-float` :
- Replié : « 1 sélection · Bob @ 2,86 » + bouton.
- Déplié : sélection (duel, camp, cote actuelle), champ mise avec raccourcis (5 · 10 · max), **plafond restant** (« 20 max sur ce duel »), **gain potentiel** (`ceil(mise × cote)`, mention « selon la cote actuelle »), solde après mise, bouton « Miser 10 ». Erreurs inline : plafond dépassé, solde insuffisant, marché fermé pendant la saisie.
- Après validation : confirmation courte, le ticket se replie, la cote sur la page bouge (ma propre mise l'a fait bouger — le montrer, c'est expliquer le mutuel).
- Mes mises actives sur ce marché : listées dans le ticket, avec « retirer » tant que c'est ouvert.
- Conçu pour accueillir plusieurs sélections plus tard (combinés v2) : la liste est déjà une liste.

### 6.9 Écran joueur — « ton duel »

Écran qui **prend le focus** quand mon duel est annoncé : adversaire (avatar, rang, face-à-face), jeu (règle en 3 lignes, dépliable), rang de passage, « les paris sur ton duel » en lecture seule (je ne peux pas miser mais je peux voir que 70 % ne croient pas en moi). Pendant le duel : score en manches en direct. Après : résultat, points gagnés (encre terrain), jetons gagnés (encre jeton) — **deux lignes distinctes**.

### 6.10 Écran joueur — Moi

Deux blocs séparés visuellement : **Terrain** (points, rang, historique des duels) et **Cagnotte** (solde, mes paris en cours / réglés, bilan paris, plus gros gain, taux de réussite). Mon équipe, mes jeux proposés. Bouton « garder mon historique » (compte).

Un bloc **Affichage** ferme la page : trois pilules — clair, sombre, l'heure de la partie — reprises de l'artboard « Joueur · Paramètres ». C'est le seul réglage du téléphone, et il vaut pour toutes ses pages, desk compris (#139, §5.6).

### 6.11 Écran joueur — classements, jeux, vote

- Classements : onglets individuel / équipes / parieurs / créateurs ; ma ligne épinglée en haut.
- Jeux : catalogue en cartes (nom, matériel, durée, format), « proposer un jeu » avec les cinq contraintes chiffrées affichées (< 10 min, ≤ 10 €, 1 min, adresse, score net).
- Vote : trois emplacements 3 · 2 · 1, on y glisse trois jeux ; mon propre jeu est grisé « pas le tien ».

### 6.12 Draft

- Maître : N colonnes (équipes) avec le capitaine en tête, les choix qui tombent un par un, « au tour de : Alice » en haut, les joueurs restants en bas.
- Capitaine (téléphone) : « c'est à toi », liste des joueurs libres triés par classement avec rang et points, un tap pour choisir, confirmation.
- Les autres : « Bob rejoint l'équipe Alice », mon équipe qui se forme.

### 6.13 Desk — saisie greffier

- Liste des duels du tour dans l'ordre de passage, état, filtre « à saisir ».
- Écran d'un duel : les deux pseudos, score en manches en grand, **deux boutons géants** « Manche pour Alice » / « Manche pour Bob » (moitié d'écran chacun), « annuler la dernière manche » en petit. Au dernier point : « Alice gagne 3–1 — confirmer ». Conflit : « déjà saisi par Karim il y a 10 s ».
- Match d'équipe : idem + choix du meilleur joueur avant confirmation.

### 6.14 Desk — direction (commissaire)

- Phase active et « phase suivante » avec la liste de ce qui sera fermé/perdu.
- « Générer le tour » → aperçu des duels, avertissements de relaxation, échanger deux joueurs, « publier ».
- Litiges : annuler un duel (motif, rejouer ?), pénalité, corriger un score, booster un marché — chaque action a un champ motif obligatoire et une note « visible de tous ».
- Demandes de reprise de session à valider.
- « Écran » : choisir la vue du maître, suivre un duel, et **forcer le mode du mur** — clair, sombre, ou l'heure de la partie (#139). Le mode auto au sens d'une alternance temporisée reste coupé.

## 7. Composants à extraire

| Composant | Utilisé dans | Variantes |
|---|---|---|
| `Avatar` | partout | xs → xl, avec rang, avec équipe (liseré couleur) |
| `Odds` (cote) | marché, grille, maître | taille, flèche ↑↓, pulsation, figée |
| `ShareBar` (répartition) | marché, grille, maître | 2 camps, N camps (annexes) |
| `CampTile` | marché joueur | ouvert, sélectionné, fermé, gagnant, perdant, désactivé |
| `BetSlip` | joueur | replié, déplié, erreur, confirmé |
| `TokenAmount` / `PointAmount` | partout | signe, taille, encre jeton vs terrain |
| `DuelCard` | grille, « ton duel », historique | à venir, en cours, terminé, annulé |
| `RankingRow` | classements | podium, ma ligne, tendance |
| `FeedItem` | feed joueur, maître | gros coup, outsider, gain, boost, décision |
| `Countdown` | lobby, maître | (existe déjà dans le DS) |
| `JoinCode` | maître, entrée | affichage, saisie |
| `BigButton` | desk | primaire, destructif, avec confirmation |
| `PhaseBanner` | joueur, desk | phase active, ce qui vient |
| `DeskPart` | desk : Les jeux, Les tours, Les duels, Les matchs | 🎯 Duel 1v1 · ⚔️ Duel équipes ; en onglets dans Les tours, en sections dans Les jeux, en interrupteur à deux positions dans Les duels et Les matchs (#149, #163) |
| `DeskBar` | desk, toutes les sections | Barre fixe en bas : Tours, Saisie, Écran, Direction, « Plus » ouvre en feuille les sections du jour du commissaire (#163, #257). « Ma partie » en haut à droite de l'en-tête ramène à l'écran joueur |
| `StateIcon` | desk | `pending` à venir ou publié · `live` en cours · `done` terminé · `cancelled` annulé, toujours suivi de son mot ; `rounds` générer · `publish` publier · `write` saisir · `empty` rien à faire · `lock` ce qui bloque — les clés de `icon()` (#165) |
| `Moment` | joueur | règlement d'un pari, révélation d'un titre |
| `Switch` (choix en pilules) | Moi (affichage), desk (mode du mur, taille des équipes, rejeu d'un litige) | 2 ou 3 choix, celui qui tient en or |

## 8. Contenu de référence pour les maquettes

Utiliser ces données, pas du lorem ipsum :

- Évènement : **Olympiade de l'adresse · Édition 2 · 10 & 11 octobre**. Code `K7PM3X`.
- Joueurs : Alice (1re, 16 pts), Bob (12e, 7 pts), Zoé, Karim, Lina, Malo, Inès, Sacha, Noé, Léa, Tom, Yanis.
- Jeux : Fléchettes molles, Palet breton, Mölkky, Tir à l'élastique, Curling de table, Lancer d'anneaux, Chamboule-tout, Puissance 4 géant.
- Marché de référence : Alice 65 (dont 5 maison) vs Bob 25 (dont 5 maison) → cotes **1,38 / 3,60**. Je mise 10 sur Bob → **1,54 / 2,86**, gain potentiel **29** (+19 net), perte **−10**.
- Barème : 3–0 → 4 pts, 3–1 → 3 pts, 3–2 → 3 pts, 2–3 → 1 pt, 1–3 → 1 pt, 0–3 → 0 pt. Jetons : 100 au départ, +10 par duel gagné, +10 par match gagné, +10 jeu retenu, +50 meilleur jeu. Plafond 20 %. Match arrangé : −3 pts.
- Feed : « Bob vient de lâcher 20 jetons sur l'outsider », « +26 pour Zoé », « ⚡ Cote boostée sur Malo », « Duel Karim–Lina annulé par le commissaire : match arrangé ».
- Titres : Champion des duels, Équipe championne, Meilleur parieur, Meilleur créateur, Champion absolu.

## 9. Ce qu'on ne dessine pas

Pas d'argent réel, pas de cash-out, pas de combinés (v2 — mais le ticket les anticipe), pas de notifications, pas d'app native, pas de profil public entre inconnus, pas d'upload d'avatar.

## 10. Questions ouvertes pour le design

1. Sur le maître, le duel en cours et le marché : une seule vue ou deux alternées ? (Notre intuition : une seule, le marché est le spectacle.)
2. Le ticket sur un écran de 390 px : replié à 56 px de haut suffit-il à rester visible sans gêner la liste des duels ?
3. Le moment « +26 » plein écran : combien de temps, et comment on le ferme d'une main ?
4. Deux économies dans la fiche « Moi » : deux colonnes, ou deux onglets ?
