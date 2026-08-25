# 13 — Backlog de développement

Tickets regroupés par **étape** de la feuille de route ([README](README.md)). Chaque ticket a un identifiant stable (`BC-xxx`), une taille (S < ½ j · M ≈ 1 j · L ≈ 2–3 j), ses dépendances et ses critères d'acceptation. Un ticket = une PR.

Convention de titre de commit/PR : comme le dépôt de la page évènement — en français, descriptif (`feat: le lobby se remplit en direct sur l'écran maître`).

Légende statut : ☐ à faire · ◐ en cours · ☑ fait.

---

## Étape 0 — Fondations (squelette, CI, outillage)

| ID | Titre | Taille | Dépend de |
|---|---|---|---|
| BC-001 | Squelette Symfony 7 (webapp), PHP 8.3, `symfony/uid`, Doctrine, PostgreSQL | S | — |
| BC-002 | `compose.yaml` : FrankenPHP (avec Mercure), Postgres 16, Mailpit ; `make dev` | M | BC-001 |
| BC-003 | Vite + `pentatrion/vite-bundle`, TypeScript strict, Stimulus, Turbo, Live Components | M | BC-001 |
| BC-004 | Qualité : PHPStan niveau max (+symfony, +doctrine, +strict-rules), PHP-CS-Fixer `@Symfony:risky`, Deptrac avec les couches de modules | M | BC-001 |
| BC-005 | PHPUnit : suites `unit` / `functional`, `dama/doctrine-test-bundle`, premier test | S | BC-004 |
| BC-006 | Playwright : config Chromium, fixtures `masterPage` / `playerPage`, premier test « la home s'affiche » | M | BC-003 |
| BC-007 | CI GitHub Actions `ci.yml` : cs → stan → deptrac → ts → unit → functional → build → e2e ; caches | M | BC-004..006 |
| BC-008 | `Shared/` : `DomainEvent`, `Clock`, `ModuleInterface`, `ModuleRegistry` (tag `betclash.module`), `ModuleEnabledMiddleware`, dispatch après commit | M | BC-001 |
| BC-009 | Importer le design system (tokens Claude Design, `ds/`) dans `assets/`, layouts `master` / `player` / `desk`, thème clair/sombre | M | BC-003, brief design |
| BC-010 | `Dockerfile` multi-stage, `deploy.yml` (GHCR → SSH → migrate → `/health` → rollback), environnements staging/prod | L | BC-007 |

**Critère de sortie** : CI verte sur `main`, `make dev` donne une page d'accueil servie par FrankenPHP, un test Playwright passe en CI.

---

## Étape 1 — Tronc commun : évènement, code de partie, lobby

| ID | Titre | Taille | Dépend de |
|---|---|---|---|
| BC-101 | Entités Core : `User`, `Event`, `Phase`, `ModuleConfig`, `Participant`, `Session`, `EventStaff` + migrations | M | BC-008 |
| BC-102 | Compte organisateur : inscription par lien magique, connexion, `/me` | M | BC-101 |
| BC-103 | Créer un évènement (nom, édition, dates, fuseau) ; machine à états `draft → open → running → finished → archived` (`symfony/workflow`) | M | BC-101 |
| BC-104 | Configuration des modules : activation, formulaire généré depuis `configSchema()`, validation JSON Schema, valeurs par défaut Olympiade | L | BC-103 |
| BC-105 | Programme : CRUD des phases, une seule active, `EventPhaseChanged` avec écran de confirmation listant ce qui sera perdu | M | BC-103 |
| BC-106 | `JoinCode` : génération, unicité, rotation, QR (`endroid/qr-code`), route `/j/{code}` | S | BC-103 |
| BC-107 | Rejoindre : formulaire pseudo/avatar/rôle, validation d'unicité, `Session` + cookie, `ParticipantJoined` | M | BC-106 |
| BC-108 | `SessionTokenAuthenticator`, firewall `event_participant`, `EventVoter` (rôles par évènement) | M | BC-107 |
| BC-109 | Rate limiting sur `/j/*` et `/join`, message uniforme code inconnu/fermé/verrouillé | S | BC-107 |
| BC-110 | Mercure : bundle, JWT d'abonnement par écran, `HubInterface` + `SpyHub` en test, `Realtime\Coalescer` | M | BC-002, BC-008 |
| BC-111 | Lobby écran maître : code + QR en grand, grille des avatars, Turbo Stream sur `/event/{id}/lobby` | M | BC-110, BC-009 |
| BC-112 | Lobby écran joueur : « tu es dans la partie », liste, programme, compte à rebours (Stimulus), heartbeat `last_seen_at` | M | BC-111 |
| BC-113 | Jeton écran maître signé (`/master?t=`), lecture seule, révocable ; onglet « Écran » du desk (vue, mode auto) | M | BC-111 |
| BC-114 | Verrouillage du lobby, `max_participants`, kick, arrivée tardive en spectateur | S | BC-107 |
| BC-115 | Reconnexion : code de reprise à 4 chiffres, parcours « c'est toi ? », validation par le commissaire sur le desk | M | BC-108 |
| BC-116 | `ScreenComposer` : assemblage des onglets maître/joueur depuis les modules actifs ; `PlayerFocus` | M | BC-104 |
| BC-117 | Check-list de lancement (`launchRequirements()` par module), transition `open → running` | S | BC-104 |
| BC-118 | Fixtures `OlympiadeFixtures` + commande `betclash:event:seed olympiade-2026` | S | BC-101 |
| BC-119 | E2E : maître + 2 téléphones, le lobby se remplit en direct sur les trois ; rechargement du maître sans reconnexion | M | BC-111, BC-006 |

