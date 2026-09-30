# 12 — Glossaire

Le vocabulaire partagé du projet. Terme français (produit) → identifiant technique (code) → définition.

**La règle que ce tableau applique** — et que le code suit sans exception :

| Ce qui est écrit | Langue |
|---|---|
| Tout identifiant : classe, méthode, propriété, variable, nom de route, chemin de template, classe CSS, nom de test, table, colonne | **anglais** |
| Tout commentaire et toute PHPDoc | **français** |
| Tout texte affiché : libellés, messages d'erreur, `config/betclash.yaml`, noms des jeux et des phases | **français** |
| Les messages de commit (`doc/09-ci-cd.md` §4) | **français** |

Un nom de test en anglais ne perd pas sa phrase : elle passe en `#[TestDox("…")]`, et
c'est elle que `phpunit --testdox` affiche. La colonne `Code` ci-dessous est l'autorité —
un terme qui n'y figure pas encore s'y ajoute avant d'être employé.

| Terme | Code | Définition |
|---|---|---|
| **Évènement** | `Event` | Une édition d'une rencontre (« Olympiade de l'adresse, édition 2 »). Racine de tout ; porte la configuration des modules et le code de partie. |
| **Module** | `ModuleInterface`, `ModuleConfig` | Brique fonctionnelle autonome, activable et configurable par évènement : Duels, Teams, Betting, Games, Titles, Admin. Core est le tronc commun. |
| **Phase** | `Phase` | Tranche du programme (« Samedi — duels »), typée par ce qu'elle déclenche : `duels`, `draft`, `team_matches`, `vote`, `ceremony`. Une seule active à la fois. |
| **Lancement de la partie** | `Launch`, `Event::isRunning()`, `ChangePhase::start()` | Le passage `open → running`, qui ouvre tout ce qui touche aux points et aux jetons (doc/03-flow-partie.md §1). `Launch::obstacle()` rend la phrase qu'un desk oppose tant que ce geste n'a pas eu lieu, en nommant le geste qu'on allait faire ; le refus opposé au parieur est `BetRefused::bettingUnavailable()`, écrit pour un autre lecteur (#96). |
| **Code de partie** | `join_code` | 6 caractères affichés sur l'écran maître pour rejoindre. |
| **Partie de test** | `Playtest`, `betclash:playtest` | Un évènement jetable monté à côté de l'édition, pour une répétition : même programme et même catalogue, son propre slug daté et son propre code. Son commissaire y entre sous le pseudo « Arbitre », en joueur, et `bin/playtest` ouvre les fenêtres qui vont avec (MVP-27b). |
| **Vérification de mise en production** | `ProductionReadiness`, `betclash:prod:check` | Ce que le conteneur de production joue avant les migrations et avant de servir : chaque variable du `.env` versionné est classée « doit changer » ou « peut rester », et une sensible restée sur sa valeur d'exemple, vide, un `APP_ENV` autre que `prod`, trois clés Mercure divergentes ou des assets non compilés font sortir en code non nul (MVP-25, ADR-021). |
| **Lobby** | topic `lobby` | La salle d'attente avant le lancement : liste vivante des participants. |
| **Participant** | `Participant` | Une personne dans **un** évènement : pseudo, avatar, rôle. Porte les points et les jetons. |
| **Compte** | `User` | Identité persistante optionnelle, rattachée à 0..n participants. Obligatoire pour l'organisateur. |
| **Session anonyme** | `Session` | Cookie qui relie un téléphone à un participant sans compte. |
| **Code de reprise** | `recovery_code` | 4 chiffres personnels pour retrouver son participant depuis un autre appareil. Coupé par le MVP au profit du lien de reprise (doc/13-tickets.md §1, ADR-014). |
| **Lien de reprise** | `recovery_nonce` | URL signée valable 10 min, montrée en QR par le commissaire, à usage unique : le nonce est écrit sur le participant et effacé dès qu'il a servi. |
| **Forfait** | `ParticipantWithdrawn` | Le commissaire sort un joueur de l'appariement : ses duels en suspens sont annulés, ses points et ses jetons lui restent. |
| **Liste du desk** | `roster` | Tous les participants d'un évènement, forfaits compris — la liste que le commissaire parcourt, à la différence du lobby. |
| **Joueur** | `role = player` | Participant apparié dans les duels. |
| **Spectateur / Public** | `role = spectator` | Participant qui parie et vote mais ne joue pas ; le dimanche, les équipes qui ne jouent pas sont le public. |
| **Organisateur** | `owner_user_id` | Le compte qui a créé l'évènement. Commissaire de droit. |
| **Commissaire** | `COMMISSIONER` | Dirige l'évènement : phases, tours, litiges, annulations, pénalités, boosts. Décision finale. |
| **Greffier** | `SCOREKEEPER` | Saisit manches et scores. Rôle délégué. |
| **Parrain** | `sponsor_id` | Participant dont le jeu a été retenu ; porte matériel et règle le jour J. |
| **Capitaine** | `Team.captain_id` | Désigné par le classement des duels ; choisit son équipe au draft. |
| **Écran maître** | `/master` | L'écran projeté : spectacle, lecture seule, piloté par l'état. |
| **Écran joueur** | `/e/{code}` | Le téléphone : toutes les actions. |
| **Desk / Tableau de bord** | `/desk` | Tout ce que tiennent le greffier et le commissaire, jamais l'une de ses pages : celle qu'ouvre la racine `/desk` s'appelle « Les tours ». « Tableau de bord » se lit dans les documents, pas à l'écran. |
| **Section du desk** | `desk/_nav.html.twig` | L'une des parties du desk, toutes au même niveau : les tours, les duels, les litiges, les équipes, les matchs, la cérémonie, l'écran, la direction, les jeux. Le **menu du desk** les montre toutes, dans cet ordre, en pied de chacune d'elles, et d'elles seules : les écrans qu'on atteint dans une section pour y faire un geste n'en ont pas. Les ADR antérieurs à #124 disent « onglet » ; ce mot désigne désormais un filtre à l'intérieur d'une page (« À saisir », « En cours », « Terminés »). |
| **Jeu** | `Game` | Une épreuve du catalogue (nom, matériel, règle, format duel/équipe/les deux, durée d'une manche). Pas de capacité en terrains : un tour se joue à un jeu, et ses duels s'y enchaînent (ADR-018). Un jeu ne se joue qu'une fois par format, et il donne un seul tour : un tour de duels (ADR-025), un tour d'équipes (ADR-029). Un jeu « les deux » peut donc donner un tour de chaque. |
| **Catalogue** | module `Games` | L'ensemble des jeux proposés, validés ou refusés pour un évènement. |
| **Jeu retiré** | `GameStatus::Retired`, `RetireGame` | Un jeu que le desk a sorti du catalogue, avant le lancement, ou le dimanche pour un jeu d'équipe tant que la fenêtre du catalogue est ouverte : ni apparié, ni soumis au vote. Un statut, jamais une suppression — il garde son nom, que `uniq_game_game_name` réserve, et se remet au catalogue sans repayer son parrain (ADR-017). |
| **Fenêtre du catalogue** | `CatalogueWindow` | Quand un jeu peut entrer au catalogue, en sortir, ou y revenir. Avant le lancement, tout jeu ; le dimanche, un jeu au format « équipe » seulement, tant que la phase des matchs d'équipe est active et qu'aucun tour d'équipes n'est publié (ADR-029). Hors d'elle, le refus est un `GameRefused`. |
| **Refus de catalogue** | `GameRefused` | Une règle du catalogue opposée au desk, dont le message est écrit pour être montré tel quel — comme `VoteRefused` l'est au votant. |
| **Tour** | `Round` | Un jeu, et les duels qui s'y enchaînent : tout le monde joue au même jeu, chacun un seul duel — **le porteur du joker excepté**, qui en joue deux (ADR-027 amende ADR-025 sur ce point). Le desk choisit le jeu à chaque tour, parmi ceux qu'aucun tour ne porte encore, et le tour publié le consomme. Le tour se clôt quand chacun de ses duels est réglé ou annulé, duel joker compris. |
| **Duel** | `Duel` | Un contre un, au jeu du tour, en X manches gagnantes, à son rang dans la file (`position`). Le sujet d'un marché. |
| **Passage** | `duel_duel.position` | Le rang d'un duel dans la file de son tour, de 1 à n, **duel joker compris**. Les duels d'un tour s'enchaînent sur le terrain du jeu : « Passage 3 » est ce que le joueur et la salle lisent. Le porteur du joker y passe deux fois, et rien n'empêche les deux de se suivre — le passage n'est pas opposable. |
| **Jeu consommé** | `UnplayedGames`, `UnplayedTeamGames` | Un jeu qu'un tour porte déjà, **par format** : un jeu « les deux » joué en duel le samedi reste jouable en équipe le dimanche (`UnplayedTeamGames`, ADR-029). Pour un format donné, le desk ne le propose plus, et une annulation ne le rend pas. C'est ce qui borne le samedi — le catalogue borne les **jeux**, et donc les tours, un jeu n'en donnant qu'un. |
| **Manche** | `Leg` | Une unité de jeu dans un duel ou un match ; la première manche saisie ferme les paris. |
| **Joker** | `duel_duel.joker_side`, `DuelSide`, `JokerAppointment` | Le **rôle** que tient un joueur nommé par l'application pour faire face à celui que l'effectif impair laisse seul (ADR-027). Il joue le duel pour de bon — manches, marché, vainqueur — mais **sans enjeu** : ni point, ni jeton, ni victoire, ni manche, et le joueur seul n'entre pas à son Buchholz. Pour le joueur d'en face, ce duel compte comme un autre. Le porteur en joue donc deux ce tour-là, le sien et celui qu'il tient ; seul le sien compte pour lui. Le rôle tourne — celui qui l'a le moins tenu le prend (§3.1 de doc/08) — et une reprise se déclare (`repeated_joker`). Écrit « Bob (joker) » sur tous les écrans. |
| **Duel joker** | `Duel::isJoker()`, `joker_side` non nul | Le duel où l'un des deux camps tient le joker. Un duel comme un autre par ailleurs : même cycle `announced → running → settled`, même marché, même carte au mur. Il remplace le duel à camp unique d'ADR-022 §3, lui-même successeur du **bye** qui exemptait. |
| **Nomination du joker** | `JokerAppointment`, `JokerDraw`, `RandomJokerDraw` | Le geste par lequel l'application choisit qui tiendra le joker, par quatre critères dans l'ordre : le joueur seul exclu, puis la charge la plus faible, puis un adversaire que le joueur seul n'a pas rencontré, puis le tirage au sort (doc/08 §3.1). Le tirage est derrière `JokerDraw`, que `RandomJokerDraw` réalise avec l'aléa ; sans tirage fourni, le domaine prend le premier candidat, ce qui garde la simulation et les tests reproductibles. |
| **Mention du joker** | `JokerMention`, fonction Twig `camp()` | La façon d'écrire un camp à l'écran : « Alice », ou « Bob (joker) » pour celui qui tient le joker. Le pseudo devant, la mention derrière — le camp porte un vrai joueur, et le greffier doit lire lequel des deux boutons il presse. La grille, « ton duel », la page Moi, le mur, l'aperçu et la saisie du desk la lisent tous par `camp()`. Betting fige la sienne à l'ouverture du marché, pour que la salle relise le nom sous lequel elle a misé : ce n'est pas un doublon, c'est la frontière de doc/01 §3.4. |
| **Rotation (des adversaires)** | `PlayerRoundRobin` | La méthode du cercle appliquée aux joueurs, sur l'ordre d'arrivée : le cran avance d'un tour au suivant, donc d'un jeu au suivant, et chacun reçoit un adversaire qu'il n'a pas encore rencontré tant que le catalogue ne dépasse pas le cercle — N−1 tours à effectif pair, N à effectif impair. Au-delà, elle **boucle**, et la revanche se déclare. Elle remplace le **système suisse** dans le module Duels, et la classe garde le nom de **round-robin** — sur N−1 jeux à effectif pair, chacun aura bien affronté tous les autres une fois. |
| **Relaxation** | `Relaxation`, `duel_duel.relaxations`, `team_match.relaxations` | Une contrainte que l'appariement a dû relâcher pour poser un duel, **jamais en silence** : le duel la porte en base et l'aperçu la dit au commissaire avant qu'il publie (ADR-018 item 3). Deux crans : `rematch`, deux joueurs qui se sont déjà rencontrés dans la partie — un duel joker est une rencontre —, et `repeated_joker`, un joueur qui **tient** le joker une deuxième fois (ADR-025, dont ADR-027 a changé le sujet : le porteur, et non le joueur seul). Une liste, et non un drapeau, pour qu'un cran de plus n'appelle pas de migration. Le dimanche n'a que le premier cran, entre équipes. |
| **Buchholz** | `buchholz` | Départage : somme des points des adversaires rencontrés. |
| **Barème** | `config.duels.points`, `config.teams.points` | Points par résultat : 3–0 → 4, 3–1 → 3, 3–2 → 3, 2–3 → 1, 1–3 → 1, 0–3 → 0. Le même pour un duel et pour un match d'équipe depuis ADR-029, mais chaque journée a le sien. Il couvre exactement les scores que le `legs_to_win` de sa section rend possibles, et la configuration refuse de compiler sinon. |
| **Points** | `points` | La monnaie **sportive** : classement individuel et par équipe. Ne s'achète pas avec des jetons. |
| **Jetons** | `LedgerEntry.amount` | La monnaie de **pari**, virtuelle. Se gagne sur le terrain, se mise sur les autres. |
| **Cagnotte (d'un joueur)** | `balance` = `SUM(ledger)`, `wallet` à l'écran | Ses jetons disponibles. À ne pas confondre avec la cagnotte d'un marché : `pool`. |
| **Cagnotte (d'un marché)** | `pool` | Total misé sur un marché, par camp et en tout. |
| **Pseudo** | `Nickname`, `nickname` | Le nom que le participant se donne en entrant. Normalisé pour la comparaison ; deux écritures voisines sont le même pseudo. |
| **Rejoindre / Entrer** | route `join`, `/j/{code}` | Le formulaire d'entrée : pseudo, avatar, « je joue » ou « je regarde ». |
| **Écran joueur** | route `player` | (voir plus haut) le téléphone. |
| **Écran maître** | route `master` | (voir plus haut) l'écran projeté. |
| **Vue du mur** | `MasterView`, `core_event.master_view` | Ce que l'écran maître projette : `lobby`, `round`, `duel`, `ranking`, `draft`, `match` — et la cérémonie plus tard. Portée par la partie, jamais par le mur lui-même : le desk la pose, et un moment du programme aussi (ADR-020). |
| **Duel épinglé** | `core_event.master_focus_duel_id` | Le duel auquel le mur est accroché. Deux mains l'écrivent, et la dernière gagne : le commissaire, depuis la section L'écran, et le greffier, qui y pose le **verdict tenu** en confirmant un score (ADR-030). Une accroche qui ne désigne plus un duel projetable laisse la place, sans qu'on la défasse ; le coup d'envoi du duel suivant, lui, la défait (ADR-020). |
| **Duel projeté** | `ProjectedDuel`, `MasterDuelFocus` | Le duel qui prend le mur en grande carte : l'accroche d'abord si elle tient, sinon en cours, puis annoncé, puis le dernier verdict ; à état égal, le tour le plus récent, puis le passage — croissant tant qu'il reste à jouer, décroissant entre verdicts, parce que la salle attend le prochain et relit le dernier. Un **duel joker s'y présente comme un autre** (ADR-027) — il a deux camps, un score et une cote. Seul l'annulé en est écarté : il n'y a rien à y montrer. |
| **Match du moment** | `TeamMatchFocus`, `ProjectedTeamMatch`, `PlayerTeamMatch` | Le match d'équipe que la salle regarde, le même pour le mur et pour les téléphones : l'accroche d'abord si elle tient, sinon en cours, puis le prochain à jouer, puis le dernier joué ; jamais l'annulé. |
| **Verdict tenu** | `core_event.master_focus_duel_id`, `master_focus_match_id` | Le duel ou le match que le mur garde en grande carte après la confirmation de son score, le temps que la salle lise le vainqueur. Le greffier le relâche par « Duel suivant » ou « Match suivant » ; à défaut, le coup d'envoi suivant s'en charge (ADR-030). |
| **Tête de l'écran joueur** | `PlayerFocus` | Laquelle des deux cartes prend le haut du téléphone : le dimanche, le match chasse le verdict du duel de la veille, mais pas un duel annoncé ou en cours. |
| **Arrondi** | `houseRounding` | Les centimes de jeton que le prorata laisse manquer ; la maison les comble. |
| **Ledger / Livre de comptes** | `bet_ledger_entry` | Journal append-only de tous les mouvements de jetons. |
| **La maison** | `participant_id = NULL` | Source des amorces, boosts et centimes d'arrondi. N'a pas de solde, ne gagne jamais. |
| **Passerelle à sens unique / Règle d'or** | `GoldenRuleTest` | Le terrain remplit la cagnotte ; la cagnotte ne remplit jamais le terrain. |
| **Marché** | `Market` | Un pari ouvert sur un sujet (duel ou match) et un type (`winner`, `exact_score`, `margin`, `best_player`). |
| **Camp / Issue** | `Outcome` | Une option sur laquelle miser (« Alice », « 2–1 », « Bob meilleur joueur »). |
| **Mise / Pari** | `Bet` | Des jetons posés par un participant sur un camp. |
| **Pari mutuel** | `Odds::fromPools` | Système où les mises font les cotes : la cagnotte est partagée par les gagnants au prorata. |
| **Instantané de marché** | `MarketSnapshot`, `MarketCamp`, `MarketStake` | Ce qu'un écran lit d'un marché sans entrer dans Betting : statut, camps avec cote et part, cagnotte, cinq dernières mises. Ne porte plus de cote une fois le marché réglé ou annulé — il n'en reste plus à lire. |
| **Cote** | `Odds::decimal` | `total / cagnotte du camp`. Vivante tant que le marché est ouvert, figée à la fermeture. |
| **Amorce** | `house_seed` | Jetons de la maison posés sur chaque camp à l'ouverture (+5/+5) pour qu'il y ait toujours une cote. |
| **Boost** | `house_boost` | Jetons de la maison ajoutés par le commissaire sur un camp délaissé. |
| **Plafond** | `max_stake_ratio` | Part maximale de sa cagnotte misable sur un marché (20 %). |
| **Camp tenu** | `CampCommitment` | Le camp sur lequel un parieur a encore au moins une mise. Tant qu'il en tient un, les autres camps de ce marché lui sont fermés : on parie sur quelqu'un, pas sur les deux. |
| **Fermeture / Coup d'envoi** | `MarketClosed` | Moment où les mises ne sont plus acceptées : la première manche. |
| **Mise tardive** | `Market::admits()`, `Bet::countsInPool()` | Une mise arrivée après la fermeture du guichet. Elle n'entre dans la cagnotte d'aucun camp — donc ne déplace aucune cote — et le règlement la **rend** au lieu de la régler, par la même écriture `bet_refund` que l'annulation. Le verrou de la pose la rend impossible ; c'est un filet, et il ne voit qu'à la seconde près (#130, ADR-024). |
| **Règlement** | `Settlement`, `MarketSettled` | Distribution de la cagnotte aux gagnants, arrondie au jeton supérieur. |
| **Remboursement / Annulation** | `MarketVoided` | Toutes les mises rendues : égalité, forfait, blessure, match arrangé. |
| **À rejouer** | `cancel_replay` | Drapeau posé en annulant un duel : une intention annoncée à la salle, affichée à côté du motif. Elle ne recrée aucun duel. |
| **Paris annexes** | `side_markets` | Marchés secondaires d'un match d'équipe : score exact, écart, meilleur joueur. |
| **Ticket** | `BetSlipComponent` | Le panneau persistant en bas de l'écran joueur où l'on compose et valide une mise. |
| **Feed** | `bet_feed_item`, topic `feed` | Le fil des moments du marché et des décisions du commissaire. |
| **Match arrangé** | `DuelCancelled(reason=fixed)` | Duel joué sans sérieux : annulé, remboursé, rejoué, −3 points au fautif. |
| **Pénalité** | `admin_penalty`, `Admin\Entity\Penalty`, `betclash:penalty` | Points (rarement jetons) retirés par le commissaire, motivés et publics. Elle se pose par la console, avec un motif et une signature, et vaut par défaut `duels.fixed_match_penalty` — la sanction du match arrangé, −3. Le classement la montre à côté du total : « 4 (−3) » (MVP-26, ADR-023). |
| **Annulation après règlement** | `betclash:duel:cancel`, `payout_clawback`, `reward_clawback` | L'annulation d'un duel **déjà réglé** — le match arrangé découvert au dépouillement. Elle reprend les gains versés aux parieurs, rend toutes les mises qui étaient en cagnotte, reprend le gain de terrain du vainqueur, et sort le duel du classement. Par la console seulement, et relançable telle quelle (MVP-26, ADR-023). |
| **Ajustement manuel** | `manual_adjustment`, `betclash:ledger:adjust` | Une ligne de plus au livre de comptes, décidée par le commissaire, avec motif et signature obligatoires. Rien n'est jamais réécrit : corriger, c'est ajouter (ADR-003). |
| **Export d'une partie** | `betclash:export`, `Admin\Service\ExportEvent` | Une partie entière en JSON — configuration, participants, jeux, tours, duels, marchés, mises, livre de comptes, sanctions, votes, titres — quel que soit son statut, et sans aucune session. Pour l'archive et la re-simulation, là où le `pg_dump` des sauvegardes restaure un serveur (MVP-26). |
| **Équipe** | `Team` | Groupe formé au draft ; joue les tours d'équipes du dimanche. Porte le nom de son capitaine — « l'équipe d'Alice » —, figé à la création. Au moins **2 joueurs** ; c'est leur **taille** que le commissaire règle (`teams.size`), et leur nombre s'en déduit de l'effectif (ADR-028). |
| **Membre d'équipe** | `TeamMember` | Un joueur dans une équipe, capitaine compris. Un joueur, une équipe : `UNIQUE (event_id, participant_id)`. |
| **Rang d'équipe** | `Team.seed` | Le numéro de la case du formulaire, de 1 au nombre d'équipes formées. Il ordonne les colonnes du mur, et rien d'autre. Les cases arrivant pré-remplies dans l'ordre du classement, il le suit tant que le commissaire ne les réordonne pas. |
| **Équipe composée** | `ComposedTeam`, `TeamPlayer` | Ce qu'un écran lit d'une équipe sans entrer dans Teams : identifiant, nom, capitaine, rang, membres — le capitaine en tête, porteur de la mention « cap. ». |
| **Composition** | `TeamsComposed` | Le fait que les équipes ont bougé : posées, ou un joueur affecté. C'est lui qui fait repeindre le mur. |
| **Moment du programme** | `OnMomentOpened` | L'un des cinq faits qui posent la vue du mur tout seuls : un tour publié, le coup d'envoi d'un duel, la naissance des équipes, le coup d'envoi d'un match d'équipe (ADR-020), et la confirmation d'un score, qui pose aussi le **verdict tenu** (ADR-030). Rien à voir avec le registre « moment », qui est un ton visuel. |
| **Naissance des équipes** | `TeamsFormed` | Le fait que les équipes viennent d'être posées, une fois par partie. C'est lui qui fait **changer** le mur de vue ; `TeamsComposed` ne fait que le repeindre (ADR-020). |
| **Taille d'équipe** | `teams.size`, `TeamFormation` | Combien de joueurs par équipe, choisi par le commissaire au desk avant de former ; la configuration en donne la valeur proposée. Le nombre d'équipes s'en déduit de l'effectif du moment, sans jamais descendre une équipe sous 2 joueurs. Sous 5 joueurs, aucune équipe ne se forme (ADR-028). |
| **Draft** | `Draft`, `DraftPick` | Constitution des équipes par choix successifs des capitaines, en serpentin, devant tout le monde. **Coupé du MVP** : il se tient à voix haute et le commissaire saisit au desk (doc/13-tickets.md §2, ADR-015). |
| **Round robin** | `RoundRobin` | La **méthode du cercle** appliquée aux équipes : chacune affronte toutes les autres, à intervalles réguliers. Depuis ADR-029, elle ne se pose plus d'un bloc : `RoundRobin::round()` en tire un tour d'équipes par jeu, le cran avance d'un jeu au suivant, et le cercle boucle au-delà de sa longueur. |
| **Tour d'équipes** | `TeamRound`, `TeamRoundPairing`, `TeamRoundPreview` | Le tour du dimanche : un jeu d'équipe, et les matchs qui s'y enchaînent. Chaque équipe y joue une fois, et rencontre une autre équipe au jeu suivant. Le desk choisit le jeu, lit l'aperçu, publie, et les matchs naissent à ce moment-là avec leurs marchés (#148, ADR-029). |
| **Repos** | `TeamRoundPairing::$resting` | À nombre impair d'équipes, celle que le cercle laisse sans adversaire ce tour-là. Elle ne joue pas, et le repos tourne d'un jeu au suivant. Il n'y a pas d'équipe joker (ADR-029). |
| **Appariement d'équipes** | `TeamPairing` | Un match tel que la rotation le propose : deux équipes, son rang **dans le tour**, et ce qu'il a fallu relâcher pour le poser (`rematch`). La publication le traduit en ordre de passage sur la phase (#148). |
| **Match d'équipe** | `TeamMatch` | Deux équipes, un jeu, un rang dans l'ordre de passage. Né de la publication d'un tour d'équipes, dont il porte le jeu. Même machine à états qu'un duel, et même format : 3 manches gagnantes (ADR-029). `number` est un **ordre d'exécution** sur la phase, continu d'un tour au suivant : il ne s'en joue qu'un à la fois. |
| **Manche de match** | `TeamMatchLeg` | Une manche d'un match d'équipe. Gagnée par une **équipe**, pas par un joueur ; la première ferme les paris. |
| **Classement par équipe** | `TeamRanking`, `TeamRankingRow`, `RankedTeam` | Points, puis différence de manches (doc/03-flow-partie.md §8). Recalculé entier à chaque match réglé, jamais incrémenté. |
| **Rotation (du public)** | `public = teams − {a, b}` | Qui joue, qui est public, à chaque match. |
| **Vote 3·2·1** | `Vote.rank` | Chacun classe trois jeux ; 3, 2, 1 points ; pas le sien. |
| **Scrutin** | phase `vote`, `BallotBox` | Une tranche du programme où l'on élit le meilleur jeu d'un format. Il s'ouvre et se ferme avec sa phase ; c'est la clôture qui dépouille. |
| **Portée du scrutin** | `VoteScope` | Les formats de jeux soumis au vote, lus dans `phase.settings.scope` : `duel_games` le samedi soir, `team_games` le dimanche. Absente, tout le catalogue est au vote. |
| **Bulletin** | `Ballot`, `BallotEntry` | Le classement d'un votant : un à trois jeux, du meilleur au troisième. Modifiable tant que le scrutin est ouvert — il se réécrit entier. |
| **Dépouillement** | `TallyVotes`, `VoteTally`, `GameBallots` | Le compte des bulletins à la clôture. Égalité départagée aux premières places, puis aux deuxièmes, puis au nom du jeu (ADR-016). |
| **Jeu élu** | `TalliedGame`, `BestGameElected` | Le meilleur jeu d'un scrutin. Une urne vide n'élit personne. Son parrain touche `rewards.best_game`. |
| **Classement des créateurs** | `CreatorRanking`, `CreatorRow`, `RankedCreator` | Points 3·2·1 cumulés par parrain sur les scrutins **dépouillés** (doc/03-flow-partie.md §8). N'y figure que qui a reçu une voix. |
| **Titre** | `Title` | Distinction calculée automatiquement : Champion des duels, Équipe championne, Meilleur parieur, Meilleur créateur, Champion absolu. |
| **Champion absolu** | `rule.method = rank_sum` | Le meilleur cumul des rangs dans les quatre autres classements. |
| **Cérémonie / Remise des prix** | phase `ceremony` | Révélation des titres un par un sur l'écran maître. |
| **Évènement de domaine** | `DomainEvent` | Fait immuable émis par un module et écouté par d'autres (`DuelSettled`). Seul canal entre modules. |
| **Topic** | `/event/{id}/…` | Canal Mercure sur lequel le serveur pousse des mises à jour. |
| **Filet de secours** | `fallback-refresh` | Le rechargement de dernier recours d'un écran temps réel : sur une partie lancée, un écran qui ne reçoit plus de `<turbo-stream>` pour lui depuis 60 s se recharge, puis toutes les 30 s tant que le silence dure. Il ne recharge jamais sous les doigts de quelqu'un qui saisit, ni sur une mise en vol. L'écran maître y ajoute un point discret « hors ligne » (MVP-28, doc/07-temps-reel.md §7). |
| **Santé de l'installation** | `HealthCheck`, `HealthReport`, route `/health`, topic `health` | Les deux sondes que la pile de production surveille : un `SELECT 1` sur la base, une vraie publication sur le canal `health` — le seul hors évènement, et privé à ce titre. 200 et `status: ok` quand les deux passent, 503 et `status: down` sinon, chaque sonde à `ok` ou `ko`. La route est publique : rien d'autre n'en sort (MVP-28). |
| **Registre « moment » / « marché »** | design system | Les deux tons visuels : spectacle sombre lu à 3 m (écran maître) ; dense et clair (écran joueur). |
