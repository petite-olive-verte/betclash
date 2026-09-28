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
    open --> draft : fermer le lobby
```

| État | Ce qui est possible | Ce qui est bloqué |
|---|---|---|
| `draft` | Configurer les modules, le programme, le catalogue | Rejoindre |
| `open` | Rejoindre par code, proposer des jeux, voir le programme | Tout ce qui touche aux points/jetons — sauf la cagnotte initiale, créditée à l'arrivée |
| `running` | Tout, selon la phase active | Modifier la config des modules actifs (verrouillée, sauf `join_code`, `lobby_locked`) |
| `finished` | Consulter, rattacher son compte | Toute écriture métier |
| `archived` | Lecture seule, sessions révoquées | — |

Passer `open → running` exige : ≥ 2 participants et ≥ 1 phase. Le catalogue n'y est **pas** vérifié : il borne les **jeux**, pas les tours (ADR-022). Chaque jeu donne autant de tours qu'il en faut pour que chacun affronte tous les autres dessus — N−1 à effectif pair, N à effectif impair — et c'est l'onglet « Les jeux » du desk qui annonce, avant le lancement, les tours par jeu et le total au vu de l'effectif. Le refus arrive le jour J, à la génération d'un tour, avec un message lisible. Le catalogue est figé au lancement (ADR-017), donc le nombre de jeux ne bouge plus après.

## 2. Phases et programme

Une phase est une tranche du programme avec un `kind` qui dit ce qu'elle déclenche. L'Olympiade édition 2 :

| # | Phase | `kind` | Ce que l'activation déclenche |
|---|---|---|---|
| 1 | Samedi — duels | `duels` | Le module Duels ouvre le samedi : le desk choisit un jeu, son round-robin donne plusieurs tours, générés un par un |
| 2 | Samedi soir — vote meilleur jeu de duel | `vote` | Games ouvre un scrutin sur les jeux `format IN (duel, both)` joués |
| 3 | Samedi soir — draft | `draft` | Teams désigne les capitaines depuis le classement, ouvre le draft |
| 4 | Dimanche — matchs d'équipe | `team_matches` | Teams génère le round robin, calcule la rotation |
| 5 | Dimanche — vote meilleur jeu d'équipe | `vote` | Games, jeux `format IN (team, both)` |
| 6 | Dimanche soir — remise des prix | `ceremony` | Titles calcule tous les titres |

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
    [*] --> joker : joueur seul (effectif impair)
    settled --> [*]
    cancelled --> [*]
    joker --> [*]
```

Remarque : `betting_open` est un état du **duel** piloté par un autre module. Pour rester dans la règle « pas d'appel direct », Duels expose la transition `openBetting` que `Betting\OnDuelAnnounced` déclenche en dispatchant la commande `Duels\Command\MarkBettingOpen` sur le bus — ou plus simplement, l'écran lit l'état du marché. **Décision** : le duel n'a pas d'état `betting_open` ; c'est le **marché** qui a un état, et l'écran joueur compose `duel.status + market.status`. L'état est gardé dans le diagramme pour la lisibilité produit ; en base `duel_duel.status ∈ {announced, running, settled, cancelled, joker}`.

Le **joker** n'est pas un état qu'on traverse : un duel y naît et y reste. Il est posé par `PublishRound` pour le joueur que l'effectif impair laisse sans adversaire — pas de repos, il joue son passage — et il ne compte pour rien : aucune manche ne s'y saisit, donc aucun verdict, aucun point, aucun jeton, aucun marché (ADR-022).

### 3.1 Qui déclenche quoi

| Transition | Acteur | Service | Évènement émis |
|---|---|---|---|
| → `announced` | Commissaire (« publier le tour ») | `Duels\Service\PublishRound` | `RoundPublished`, `DuelAnnounced` × n |
| → `joker` | Commissaire (« publier le tour »), effectif impair | `Duels\Service\PublishRound` | `RoundPublished` seul — sans adversaire, il n'y a rien à annoncer |
| → `running` | Greffier (première manche, ou bouton « démarrer ») | `Duels\Service\StartDuel` | `DuelStarted` → Betting ferme le marché |
| manche saisie | Greffier | `Duels\Service\RecordLeg` | `LegRecorded` (interne) |
| → `settled` | automatique quand `max(score) = legs_to_win` | `Duels\Service\SettleDuel` | `DuelSettled(winner, loser, 2-1…)` |
| → `cancelled` | Commissaire, motif obligatoire | `Duels\Service\CancelDuel` | `DuelCancelled(reason, replay: bool)` |
| correction de score | Commissaire | `Admin\Service\CorrectScore` → réouvre puis re-règle | `ScoreCorrected`, puis `DuelSettled` à nouveau (les listeners sont idempotents et gèrent le « re-settle » : voir [06-paris-et-cotes.md](06-paris-et-cotes.md) §7) |

### 3.2 Barème et points

`DuelSettled` porte le score en manches ; **Duels** applique `config.points["2-1"]` et fige `points_a/points_b` sur le duel. Les points sont à Duels, les jetons sont à Betting — le même évènement alimente les deux, chacun dans sa colonne.

## 4. Un tour de duels, de bout en bout

**Un tour = un jeu, un jeu = plusieurs tours.** Tout le monde joue au même jeu, chacun une fois contre un adversaire, et les duels du tour **s'enchaînent** sur le terrain de ce jeu, dans l'ordre de la grille. On reste sur ce jeu tant que son **round-robin** n'est pas allé au bout — autant de tours qu'il en faut pour que chaque joueur ait affronté tous les autres dessus — et c'est seulement là que le desk en annonce un autre (ADR-022). Le samedi s'arrête quand le catalogue est épuisé, ou quand le commissaire clôt la phase.