**Critère de sortie** : démo « Kahoot » — un code sur l'écran, trois téléphones qui entrent, la grille qui se remplit.

---

## Étape 2 — Ledger, marché, cotes en direct (risque n°1)

| ID | Titre | Taille | Dépend de |
|---|---|---|---|
| BC-201 | `bet_ledger_entry` : entité, migration, trigger interdisant UPDATE/DELETE, `Wallet::balance()`, clé d'idempotence | M | BC-101 |
| BC-202 | `OnParticipantJoined` → `starting_tokens` ; solde affiché dans le lobby joueur | S | BC-201, BC-107 |
| BC-203 | `Odds` (value object) : cotes, parts, gain potentiel ; tests unitaires sur l'exemple de référence | S | — |
| BC-204 | `Settlement` : payouts avec `ceil`, `house_rounding` ; tests de propriétés (arrondi, égalité, mise seule) | M | BC-203 |
| BC-205 | Entités `Market`, `Outcome`, `Bet` ; machine à états du marché ; `OpenMarket` avec amorce maison sur chaque camp | M | BC-201 |
| BC-206 | `PlaceBet` : transaction, `FOR UPDATE`, toutes les gardes (plafond fractionné, propre duel, solde, marché ouvert), `Idempotency-Key` | L | BC-205 |
| BC-207 | `WithdrawBet` (retrait, modification = retrait + repose) | S | BC-206 |
| BC-208 | `CloseMarket`, `SettleMarket` (mise postérieure à la fermeture → remboursée), `VoidMarket` (depuis open/closed/settled avec inversion) | L | BC-204, BC-206 |
| BC-209 | Tests d'intégration concurrence : deux mises simultanées, mise pendant la fermeture, rejeu d'un règlement | M | BC-208 |
| BC-210 | `MarketComponent` (Live) : cagnottes, cotes, répartition « 78 % sur Alice », statut ; publication sur `/event/{id}/market/{id}` | M | BC-205, BC-110 |
| BC-211 | Stimulus `odds` : ↑/↓ et pulsation au changement, `tabular-nums` | S | BC-210 |
| BC-212 | `BetSlipComponent` : ticket persistant en bas d'écran, sélection, mise, plafond restant, gain potentiel, validation, erreurs | L | BC-206, BC-210 |
| BC-213 | `BoostMarket` (commissaire, plafond `boost_max_per_market`, audité, annoncé) | S | BC-208 |
| BC-214 | Feed : `bet_feed_item`, `FeedProjector` (gros coups, outsider, gains, boosts), topic `/feed`, affichage joueur + maître | M | BC-208 |
| BC-215 | Fiche joueur « Moi » : solde, mes paris en cours/réglés, bilan, plus gros gain, taux de réussite | M | BC-208 |
| BC-216 | Écran maître : vue « marché » d'un duel (cotes géantes, barre de répartition, derniers coups) | M | BC-210, BC-009 |
| BC-217 | Test d'architecture `GoldenRuleTest` + règle Deptrac Betting → autres modules | S | BC-004 |
| BC-218 | E2E : un téléphone mise, la cote bouge sur l'autre téléphone et sur le maître en < 500 ms ; règlement → « +26 » | M | BC-212 |
| BC-219 | Commande de démo `betclash:demo:market` : ouvre un marché factice et simule des mises (pour la démo et le chrono) | S | BC-208 |

**Critère de sortie** : la démo qui vend le produit — lobby + un marché dont les cotes bougent en direct sur tous les écrans.

---

## Étape 3 — Duels : machine à états, greffier, appariement suisse

