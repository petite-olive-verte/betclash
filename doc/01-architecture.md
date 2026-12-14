# 01 — Architecture

## 1. Résumé

BetClash est un **monolithe modulaire Symfony 7** : un seul déploiement, un seul schéma PostgreSQL, un seul hub Mercure — mais un code découpé en **modules aux frontières strictes** qui ne se parlent que par **évènements de domaine**.

Deux règles d'or, non négociables :

1. **Les modules communiquent uniquement par évènements de domaine** (Symfony Messenger, bus synchrone en v1). Jamais d'appel direct d'un service d'un module vers un service d'un autre module.
2. **Tout mouvement de jetons passe par le ledger append-only**, dans une transaction. Il n'existe aucun champ `balance` écrasable.

Une troisième règle découle du produit : **aucun chemin dans le code ne convertit des jetons en points sportifs.** Le module Betting n'émet aucun évènement que Duels, Teams ou Titles écoutent pour produire des points (voir [10-securite.md](10-securite.md) §2).

## 2. Vue d'ensemble

```mermaid
flowchart LR
    subgraph clients["Clients (navigateur)"]
        M["Écran maître<br/>(projeté)"]
        P["Écran joueur<br/>(téléphone)"]
        A["Tableau de bord<br/>commissaire / greffier"]
    end

    subgraph app["Symfony 7 (monolithe modulaire)"]
        HTTP["Contrôleurs · Live Components · Turbo"]
        BUS["Messenger (bus d'évènements de domaine)"]
        subgraph modules["Modules"]
            CORE["Core<br/>Event · Participant · Session"]
            DUELS["Duels"]
            TEAMS["Teams"]
            BET["Betting<br/>Ledger · Market"]
            GAMES["Games"]
            TITLES["Titles"]
            ADMIN["Admin"]
        end
        PUB["Publisher Mercure"]
    end

    PG[("PostgreSQL")]
    MERC["Hub Mercure"]

    M & P & A -- "HTTP / Turbo" --> HTTP
    HTTP --> modules
    modules <--> BUS
    modules --> PG
    modules --> PUB --> MERC
    MERC -- "SSE" --> M & P & A
```

## 3. Modules