```mermaid
flowchart TD
    A[Commissaire : « Générer le tour n »<br/>jeu imposé si un round-robin est en cours,<br/>sinon choisi parmi ceux pas encore joués] --> B[PlayerRoundRobin.round<br/>effectif du moment · rang du tour dans le jeu]
    B --> D[Aperçu : « le jeu · tour k sur K »,<br/>ses duels dans leur ordre de passage,<br/>jokers et revanches déclarés]
    D --> E[« Publier »<br/>tour → jeu, duels → announced]
    E --> F[Betting : marchés winner ouverts<br/>+ amorce maison, sur tous les duels du tour]
    F --> G[Écran maître : « Tour n · le jeu »<br/>Écran joueur : « ton duel », marché des autres]
    G --> H[Greffier saisit manche 1 du duel qui passe<br/>→ duel running, marché closed]
    H --> I[Manches jusqu'à legs_to_win]
    I --> J[DuelSettled → points, +10 jetons,<br/>règlement du marché, classement]
    J --> K{Tous les duels du tour settled/cancelled ?}
    K -- non --> H
    K -- oui --> L[Tour closed · « Générer le tour n+1 »<br/>sur le même jeu tant que son round-robin dure]
```

La **fenêtre de paris** vient de la file : les marchés des duels qui attendent leur passage sont ouverts, et la salle parie sur eux pendant que le premier se joue. C'est le cœur de l'expérience, et il tient désormais à l'intérieur du tour.

Deux tours peuvent malgré tout se **chevaucher** : rien n'interdit au commissaire de publier le tour n+1 avant la fin du n. Le round-robin se recalcule alors sur l'**effectif du moment**, pas sur un classement — donc rien ne bouge sous les yeux du commissaire parce qu'un verdict vient de tomber (voir [08-appariement-suisse.md](08-appariement-suisse.md) §6). Ce qui est refusé, ce n'est pas le chevauchement de deux **tours**, c'est l'entrelacement de deux **jeux** : tant que le round-robin courant n'est pas publié jusqu'au bout, le desk n'a pas de jeu à choisir.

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

## 6. Un match d'équipe

Même machine à états que le duel (§3). Différences :

- Généré par `Teams\Domain\RoundRobin` : pour N équipes, N(N−1)/2 matchs, ordonnés par la méthode du cercle pour que chaque équipe joue à intervalles réguliers. La **rotation joueurs/public** est déduite : pour chaque match, `public = toutes les équipes − {a, b}`.
- Le marché `winner` a deux camps (équipes). Les paris annexes (`exact_score`, `margin`, `best_player`) sont des marchés séparés sur le même `subject_id`, ouverts en même temps si `config.betting.side_markets` les inclut.
- Interdiction de parier pour les membres des deux équipes en lice (`forbid_own_team_match`).
- `TeamMatchSettled` → Betting crédite `rewards.team_match_won` **à chaque membre** de l'équipe gagnante (une entrée ledger par joueur, clé d'idempotence `reward:team_match:{id}:participant:{id}`), Teams met à jour le classement par équipe, Betting règle les 1 à 4 marchés du match.
- `best_player_id` est saisi par le greffier **avant** le règlement du match ; s'il est absent et que le marché `best_player` existe, le match ne peut pas être réglé (garde).

## 7. Les votes

- Une phase `vote` ouvre un scrutin sur un sous-ensemble de jeux (`phase.settings.scope`). Chaque participant classe 3 jeux ; on ne peut pas voter pour un jeu qu'on a proposé.
- Les votes sont modifiables tant que la phase est active. À la clôture, `Games\Service\TallyVotes` calcule 3·2·1, émet `BestGameElected(gameId, sponsorId, phaseId)` → Betting crédite `rewards.best_game` au parrain, Titles met à jour le classement créateurs (cumul des deux votes).
- Égalité : départagée par le nombre de premières places, puis de secondes ; si toujours égal, le commissaire tranche (audité).

## 8. Titres et cérémonie

À l'activation de la phase `ceremony`, `Titles\Service\ComputeTitles` :

1. Ferme tout ce qui traîne (un marché ouvert à ce stade est annulé et remboursé).
2. Calcule chaque titre depuis sa `rule` :
   - `duel_champion` : classement individuel (points, puis Buchholz, puis manches).
   - `team_champion` : classement par équipe (points, puis différence de manches).
   - `best_bettor` : **net des paris** (voir [02-base-de-donnees.md](02-base-de-donnees.md) §10) — pas la cagnotte totale.
   - `best_creator` : cumul des votes 3·2·1 sur les deux scrutins.
   - `absolute_champion` : `rank_sum` — somme des rangs dans les quatre classements précédents, plus petite somme gagne ; départage par le meilleur rang individuel. Un participant absent d'un classement (pas d'équipe, aucun pari) prend le rang `dernier + 1`.
3. Fige `standings` (top 5) et passe `computed`.

La cérémonie est pilotée depuis le tableau de bord : « révéler le titre suivant » → `TitleRevealed` → l'écran maître joue la révélation (3e, 2e, 1er), les téléphones reçoivent le résultat après l'écran (délai de 3 s côté client pour que la salle regarde l'écran).

## 9. Après

- `finished` : les participants anonymes voient un écran « garde ton historique » → création/rattachement de compte ([04-flow-utilisateurs.md](04-flow-utilisateurs.md) §4).
- Export : `bin/console betclash:event:export {id}` → JSON complet (config, participants, duels, ledger, votes, titres) pour archivage et pour re-simuler.
- `archived` à J+30 par une commande planifiée ; les sessions sont révoquées, les données restent.
