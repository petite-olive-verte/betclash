# 03 — Flow d'une partie

Ce document suit un évènement de sa création à la remise des prix, avec les machines à états qui le régissent. Toutes les transitions sont déclarées avec `symfony/workflow` ; les gardes (« qui peut », « dans quel état ») sont testées unitairement.

## 1. Cycle de vie d'un évènement

```mermaid
stateDiagram-v2
    [*] --> draft : créer
    draft --> open : ouvrir le lobby<br/>(code de partie affiché)
    open --> running : lancer<br/>(première phase active)
    running --> running : phase suivante
    running --> finished : clore<br/>(cérémonie terminée)
    finished --> archived : archiver (J+30 auto)
    draft --> archived : supprimer (ADR-051)
    open --> archived : supprimer (ADR-051)
    open --> draft : fermer le lobby
```

| État | Ce qui est possible | Ce qui est bloqué |
|---|---|---|
| `draft` | Configurer les modules, le programme, le catalogue | Rejoindre |
| `open` | Rejoindre par code, proposer des jeux, voir le programme | Tout ce qui touche aux points/jetons — sauf la cagnotte initiale, créditée à l'arrivée |
| `running` | Tout, selon la phase active | Modifier la config des modules actifs (verrouillée, sauf `join_code`, `lobby_locked`) |
| `finished` | Consulter, rattacher son compte | Toute écriture métier |
| `archived` | Lecture seule, sessions révoquées. On y entre aussi par « Supprimer » depuis `draft` ou `open` (ADR-051) | — |

Passer `open → running` exige : ≥ 2 participants et ≥ 1 phase. Le catalogue n'y est **pas** vérifié : il borne les **jeux**, et donc les tours, un jeu n'en donnant qu'un (ADR-025). C'est la section « Les jeux » du desk qui annonce, avant le lancement, ce que le catalogue promet au vu de l'effectif. Le refus arrive le jour J, à la génération d'un tour, avec un message lisible. Le catalogue est figé au lancement (ADR-017), donc le nombre de jeux de duel ne bouge plus après. Seule exception : un jeu au format « équipe » s'ajoute encore le dimanche, tant que la phase des matchs d'équipe est active et qu'aucun tour d'équipes n'est publié (ADR-029).

## 2. Phases et programme

Une phase est une tranche du programme avec un `kind` qui dit ce qu'elle déclenche. L'Olympiade édition 2 :

| # | Phase | `kind` | Ce que l'activation déclenche |
|---|---|---|---|
| 1 | Samedi — duels | `duels` | Le module Duels ouvre le samedi : le desk choisit un jeu par tour, et la rotation des adversaires avance d'un jeu au suivant |
| 2 | Équipes — draft et matchs | `team_matches` | Le draft s'ouvre avec la phase et se ferme au premier tour d'équipes publié (ADR-047). Ensuite le desk choisit un jeu d'équipe par tour, et la rotation des adversaires avance d'un jeu au suivant (ADR-029) |
| 3 | Dimanche soir — vote du meilleur jeu | `vote` | Games ouvre **le** scrutin, sur tout le catalogue (`all_games`) ; le mur passe sur la vue `vote` (ADR-035) |
| 4 | Dimanche soir — remise des prix | `ceremony` | Titles calcule tous les titres |

Les phases sont **strictement séquentielles** : `EventPhaseChanged(previous, next)` ferme la précédente (ses marchés encore ouverts sont **annulés/remboursés**, ses duels non joués passent `cancelled`) et active la suivante. Le commissaire confirme explicitement : l'écran lui liste ce qui sera perdu.

```mermaid
sequenceDiagram
    actor C as Commissaire
    participant Core
    participant Bus
    participant Duels
    participant Betting
    participant Teams
    C->>Core: activer phase 3 (draft)
    Core->>Core: phase 2 → closed, phase 3 → active
    Core->>Bus: EventPhaseChanged(prev=vote, next=draft)
    Bus->>Duels: (phase duels déjà close) — rien
    Bus->>Betting: annule marchés open/closed non réglés de la phase précédente (aucun ici)
    Bus->>Teams: OnPhaseActivated(draft) → lit RankingReader, crée Team × N, captains
    Teams->>Bus: DraftStarted
```

## 3. Un duel : machine à états

```mermaid
stateDiagram-v2
    [*] --> announced : PublishRound (appariement)
    announced --> betting_open : Betting écoute DuelAnnounced<br/>→ MarketOpened (ou reste announced si Betting inactif)
    betting_open --> running : première manche saisie<br/>ou greffier « démarrer »
    announced --> running : (Betting inactif)
    running --> settled : legs_to_win atteint
    running --> cancelled : commissaire annule<br/>(match arrangé, blessure)
    betting_open --> cancelled : forfait avant le début
    announced --> cancelled
    settled --> cancelled : commissaire annule après coup<br/>(rare — rembourse + inverse ledger)
    settled --> [*]
    cancelled --> [*]
```

