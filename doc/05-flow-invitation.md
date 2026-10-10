# 05 — Flow d'invitation (le principe Kahoot)

## 1. Objectif

Un participant doit pouvoir passer de « je suis dans la pièce » à « je suis dans le lobby avec 100 jetons » en **moins de 30 secondes**, sans compte, sans app store, sans email. L'écran maître est le support d'invitation : il affiche le code et le QR ; les téléphones font le reste.

## 2. Le code de partie

- **6 caractères**, alphabet sans ambiguïté `ABCDEFGHJKLMNPQRSTUVWXYZ23456789` (32 symboles, pas de 0/O, 1/I) → 2^30 ≈ 1 milliard de combinaisons. Insensible à la casse à la saisie.
- Généré par `Core\Domain\JoinCode::random()` à l'ouverture du lobby (`draft → open`), unique parmi les évènements non archivés.
- Régénérable par l'organisateur (`join_code.rotated` audité) — utile si le code fuit sur un réseau social. Les sessions existantes ne sont pas affectées.
- Le QR encode `https://betclash.app/j/{CODE}` ; l'URL courte fonctionne aussi tapée à la main.
- **Anti-bruteforce** : limiteur `symfony/rate-limiter` sur `/j/*` et `POST /join` — 10 essais / 5 min par IP, 3 essais / min par cookie. Un code faux affiche « code inconnu » sans distinguer « inexistant » de « fermé ».

## 3. Séquence d'entrée

```mermaid
sequenceDiagram
    actor O as Organisateur
    participant Master as Écran maître
    actor P as Joueur (téléphone)
    participant App as Symfony
    participant DB
    participant M as Mercure

    O->>App: ouvrir le lobby
    App->>DB: event.status = open, join_code = "K7PM3X"
    App-->>Master: affiche code + QR + liste vide
    Master->>M: subscribe /event/{id}/lobby

    P->>App: GET /j/K7PM3X (QR) ou saisie du code
    App->>DB: event par code, status = open, lobby non verrouillé ?
    App-->>P: formulaire : pseudo · avatar · je joue / je regarde
    P->>App: POST /join
    App->>DB: BEGIN · Participant · Session · COMMIT
    App->>App: dispatch ParticipantJoined
    App->>DB: Betting : ledger +100 starting_tokens
    App->>M: publish /event/{id}/lobby (Turbo Stream : append participant)
    App-->>P: Set-Cookie bc_session · redirect /e/K7PM3X
    M-->>Master: le pseudo apparaît (animation d'entrée)
    P->>M: subscribe /event/{id}/lobby, /event/{id}/participant/{pid}
```

Détails :
- Le pseudo est validé : 2–24 caractères, unique dans l'évènement (insensible à la casse et aux accents), filtre de mots réservés (`maison`, `commissaire`…).
- L'avatar est choisi parmi ~24 avatars prédéfinis (SVG inline, pas d'upload en v1).
- **Chacun son avatar** : celui qu'un participant porte, joueur ou spectateur, est grisé pour les autres, à l'entrée comme dans les paramètres, et le serveur le refuse. Au-delà de 24 participants, tous sont pris : ils se partagent à nouveau, plutôt que de fermer la porte.
- « Je joue / je regarde » fixe `participant.role`. Modifiable jusqu'au lancement.
- La cagnotte de départ est créditée **à l'arrivée**, même en `open` : le joueur voit tout de suite « 100 jetons » — c'est la promesse visible du produit.

## 4. Le lobby

