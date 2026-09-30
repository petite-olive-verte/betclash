# Documentation technique BetClash

> Base : *Pitch & Brief produit v1.0 — 25 août 2026* et règlement de l'Olympiade de l'adresse (édition 2).
> Ces documents décrivent la **cible v1**. Ils sont mis à jour à chaque décision (voir [11-decisions.md](11-decisions.md)).

## Ordre de lecture conseillé

1. [Glossaire](12-glossaire.md) — cinq minutes pour parler la même langue.
2. [Architecture](01-architecture.md) — le monolithe modulaire, les modules, les deux règles d'or.
3. [Base de données](02-base-de-donnees.md) — le schéma, le ledger, les invariants.
4. [Flow d'une partie](03-flow-partie.md) — ce qui se passe entre « créer l'évènement » et « remise des prix ».
5. [Flow des utilisateurs](04-flow-utilisateurs.md) et [Flow d'invitation](05-flow-invitation.md) — qui fait quoi, comment on entre.
6. [Paris & cotes](06-paris-et-cotes.md) — le cœur du produit, avec les formules.
7. [Temps réel](07-temps-reel.md) et [Rotation des adversaires](08-appariement-suisse.md) — les deux risques techniques.
8. [CI/CD](09-ci-cd.md), [Sécurité](10-securite.md).
9. [Plan MVP](13-tickets.md) — **à lire avant de coder** : ce qu'on construit en 5–6 jours, ce qui attend.
10. [Brief de design](14-design-brief.md) — autonome, à copier tel quel dans Claude Design.
11. [Maquettes](15-maquettes.md) — où sont les canvas dessinés, et ce que le design system interdit.

## Conventions dans ces documents

- Les diagrammes sont en **Mermaid** (rendus par GitHub).
- Les valeurs chiffrées (100 jetons, 20 %, +5/+5, 4/3/1/0…) sont celles de l'**Olympiade édition 2**. Elles sont toujours des **paramètres d'évènement**, jamais des constantes — quand un document cite un chiffre, il cite la clé de configuration correspondante entre backticks (`betting.max_stake_ratio`).
- « Doit » = invariant à faire respecter par le code (test unitaire attendu). « Devrait » = recommandation.
- Les noms de code (entités, évènements de domaine, topics Mercure) sont en anglais ; la prose est en français.

## Feuille de route (cible)

> Le **MVP** ([13-tickets.md](13-tickets.md)) traverse les étapes 1 à 6 en version réduite en une semaine ; la feuille de route ci-dessous est celle de la plateforme complète, reprise après l'évènement.

| Étape | Livrable | Doc de référence |
|---|---|---|
| 0 | Squelette Symfony + CI verte + Docker compose (Postgres, Mercure) | [09-ci-cd.md](09-ci-cd.md) |
| 1 | Tronc commun : évènement, code de partie, lobby Mercure | [05-flow-invitation.md](05-flow-invitation.md), [07-temps-reel.md](07-temps-reel.md) |
| 2 | Ledger + marché + cotes en direct (prototype du risque n°1) | [06-paris-et-cotes.md](06-paris-et-cotes.md) |
| 3 | Duels : machine à états, saisie greffier, rotation des adversaires | [03-flow-partie.md](03-flow-partie.md), [08-appariement-suisse.md](08-appariement-suisse.md) |
| 4 | Équipes : draft en direct, tours d'équipes, rotation public | [03-flow-partie.md](03-flow-partie.md) |
| 5 | Catalogue, votes, titres, cérémonie | [03-flow-partie.md](03-flow-partie.md) |
| 6 | Administration, audit, répétition générale | [10-securite.md](10-securite.md) |
| 7 | **10–11 octobre 2026** : Olympiade édition 2 | — |
