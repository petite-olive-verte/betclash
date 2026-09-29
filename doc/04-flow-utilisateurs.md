# 04 — Flow des utilisateurs

## 1. Deux notions distinctes : `User` et `Participant`

| | `User` (compte) | `Participant` (dans un évènement) |
|---|---|---|
| Existe pour | retrouver son historique d'une édition à l'autre ; **obligatoire pour l'organisateur** | jouer, parier, voter dans **un** évènement |
| Identifié par | email + mot de passe (ou lien magique) | pseudo unique dans l'évènement + session anonyme (cookie) |
| Durée de vie | permanent | l'évènement |
| Un `User` a | 0..n `Participant` (un par évènement) | 0..1 `User` |

Tout ce qui est métier (points, jetons, mises, votes) est rattaché au **Participant**, jamais au User. Rattacher un compte plus tard ne déplace aucune donnée : ça pose un `user_id` sur le participant.

## 2. Rôles et autorisations

Les rôles sont **par évènement** (un commissaire ici est un simple joueur ailleurs) et résolus par un `EventVoter` Symfony à partir de :

- `core_event.owner_user_id` → `ORGANIZER` (implique `COMMISSIONER`)
- `core_event_staff.role` → `COMMISSIONER`, `SCOREKEEPER`
- `core_participant.role` → `PLAYER`, `SPECTATOR`
- Dérivés dynamiques : `SPONSOR` (a un jeu `approved`), `CAPTAIN` (capitaine d'une équipe)

| Action | Player | Spectator | Scorekeeper | Commissioner | Organizer |
|---|:-:|:-:|:-:|:-:|:-:|
| Rejoindre, choisir pseudo/avatar | ✔ | ✔ | ✔ | ✔ | ✔ |
| Voir son duel, le programme, les classements | ✔ | ✔ | ✔ | ✔ | ✔ |
| Parier (hors son propre duel / match) | ✔ | ✔ | ✔ | ✔ | ✔¹ |
| Proposer un jeu, voter | ✔ | ✔ | ✔ | ✔ | ✔ |
| Choisir au draft (si capitaine) | ✔ | — | ✔ | ✔ | — |
| Saisir manches / scores / meilleur joueur | — | — | ✔ | ✔ | ✔ |
| Démarrer un duel | — | — | ✔ | ✔ | ✔ |
| Publier un tour, activer une phase | — | — | — | ✔ | ✔ |
| Annuler un duel, pénalité, corriger un score | — | — | — | ✔ | ✔ |
| Booster un marché | — | — | — | ✔ | ✔ |
| Déléguer greffier/commissaire | — | — | — | ✔ | ✔ |
| Configurer l'évènement, régénérer le code | — | — | — | — | ✔ |
| Exporter, archiver | — | — | — | — | ✔ |

¹ L'organisateur peut parier s'il est aussi participant. En pratique le commissaire de l'Olympiade joue : la séparation des pouvoirs repose sur l'**audit** (toute action de staff est journalisée et visible de tous sur l'écran maître dans le feed « décisions ») plutôt que sur une interdiction.

## 3. Parcours par rôle

### 3.1 Organisateur

```mermaid
flowchart LR
    A[Créer un compte] --> B[Créer l'évènement<br/>nom, édition, dates]
    B --> C[Activer et configurer les modules<br/>Duels · Betting · Teams · Games · Titles]
    C --> D[Programme : phases]
    D --> E[Catalogue : ajouter / valider les jeux]
    E --> F[Ouvrir le lobby<br/>code + QR sur l'écran maître]
    F --> G[Rejoindre lui-même par code<br/>→ devient Participant + Commissaire]
    G --> H[Déléguer un greffier]
    H --> I[Lancer]
```

Points d'attention :
- La configuration est un **assistant** : les valeurs par défaut sont celles de l'Olympiade (`ModuleInterface::defaultConfig()`), un tournoi de fléchettes ne fait que désactiver.
- L'organisateur voit un **check-list de lancement** (`Core\Service\LaunchChecklist`) qui agrège les prérequis de chaque module actif (`ModuleInterface::launchRequirements()`).
- L'écran maître est ouvert sur un navigateur dédié (projecteur) avec une session **de type `master`** : un jeton signé, lecture seule, sans identité de participant (voir [05-flow-invitation.md](05-flow-invitation.md) §6).

### 3.2 Joueur

```mermaid
flowchart TD
    J[Scanner le QR / entrer le code] --> P[Pseudo + avatar]
    P --> L[Lobby : je me vois sur l'écran maître<br/>+ 100 jetons crédités]
    L --> W{Phase active}
    W -- duels --> D[« Ton duel » : adversaire, jeu du tour, rang de passage<br/>+ marché des autres duels]
    D --> D2[Je joue · le greffier saisit]
    D2 --> D3[Résultat, points, jetons · classement]
    D3 --> W
    W -- vote --> V[Classer 3 jeux]
    W -- draft --> DR[Je vois mon équipe se former<br/>ou je choisis si capitaine]
    W -- team_matches --> T[Mon match : équipe adverse, jeu<br/>ou : je suis public → je parie]
    W -- ceremony --> C[Titres révélés]
    C --> K[Garder mon historique → compte]
```

L'écran joueur est **une seule page** (`/e/{code}`) avec des onglets composés depuis les modules actifs. L'onglet mis en avant dépend de la phase et de l'état du joueur (`Core\Service\PlayerFocus`) : « ton duel commence, passage 3 » l'emporte sur le marché.

### 3.3 Greffier

Le greffier est un participant à qui on a délégué. Son tableau de bord (`/e/{code}/desk`) :

1. Liste des duels de la phase, filtrés `announced | running`, triés par tour puis par ordre de passage : un tour se joue à un jeu et ses duels s'y enchaînent (ADR-018).
2. Ouvrir un duel → deux gros boutons « Manche pour A » / « Manche pour B » (+ score interne optionnel).
3. Première manche → `DuelStarted` (le marché ferme). Manche décisive → `DuelSettled`.
4. Erreur de saisie : « annuler la dernière manche » possible **tant que le duel n'est pas réglé** (audité). Après règlement, c'est une correction commissaire.

Un duel peut être saisi par plusieurs greffiers ; le verrou optimiste évite les doublons. L'UI est calibrée pour un téléphone tenu à une main, dehors.

### 3.4 Commissaire

Même tableau de bord avec un onglet « Direction » : phase active, générer/publier un tour, draft, litiges (annuler, pénaliser, corriger), booster un marché, déléguer. Chaque action destructive demande un **motif** (texte libre, journalisé et affiché dans le feed des décisions).

### 3.5 Spectateur

Rejoint par le même code avec `role = spectator` (choix à l'entrée : « je joue » / « je regarde »). Reçoit la cagnotte de départ, parie, vote. N'est jamais apparié. Peut devenir joueur avant le lancement (ou inversement) ; après, c'est figé.

## 4. Sessions anonymes et comptes

### 4.1 Session anonyme

- À l'entrée par code, `Core\Service\JoinEvent` crée `Participant` + `Session` et pose un cookie `bc_session` (`HttpOnly`, `Secure`, `SameSite=Lax`, durée 30 jours) contenant un jeton aléatoire 256 bits. La base stocke son SHA-256.
- Le firewall Symfony `event_participant` authentifie via un `SessionTokenAuthenticator` : cookie → hash → `Session` non révoquée → `Participant` → `UserInterface` léger (`ParticipantIdentity`).
- Une session est liée à **un** participant, donc un évènement. Un joueur qui participe à deux évènements a deux cookies (nommés par évènement : `bc_session_{slug}`) — cas rare, accepté.

### 4.2 Reconnexion

Voir [05-flow-invitation.md](05-flow-invitation.md) §5 pour le cas « j'ai perdu mon cookie » (nouveau téléphone, navigation privée).

### 4.3 Compte optionnel

À tout moment (bouton « Garder mon historique » dans la fiche joueur), et surtout à la fin :

1. Le participant crée un `User` (email + mot de passe / lien magique) **ou** se connecte à un existant.
2. `Core\Service\AttachAccount` pose `participant.user_id`. Refusé si le `User` a déjà un participant dans cet évènement.
3. Le cookie de session reste valable ; le compte sert à **retrouver** ce participant plus tard (« Mes évènements » sur `/me`).

À la prochaine édition, un `User` connecté qui entre un code voit son pseudo et son avatar pré-remplis, et un lien « historique » sur sa fiche joueur (édition 1 : 3e des duels…). Les stats inter-éditions ne sont pas un objectif v1 ; le rattachement, si.

## 5. Les trois écrans

| Écran | URL | Auth | Registre design | Contenu |
|---|---|---|---|---|
| **Maître** | `/e/{code}/master?t={jeton}` | jeton maître signé | « moment » (lu à 3 m, clair le jour et sombre la nuit) | Lobby, grille du tour, duel en cours + cotes, classements, draft, feed, cérémonie. Piloté par l'état de l'évènement, aucune interaction sauf navigation entre vues |
| **Joueur** | `/e/{code}` | session anonyme | « marché » (dense, clair le jour et sombre la nuit, ou au choix du joueur depuis « Moi ») | Onglets : Moi · Duels · Marché · Classements · Jeux · Équipe (selon modules) ; ticket de pari persistant en bas |
| **Tableau de bord** | `/e/{code}/desk` | session + rôle staff | « marché » | Saisie, direction, litiges, audit |

Le **routeur d'écrans** (`Core\Screen\ScreenComposer`) demande à chaque module actif ses onglets (`masterScreenTabs`, `playerScreenTabs`) et les assemble. Un module désactivé n'existe pas à l'écran.

## 6. Fiche joueur

Onglet « Moi » : pseudo, avatar, équipe, **points** (rang), **cagnotte** (solde ledger), historique des duels (adversaire, jeu, score, points, ±jetons), historique des paris (en cours / réglés, gain ou perte, cote finale), stats parieur (bilan, plus gros gain, taux de réussite), jeux proposés (statut, votes reçus). C'est la matière du titre « Meilleur parieur » rendue visible tout le week-end.
