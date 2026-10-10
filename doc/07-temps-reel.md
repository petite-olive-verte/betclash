# 07 — Temps réel (Mercure)

## 1. Rôle

Mercure fait le « Kahoot » : le lobby qui se remplit, les cotes qui bougent, le classement qui se met à jour **sur tous les téléphones et l'écran maître en même temps**. Le serveur pousse ; les clients n'interrogent jamais.

Principe : **le serveur publie des faits ou des fragments HTML, jamais de l'état à recalculer côté client.** Deux formes :

- **Turbo Streams** (HTML) pour les mises à jour de présentation : « ajoute ce participant au lobby », « remplace la ligne de classement ».
- **Live Components** qui se re-rendent côté serveur sur réception d'un signal (`data-live-listen`), pour les écrans à état (marché, ticket, draft).

## 2. Topics

Tous préfixés par l'évènement. `{id}` est l'UUID de l'évènement (pas le code, qui peut tourner).

| Topic | Publié par | Contenu | Abonnés |
|---|---|---|---|
| `/event/{id}/lobby` | Core | arrivées, départs, changements de pseudo/avatar, verrouillage | Maître, joueurs |
| `/event/{id}/state` | Core | changement de statut, de phase active, compte à rebours | Tous |
| `/event/{id}/round/{roundId}` | Duels | publication du tour, état des duels (announced → running → settled) | Maître, joueurs, desk |
| `/event/{id}/duel/{duelId}` | Duels | manches saisies, score courant | Écran du duel (maître), les deux joueurs, marché |
| `/event/{id}/market/{marketId}` | Betting | cagnottes par camp (→ cotes), statut | Tous ceux qui ont le marché ouvert, maître |
| `/event/{id}/feed` | Betting, Admin | items du feed (gros coups, gains, boosts, décisions) | Maître, joueurs |
| `/event/{id}/ranking/{kind}` | Duels, Teams, Titles | `individual`, `team`, `bettor`, `creator` | Maître, onglet classements |
| `/event/{id}/draft` | Teams | picks, tour de qui | Maître, joueurs |
| `/event/{id}/match/{matchId}` | Teams | idem duel | |
| `/event/{id}/ceremony` | Titles | révélations | Maître, joueurs |
| `/event/{id}/participant/{pid}` | Betting, Duels, Core | **privé** : solde, « ton duel commence », résultat de tes paris, ton tour au draft, la réponse du greffier à ta demande pour jouer (#264) | Le participant seul |
| `/event/{id}/desk` | Duels, Admin | **staff** : demandes de reprise de session, duels en attente de saisie | Greffiers, commissaires |

Une seule exception au préfixe : `/health`, le battement que la route de surveillance publie pour prouver que le hub accepte encore nos publications (MVP-28). Il ne parle d'aucune partie, aucun jeton d'abonnement ne le nomme, et il est **privé** à ce titre — un canal hors évènement n'est jamais public.

Les topics `participant/*` et `desk` sont **privés** (publiés avec `private: true`) ; les autres sont publics à l'intérieur de l'évènement mais nécessitent quand même un cookie d'abonnement (pas d'écoute anonyme d'un évènement dont on n'a pas le code).

## 3. Du domaine à Mercure

Les modules ne publient pas directement. Chaque module a un `Realtime\XxxPublisher` qui **écoute ses propres évènements de domaine** (et seulement les siens) et publie. Ainsi la diffusion est un effet de bord découplé, testable en remplaçant le `HubInterface` par un espion.

```mermaid
flowchart LR
    S[Betting\Service\PlaceBet] --> E[BetPlaced]
    E --> H1[Betting\EventListener\…]
    E --> P[Betting\Realtime\BettingPublisher]
    P --> R1["market/{id} : Turbo Stream<br/>(cagnottes, cotes)"]
    P --> R2["feed : item si gros coup"]
    P --> R3["participant/{pid} : solde"]
```

Contenu d'une publication de marché (Turbo Stream) :

```html
<turbo-stream action="replace" target="market-{{ market.id }}-odds">
  <template>{{ include('@Betting/market/_odds.html.twig') }}</template>
</turbo-stream>
```

Le fragment est rendu **une fois** côté serveur et reçu par tous les abonnés. Pour les vues qui dépendent du lecteur (le ticket : « ta mise », « ton plafond ») on publie sur `participant/{pid}` ou on laisse le Live Component se re-rendre.

## 4. Autorisation

