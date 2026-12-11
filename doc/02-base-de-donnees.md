# 02 — Base de données

PostgreSQL 16, Doctrine ORM. Toutes les clés primaires sont des **UUID v7** (`symfony/uid`, triables par date de création). Tous les horodatages sont `timestamptz`. Les configurations libres sont en `jsonb`.

## 1. Principes

1. **Le solde n'existe pas en base.** Il se calcule : `SELECT SUM(amount) FROM ledger_entry WHERE participant_id = ?`. Une vue matérialisée `participant_balance` peut servir de cache de lecture, jamais de source de vérité.
2. **Tout est rattaché à un `event`.** Chaque table métier porte `event_id` (redondant parfois, mais c'est la clé de partition des autorisations, des topics Mercure, des purges).
3. **Un module = un préfixe de table.** `core_*`, `duel_*`, `team_*`, `bet_*`, `game_*`, `title_*`, `admin_*`. Une table ne référence une table d'un autre module **que par UUID sans contrainte FK**, sauf vers `core_event` et `core_participant`.
4. **Rien ne se supprime physiquement** pendant un évènement en cours : annulations et corrections sont de nouveaux enregistrements (statut, ledger inverse, entrée d'audit).

## 2. Schéma d'ensemble

```mermaid
erDiagram
    core_user ||--o{ core_participant : "possède (optionnel)"
    core_event ||--o{ core_participant : "accueille"
    core_event ||--o{ core_module_config : "active"
    core_event ||--o{ core_phase : "découpe"
    core_participant ||--o{ core_session : "ouvre"
    core_event ||--o{ core_event_staff : "délègue"

    core_phase ||--o{ duel_round : "contient"
    duel_round ||--o{ duel_duel : "apparie"
    duel_duel ||--o{ duel_leg : "manches"
    core_participant ||--o{ duel_duel : "joue (a, b)"
    game_game ||--o{ duel_round : "jeu du tour"
    game_game ||--o{ team_round : "jeu du tour"
    game_game ||--o{ duel_duel : "sur, copié du tour"

    core_event ||--o{ team_team : "forme"
    team_team ||--o{ team_member : "compte"
    core_event ||--|| team_draft : "draft"
    team_draft ||--o{ team_draft_pick : "choix"
    core_phase ||--o{ team_round : "tours d'équipes"
    team_round ||--o{ team_match : "matchs"
    team_match ||--o{ team_match_leg : "manches"

    core_event ||--o{ bet_market : "ouvre"
    bet_market ||--o{ bet_outcome : "camps"
    bet_market ||--o{ bet_bet : "mises"
    bet_outcome ||--o{ bet_bet : "sur"
    core_participant ||--o{ bet_bet : "parie"
    core_event ||--o{ bet_ledger_entry : "livre"
    core_participant ||--o{ bet_ledger_entry : "mouvements"

    core_event ||--o{ game_game : "catalogue"
    core_participant ||--o{ game_game : "propose / parraine"
    core_event ||--o{ game_vote : "votes"

    core_event ||--o{ title_title : "décerne"
    core_event ||--o{ admin_audit_log : "journalise"
```

## 3. Module Core

### `core_user` — le compte de l'organisateur

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| email | varchar(180) UNIQUE | en minuscules, écrite par `EmailAddress` (la casse ne distingue pas deux comptes) |
| created_at | timestamptz | le premier lien de connexion suivi |
| last_login_at | timestamptz null | la dernière connexion ; elle entre dans la signature du lien, qui ne sert donc qu'une fois (ADR-038) |

Pas de mot de passe ni de nom : on se connecte par lien magique, et le nom qu'on montre est celui du participant (#169).

### `core_event`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| owner_user_id | uuid FK → core_user, nullable, `ON DELETE SET NULL` | l'organisateur. Un organisateur **a** un compte (seul rôle qui l'exige). Vide pour une partie montée par `seed` ou `playtest`, que `betclash:event:owner` rattache (#170) ; la relance le recopie |
| name | varchar(80) | « Olympiade de l'adresse » |
| edition | varchar(40) | « Édition 2 » |
| slug | varchar(80) UNIQUE | URL publique |
| join_code | char(6) UNIQUE (partiel : `WHERE status <> 'archived'`) | Code de partie, alphabet sans ambiguïté (`ABCDEFGHJKLMNPQRSTUVWXYZ23456789`) |
| join_code_rotated_at | timestamptz | régénérable par l'organisateur |
| status | enum `draft · open · running · finished · archived` | machine à états, voir [03-flow-partie.md](03-flow-partie.md) §1 |
| starts_at, ends_at | timestamptz | |
| timezone | varchar(40) | `Europe/Paris` |
| venue | varchar(80) null | le lieu, facultatif (#172) |
| setup_step | smallint, défaut 1 | l'étape de l'assistant de création atteinte, de 1 à 6 : « Reprendre » y ramène un brouillon (#172) |
| rules | jsonb | les règles de la partie, aux clés de `betclash.yaml` : `duels`, `teams`, `betting`, `titles` (`EventRules`, #171). Figées au lancement |
| settings | jsonb | paramètres du tronc commun : `{"lobby_locked": false, "max_participants": 40, "allow_late_join": true}` |
| restarted_from_id | uuid FK → core_event nullable | La partie que celle-ci relance, s'il y en a une (#147). La relance **prend** le code de partie de l'archive, pour que téléphones, mur et desk gardent leur adresse : sans ce lien, le code neuf de l'archive ne serait lisible que le temps d'un affichage. `ON DELETE SET NULL` |
| master_view | enum `lobby · round · duel · ranking · draft · match · ceremony` | Ce que l'écran maître projette. Posé depuis le desk ou par un moment du programme (ADR-020), porté par la partie : le vidéoprojecteur rallumé retrouve son réglage |
| master_theme | enum `light · dark`, nullable | Le mode d'affichage que le commissaire force sur le mur. `NULL` = il suit l'heure de la partie, ce qui est le défaut. Porté par la partie pour la même raison que `master_view` : le vidéoprojecteur rallumé retrouve son réglage (#139) |
| master_focus_duel_id | uuid, **sans FK** | Le duel auquel le mur est accroché, s'il l'est : l'épingle du commissaire, ou le verdict que le greffier vient de confirmer (ADR-030). Sans contrainte : `duel_duel` est d'un autre module (§1.3) |
| master_focus_match_id | uuid, **sans FK** | Le match d'équipe auquel le mur est accroché : le verdict tenu du dimanche, jusqu'à « Match suivant » (ADR-030). Sans contrainte, pour la même raison |
| staff_password | varchar(255) nullable | Le mot de passe commissaire de la partie, choisi par son organisateur (ADR-049). En clair : il se relit pour se dicter. `NULL` = la partie s'ouvre avec `BETCLASH_STAFF_PASSWORD`. Hors de `rules`, il ne gèle pas ; la relance le recopie |
| created_at, updated_at | | |

### `core_module_config`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK | |
| module_key | varchar(32) | `duels`, `betting`… UNIQUE (event_id, module_key) |
| enabled | bool | |
| config | jsonb | validé contre `ModuleInterface::configSchema()` |
| updated_at | | |

Exemple de `config` pour `betting` (Olympiade éd. 2) :

```json
{
  "starting_tokens": 100,
  "max_stake_ratio": 0.20,
  "house_seed_per_outcome": 5,
  "rounding": "ceil",
  "close_at": "first_leg",
  "forbid_own_duel": true,
  "forbid_own_team_match": true,
  "side_markets": ["exact_score", "margin", "best_player"],
  "boost_enabled": true,
  "rewards": {
    "duel_won": 10,
    "team_match_won": 10,
    "game_approved": 10,
    "best_game": 0
  }
}
```

Exemple pour `duels` : pas de `rounds`, il y a autant de tours que de jeux de duel au catalogue (#99), et pas de `no_same_game`, le jeu se choisit au niveau du tour.

```json
{
  "pairing": "swiss",
  "legs_to_win": 3,
  "points": {"3-0": 4, "3-1": 3, "3-2": 3, "2-3": 1, "1-3": 1, "0-3": 0},
  "fixed_match_penalty": -3,
  "constraints": {"no_rematch": true}
}
```

### `core_phase`

Une journée ou un temps fort. Les modules y accrochent leurs tours et matchs.

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK | |
| position | smallint | ordre |
| kind | enum `slogans · duels · team_matches · vote · slogan_vote · ceremony · free` | ce que la phase déclenche. Le draft n'en est pas une : il ouvre `team_matches` (ADR-047) |
| label | varchar(60) | « Samedi — duels » |
| status | enum `pending · active · closed` | une seule phase `active` par évènement (index unique partiel) |
| starts_at | timestamptz nullable | pour le programme |
| settings | jsonb | ex. pour `vote` : `{"scope": "all_games"}` |

### `core_participant`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK | |
| user_id | uuid FK nullable | rattachement optionnel |
| nickname | varchar(24) | UNIQUE (event_id, lower(nickname)) |
| avatar | varchar(32) | identifiant d'avatar prédéfini |
| role | enum `player · spectator` | un spectateur parie mais ne joue pas |
| status | enum `active · withdrawn · kicked` | `withdrawn` = forfait (blessure) : ses duels en suspens sont **annulés**, et aucun joker n'est refabriqué (MVP-19 — l'adversaire se retrouve simplement sans duel ce tour-ci, et le round-robin suivant se recompose sans le partant ; vaut aussi pour le duel qu'il tenait en joker, #135) |
| joined_at | timestamptz | |
| last_seen_at | timestamptz | présence dans le lobby |
| recovery_nonce | varchar(32) nullable | jeton du lien de reprise en cours, effacé dès qu'il a servi (ADR-014) |
| play_requested_at | timestamptz nullable | **demande pour jouer** d'un spectateur, tant que le greffier n'a pas répondu (#264, ADR-055) ; vide quand il le fait jouer ou refuse, et au forfait |

### `core_session` — session anonyme (le « façon Kahoot »)

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| participant_id | uuid FK | |
| token_hash | char(64) | SHA-256 du jeton stocké en cookie ; jamais le jeton en clair |
| user_agent_hint | varchar(120) | aide à la reconnexion (voir [05-flow-invitation.md](05-flow-invitation.md) §5) |
| staff | boolean | le téléphone tient le desk |
| staff_member_id | uuid nullable, **sans FK** | l'invitation qui a ouvert le desk par le pont (ADR-042 §4) ; la retirer rend la session à la salle |
| staff_by_password | boolean, défaut `false` | le desk a été ouvert par le mot de passe commissaire ; le changer rend la session à la salle (ADR-049) |
| created_at, last_used_at, revoked_at | timestamptz | |

### `core_event_staff` — l'équipe d'organisation

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK → core_event, `ON DELETE CASCADE` | |
| email | varchar(180) | l'adresse invitée, en minuscules. Une seule invitation vivante par partie et par adresse (`uniq_core_event_staff_active`, partiel : `WHERE revoked_at IS NULL`) |
| role | enum `commissioner · scorekeeper` | les deux donnent le desk entier dans cette passe (ADR-042) |
| user_id | uuid FK → core_user null | le compte de l'invité, posé quand il suit son lien |
| invited_by_id | uuid FK → core_user null | |
| invited_at, accepted_at, revoked_at | timestamptz | |

On invite une **adresse**, avant que la personne ait rejoint la partie (#174) : c'est l'écart à la première version de ce document, qui rattachait le staff à un participant. Le desk, lui, se tient toujours depuis la session d'un téléphone entré dans la partie (`core_session.staff`).

L'organisateur (`core_event.owner_user_id`) est commissaire de droit.

## 4. Module Duels

### `duel_round`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id, phase_id | uuid | |
| number | smallint | 1..N, UNIQUE (phase_id, number) |
| game_id | uuid | le jeu du tour → `game_game`, sans FK inter-module ; **un tour = un jeu** (#99), et **un jeu = un tour** (#133), UNIQUE (event_id, game_id) |
| status | enum `pending · published · running · closed` | |
| published_at, closed_at | | |

Un tour publié **consomme** son jeu : le desk ne propose plus que les jeux `approved` de format `duel` qu'aucun tour ne porte (`Duels\Service\UnplayedGames`). Le catalogue borne donc les **jeux**, et donc les tours (#133), et une annulation ne rend pas le jeu.

Contraintes : UNIQUE (phase_id, number), qui tient la course de deux publications simultanées — elles calculent forcément le **même** numéro, donc l'une des deux le heurte —, et UNIQUE (event_id, game_id), rétabli par #133 après que #123 l'eut fait sauter. Le second est le filet du « un jeu, un tour » ; la règle, elle, se lit dans `UnplayedGames`, qui la dit au commissaire avec ses mots. La migration qui le rétablit **s'arrête** si la base porte encore un jeu à deux tours, hérité de #123 : elle ne peut pas nettoyer d'elle-même, le livre de comptes refusant tout `DELETE` en cascade (ADR-003) et `bet_market` n'ayant pas de FK vers le duel.

### `duel_duel`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id, round_id | uuid | |
| participant_a_id, participant_b_id | uuid FK | `a < b` (UUID) pour l'unicité ; CHECK a ≠ b |
| game_id | uuid | → `game_game`, sans FK inter-module ; **copié du tour** à l'annonce, comme `legs_to_win` l'est de la config |
| position | smallint nullable | le rang du duel dans la file du tour, 1..n, **duel joker compris** ; nullable par héritage — les exempts d'avant #123 n'en ont pas, tout duel posé depuis en porte une |
| status | enum `announced · betting_open · running · settled · cancelled` | machine à états, [03-flow-partie.md](03-flow-partie.md) §3 ; `joker` a disparu — un duel joker vit comme un autre (#135, migration `UPDATE` vers `cancelled`) |
| joker_side | enum `a · b` nullable | le camp qui **tient le joker**, nul pour un duel ordinaire (#135) ; sans contrainte en base, l'énumération PHP la tient |
| legs_to_win | smallint | copié de la config à la création (le duel reste juste si la config change) |
| winner_id | uuid nullable | |
| score_a, score_b | smallint | manches gagnées |
| points_a, points_b | smallint | issus du barème, figés au règlement |
| started_at, settled_at, cancelled_at | timestamptz | |
| cancel_reason | text | motif de l'annulation, obligatoire et public |
| cancel_replay | boolean | « à rejouer » : une intention annoncée à la salle, affichée à côté du motif — elle ne recrée aucun duel |
| relaxations | json | ce que l'appariement a relâché pour ce duel : `rematch`, `repeated_joker` — une liste, et non un drapeau, pour qu'un cran de plus n'appelle pas de migration (#133) |
| version | int | verrou optimiste |

Contraintes :
- « Jamais deux fois le même adversaire » n'est **pas** une contrainte de base, et n'en a jamais eu : c'est une **préférence**, que la rotation du cercle sert par construction tant que le catalogue ne la dépasse pas (doc/08-appariement-suisse.md §3). Elle tombe quand le catalogue boucle le cercle, ou quand l'effectif change — forfait, retardataire — et la répétition est alors **déclarée** dans la colonne `relaxations`, jamais silencieuse (§4).
- « Jamais deux fois le même jeu » est vérifiée au niveau du **tour**, par `Duels\Service\UnplayedGames`, que `GenerateRound` et `PublishRound` interrogent tous les deux, et l'unique `(event_id, game_id)` la tient en base.
- Un **duel joker** est un duel à deux camps comme un autre, marqué par `joker_side` (#135, ADR-027). Il porte le jeu du tour, sa position, son marché, ses manches et son vainqueur. C'est la marque, et elle seule, qui dit lequel des deux joue sans enjeu : ce camp-là ne marque ni point, ni jeton, et n'entre au Buchholz de personne. Il porte aussi ses relaxations : `repeated_joker` déclare un joueur qui **tient** le joker une deuxième fois (#133, dont #135 a changé le sujet).
- Un `participant_b_id` **nul** ne se rencontre plus que sur une ligne d'avant #135 — un joker d'alors, sans adversaire, que la migration a passé en `cancelled` avec un motif qui le nomme. Aucun duel neuf n'en porte : `Duel::announce()` exige ses deux joueurs.

### `duel_leg` — manche

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| duel_id | uuid FK | |
| number | smallint | UNIQUE (duel_id, number) |
| winner_id | uuid FK → core_participant | |
| score_a, score_b | int nullable | score interne à la manche si le jeu en a un |
| recorded_by | uuid FK → core_participant | le greffier |
| recorded_at | timestamptz | |

### `duel_ranking_snapshot` (cache de lecture)

Recalculé à chaque `DuelSettled` par `Duels\Service\RecomputeRanking`. Sert au draft (capitaines) et à l'affichage ; la source de vérité reste `duel_duel`.

| Colonne | Type |
|---|---|
| event_id, participant_id | uuid, PK composite |
| points | int |
| wins, losses, legs_for, legs_against | int |
| buchholz | numeric | départage (somme des points des adversaires rencontrés) ; celui qui **tient** le joker y entre pour le joueur qu'il affronte — ce duel compte pour ce dernier —, et le joueur seul n'entre pas dans le sien (#135, ADR-027, qui écarte la proposition inverse) |
| rank | int |
| computed_at | timestamptz |

## 5. Module Teams

### `team_team`
`id, event_id, name, color, captain_id (uuid → participant, nullable), seed (smallint), points, wins, losses, created_at, slogan (varchar 140, nullable), slogan_written_at (nullable)`

Le slogan (#279) : tout membre l'écrit, la dernière version gagne, le desk le corrige.

`captain_id` est **nullable** depuis #283 : une équipe nommée naît sans capitaine (ADR-056). Une équipe de draft en a toujours un.

`color` **n'est pas créée** : la couleur d'une équipe se déduit de son rang (`TeamHue`, tokens `--team-1` à `--team-4`, ADR-056). Une colonne serait une seconde vérité à tenir d'accord avec `seed`.

### `team_member`
`id, event_id, team_id, participant_id, created_at, UNIQUE (team_id, participant_id), UNIQUE (event_id, participant_id)` — un joueur, une équipe. Le capitaine est membre de sa propre équipe : MVP-21 crédite *chaque membre* du vainqueur.

`event_id` est **ajoutée** (MVP-20) : la contrainte `UNIQUE (event_id, participant_id)` ci-dessus l'exige, et l'invariant 2 du §1 la demande de toute table métier. `picked_at_round` n'est **pas créée** : c'est le numéro de tour du draft, et le draft en direct est coupé (ADR-015).

### `team_slogan_vote`
`id, event_id, phase_id, voter_id (→ participant), team_id, rank (smallint, CHECK 1..3), cast_at, UNIQUE (phase_id, voter_id, rank), UNIQUE (phase_id, voter_id, team_id)`

Le bulletin du vote du slogan (#280, ADR-061) : une ligne par place donnée. Réécrire son bulletin efface les lignes et les repose, comme `game_vote` (ADR-061 §3). Le rang 1 vaut 3 points.

### `team_draft`
`id, event_id UNIQUE, mode enum (draft · random · free), status enum (pending · running · completed), order jsonb (liste ordonnée des team_id, ex. serpentin), current_pick smallint, version int`

### `team_draft_pick`
`id, draft_id, pick_number smallint UNIQUE (draft_id, pick_number), team_id, participant_id, picked_by (uuid capitaine), picked_at`

Ces deux tables **ne sont pas créées** par le MVP : elles portent le draft en direct, coupé par ADR-015. Les modes `random` et `free` supposent le même objet.

### `team_round`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id, phase_id | uuid | |
| number | smallint | 1..N, UNIQUE (phase_id, number) |
| game_id | uuid | le jeu du tour → `game_game`, sans FK inter-module ; UNIQUE (event_id, game_id) |
| published_at | timestamptz | |

Le tour d'équipes (#148, ADR-029), de la forme de `duel_round` : un jeu d'équipe, et les matchs qui s'y enchaînent. Le second unique est le filet de « un jeu, un tour », **par format** : `duel_round` a le sien. Depuis #149, un jeu n'a qu'un format, donc il n'est consommé que d'un côté. `game_id` sans clé étrangère, Games étant un autre module. Pas de colonne d'état : il se lit de ses matchs.

### `team_match`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id, phase_id | uuid | |
| round_id | uuid FK nullable | le tour d'équipes qui l'a posé ; nul pour un match du round robin d'avant #148 |
| number | smallint | ordre de passage sur la phase, continu d'un tour au suivant |
| relaxations | json | ce que la rotation a relâché, `rematch` ; liste vide par défaut |
| team_a_id, team_b_id | uuid FK | |
| game_id | uuid | |
| status | enum `announced · betting_open · running · settled · cancelled` | même machine que `duel_duel` |
| legs_to_win | smallint | |
| scoring | enum `legs · points · last_standing`, défaut `legs` | copié du jeu à l'annonce (#277, ADR-058), `CHECK` |
| winner_team_id | uuid nullable | à égalité de points, l'équipe du départage |
| score_a, score_b | smallint | les manches, ou le total de chaque équipe pour un match aux points (0 à 999) |
| best_player_id | uuid nullable | désigné par le greffier, résout le pari annexe |
| started_at, settled_at, cancelled_at | | |
| version | int | |

### `team_battle`

Une bataille : toutes les équipes dans une seule partie, sur un jeu au dernier survivant (#278, ADR-059). Elle naît d'un tour d'équipes, à la place de ses matchs.

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id, phase_id | uuid FK | |
| round_id | uuid FK unique | le tour qui l'a posée ; un tour porte des matchs ou une bataille |
| game_id | uuid | |
| status | enum `announced · running · settled · cancelled` | les états d'un match ; le verdict passe d'annoncée à réglée en un geste |
| survivor_id | uuid FK → participant nullable | le dernier debout, désigné au desk |
| winner_team_id | uuid FK → team nullable | l'équipe du survivant au verdict : elle gagne |
| settled_at, cancelled_at, cancel_reason | | |
| version | int | |

### `team_match_leg`
Identique à `duel_leg` avec `match_id`.

## 6. Module Betting

### `bet_ledger_entry` — **le livre de comptes, append-only**

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | v7 → ordre chronologique |
| event_id | uuid FK | |
| participant_id | uuid FK nullable | **null = la maison** (amorce, boost, centimes absorbés) |
| amount | int | signé. Jetons entiers, jamais de décimales |
| kind | enum | voir ci-dessous |
| reference_type | varchar(32) | `market`, `bet`, `duel`, `team_match`, `team_battle`, `game`, `penalty`, `manual` |
| reference_id | uuid nullable | |
| idempotency_key | varchar(80) UNIQUE | ex. `settle:market:{id}:bet:{id}`, garantit qu'un règlement rejoué n'écrit pas deux fois |
| memo | varchar(120) | texte du feed : « +26 · pari sur Bob » |
| created_by | uuid nullable | participant ou staff à l'origine (manuel) |
| created_at | timestamptz | |

`kind` :

| kind | signe | source |
|---|---|---|
| `starting_tokens` | + | `ParticipantJoined` |
| `duel_won` | + | `DuelSettled` |
| `team_match_won` | + | `TeamMatchSettled`, une entrée par membre |
| `game_approved` | + | `GameApproved` |
| `best_game` | + | `BestGameElected` — à 0 depuis ADR-035 : rien n'est écrit, la ligne reste pour l'historique |
| `bet_stake` | − | `PlaceBet` |
| `bet_withdrawn` | + | `WithdrawBet` (inverse exact de la mise) |
| `bet_payout` | + | `SettleMarket` (gain brut, mise comprise) |
| `bet_refund` | + | `VoidMarket` |
| `house_seed` | − (maison) | `OpenMarket` |
| `house_boost` | − (maison) | `BoostMarket` |
| `house_rounding` | − (maison) | `SettleMarket`, complément d'arrondi |
| `penalty_tokens` | − | Admin (rare ; la pénalité de référence est en points, pas en jetons) |
| `manual_adjustment` | ± | Admin, toujours avec `memo` et `created_by` |

Règles (renforcées par un trigger PostgreSQL **et** par le code) :
- `UPDATE` et `DELETE` interdits sur cette table (`CREATE RULE … DO INSTEAD NOTHING` ou trigger `RAISE EXCEPTION`).
- Index `(participant_id, event_id)` et `(event_id, reference_type, reference_id)`.
- Le solde d'un participant **doit** rester ≥ 0 : vérifié dans la transaction de mise sous verrou (voir [06-paris-et-cotes.md](06-paris-et-cotes.md) §5). Un trigger de garde est un filet supplémentaire.

### `bet_participant_balance` — vue matérialisée (lecture)

```sql
CREATE MATERIALIZED VIEW bet_participant_balance AS
SELECT event_id, participant_id, SUM(amount) AS balance, MAX(created_at) AS as_of
FROM bet_ledger_entry WHERE participant_id IS NOT NULL
GROUP BY event_id, participant_id;
```

Rafraîchie après chaque transaction ledger (`REFRESH … CONCURRENTLY`) ou remplacée par une requête directe : à 40 participants et quelques milliers de lignes, la somme directe est instantanée. **Décision : v1 = somme directe, pas de vue.** La vue reste documentée comme option de montée en charge.

### `bet_market`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK | |
| subject_type | enum `duel · team_match` | |
| subject_id | uuid | → duel_duel / team_match, sans FK |
| kind | enum `winner · exact_score · margin · best_player` | un marché par type par sujet ; UNIQUE (subject_type, subject_id, kind) |
| status | enum `open · closed · settled · voided` | |
| max_stake_ratio | numeric(4,3) | copié de la config à l'ouverture |
| opened_at, closed_at, settled_at, voided_at | | |
| winning_outcome_id | uuid nullable | |
| void_reason | text | |
| version | int | |

### `bet_outcome` — un camp

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| market_id | uuid FK | |
| label | varchar(40) | « Alice », « 2–0 », « Écart ≥ 2 » |
| ref_participant_id | uuid nullable | pour `winner` (duel) et `best_player` |
| ref_team_id | uuid nullable | pour `winner` (match d'équipe) |
| ref_value | varchar(20) nullable | `"2-0"` pour exact_score, `">=2"` pour margin |
| position | smallint | ordre d'affichage |

Le total misé par camp **n'est pas stocké** : `SELECT outcome_id, SUM(amount) FROM bet_bet WHERE market_id = ? AND status = 'active' GROUP BY outcome_id`, plus l'amorce et le boost lus dans le ledger (`reference_id = market_id`, `kind IN ('house_seed','house_boost')`). Voir [06-paris-et-cotes.md](06-paris-et-cotes.md) §3.

### `bet_bet` — une mise

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id, market_id, outcome_id, participant_id | uuid | |
| amount | int | > 0, CHECK |
| status | enum `active · withdrawn · won · lost · refunded` | |
| payout | int nullable | figé au règlement (brut, mise comprise) |
| odds_at_placement | numeric(8,3) | **indicatif seulement** — en mutuel la cote finale est celle de la fermeture. Sert au feed et aux stats |
| placed_at, withdrawn_at, settled_at | | |

Index `(market_id, status)`, `(participant_id, event_id)`. Un participant peut avoir **plusieurs mises** sur un même marché (il en ajoute) ; le plafond s'applique à la somme de ses mises actives sur ce marché.

Ces mises portent en revanche toutes sur **un seul camp** : un parieur qui tient Alice ne mise plus sur Bob tant qu'il ne l'a pas retirée (ADR-019). **Pas de contrainte SQL** — un index unique partiel sur `(market_id, participant_id)` filtré `status = 'active'` interdirait aussi de renforcer son camp, ce que la règle autorise. L'invariant tient dans `PlaceBet`, sous le `FOR UPDATE` de la ligne participant, et par ses tests.

### `bet_feed_item` — le fil du marché

`id, event_id, kind enum (big_bet · upset · payout · boost · market_open · market_close), payload jsonb, created_at`. Table de présentation, purgeable. Alimentée par `Betting\Realtime\FeedProjector`.

## 7. Module Games

### `game_game`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK | |
| proposed_by | uuid FK → participant nullable | null = ajouté par l'organisateur |
| sponsor_id | uuid FK nullable | = `proposed_by` une fois validé (le parrain) |
| name | varchar(60) | |
| material | text | |
| rules | text | 3 lignes max (limite UI, pas base) |
| win_condition | text | |
| format | enum `duel · team` | un jeu est 1v1 ou équipe, jamais les deux (#149, ADR-031) ; les `both` d'avant ont été convertis |
| leg_duration_min | smallint | |
| scoring | enum `legs · points · last_standing`, défaut `legs` | le mode de score (#276, ADR-057) ; `points` et `last_standing` exigent `format = team` (`CHECK`) |
| opens_bets | boolean, défaut `true` | le jeu ouvre-t-il des marchés (#276) ; toujours `false` pour `last_standing` (`CHECK`) |
| status | enum `proposed · approved · rejected · retired` | |
| reviewed_by, reviewed_at | | |

### `game_vote`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id, phase_id | uuid | la phase de vote (dimanche soir) |
| voter_id | uuid FK | |
| game_id | uuid FK | |
| rank | smallint | 1, 2, 3 → 3, 2, 1 points ; CHECK 1..3 |
| cast_at | | |

UNIQUE (phase_id, voter_id, rank) et UNIQUE (phase_id, voter_id, game_id). Interdiction de voter pour son jeu : CHECK impossible (jointure), vérifié dans `Games\Service\CastVote` + test.

## 8. Module Titles

### `title_title`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK | |
| key | varchar(32) | `duel_champion`, `team_champion`, `best_bettor`, `best_creator`, `absolute_champion`, `best_slogan`, `winner_of_winners` (#281) |
| label | varchar(60) | |
| rule | jsonb | `{"source": "ranking", "ranking": "individual"}` ou `{"source": "composite", "of": ["duel_champion","team_champion","best_bettor","best_creator"], "method": "rank_sum"}` |
| position | smallint | ordre de révélation |
| status | enum `pending · computed · revealed` | |
| winner_participant_id, winner_team_id | uuid nullable | |
| standings | jsonb | top 5 figé au calcul, pour la cérémonie. Le Champion absolu garde tous les joueurs, chacun avec `breakdown` (place, score et `absent` par trophée) et `total` (#256) |
| computed_at, revealed_at | | |

## 9. Module Admin

### `admin_audit_log`

| Colonne | Type | Notes |
|---|---|---|
| id | uuid PK | |
| event_id | uuid FK | |
| actor_participant_id | uuid nullable | |
| actor_user_id | uuid nullable | |
| action | varchar(48) | `score.recorded`, `score.corrected`, `duel.cancelled`, `penalty.applied`, `market.boosted`, `staff.granted`, `config.changed`, `join_code.rotated` |
| subject_type, subject_id | | |
| before, after | jsonb | diff |
| reason | text | obligatoire pour `corrected`, `cancelled`, `penalty` |
| ip_hash | char(64) | |
| created_at | timestamptz | |

Append-only comme le ledger. Toute action de staff écrit ici via un `AuditMiddleware` sur les commandes du module Admin, et les listeners des modules Duels/Teams y écrivent la saisie de score (`recorded_by` est déjà dans `duel_leg`, l'audit ajoute le contexte).

### `admin_penalty`
`id, event_id, participant_id, points int (négatif), tokens int (négatif, optionnel), reason text, related_duel_id uuid nullable, applied_by, applied_at`. Les points de pénalité sont lus par `Duels\Service\RecomputeRanking` (via `Admin\Contract\PenaltyReaderInterface`).

## 10. Requêtes de référence

Solde :
```sql
SELECT COALESCE(SUM(amount), 0) FROM bet_ledger_entry
WHERE event_id = :event AND participant_id = :p;
```

Cagnotte d'un marché par camp (avec maison) :
```sql
SELECT o.id, o.label,
       COALESCE(b.total, 0) + COALESCE(h.total, 0) AS pool
FROM bet_outcome o
LEFT JOIN (SELECT outcome_id, SUM(amount) total FROM bet_bet
           WHERE market_id = :m AND status = 'active' GROUP BY outcome_id) b ON b.outcome_id = o.id
LEFT JOIN (SELECT reference_id AS outcome_id, SUM(-amount) total FROM bet_ledger_entry
           WHERE reference_type = 'outcome' AND kind IN ('house_seed','house_boost')
           GROUP BY reference_id) h ON h.outcome_id = o.id
WHERE o.market_id = :m ORDER BY o.position;
```
(Les entrées maison d'amorce sont référencées sur l'**outcome**, pas sur le marché, pour savoir de quel côté elles tombent.)

Classement parieurs (jetons gagnés par les paris uniquement, pas la cagnotte totale — sinon le champion des duels serait aussi meilleur parieur) :
```sql
SELECT participant_id, SUM(amount) AS betting_net
FROM bet_ledger_entry
WHERE event_id = :event AND kind IN ('bet_stake','bet_withdrawn','bet_payout','bet_refund')
GROUP BY participant_id ORDER BY betting_net DESC;
```

## 11. Migrations et données de test

- Migrations Doctrine versionnées, une par PR, jamais éditées après merge.
- `App\DataFixtures\OlympiadeFixtures` : l'évènement de référence (édition 2) avec sa configuration complète, 24 participants, le catalogue de jeux. C'est le jeu de données des tests fonctionnels et de la démo.
- `App\DataFixtures\ChristmasFixtures` : l'Olympiade de Noël (#282), que monte `betclash:playtest --noel` : ses quatre phases, ses trois jeux d'équipe, vingt joueurs placés en quatre équipes nommées, et ses titres dans l'ordre de la cérémonie.
- Un `bin/console betclash:event:seed olympiade-2026` recharge cet évènement en dev.