| Module | Namespace | Activable ? | Responsabilité | Émet | Écoute |
|---|---|---|---|---|---|
| **Core** | `App\Module\Core` | Toujours actif | Évènement, phases, code de partie, participants, sessions anonymes, écran maître/joueur (composition), programme, compte à rebours | `EventCreated`, `EventPhaseChanged`, `EventRestarted`, `ParticipantJoined`, `ParticipantLeft`, `PlayRequestAnswered` | — |
| **Duels** | `App\Module\Duels` | Optionnel | Tours, rotation des adversaires, duels, manches, barème, classement individuel | `RoundPublished`, `DuelAnnounced`, `DuelStarted`, `DuelSettled`, `DuelCancelled`, `IndividualRankingUpdated` | `ParticipantJoined`, `GameApproved` |
| **Teams** | `App\Module\Teams` | Optionnel | Équipes, draft, tours d'équipes, matchs d'équipe, batailles, rotation public, classement par équipe, slogans et leur vote | `DraftStarted`, `DraftPickMade`, `DraftCompleted`, `TeamMatchAnnounced`, `TeamMatchBetsOpened`, `TeamMatchStarted`, `TeamMatchSettled`, `TeamMatchCancelled`, `TeamBattleAnnounced`, `TeamBattleSettled`, `TeamBattleCancelled`, `SloganWritten`, `SloganVoteCast` | `IndividualRankingUpdated` (capitaines) |
| **Betting** | `App\Module\Betting` | Optionnel | Ledger, cagnottes, marchés, mises, cotes, règlement, remboursement, boost, feed | `MarketOpened`, `BetPlaced`, `BetWithdrawn`, `MarketClosed`, `MarketSettled`, `MarketVoided`, `TokensCredited` | `ParticipantJoined` (cagnotte initiale), `DuelAnnounced`/`TeamMatchBetsOpened` (ouvre le marché), `DuelStarted`/`TeamMatchStarted` (ferme), `DuelSettled`/`TeamMatchSettled` (règle + crédite le gain de terrain), `DuelCancelled`/`TeamMatchCancelled` (rembourse), `GameApproved`, `BestGameElected` (bonus), `EventRestarted` (rend la cagnotte de départ) |
| **Games** | `App\Module\Games` | Optionnel | Catalogue, propositions, validation, parrains, votes 3·2·1, classement créateurs | `GameProposed`, `GameApproved`, `GameRejected`, `VoteCast`, `BestGameElected` | `EventPhaseChanged` (ouverture/fermeture du vote), `EventRestarted` (recopie le catalogue) |
| **Titles** | `App\Module\Titles` | Optionnel | Définition des titres, calcul, cérémonie | `TitleComputed`, `TitleRevealed` | `IndividualRankingUpdated`, `TeamMatchSettled`, `MarketSettled`, `BestGameElected` |
| **Organizer** | `App\Module\Organizer` | Toujours actif | Les pages web de l'organisateur : connexion par lien magique, mes évènements, l'assistant de création, le tableau de bord (#169 à #175, ADR-038). Le compte (`User`) vit dans Core. | — | — |
| **Admin** | `App\Module\Admin` | Toujours actif | Litiges, annulation, pénalités, correction de score, journal d'audit. La délégation greffier et commissaire est passée à Core (`StaffMember`) et Organizer (l'étape 5 de l'assistant, #174, ADR-042) | `PenaltyApplied`, `ScoreCorrected` | tout (journalisation) |

### 3.1 Le contrat de module

```php
interface ModuleInterface
{
    /** Clé stable, ex. "betting". Sert de clé dans ModuleConfig. */
    public static function key(): string;

    /** Modules dont l'activation est requise (ex. Teams requiert Duels si draft par classement). */
    public static function dependsOn(): array;

    /** Schéma JSON de la configuration (validé à l'enregistrement). */
    public function configSchema(): array;

    /** Valeurs par défaut de la configuration. */
    public function defaultConfig(): array;

    /** Onglets exposés sur l'écran maître, dans l'ordre. */
    public function masterScreenTabs(EventContext $ctx): iterable;

    /** Onglets exposés sur l'écran joueur. */
    public function playerScreenTabs(EventContext $ctx): iterable;
}
```

- Découverte par **service tagué** : `#[AutoconfigureTag('betclash.module')]`. Le `ModuleRegistry` les collecte ; ajouter un module = ajouter une classe.
- Activation et configuration **en base** : `Event ──< ModuleConfig(module_key, enabled, config JSONB)`. La configuration est validée contre `configSchema()` (bibliothèque `opis/json-schema` ou `justinrainbow/json-schema`).
- Un module désactivé : ses handlers d'évènements sont court-circuités par un `ModuleEnabledMiddleware` sur le bus (vérifie `ModuleConfig.enabled` pour l'évènement courant avant de dispatcher au handler). Ses onglets n'apparaissent pas. Ses routes retournent 404.

### 3.2 Structure d'un module

```
src/Module/Betting/
├── BettingModule.php               # implémente ModuleInterface
├── Config/BettingConfig.php        # objet typé lu depuis ModuleConfig.config
├── Domain/                         # logique pure, testée sans base
│   ├── Odds.php                    # calcul des cotes (value object)
│   ├── Settlement.php              # calcul des gains
│   ├── MarketState.php             # enum + transitions
│   └── Exception/
├── Entity/
│   ├── Market.php
│   ├── Bet.php
│   └── LedgerEntry.php
├── Repository/
├── Service/                        # orchestration : transactions, dispatch
│   ├── PlaceBet.php
│   ├── SettleMarket.php
│   ├── VoidMarket.php
│   └── Wallet.php                  # lecture du solde (SUM du ledger)
├── EventListener/                  # handlers Messenger des évènements d'autres modules
│   ├── OnDuelAnnounced.php
│   ├── OnDuelStarted.php
│   ├── OnDuelSettled.php
│   └── OnDuelCancelled.php
├── Event/                          # évènements de domaine émis par ce module
│   ├── BetPlaced.php
│   └── MarketSettled.php
├── Controller/
├── LiveComponent/
│   ├── MarketComponent.php         # cotes en direct, cagnotte
│   └── BetSlipComponent.php        # le ticket
├── Realtime/BettingPublisher.php   # traduit les évènements de domaine en messages Mercure
└── templates/
```