Remarque : `betting_open` est un état du **duel** piloté par un autre module. Pour rester dans la règle « pas d'appel direct », Duels expose la transition `openBetting` que `Betting\OnDuelAnnounced` déclenche en dispatchant la commande `Duels\Command\MarkBettingOpen` sur le bus — ou plus simplement, l'écran lit l'état du marché. **Décision** : le duel n'a pas d'état `betting_open` ; c'est le **marché** qui a un état, et l'écran joueur compose `duel.status + market.status`. L'état est gardé dans le diagramme pour la lisibilité produit ; en base `duel_duel.status ∈ {announced, running, settled, cancelled}`.

Le **duel joker** n'a plus d'état à lui (ADR-027, qui supplante ADR-022 §3). C'est un duel comme un autre — deux joueurs, un marché, des manches, un vainqueur — et il suit le même cycle. Ce qui le distingue est `duel_duel.joker_side`, qui dit lequel de ses deux camps **tient le joker** : celui-là joue sans enjeu et ne marque rien, ni point, ni jeton, ni place au Buchholz. L'application le nomme par un roulement quand l'effectif impair laisse un joueur sans adversaire ; le joueur d'en face, lui, joue un duel qui compte pour lui comme les autres.

### 3.1 Qui déclenche quoi

| Transition | Acteur | Service | Évènement émis |
|---|---|---|---|
| → `announced` | Commissaire (« publier le tour ») | `Duels\Service\PublishRound` | `RoundPublished`, `DuelAnnounced` × n — **tous** les duels du tour, joker compris, l'annonce portant le camp joker |
| → `running` | Greffier (première manche, ou bouton « démarrer ») | `Duels\Service\StartDuel` | `DuelStarted` → Betting ferme le marché |
| manche saisie | Greffier | `Duels\Service\RecordLeg` | `LegRecorded` (interne) |
| → `settled` | automatique quand `max(score) = legs_to_win` | `Duels\Service\SettleDuel` | `DuelSettled(winner, loser, 3-1…)` |
| → `cancelled` | Commissaire, motif obligatoire | `Duels\Service\CancelDuel` | `DuelCancelled(reason, replay: bool)` |
| correction de score | Commissaire | `Admin\Service\CorrectScore` → réouvre puis re-règle | `ScoreCorrected`, puis `DuelSettled` à nouveau (les listeners sont idempotents et gèrent le « re-settle » : voir [06-paris-et-cotes.md](06-paris-et-cotes.md) §7) |

### 3.2 Barème et points

`DuelSettled` porte le score en manches ; **Duels** applique `config.points["3-1"]` et fige `points_a/points_b` sur le duel. Les points sont à Duels, les jetons sont à Betting — le même évènement alimente les deux, chacun dans sa colonne.

## 4. Un tour de duels, de bout en bout

**Un tour = un jeu, un jeu = un tour.** Tout le monde joue au même jeu, chacun un seul duel, et les duels du tour **s'enchaînent** sur le terrain de ce jeu, dans l'ordre de la grille. Le tour publié consomme son jeu, et le suivant se joue sur un autre, que le desk choisit parmi ceux qui restent (ADR-025). D'un jeu au suivant, la **rotation** du cercle avance d'un cran : on préfère donner à chacun un adversaire qu'il n'a pas encore rencontré, sans que ce soit une interdiction. Le samedi s'arrête quand le catalogue est épuisé, ou quand le commissaire clôt la phase.

```mermaid
flowchart TD
    A[Commissaire : « Générer le tour n »<br/>jeu choisi parmi ceux pas encore joués] --> B[PlayerRoundRobin.round<br/>effectif du moment · rang du tour dans la partie]
    B --> D[Aperçu : « le jeu »,<br/>ses duels dans leur ordre de passage,<br/>le joker nommé, revanches déclarées]
    D --> E[« Publier »<br/>tour → jeu, duels → announced]
    E --> F[Betting : marchés winner ouverts<br/>+ amorce maison, sur tous les duels du tour]
    F --> G[Écran maître : « Tour n · le jeu »<br/>Écran joueur : « ton duel », marché des autres]
    G --> H[Greffier saisit manche 1 du duel qui passe<br/>→ duel running, marché closed]
    H --> I[Manches jusqu'à legs_to_win]
    I --> J[DuelSettled → points, +10 jetons,<br/>règlement du marché, classement]
    J --> K{Tous les duels du tour settled/cancelled ?}
    K -- non --> H
    K -- oui --> L[Tour closed · « Générer le tour n+1 »<br/>sur un autre jeu du catalogue]
```

