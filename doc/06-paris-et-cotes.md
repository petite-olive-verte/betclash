# 06 — Paris & cotes (module Betting)

## 1. Le modèle : pari mutuel

Personne ne fixe les cotes. Toutes les mises d'un marché forment une **cagnotte** ; à la fermeture, la cagnotte entière est redistribuée aux parieurs du camp gagnant, **au prorata** de leurs mises. La cote d'un camp est donc :

```
cote(camp) = cagnotte_totale / cagnotte(camp)
```

et elle **bouge à chaque mise**. Plus un camp est chargé, moins il paie. Il n'y a pas de marge de la maison : la maison **apporte** des jetons (amorce, boost, centimes d'arrondi), elle n'en prend jamais.

## 2. Cycle de vie d'un marché

```mermaid
stateDiagram-v2
    [*] --> open : DuelAnnounced / TeamMatchBetsOpened<br/>+ amorce maison
    open --> closed : DuelStarted (première manche)<br/>ou fermeture manuelle
    closed --> settled : DuelSettled → payouts
    open --> voided : DuelCancelled
    closed --> voided : DuelCancelled (forfait, égalité, match arrangé)
    settled --> voided : annulation après coup<br/>(inverse les payouts, rembourse)
    settled --> [*]
    voided --> [*]
```

| État | Miser | Retirer | Ce qui s'affiche |
|---|---|---|---|
| `open` | ✔ | ✔ | Cotes vivantes, répartition, ticket actif |
| `closed` | — | — | Cotes figées « dernières cotes », « en cours » |
| `settled` | — | — | Résultat, gains, « +26 » |
| `voided` | — | — | « Remboursé : {motif} » |

Le marché d'un match d'équipe n'ouvre pas à la publication de son tour, mais au **moment des paris** : le desk l'ouvre au mur, puis « Fermer les paris et lancer le match » le ferme (ADR-063).

## 3. Calcul des cotes

Value object pur, `Betting\Domain\Odds` :

```php
final readonly class Odds
{
    /** @param array<string,int> $pools  outcomeId => total misé (joueurs + maison) */
    public static function fromPools(array $pools): self;

    public function total(): int;
    public function decimal(string $outcomeId): float;     // total / pool[outcome], ≥ 1.0
    public function share(string $outcomeId): float;       // pool[outcome] / total, pour « 78 % sur Alice »
    public function potentialPayout(string $outcomeId, int $stake): int; // voir §4, en simulant la mise
}
```

- Une cote se calcule sur **la cagnotte incluant la mise qu'on s'apprête à faire** pour afficher un gain potentiel honnête : miser 10 sur Bob (25 → 35) avec Alice à 65 donne `total = 100`, cote Bob = 100/35 = 2,857, gain potentiel = `ceil(10 × 2,857) = 29`… **mais** ce n'est qu'indicatif : la cote finale est celle de la fermeture. L'UI le dit (« cote actuelle », jamais « ta cote »).
- Affichage : décimale à 2 chiffres, `tabular-nums`, flèche ↑/↓ au changement, pulsation.
- `share` alimente la barre de répartition (« 78 % des jetons sont sur Alice ») — en mutuel, cette information **est** la cote.

Exemple de référence (celui de la page évènement, `bettingExample`) : Alice 65 (dont 5 maison), Bob 25 (dont 5 maison), je mise 10 sur Bob.

| | Avant ma mise | Après |
|---|---|---|
| Cagnotte Alice | 65 | 65 |
| Cagnotte Bob | 25 | 35 |
| Total | 90 | 100 |
| Cote Alice | 1,38 | 1,54 |
| Cote Bob | 3,60 | 2,86 |

Bob gagne : je touche `ceil(10 × 100 / 35) = ceil(28,57) = 29`, soit **+19 net**. Alice gagne : **−10**.

## 4. Règlement

`Betting\Domain\Settlement::compute(Odds $final, string $winningOutcome, array $bets): array<betId, payout>` :

```
pour chaque mise gagnante m :
    payout(m) = ceil( m.amount × total / pool[winning] )
```