### 3.3 Les trois couches, à l'intérieur d'un module

| Couche | Contenu | Règle | Tests |
|---|---|---|---|
| **Présentation** | Contrôleurs, Live Components, templates Twig, contrôleurs Stimulus | Fins. Reçoivent, valident la forme, délèguent à un service, affichent. Zéro logique métier. | `WebTestCase` sur les parcours critiques ; Playwright pour le temps réel |
| **Domaine / Application** | `Domain/` (pur : value objects, calculs, machines à états) et `Service/` (orchestration : transaction, repositories, dispatch d'évènements) | `Domain/` n'importe **ni Doctrine ni Symfony**. `Service/` est le seul endroit qui ouvre une transaction. | Unitaires PHPUnit, sans base, sur `Domain/` ; intégration ciblée sur `Service/` |
| **Persistance** | Entités Doctrine, repositories | Les invariants simples vivent dans les entités (`Bet::__construct` refuse une mise ≤ 0). Pas de logique de calcul. | Couverts par les tests de service |

### 3.4 Frontières : ce qui est interdit

- `App\Module\X\*` ne peut importer `App\Module\Y\*` **que** depuis `Y\Event\*` (les évènements) et `Y\Contract\*` (interfaces de lecture publiques, ex. `RankingReaderInterface`). Vérifié par une règle **PHPStan** (`phpstan-deptrac`-like via `ergebnis/phpstan-rules` ou `deptrac`) en CI.
- Les entités d'un module peuvent référencer une entité d'un autre module **uniquement par identifiant** (`Uuid $duelId`), jamais par association Doctrine (`ManyToOne`). Exception : tout le monde peut référencer `Core\Entity\Event` et `Core\Entity\Participant` par association, ce sont le tronc commun.
- Le module `Betting` ne peut être écouté par `Duels`, `Teams`, `Titles` pour rien qui touche aux points — le seul usage de `MarketSettled` côté `Titles` est le classement **parieurs** (en jetons).

## 4. Évènements de domaine

### 4.1 Forme

```php
final readonly class DuelSettled implements DomainEvent
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $duelId,
        public Uuid $winnerId,
        public Uuid $loserId,
        public int $winnerRounds,
        public int $loserRounds,
        public \DateTimeImmutable $occurredAt,
    ) {}
}
```

- Immutables, sérialisables (nécessaire pour passer en asynchrone plus tard).
- Portent **des identifiants et des faits**, pas des entités.
- Toujours `eventId` en premier : c'est la clé de partition de tout (modules actifs, topics Mercure, autorisations).

### 4.2 Dispatch et transaction

Les évènements sont dispatchés **après commit** de la transaction qui les a produits (`DoctrineTransactionMiddleware` + `DispatchAfterCurrentBusMiddleware`). Un handler qui échoue ne doit pas annuler le fait d'origine (le duel *est* terminé même si le règlement du marché plante — on le rejoue depuis le journal d'échec).

```mermaid
sequenceDiagram
    participant G as Greffier (Live Component)
    participant S as Duels\Service\RecordRound
    participant DB as PostgreSQL
    participant B as Messenger bus
    participant BT as Betting\OnDuelSettled
    participant T as Titles\OnDuelSettled
    participant MP as Mercure

    G->>S: recordRound(duelId, scoreA, scoreB)
    S->>DB: BEGIN
    S->>DB: INSERT manche, UPDATE duel.status = SETTLED
    S->>DB: COMMIT
    S->>B: dispatch(DuelSettled)
    B->>BT: handle
    BT->>DB: BEGIN · ledger (gains de terrain + règlement marché) · COMMIT
    BT->>B: dispatch(MarketSettled, TokensCredited)
    B->>T: handle → recalcule classements
    B-->>MP: publishers → topics /event/{id}/…
```

### 4.3 Synchrone en v1, asynchrone sans réécriture

`config/packages/messenger.yaml` route tous les `DomainEvent` sur le transport `sync://`. Passer un module en asynchrone = changer le routage vers `doctrine://default` (transport Doctrine, pas de Redis à opérer). Les handlers sont déjà idempotents (voir §6).

## 5. Front : Symfony UX