- Le hub Mercure tourne à côté de Symfony (`compose.yaml` en dev, service dédié en prod), même domaine via reverse proxy (`/.well-known/mercure`) → cookie `mercureAuthorization` `SameSite=Strict` possible.
- À chaque rendu d'un écran, Symfony génère un **JWT d'abonnement** (`Authorization` / `Discovery`) listant les topics autorisés :
  - Joueur : `/event/{id}/*` public + `/event/{id}/participant/{pid}`.
  - Staff : + `/event/{id}/desk`.
  - Maître : `/event/{id}/*` public uniquement (jamais `participant/*`, jamais `desk`).
- Le JWT expire avec la session (renouvelé à chaque navigation Turbo).
- Le JWT de **publication** n'est connu que du serveur Symfony.

## 5. Stratégie de diffusion et charge

Ordres de grandeur pour l'Olympiade : 30–40 téléphones, 1 écran maître, 2–3 desks. Un tour = ~15 duels, ~15 marchés, quelques centaines de mises. C'est **minuscule** ; le risque n'est pas la charge mais la **cohérence** et la **reconnexion**.

- **Coalescence** : plusieurs mises en 200 ms sur le même marché → une seule publication (`Realtime\Coalescer`, tampon en mémoire par requête ; en synchrone chaque requête HTTP publie au plus une fois par topic).
- **Reconnexion** : `EventSource` natif reconnecte tout seul ; Mercure rejoue les évènements manqués grâce à `Last-Event-ID`. Chaque écran fait en plus un **rechargement complet** (Turbo visit) après une déconnexion > 30 s — plus simple que de garantir le rejeu.
- **Snapshot d'abord** : toute page rend l'état complet côté serveur puis s'abonne. Un client qui arrive tard n'a pas besoin de l'historique du topic.
- **Ordre** : les publications d'un même topic sont ordonnées par le serveur ; entre topics, aucune garantie — les fragments ne doivent pas dépendre les uns des autres.

## 6. Écran maître : pilotage

L'écran maître est **piloté** par l'état de l'évènement, pas par un humain : `/event/{id}/state` porte `{"view": "lobby" | "round" | "duel" | "draft" | "ranking" | "ceremony", "focus": {...}}`. Le desk a un onglet « Écran » avec des boutons (« montrer le classement », « suivre ce duel », « mode auto »). Le mode auto suit la phase et alterne duel en cours / marché / classement toutes les N secondes.

Le suivi automatique livré n'est pas ce mode auto : il est **piloté par les faits**, pas par une horloge — un tour publié, un coup d'envoi de duel, la naissance des équipes, le coup d'envoi d'un match d'équipe changent la vue, et le choix du commissaire tient jusqu'au fait suivant (ADR-020). Un cinquième fait s'y ajoute : la confirmation d'un score, qui met le verdict au mur et l'y **tient** jusqu'à « Duel suivant » ou jusqu'au coup d'envoi qui suit (ADR-030). L'alternance temporisée reste coupée.

Le fragment poussé sur ce canal porte aussi le **mode d'affichage** du mur, clair
ou sombre (#139). Il est résolu sur la **partie**, et jamais sur la requête qui
publie : celle-ci est le plus souvent le POST d'un greffier, et elle porte le
cookie de *son* téléphone. Le commissaire le force depuis l'onglet « Écran »,
comme il pose une vue ; sans forçage, le mur suit les deux bornes horaires de
`betclash.display` (ADR-033).

## 7. Dégradation

Sans Mercure (hub tombé, réseau capricieux) : un contrôleur Stimulus `fallback-refresh` détecte l'absence de messages depuis 60 s alors que l'évènement est `running` et rafraîchit la page toutes les 30 s. Lent, mais l'Olympiade continue. L'écran maître affiche un point discret « hors ligne ».

## 8. Développement et test

- Dev : image `dunglas/mercure` dans `compose.yaml`, `MERCURE_JWT_SECRET` partagé via `.env`.
- Tests fonctionnels : `HubInterface` remplacé par un `SpyHub` qui enregistre les `Update` ; on affirme sur les topics et le contenu.
- E2E : Playwright **contextes multiples** — un contexte maître + N contextes joueurs dans un même test, vrai hub Mercure (`compose` en CI). Cas couverts : lobby, mise → cote sur un autre contexte, saisie → résultat sur les deux joueurs et le maître, draft.
- Le prototype de l'étape 2 de la feuille de route est exactement ça : lobby + marché, mesuré au chrono (latence perçue < 500 ms sur le réseau Wi-Fi de la salle).