- **Arrondi au jeton supérieur** (`config.rounding = ceil`) : la somme des payouts peut dépasser la cagnotte de quelques jetons ; la différence est une entrée ledger `house_rounding` (maison, négative). La maison absorbe les centimes, jamais le joueur.
- Les mises perdantes passent `lost`, `payout = 0`. Leur mise a déjà été débitée à la pose.
- Les mises gagnantes passent `won`, `payout` figé, et une entrée ledger `bet_payout` (+payout) par mise, clé d'idempotence `settle:{marketId}:{betId}`.
- Si **personne n'a misé sur le camp gagnant** (seulement l'amorce maison) : toutes les mises sont perdantes, la cagnotte va à la maison (entrée `house_rounding` positive… non : on n'écrit rien pour la maison, le ledger de la maison n'a pas besoin d'être équilibré — les entrées maison servent seulement à calculer les cagnottes). **Décision** : la maison n'a pas de solde ; ses entrées sont des faits, pas un compte.
- Si le camp gagnant n'a **que** de la maison et personne d'autre — cas ci-dessus — le feed dit « Personne n'y croyait. »

Propriétés testées unitairement (`tests/Unit/Module/Betting/SettlementTest`) :
- `Σ payouts ≥ total` et `Σ payouts − total < nombre de mises gagnantes` (au plus 1 jeton d'arrondi par mise).
- Une mise seule sur le camp gagnant reçoit exactement `total`.
- Deux mises égales reçoivent le même payout.
- Payout d'une mise ≥ sa mise (cote ≥ 1).

## 5. Poser une mise : la transaction

`Betting\Service\PlaceBet::__invoke(PlaceBetCommand $c)` — c'est **la** transaction sensible du projet.

```mermaid
sequenceDiagram
    participant LC as BetSlipComponent
    participant S as PlaceBet
    participant DB
    participant Bus
    LC->>S: (participant, market, outcome, amount)
    S->>DB: BEGIN
    S->>DB: SELECT participant FOR UPDATE  (sérialise les mises d'un même joueur)
    S->>DB: SELECT market (version) — status = open ?
    S->>S: gardes (voir liste)
    S->>DB: solde = SUM(ledger) ; déjà misé sur ce marché = SUM(bets active)
    S->>S: amount ≤ solde ? amount + déjà_misé ≤ floor(solde_avant_marché × ratio) ?
    S->>DB: INSERT bet (active) ; INSERT ledger bet_stake −amount
    S->>DB: COMMIT
    S->>Bus: BetPlaced(marketId, outcomeId, amount, participantId)
    Bus-->>LC: (via Mercure) nouvelles cotes pour tous
```

Gardes, toutes testées :

| Garde | Erreur | Config |
|---|---|---|
| Marché `open` | `MarketClosed` | — |
| Montant entier > 0 | `InvalidStake` | — |
| Solde suffisant | `InsufficientTokens` | — |
| Plafond : `Σ mises actives du joueur sur ce marché + amount ≤ floor(solde_de_référence × max_stake_ratio)` | `StakeCapExceeded` | `max_stake_ratio` (0,20) |
| Pas sur son propre duel (participant ∈ {a, b}) | `OwnDuel` | `forbid_own_duel` |
| Pas sur le match de son équipe (membre de a ou b) | `OwnTeamMatch` | `forbid_own_team_match` |
| Un seul camp par marché : aucune mise active sur un **autre** camp (renforcer le sien reste permis ; retirer rend la main — ADR-019) | `CampAlreadyBacked` | — |
| Participant `active` | `ParticipantInactive` | — |
| Module actif, évènement `running` | `BettingUnavailable` | — |

**Solde de référence pour le plafond** : le solde **au moment de la mise, mises déjà engagées sur ce marché non déduites** (sinon on pourrait contourner en misant en trois fois ; avec cette définition on ne peut pas dépasser 20 % du solde d'entrée sur un même marché). Formellement : `ref = solde_courant + Σ mises actives du joueur sur ce marché`. Un solde de 100 → 20 max sur un marché, que ce soit en une ou en quatre mises.

Le verrou `FOR UPDATE` sur la ligne participant suffit : il sérialise toutes les écritures ledger d'un joueur (mise, retrait). Les crédits (gains, règlements) sont faits par les handlers et prennent le même verrou. Pas de verrou sur le marché à la pose (il y aurait contention entre 30 parieurs) ; la fermeture prend un verrou sur le marché **et** vérifie qu'aucune mise ne s'insère après (`closed_at` comparé à `placed_at` dans la transaction de règlement — une mise postérieure à la fermeture est remboursée, pas réglée).

## 6. Retirer ou modifier une mise

Tant que le marché est `open` : `WithdrawBet` passe la mise `withdrawn` et écrit `bet_withdrawn +amount` (jamais de suppression). Modifier = retirer + reposer (deux entrées ledger, une trace complète). Le feed ne célèbre pas les retraits, mais l'historique du joueur les montre.

Pas de cash-out : revendre une position en cours de duel n'a pas de sens propre en mutuel (à qui ?). Écarté sciemment.

## 7. Annulation et remboursement

`VoidMarket(reason)` :
- Depuis `open`/`closed` : chaque mise `active` → `refunded`, ledger `bet_refund +amount` (clé `refund:{marketId}:{betId}`).
- Depuis `settled` (annulation après coup — match arrangé découvert après, correction de score) : pour chaque mise `won`, ledger `bet_payout` **inverse** (`−payout`, kind `bet_payout`, memo « annulation »), puis remboursement de toutes les mises comme ci-dessus. Le solde du joueur peut passer **négatif transitoirement** s'il a déjà remisé ses gains — accepté, c'est le prix d'une annulation tardive ; l'UI l'explique (« ton gain de 26 sur le duel annulé a été repris »). Un solde négatif bloque les mises jusqu'à remontée > 0.
- Correction de score après règlement (`ScoreCorrected` avec inversion du vainqueur) = `VoidMarket` puis **re-règlement** avec le bon vainqueur (nouvelles clés d'idempotence suffixées `:v2`). Même mécanique, donc même tests.

Déclencheurs : `DuelCancelled`, `TeamMatchCancelled`, `EventPhaseChanged` (marchés orphelins), fermeture de l'évènement, action manuelle du commissaire sur un marché seul.

## 8. Amorce et boost (la maison)

- **Amorce** (`house_seed_per_outcome`, 5) : à l'ouverture, une entrée ledger par camp, `participant_id = NULL`, `kind = house_seed`, `reference_type = outcome`, `amount = −5`. Elle compte dans la cagnotte du camp — donc dans la cote — mais ne touche **aucun payout** : la maison ne « gagne » jamais. Concrètement, un camp gagnant où seuls des joueurs ont misé se partage aussi les 10 jetons d'amorce : c'est le cadeau de la maison qui garantit qu'il y a toujours une cote à prendre.
- **Boost** (`boost_enabled`) : le commissaire ajoute N jetons maison sur un camp délaissé (`house_boost`, audité, annoncé dans le feed et sur l'écran maître : « ⚡ Cote boostée sur Bob »). Plafond `boost_max_per_market` (défaut 20) pour éviter de fausser un marché. Outil d'animation, pas de correction.

## 9. Marchés annexes (matchs d'équipe)

| kind | Camps | Résolution |
|---|---|---|
| `winner` | équipe A, équipe B | `winner_team_id` |
| `exact_score` | toutes les issues possibles pour `legs_to_win` (2–0, 2–1, 1–2, 0–2) | `score_a–score_b` |
| `margin` | « net » (2–0 / 0–2), « serré » (2–1 / 1–2) | `|score_a − score_b|` |
| `best_player` | chaque joueur des deux équipes | `best_player_id` saisi par le greffier |

Chaque marché a sa cagnotte, ses cotes, son amorce, son propre plafond (20 % s'applique par marché). Ils s'ouvrent et se ferment avec le marché `winner`. Les paris annexes sont ce qui sauve l'intérêt d'un match joué d'avance.

En v1 les annexes n'existent que sur les **matchs d'équipe** (`subject_type = team_match`) ; rien ne les empêche techniquement sur les duels — c'est un paramètre (`side_markets_on_duels`, défaut `false`).

## 10. Le ticket et l'expérience

- **Ticket persistant** (Live Component `BetSlipComponent`, ancré en bas de l'écran joueur) : on y ajoute une sélection depuis n'importe quelle vue du marché, on saisit la mise, on voit solde, plafond restant, cote actuelle et gain potentiel, on valide d'un geste. En v1, **une sélection à la fois** (les combinés sont v2 ; le ticket est conçu pour en accueillir plusieurs).
- **Cotes vivantes** : `MarketComponent` reçoit les nouvelles cagnottes par Mercure ; un contrôleur Stimulus `odds` compare l'ancienne et la nouvelle valeur, affiche ↑/↓ et pulse 600 ms.
- **Tendances** : sur le marché et sur l'écran maître, la répartition par camp et « les plus pariés ».
- **Feed** (`bet_feed_item`) : gros coups (`amount ≥ feed.big_bet_threshold`, défaut 15), mises sur l'outsider (`share < 0,25`), gains ≥ 20, boosts, ouvertures/fermetures. Sur l'écran maître, un gros gain déclenche une célébration.
- **Historique & stats** : onglet « Moi » — voir [04-flow-utilisateurs.md](04-flow-utilisateurs.md) §6.

## 11. La règle d'or, dans le code

Aucun handler dans `Duels`, `Teams`, `Titles` (hors classement **parieurs**) n'écoute un évènement de `Betting`. Vérifié par :
1. Une règle PHPStan interdisant `App\Module\Betting\Event\*` dans les `EventListener` de ces modules (sauf `Titles\EventListener\OnMarketSettledForBettorRanking`).
2. Un test d'architecture (`tests/Architecture/GoldenRuleTest`) qui introspecte les handlers Messenger enregistrés.
3. Un test de propriété : après n'importe quelle séquence de mises et de règlements, les `points` de `duel_ranking_snapshot` sont inchangés.

## 12. Ce qui est testé

| Test | Type |
|---|---|
| Cotes, parts, gain potentiel sur l'exemple de référence | Unitaire |
| Règlement : propriétés d'arrondi (§4) | Unitaire (property-based, `eris` ou boucles seedées) |
| Plafond en mises fractionnées | Unitaire + intégration |
| Mise concurrente de deux joueurs, mise pendant la fermeture | Intégration (transactions réelles, Postgres) |
| Annulation après règlement : soldes cohérents, idempotent au rejeu | Intégration |
| Ticket : miser, voir la cote bouger sur un autre téléphone | Playwright |
| Règle d'or | Architecture |
