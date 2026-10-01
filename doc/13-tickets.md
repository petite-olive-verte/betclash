# 13 — Plan MVP : l'Olympiade en quelques jours

> Objectif : une application **qui fait tourner l'Olympiade du 10–11 octobre 2026**, développée en **5 à 6 jours**. Le reste de la documentation (01 → 12) décrit la cible ; ce document décrit ce qu'on construit **maintenant** et ce qu'on laisse pour après. Quand les deux divergent, ce document gagne — jusqu'au lendemain de l'évènement.

## 1. Ce qu'on coupe, et pourquoi c'est sans regret

| Coupé | Remplacé par | Reviendra quand |
|---|---|---|
| Système de modules (`ModuleInterface`, `ModuleConfig`, tags, JSON Schema, composition d'onglets) | **Un fichier `config/betclash.yaml`** avec les paramètres de l'édition ; tous les « modules » sont actifs. Le code garde les **namespaces** `src/Module/*` et les **évènements de domaine** : c'est gratuit et ça évite de tout réécrire plus tard. | On organise un second évènement |
| ~~Comptes utilisateurs~~ **rouvert pour l'organisateur (#169, ADR-038), puis pour garder l'historique d'un joueur (#194, ADR-046)** | L'organisateur a un compte, par lien magique. Le joueur joue avec sa session anonyme, et peut rattacher sa partie à un compte depuis ses paramètres ; la page « mes parties » d'un joueur attend toujours. | Édition 3 pour « mes parties » |
| ~~Reconnexion par code de reprise~~ **rouvert (#192, ADR-044)** | Le code à 4 chiffres revient à côté du lien du commissaire (URL signée, valable 10 min, en QR), qui reste le recours. | fait |
| Configuration en UI, assistant de création, check-list | Fixtures + commande `seed`. L'évènement est créé par le code. | v1 |
| ~~Draft en direct sur les téléphones~~ **rouvert (#193, ADR-045)** | Pendant la phase de draft, chaque capitaine choisit depuis son téléphone, en serpent ; le commissaire garde l'affectation manuelle sur le desk. | fait |
| Paris annexes, boost, feed riche, stats parieur, face-à-face | Marché `winner` seulement. Le feed = les 5 dernières mises sur l'écran maître. | v1 |
| Correction de score après règlement, pénalités en UI | Annulation d'un duel (remboursement + rejouer) et pénalité **par commande console** avec motif. Ça arrive une fois par week-end. | v1 |
| Audit log complet, Deptrac, test d'architecture | `recorded_by` sur les manches, `created_by` sur le ledger, logs Monolog. PHPStan reste. | v1 |
| Playwright | Tests unitaires sur le domaine pur (cotes, règlement, pairing) + **une répétition à la main avec 5 téléphones**. | v1 |
| Live Components | **Turbo Streams via Mercure + formulaires classiques + Stimulus**. Moins de magie, moins de surprises à déboguer le samedi. | quand un écran le mérite |
| Cérémonie animée | Une page « titres » sur le maître, révélée titre par titre par le desk, sans chorégraphie. | v1 |
| Déploiement CI → staging → prod, rollback | Un `Dockerfile`, un VPS, `docker compose up -d` à la main. CI = cs + phpstan + phpunit. | v1 |
| ~~Thème clair/sombre~~ **rouvert (#139)** | Tous les écrans, le mur compris, sont clairs le jour et sombres la nuit à deux bornes configurées ; le joueur choisit depuis « Moi », le commissaire force le mur depuis « L'écran ». Décision de l'organisateur du 28 septembre 2026. | fait |

**Ce qu'on ne coupe pas** : le ledger append-only (c'est trois lignes de plus qu'un `balance` et ça évite le bug qui fâche), le pari mutuel avec `ceil`, la rotation des adversaires, Mercure, l'interdiction de parier sur son duel, le remboursement en cas d'annulation. C'est le produit.

Le nombre de tours ne se règle pas ici : un tour = un jeu (MVP-13b, ADR-018) et un jeu = un tour (MVP-13d, ADR-025). Le catalogue borne donc les **jeux**, et donc les tours ; c'est lui, ou la clôture de la phase, qui arrête le samedi.

## 2. Les paramètres de l'édition (`config/betclash.yaml`)

Depuis #171 (ADR-039), les sections `duels`, `teams`, `betting` et `titles` ne sont plus que les règles **par défaut** : chaque partie porte les siennes dans `core_event.rules`, recopiées de ce fichier à sa naissance. Changer le YAML ne touche plus une partie déjà créée.

```yaml
betclash:
  event: { name: "Olympiade de l'adresse", edition: "Édition 2", starts_at: "2026-10-10T10:00:00+02:00" }
  duels: { legs_to_win: 3, points: { "3-0": 4, "3-1": 3, "3-2": 3, "2-3": 1, "1-3": 1, "0-3": 0 }, fixed_match_penalty: -3 }
  teams: { size: 4, legs_to_win: 3, points: { "3-0": 4, "3-1": 3, "3-2": 3, "2-3": 1, "1-3": 1, "0-3": 0 } }
  betting: { starting_tokens: 100, max_stake_ratio: 0.20, house_seed: 5,
             rewards: { duel_won: 10, team_match_won: 10, game_approved: 10, best_game: 0 } }
  titles: [duel_champion, team_champion, best_bettor, best_creator, absolute_champion]
```

## 3. Le plan, jour par jour

Un ticket = un commit ou deux. Ordre = dépendances. Les tailles sont en heures.

### Jour 1 — Socle et entrée dans la partie

| ID | Ticket | h |
|---|---|---|
| MVP-01 | Squelette Symfony 7 + Postgres + Mercure (`compose.yaml` FrankenPHP), Turbo + Stimulus via **AssetMapper** (pas de build, pas de Vite : le TS attendra) | 2 |
| MVP-02 | PHPStan max + CS-Fixer + PHPUnit, CI GitHub Actions minimale (cs → stan → test) | 1 |
| MVP-03 | Entités `Event`, `Phase`, `Participant`, `Session`, `Game` + migrations ; `config/betclash.yaml` typé ; fixtures + `betclash:seed` (évènement, catalogue de 8 jeux) | 2 |
| MVP-04 | Rejoindre : `/j/{code}` → pseudo + avatar + je joue/je regarde → cookie de session ; authenticator + voter (`participant`, `staff`) ; rate limit | 2 |
| MVP-05 | Mercure : bundle, JWT d'abonnement par écran, topics `lobby`, `state`, `duel/{id}`, `market/{id}`, `ranking`, `participant/{id}` ; helper `Publish::stream(topic, template)` | 1,5 |
| MVP-06 | Lobby maître (`/master?t=`, jeton signé en `.env`) : code + QR en grand, grille qui se remplit ; lobby joueur : « tu es dans la partie », ta cagnotte | 1,5 |

### Jour 2 — Jetons et marché

| ID | Ticket | h |
|---|---|---|
| MVP-07 | `LedgerEntry` append-only (trigger anti-UPDATE/DELETE), `Wallet::balance()`, clé d'idempotence ; +100 à l'entrée | 1,5 |
| MVP-08 | `Odds` + `Settlement` en domaine pur, **tests unitaires** sur l'exemple Alice/Bob et les propriétés d'arrondi | 1,5 |
| MVP-09 | `Market`, `Outcome`, `Bet` ; `OpenMarket` (amorce +5/+5), `CloseMarket`, `SettleMarket`, `VoidMarket` (depuis open/closed ; le cas « après règlement » passe par la commande console) | 2 |
| MVP-10 | `PlaceBet` transactionnel : `FOR UPDATE`, plafond 20 % sur la somme des mises du marché, un seul camp par marché (MVP-10b), pas son duel, solde, marché ouvert ; `WithdrawBet` | 2 |
| MVP-11 | Page marché joueur : deux tuiles de camp, cote + part + barre, formulaire de mise (5 · 10 · max), mes mises avec « retirer » ; Turbo Stream sur `market/{id}` ; Stimulus `odds` (flèche + pulsation) | 2 |

### Jour 3 — Duels

| ID | Ticket | h |
|---|---|---|
| MVP-12 | L'appariement d'un tour et sa simulation — réécrit par MVP-13c en `PlayerRoundRobin` (méthode du cercle, joker, relaxations déclarées), étalé sur la journée par MVP-13d (un tour par jeu, le cercle qui boucle) + **tests** sans base + `betclash:simulate` | 3 |
| MVP-13 | `Round`, `Duel`, `Leg` ; `GenerateRound` → aperçu sur le desk → `PublishRound` (`DuelAnnounced` → marché ouvert) | 2 |
| MVP-14 | Desk greffier : liste dans l'ordre de passage, écran à deux gros boutons, première manche ferme le marché, dernière règle le duel : points selon barème, +10 jetons, règlement du marché, annuler la dernière manche | 2 |
| MVP-15 | Classement individuel (points, Buchholz, manches) recalculé à chaque `DuelSettled`, topic `ranking` | 1 |

### Jour 4 — Écrans du samedi

| ID | Ticket | h |
|---|---|---|
| MVP-16 | Joueur : « ton duel » (adversaire, jeu, rang de passage, score en direct, résultat points/jetons sur deux lignes) — prend le focus quand le tour est publié | 2 |
| MVP-17 | Joueur : grille du tour (à venir / en cours / terminés, lien vers chaque marché), classements (individuel, parieurs = net des paris), « Moi » (solde, mes paris, mes duels) | 2 |
| MVP-18 | Maître : grille du tour avec cotes, vue « duel en cours + marché » (score géant, cotes, barre, 5 dernières mises), classement ; onglet « Écran » du desk pour choisir la vue | 3 |
| MVP-19 | Desk commissaire : changer de phase, publier un tour, annuler un duel (motif, rejouer), forfait d'un joueur, nouveau lien pour un participant | 1,5 |

### Jour 5 — Dimanche, votes, titres

| ID | Ticket | h |
|---|---|---|
| MVP-20 | `Team`, `TeamMember` : saisie des équipes par le commissaire (capitaines pré-remplis depuis le classement), affichage maître en direct | 1,5 |
| MVP-21 | `TeamMatch` : un tour d'équipes par jeu, généré et publié au desk comme le samedi (#148, ADR-029), même écran greffier, marché `winner` par équipe, interdiction pour les membres, +10 par joueur de l'équipe gagnante, classement par équipe | 2,5 |
| MVP-22 | Joueur : « mon match » / « tu es public : parie » ; maître : match en cours | 1,5 |
| MVP-23 | Votes 3·2·1 (pas le sien, modifiable pendant la phase), dépouillement à la clôture, +50 au parrain, classement créateurs ; +10 au parrain à la validation d'un jeu (commande console ou desk) | 2 |
| MVP-24 | Titres : calcul des cinq (rank_sum pour l'absolu), page maître « titres » révélée un par un depuis le desk | 1,5 |

### Jour 6 — Répétition et mise en prod

| ID | Ticket | h |
|---|---|---|
| MVP-25 | `Dockerfile`, VPS, `compose.prod.yaml`, TLS (Caddy dans FrankenPHP), `.env` prod, `pg_dump` cron 15 min | 2 |
| MVP-26 | Commandes console de secours : `betclash:duel:cancel`, `betclash:penalty`, `betclash:ledger:adjust` (avec motif), `betclash:export` | 1 |
| MVP-27 | **Répétition** avec 5 téléphones réels : entrée, tour complet, mises, saisie, match d'équipe, vote, titres. Corriger ce qui casse. | 4 |
| MVP-28 | Stimulus `fallback-refresh` (rechargement toutes les 30 s si Mercure est muet), page `/health` | 1 |

Total ≈ **52 h**. C'est serré pour 6 jours seuls ; la marge est dans le jour 6 et dans la liste « si on a le temps ».

## 4. Si on a le temps (dans cet ordre)

1. Feed sur l'écran joueur et célébration « +26 » plein écran.
2. Draft en direct sur le téléphone des capitaines.
3. Paris annexes « score exact » sur les matchs d'équipe.
4. ~~Thème sombre sur l'écran joueur.~~ Fait, et élargi à tous les écrans (#139).
5. Boost du commissaire.

## 5. Si on manque de temps (dans cet ordre)

1. Le classement créateurs et le titre Meilleur créateur → dépouillé à la main, saisi par commande.
2. La vue « duel en cours » du maître → la grille du tour suffit.
3. « Ton duel » avec focus → la grille du tour et un bandeau.
4. La génération des tours d'équipes → le commissaire saisit les matchs.

Ce qui ne se coupe **jamais** : rejoindre par code, le marché avec cotes en direct, la saisie greffier, le classement, le remboursement à l'annulation.

## 6. Ce que le MVP laisse en place pour la suite

- Les namespaces `src/Module/*` et les évènements de domaine (`DuelSettled`, `MarketSettled`…) : passer au vrai système de modules = remplacer `betclash.yaml` par `ModuleConfig`, pas réécrire les services.
- Le ledger et ses clés d'idempotence : l'audit et la correction après règlement viennent s'y greffer.
- Les topics Mercure : identiques à la cible.
- Le schéma de base : sous-ensemble de [02](02-base-de-donnees.md) — pas de renommage à prévoir.

Après le 11 octobre : export de l'évènement, retour d'expérience, puis reprise du backlog complet depuis [11-decisions.md](11-decisions.md) et l'ancienne version de ce document (`git log -- doc/13-tickets.md`).