La **fenêtre de paris** vient de la file : les marchés des duels qui attendent leur passage sont ouverts, et la salle parie sur eux pendant que le premier se joue. C'est le cœur de l'expérience, et il tient désormais à l'intérieur du tour.

Deux tours peuvent malgré tout se **chevaucher** : rien n'interdit au commissaire de publier le tour n+1 avant la fin du n. La rotation se recalcule alors sur l'**effectif du moment**, pas sur un classement — donc rien ne bouge sous les yeux du commissaire parce qu'un verdict vient de tomber (voir [08-appariement-suisse.md](08-appariement-suisse.md) §6). Ce qui est refusé, c'est de rejouer un jeu qu'un tour porte déjà.

## 5. Le draft

```mermaid
sequenceDiagram
    participant Teams
    participant Master as Écran maître
    participant Cap as Capitaine (tél.)
    participant Others as Autres joueurs (tél.)
    Teams->>Teams: capitaines = top N du classement individuel<br/>(N = config.teams.count)
    Teams->>Teams: ordre = serpentin (1..N, N..1, 1..N …)
    Teams-->>Master: DraftStarted → tableau vide, « au tour de : Alice »
    Teams-->>Cap: ton tour : liste des joueurs disponibles
    Cap->>Teams: pick(participant)
    Teams->>Teams: vérifie : c'est bien son tour, joueur libre (version + verrou)
    Teams-->>Master: DraftPickMade → le nom rejoint l'équipe (animation)
    Teams-->>Others: « Bob rejoint l'équipe Alice »
    loop jusqu'à ce que tout le monde soit pris
        Teams-->>Cap: capitaine suivant
    end
    Teams-->>Master: DraftCompleted → équipes complètes
```

- Mode `random` : `Teams\Domain\RandomAssignment` (tirage équilibré par classement — serpentin automatique) ; mode `free` : chaque joueur choisit son équipe dans la limite des places.
- Un capitaine absent : le commissaire peut « choisir pour lui » (audité).
- Le draft est un Live Component pour les capitaines, un Turbo Stream pour le reste.

## 6. Le dimanche : les tours d'équipes

Le dimanche se tient comme le samedi (§4, ADR-029). **Un jeu d'équipe donne un tour, et un tour, un jeu.** Chaque équipe y joue une fois, les matchs du tour s'enchaînent, et le tour publié consomme son jeu. Un jeu est consommé **par format**, et n'en a qu'un depuis ADR-031 : un jeu qui se joue les deux jours est deux jeux, l'un 1v1, l'autre « … en équipe ».

```mermaid
flowchart TD
    A[Commissaire : « Générer le tour n »<br/>jeu d'équipe choisi parmi ceux pas encore joués] --> B[RoundRobin.round<br/>équipes dans l'ordre de leur rang · rang du tour]
    B --> D[Aperçu : le jeu, ses matchs dans leur ordre de passage,<br/>l'équipe au repos, les revanches déclarées]
    D --> E[« Publier » : tour → jeu, matchs → announced]
    E --> F[Betting : un marché winner par match,<br/>amorce maison, tous ouverts ensemble]
    F --> H[Greffier saisit la manche 1 du match qui passe<br/>→ match running, marché closed]
    H --> I[Manches jusqu'à legs_to_win = 3]
    I --> J[TeamMatchSettled → points d'équipe,<br/>+10 jetons par membre, règlement du marché]
```

- Rien ne se pose à l'activation de la phase. Le desk génère un tour dans la section Les tours, qui montre les tours d'équipes dès que la phase du dimanche a commencé. Générer et publier exigent la phase **active**.
- La rotation est la **méthode du cercle** de `Teams\Domain\RoundRobin` : le cran avance d'un tour au suivant, et chaque équipe rencontre une équipe nouvelle tant que le catalogue d'équipe ne dépasse pas le cercle. Au-delà, il boucle, et la revanche se déclare.
- À nombre impair, **une équipe se repose** à chaque tour, et le repos tourne. Il n'y a pas d'équipe joker.
- Un match se gagne au mode de score de son jeu (ADR-057) : en **3 manches** par défaut, avec le barème des duels (§3.2), ou aux points, le total de chaque équipe saisi en un geste, avec un départage à égalité (ADR-058). La machine à états est celle du duel (§3) ; un match aux points démarre à son coup d'envoi, qui ferme les paris.
- La **rotation joueurs/public** est déduite : pour chaque match, `public = toutes les équipes − {a, b}`.
- Le catalogue d'équipe s'ouvre le dimanche, tant qu'aucun tour d'équipes n'est publié (§1).

Ce qui reste d'un match d'équipe, tour ou pas :