| Besoin | Outil | Exemple |
|---|---|---|
| Navigation sans rechargement | **Turbo Drive** | Tout l'écran joueur |
| Mise à jour poussée d'un fragment | **Turbo Streams via Mercure** | Le lobby qui se remplit, le classement, le feed |
| Écran réactif avec état serveur | **Live Components** | Marché d'un duel, ticket de pari, saisie de scores, draft |
| Comportement fin côté client | **Stimulus (TypeScript strict)** | Compte à rebours, pulsation d'une cote qui change (↑↓), scanner QR, vibration au règlement |
| Build | **Vite** (`pentatrion/vite-bundle`) | TS strict, HMR en dev |

Règle : **la logique reste côté serveur**. Un contrôleur Stimulus ne calcule jamais une cote, il anime une cote reçue. Si de la logique client apparaît (formatage complexe du ticket), on ajoute Vitest à ce moment-là, pas avant.

Deux « applications » d'interface, une seule base de code :

- **Écran maître** (`/e/{code}/master`) — grand, registre « moment » du design system, clair le jour et sombre la nuit comme tous les écrans de la salle (#139). Pas d'action, que du spectacle. Il s'abonne à beaucoup de topics.
- **Écran joueur** (`/e/{code}`) — téléphone, registre « marché ». Toutes les actions : parier, voir son duel, voter.
- Le **tableau de bord** (`/e/{code}/desk`) — greffier et commissaire. Saisie et administration.

## 6. Idempotence et concurrence

- Chaque handler d'évènement vérifie l'état avant d'agir (`if ($market->isSettled()) return;`). Rejouer un évènement est sans effet.
- Les entités à état (`Duel`, `Market`, `Draft`) portent un `version` Doctrine (**verrouillage optimiste**). Deux greffiers qui saisissent la même manche : le second reçoit un `OptimisticLockException` traduit en message « déjà saisi par X ».
- Les opérations sur le ledger utilisent `SELECT … FOR UPDATE` sur le participant (verrou pessimiste court) pour garantir le plafond de mise (cf. [06-paris-et-cotes.md](06-paris-et-cotes.md) §5).

## 7. Arborescence du projet

```
betclash/
├── assets/                      # TS strict, contrôleurs Stimulus, CSS (design system)
│   ├── controllers/
│   ├── ds/                      # tokens importés de Claude Design (même source que la page évènement)
│   └── app.ts
├── config/
├── doc/                         # ← vous êtes ici
├── migrations/
├── public/
├── src/
│   ├── Kernel.php
│   ├── Shared/                  # DomainEvent, Uuid, Clock, ModuleInterface, ModuleRegistry, middlewares
│   └── Module/
│       ├── Core/
│       ├── Duels/
│       ├── Teams/
│       ├── Betting/
│       ├── Games/
│       ├── Titles/
│       ├── Organizer/
│       └── Admin/
├── templates/                   # layouts ; les templates de module vivent dans le module
├── tests/
│   ├── Unit/Module/…            # miroir de src, domaine pur
│   ├── Functional/              # WebTestCase
│   └── e2e/                     # Playwright (TS)
├── compose.yaml                 # postgres, mercure, mailpit
└── .github/workflows/
```

## 8. Dépendances principales

| Paquet | Usage |
|---|---|
| `symfony/symfony` 7.x (skeleton web) | Base |
| `symfony/ux-turbo`, `symfony/ux-live-component`, `symfony/stimulus-bundle` | Front |
| `symfony/mercure-bundle` | Temps réel |
| `symfony/messenger` | Bus d'évènements de domaine |
| `doctrine/orm`, `doctrine/migrations` | Persistance |
| `symfony/uid` | UUID v7 partout (triables par temps) |
| `symfony/workflow` | Machines à états `Duel`, `Market`, `Event` (définitions déclaratives + garde-fous) |
| `pentatrion/vite-bundle` | Build TS |
| `endroid/qr-code` | QR du code de partie |
| `opis/json-schema` | Validation des `ModuleConfig` |
| `phpstan/phpstan` + `-symfony` + `-doctrine`, `friendsofphp/php-cs-fixer`, `phpunit/phpunit`, `dama/doctrine-test-bundle` | Qualité |
| `@playwright/test` | E2E multi-contextes |