- **Écran maître** : grille des avatars + pseudos, compteur « 23 participants », le code en très grand, le QR. Chaque arrivée : entrée animée + son discret (configurable). Un participant inactif depuis > 2 min (`last_seen_at`) est grisé.
- **Écran joueur** : « Tu es dans la partie », son avatar, sa cagnotte, la liste des autres, le programme, le compte à rebours jusqu'au lancement. Un bouton « changer de pseudo/avatar » tant que `open`.
- **Verrouillage** : l'organisateur peut verrouiller le lobby (`settings.lobby_locked`) — les nouveaux codes sont refusés, les sessions existantes continuent. Après `running`, un retardataire qui choisit « Je joue » entre dans le **public avec une demande pour jouer** (`play_requested_at`) : la page d'entrée le prévient avant l'appui. La barre du desk signale la demande, la Direction la liste ; le greffier la valide (« Faire jouer ») ou la refuse, chacun par son écran de validation. Validé, le spectateur devient joueur et entre au cercle du **prochain tour généré** ; un tour déjà publié ne change pas. Un spectateur peut aussi demander depuis son téléphone (« Je veux jouer »), et le commissaire faire jouer un spectateur qui n'a rien demandé (#264, ADR-055).

Présence : le client envoie un `heartbeat` toutes les 60 s (`fetch` léger) qui met à jour `last_seen_at`. Pas de topic Mercure pour ça — c'est du bruit.

## 5. Reconnexion d'une session anonyme

Le risque : un joueur perd son cookie (téléphone qui meurt, navigation privée, cache vidé) et se retrouve devant « entrer le code » alors qu'il a un participant avec des jetons et des duels.

### 5.1 Stratégie

1. **Le cookie d'abord** : 30 jours, `SameSite=Lax`, survit aux fermetures d'onglet. C'est le cas nominal, 95 % des situations.
2. **Réclamer son pseudo** : si le joueur entre le code et tape un pseudo **déjà pris**, l'app ne dit pas « pseudo pris » mais « c'est toi ? ». Deux voies :
   - **Code de reprise** : chaque participant a un code personnel à 4 chiffres visible dans sa fiche joueur (« ton code de reprise : 4821 — note-le »), généré à l'entrée et affiché une fois en grand. Le taper depuis un nouvel appareil crée une **nouvelle session** sur le même participant. Limité à 5 essais / 15 min par participant.
   - **Validation par le commissaire** : sans code de reprise, la demande apparaît dans le tableau de bord (« Bob demande à reprendre sa session ») ; le commissaire, qui voit Bob en face de lui, valide. Audité.
3. **Compte** : si le participant a rattaché un `User`, se connecter suffit — « Mes évènements » liste ses participants et rouvre une session.

Une réclamation acceptée **révoque les anciennes sessions** du participant (une seule session active par participant ; option `settings.multi_device` pour en autoriser plusieurs — utile pour un commissaire tablette + téléphone).

### 5.2 Diagramme

```mermaid
flowchart TD
    A[Entrer le code] --> B{Cookie valide<br/>pour cet évènement ?}
    B -- oui --> Z[Écran joueur]
    B -- non --> C[Pseudo]
    C --> D{Pseudo libre ?}
    D -- oui --> E[Nouveau participant] --> Z
    D -- non --> F["« C'est toi ? »"]
    F --> G[Code de reprise 4 chiffres]
    G -- ok --> H[Nouvelle session,<br/>anciennes révoquées] --> Z
    G -- inconnu --> I[Demander au commissaire]
    I --> J[Validation sur le desk] --> H
    F --> K[Non, choisir un autre pseudo] --> E
```

## 6. L'écran maître : un accès à part

L'écran maître n'est pas un participant. Il est ouvert par l'organisateur, souvent sur un autre appareil (PC + projecteur), et doit **survivre à un rechargement** sans reconnexion.

- URL `/e/{code}/master?t={jeton}` où `t` est un JWT signé (`lexik` non nécessaire : `symfony/security` + `firebase/php-jwt` ou simplement un HMAC via `Uri signer`) de portée `master:{eventId}`, valable la durée de l'évènement + 24 h.
- Généré depuis le tableau de bord organisateur (« Ouvrir l'écran maître » → nouvel onglet ; « copier le lien » pour l'ouvrir ailleurs).
- Lecture seule : aucune route d'écriture n'accepte ce jeton. Il donne un cookie Mercure d'abonnement aux topics `/event/{id}/**` (voir [07-temps-reel.md](07-temps-reel.md) §4).
- Révocable en régénérant (invalide les précédents via un `master_token_version` sur l'évènement).

## 7. Invitation en amont (avant le jour J)

Pas de système d'invitation par email en v1 : on partage l'URL publique de l'évènement (`/{slug}`, page vitrine avec programme et compte à rebours — la page « Olympiade de l'adresse » actuelle est ce que cette route rendra). Le code de partie n'est communiqué que **dans la pièce**, sur l'écran maître. C'est un choix : le code est un secret faible, l'écran est le contrôle d'accès.

Option à ajouter sans toucher au reste (module futur `Invitations`) : liens d'invitation nominatifs pré-remplissant le pseudo, ou pré-inscription pour proposer des jeux avant le jour J.

## 8. Ce qui est testé

| Test | Type |
|---|---|
| Code inconnu, évènement fermé, lobby verrouillé → messages identiques | Fonctionnel |
| Pseudo pris → parcours « c'est toi ? » | Fonctionnel |
| Code de reprise : succès, échec, limite d'essais | Fonctionnel |
| Entrée → ledger +100, ParticipantJoined dispatché | Fonctionnel |
| Deux téléphones + écran maître : le lobby se remplit en direct sur les trois | **Playwright multi-contextes** |
| Rechargement de l'écran maître : reprend sans reconnexion | Playwright |