- Le marché `winner` a deux camps (équipes). Les paris annexes (`exact_score`, `margin`, `best_player`) sont des marchés séparés sur le même `subject_id`, ouverts en même temps si `config.betting.side_markets` les inclut.
- Interdiction de parier pour les membres des deux équipes en lice (`forbid_own_team_match`).
- `TeamMatchSettled` → Betting crédite `rewards.team_match_won` **à chaque membre** de l'équipe gagnante (une entrée ledger par joueur, clé d'idempotence `reward:team_match:{id}:participant:{id}`), Teams met à jour le classement par équipe, Betting règle les 1 à 4 marchés du match.
- `best_player_id` est saisi par le greffier **avant** le règlement du match ; s'il est absent et que le marché `best_player` existe, le match ne peut pas être réglé (garde).

## 7. Les votes

- Un seul scrutin, le dimanche soir juste avant la remise des prix, sur tout le catalogue — 1v1 et équipe ensemble : chaque joueur n'amène qu'un jeu (ADR-035). La portée reste lue dans `phase.settings.scope`, pour les parties d'avant. Chaque participant classe 3 jeux ; on ne peut pas voter pour un jeu qu'on a proposé.
- **Au moins 3 jeux au catalogue** : chacun en classe trois. La partie ne se lance pas en dessous, et le vote ne s'ouvre pas si des jeux d'équipe retirés le dimanche l'ont fait tomber sous ce seuil (#179, ADR-040). Quand le vote s'ouvre, le téléphone signale l'onglet Vote — une pastille « Nouveau » et une bulle — jusqu'à ce que le joueur ait ouvert la page de vote.
- Les votes sont modifiables tant que la phase est active. Le mur montre les jeux en lice et combien ont voté, jamais qui mène. À la clôture, `Games\Service\TallyVotes` calcule 3·2·1 et émet `BestGameElected(gameId, sponsorId, phaseId)`. Le jeu élu reste secret jusqu'à la révélation du titre Meilleur créateur : le mur et le téléphone disent seulement que le vote est clos et combien ont voté, et le classement des créateurs se tait (ADR-052). Le commissaire le lit dans son onglet Cérémonie. **Aucun jeton** : `rewards.best_game` vaut 0, les points vont au classement des créateurs, et c'est tout.
- Égalité : départagée par le nombre de premières places, puis de secondes ; si toujours égal, le commissaire tranche (audité).

## 8. Titres et cérémonie

À l'activation de la phase `ceremony`, `Titles\Service\ComputeTitles` :

1. Ferme tout ce qui traîne (un marché ouvert à ce stade est annulé et remboursé).
2. Calcule chaque titre depuis sa `rule` :
   - `duel_champion` : classement individuel (points, puis Buchholz, puis manches).
   - `team_champion` : classement par équipe (points, puis différence de manches ou de points, puis manches ou points marqués). Une victoire aux points vaut le meilleur gain du barème : une partie aux points se classe aux victoires (ADR-058).
   - `best_bettor` : **net des paris** (voir [02-base-de-donnees.md](02-base-de-donnees.md) §10) — pas la cagnotte totale.
   - `best_creator` : points 3·2·1 du scrutin du dimanche soir (cumulés sur tous les scrutins dépouillés, pour les parties d'avant qui en avaient deux).
   - `absolute_champion` : `rank_sum` — somme des rangs dans les quatre classements précédents, plus petite somme gagne ; départage par le meilleur rang individuel. Un participant absent d'un classement (pas d'équipe, aucun pari) prend le rang `dernier + 1`.
   - `best_slogan` : le dépouillement du vote du slogan (#280), une marche par équipe, son slogan et ses joueurs figés avec elle (#281).
   - `winner_of_winners` : le survivant de la dernière bataille réglée (#278), couronné avec son équipe (#281).

   Les titres se calculent dans l'ordre de `rules.titles`, que l'organisateur choisit à l'étape des points de l'assistant (#281). `best_slogan` et `winner_of_winners` ne s'enregistrent pas quand la partie n'a pas de quoi les décerner (aucun bulletin, aucune bataille réglée) : la cérémonie compte alors un titre de moins.
3. Fige `standings` (top 5, sauf le Champion absolu, figé pour tous les joueurs avec la place et le score de chaque trophée, #256) et passe `computed`.

La cérémonie est pilotée depuis le tableau de bord : « révéler le titre suivant » → `TitleRevealed` → l'écran maître joue la révélation (3e, 2e, 1er), les téléphones reçoivent le résultat après l'écran (délai de 3 s côté client pour que la salle regarde l'écran).

## 9. Après

- `finished` : les participants anonymes voient un écran « garde ton historique » → création/rattachement de compte ([04-flow-utilisateurs.md](04-flow-utilisateurs.md) §4).
- Export : `bin/console betclash:event:export {id}` → JSON complet (config, participants, duels, ledger, votes, titres) pour archivage et pour re-simuler.
- `archived` à J+30 par une commande planifiée ; les sessions sont révoquées, les données restent.