| ID | Titre | Taille | Dépend de |
|---|---|---|---|
| BC-301 | Entités `Round`, `Duel`, `Leg`, `RankingSnapshot` ; contraintes d'unicité ; `symfony/workflow` du duel | M | BC-101 |
| BC-302 | Entité `Game` minimale (nom, format, capacité) + saisie par l'organisateur (le catalogue complet est en étape 5) | S | BC-101 |
| BC-303 | `SwissPairing` : algorithme glouton + backtracking, capacité des jeux, bye, seed, relaxations déclarées | L | — |
| BC-304 | Tests de propriétés du pairing (8→40 joueurs × 5 tours × 200 seeds), simulateur CLI `betclash:simulate:swiss` | M | BC-303 |
| BC-305 | `GenerateRound` (brouillon) + écran commissaire : aperçu, avertissements, correction manuelle avec revérification, `PublishRound` | L | BC-303 |
| BC-306 | `StartDuel`, `RecordLeg`, `SettleDuel` (barème → points figés), annulation de la dernière manche, verrou optimiste | M | BC-301 |
| BC-307 | Desk greffier : liste par terrain, écran de saisie à deux gros boutons, à une main ; conflits « déjà saisi par X » | M | BC-306 |
| BC-308 | `RecomputeRanking` (points, Buchholz, manches, pénalités via `PenaltyReaderInterface`), topic `/ranking/individual` | M | BC-306 |
| BC-309 | Betting écoute Duels : `OnDuelAnnounced` (ouvre), `OnDuelStarted` (ferme), `OnDuelSettled` (+10 & règle), `OnDuelCancelled` (rembourse) | M | BC-208, BC-306 |
| BC-310 | `CancelDuel` (commissaire, motif, rejouer oui/non), `WithdrawParticipant` (forfait → bye pour l'adversaire) | M | BC-306 |
| BC-311 | Écran joueur « ton duel » : adversaire, jeu, terrain, score en direct ; focus automatique quand ça commence | M | BC-306, BC-116 |
| BC-312 | Écran joueur « duels » : grille du tour, filtres à venir / en cours / terminés, accès au marché de chacun | M | BC-311 |
| BC-313 | Écran maître : grille du tour, vue « duel en cours » (score + cotes), classement individuel animé | L | BC-308, BC-216 |
| BC-314 | Historique des duels dans la fiche joueur ; face-à-face sur la page d'un duel | S | BC-308 |
| BC-315 | Onglet classements joueur (individuel, parieurs) | S | BC-308 |
| BC-316 | E2E : publier un tour, saisir un duel sur le desk, résultat sur les deux téléphones et le maître, marché réglé | M | BC-313 |

**Critère de sortie** : un samedi complet jouable — 5 tours, saisie, classements, paris.

---

## Étape 4 — Équipes : draft, round robin, matchs, rotation

| ID | Titre | Taille | Dépend de |
|---|---|---|---|
| BC-401 | Entités `Team`, `TeamMember`, `Draft`, `DraftPick`, `TeamMatch`, `TeamMatchLeg` | M | BC-101 |
| BC-402 | Ouverture du draft à l'activation de la phase : capitaines depuis `RankingReaderInterface`, ordre serpentin ; modes `random` / `free` | M | BC-401, BC-308 |
| BC-403 | `MakePick` (garde : bon tour, joueur libre, verrou), « choisir pour lui » par le commissaire | M | BC-402 |
| BC-404 | Draft écran maître (tableau qui se remplit, « au tour de… ») + Live Component capitaine + vue joueur « mon équipe se forme » | L | BC-403 |
| BC-405 | `RoundRobin` (méthode du cercle) + rotation public ; génération des matchs à l'activation de la phase ; tests | M | BC-401 |
| BC-406 | Machine à états du match, saisie greffier (réutilise BC-307), `best_player_id` obligatoire si marché annexe, `TeamMatchSettled` | M | BC-405, BC-307 |
| BC-407 | Betting : marchés `winner` par équipe, `forbid_own_team_match`, +10 par membre de l'équipe gagnante (idempotent par joueur) | M | BC-406, BC-309 |
| BC-408 | Paris annexes : `exact_score`, `margin`, `best_player` — ouverture groupée, résolution, plafond par marché | L | BC-407 |
| BC-409 | Classement par équipe, topic `/ranking/team` | S | BC-406 |
| BC-410 | Écran joueur « mon match » / « je suis public → parier » ; écran maître : match en cours, marchés annexes, classement par équipe | L | BC-408 |
| BC-411 | E2E : draft à deux capitaines sur deux contextes ; match d'équipe avec pari annexe | M | BC-410 |

---

## Étape 5 — Catalogue, votes, titres, cérémonie

| ID | Titre | Taille | Dépend de |
|---|---|---|---|
| BC-501 | Catalogue complet : proposition par un participant (formulaire avec contraintes affichées), validation/refus organisateur → `GameApproved`, parrain | M | BC-302 |
| BC-502 | Betting : `OnGameApproved` (+10 parrain), `OnBestGameElected` (+50) | S | BC-501 |
| BC-503 | Votes 3·2·1 : `CastVote` (pas le sien, modifiable pendant la phase), UI de classement à trois cases | M | BC-501, BC-105 |
| BC-504 | `TallyVotes` à la clôture de la phase, départage, `BestGameElected` ; classement créateurs cumulé, topic `/ranking/creator` | M | BC-503 |
| BC-505 | Entité `Title`, règles (`ranking`, `composite rank_sum`), `ComputeTitles` à l'activation de la cérémonie ; net des paris pour `best_bettor` | M | BC-308, BC-409, BC-504 |
| BC-506 | Cérémonie : desk « révéler le suivant », écran maître (3e, 2e, 1er, animation), téléphones avec 3 s de délai | L | BC-505 |
| BC-507 | Onglet « jeux » joueur : catalogue, mes propositions, votes reçus | S | BC-501 |
| BC-508 | E2E : vote sur deux téléphones, clôture, titre révélé sur le maître | S | BC-506 |

---

## Étape 6 — Administration, audit, robustesse

| ID | Titre | Taille | Dépend de |
|---|---|---|---|
| BC-601 | `admin_audit_log` append-only, `AuditMiddleware` sur les commandes de staff, entrées de saisie de score | M | BC-008 |
| BC-602 | Pénalités (points, jetons optionnels, motif, duel lié) ; prise en compte dans le classement | S | BC-601, BC-308 |
| BC-603 | Correction de score après règlement : `CorrectScore` → void + re-règlement (clés `:v2`), motif obligatoire | M | BC-601, BC-208 |
| BC-604 | Délégation des rôles (greffier / commissaire) depuis le desk, révocation | S | BC-108 |
| BC-605 | Feed des décisions (annulations, pénalités, corrections, boosts) sur l'écran maître et l'onglet classements | S | BC-601, BC-214 |
| BC-606 | Rattachement de compte depuis la fiche joueur et à la fin de l'évènement ; `/me` liste les participations | M | BC-102 |
| BC-607 | Dégradation sans Mercure : Stimulus `fallback-refresh`, indicateur « hors ligne » sur le maître | S | BC-110 |
| BC-608 | Page `/health`, onglet « santé » du desk (connexions Mercure, dernière publication, erreurs), logs JSON, Sentry | M | BC-010 |
| BC-609 | Export JSON de l'évènement, archivage automatique J+30, révocation des sessions | S | BC-103 |
| BC-610 | Suppression de compte (détachement des participants) | S | BC-606 |
| BC-611 | CSP, entêtes de sécurité, `composer audit` / `npm audit` en CI | S | BC-007 |
| BC-612 | Répétition générale sur staging avec 10 téléphones ; sauvegardes `pg_dump` 15 min ; gel de prod | M | BC-010 |

---

## v2 (hors périmètre, notés pour mémoire)

| ID | Titre |
|---|---|
| BC-901 | Paris combinés avec plafond dédié ; ticket multi-sélections |
| BC-902 | Bet builder (annexes combinés d'un même match) |
| BC-903 | Notifications web push (« ton marché ferme dans 2 min », « pari réglé : +26 ») |
| BC-904 | Module Invitations : liens nominatifs, pré-inscription, propositions de jeux avant le jour J |
| BC-905 | Heuristique de détection de match arrangé (alerte au commissaire, jamais automatique) |
| BC-906 | Formats de tournoi supplémentaires : élimination directe, poules |
| BC-907 | Succès / badges |
| BC-908 | Statistiques inter-éditions sur `/me` |

---

## Vue d'ensemble des dépendances

```mermaid
flowchart LR
    E0[Étape 0<br/>Fondations] --> E1[Étape 1<br/>Tronc commun]
    E1 --> E2[Étape 2<br/>Ledger & marché]
    E1 --> E3[Étape 3<br/>Duels]
    E2 --> E3
    E3 --> E4[Étape 4<br/>Équipes]
    E3 --> E5[Étape 5<br/>Catalogue · votes · titres]
    E4 --> E5
    E2 & E3 & E4 & E5 --> E6[Étape 6<br/>Admin · robustesse]
    E6 --> J[10–11 octobre 2026]
```

Chemin critique : 0 → 1 → 2 → 3 → 4 → 5 → 6. Les étapes 2 et 3 peuvent se chevaucher (le pairing et les tests de `Odds`/`Settlement` sont du domaine pur, sans dépendance).
