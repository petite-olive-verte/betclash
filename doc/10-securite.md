# 10 — Sécurité & intégrité

Le modèle de menace de BetClash n'est pas l'attaquant anonyme sur Internet (le code n'est communiqué que dans la pièce, il n'y a pas d'argent réel). C'est **le pote malin** : celui qui voudrait gonfler sa cagnotte, truquer un duel, voter pour son jeu, ou saisir un score à la place du greffier. L'intégrité du jeu passe avant la confidentialité.

## 1. Menaces et réponses

| Menace | Réponse | Où |
|---|---|---|
| Perdre exprès pour toucher un pari | Règle d'or : jetons ≠ points ; pas de pari sur son propre duel ; +10 jetons par victoire rendent la défaite volontaire non rentable | Produit + [06](06-paris-et-cotes.md) §11 |
| Match arrangé à deux | Annulation par le commissaire → remboursement intégral, duel rejoué, −3 points. Un match truqué ne rapporte rien | [03](03-flow-partie.md) §3, [06](06-paris-et-cotes.md) §7 |
| Contourner le plafond de mise en fractionnant | Plafond calculé sur la somme des mises actives du marché, solde de référence figé | [06](06-paris-et-cotes.md) §5 |
| Miser après le coup d'envoi (latence) | Fermeture transactionnelle ; toute mise `placed_at > closed_at` est remboursée, pas réglée | [06](06-paris-et-cotes.md) §5 |
| Double soumission (double tap, rejeu réseau) | Clé d'idempotence côté client sur le ticket (`Idempotency-Key` UUID par validation), unique par participant | Betting |
| Modifier une requête (montant, camp, participant) | Le participant vient **toujours** de la session, jamais du formulaire ; montants et identifiants validés côté serveur ; Live Components signent leurs props | Présentation |
| Usurper un autre joueur | Jeton de session 256 bits, hashé en base, `HttpOnly`, `Secure` ; code de reprise à 4 chiffres limité à 5 essais / 15 min, validé sinon par le commissaire | [05](05-flow-invitation.md) §5 |
| Saisir un score sans être greffier | `EventVoter` sur chaque action ; les rôles sont en base, pas dans le cookie | [04](04-flow-utilisateurs.md) §2 |
| Greffier qui « arrange » | Toute saisie est horodatée et attribuée (`recorded_by`) ; correction après règlement réservée au commissaire, motif obligatoire, **visible de tous** dans le feed des décisions | Admin |
| Commissaire qui parie et arbitre | Pas d'interdiction (il joue), mais transparence : boosts, annulations, corrections, pénalités sont publiées sur l'écran maître | Admin |
| Voter pour son propre jeu | Refusé par `CastVote` ; test | Games |
| Bruteforce du code de partie | Alphabet 32 symboles × 6, rate limiting IP + cookie, message uniforme | [05](05-flow-invitation.md) §2 |
| Deviner le mot de passe commissaire | Un par partie, choisi par son organisateur (8 caractères au moins), lu par lui seul ; 5 essais / 15 min par identité, et 20 échecs / 15 min par adresse IP ; le changer retire le desk aux téléphones entrés avec | [11](11-decisions.md) ADR-049 |
| Spam d'entrées dans le lobby (40 faux pseudos) | `max_participants`, verrouillage du lobby, kick par le commissaire (le participant `kicked` garde ses données mais sa session est révoquée) | Core |
| Lecture des topics Mercure d'un autre évènement | JWT d'abonnement limité à `/event/{id}/*` ; topics privés pour `participant/*` et `desk` | [07](07-temps-reel.md) §4 |
| Solde négatif / double dépense | Ledger append-only, `SELECT FOR UPDATE` par participant, vérification du solde dans la transaction, trigger de garde | [02](02-base-de-donnees.md) §6 |
| Perte de données en plein tournoi | Sauvegardes toutes les 15 min, migrations additives pendant l'évènement, export JSON | [09](09-ci-cd.md) §4 |

## 2. La règle d'or, mécaniquement

« Aucun chemin dans l'appli ne convertit des jetons en points sportifs. » Trois verrous, du plus structurel au plus vérifiable :

1. **Modèle** : les points vivent dans `duel_duel.points_*`, `duel_ranking_snapshot`, `team_team.points`, `admin_penalty.points`. Aucune de ces colonnes n'est écrite par un service du module `Betting`, et le module `Betting` n'a pas accès en écriture aux entités des autres modules (frontières Deptrac).
2. **Évènements** : `Duels`, `Teams` n'ont aucun handler sur un évènement de `Betting`. `Titles` en a un seul (`OnMarketSettledForBettorRanking`) qui alimente le classement **parieurs**, en jetons.
3. **Test d'architecture** (`tests/Architecture/GoldenRuleTest`) : introspecte les handlers Messenger et échoue si un handler hors liste blanche écoute `App\Module\Betting\Event\*`.

Dans l'autre sens, la passerelle est explicite et unique : `Betting\EventListener\OnDuelSettled`, `OnTeamMatchSettled`, `OnGameApproved`, `OnBestGameElected` — quatre listeners, quatre lignes du tableau des sources de jetons.

## 3. Audit

- `admin_audit_log` append-only : qui, quoi, avant/après, motif, quand, IP hashée.
- Toute action de staff passe par une commande Messenger décorée par `AuditMiddleware`.
- Les saisies de score écrivent aussi une entrée (contexte : tour, duel, manche).
- Le **feed des décisions** sur l'écran maître et dans l'onglet classements affiche les entrées `duel.cancelled`, `penalty.applied`, `score.corrected`, `market.boosted` en clair : la transparence est la sanction sociale.
- Rétention : conservé avec l'évènement archivé.

## 4. Données personnelles

- Données collectées pour un participant anonyme : pseudo, avatar, user-agent tronqué, IP hashée dans l'audit. Pas d'email, pas de nom.
- Un retour (« Un bug, une idée ? »), si le joueur en envoie un : son texte, son pseudo et son rôle, son user-agent tronqué, la partie et sa phase, l'heure, déposés en ticket sur le dépôt GitHub privé du projet (ADR-050). Ce texte sort de l'application et ne s'efface qu'à la main ; la feuille le dit avant l'envoi.
- Compte optionnel : email + mot de passe (`password_hash` argon2id via `symfony/password-hasher`) ou lien magique (préféré : pas de mot de passe à gérer).
- Suppression : un `User` peut demander l'effacement (`/me/delete`) → détachement de ses participants (le pseudo reste dans les classements de l'évènement, il fait partie du résultat sportif ; le lien vers la personne disparaît). Un participant anonyme n'est identifiable par personne — rien à effacer dans l'application.
- Aucun tracker tiers. Pas de police externe si possible (fonts auto-hébergées).

## 5. Sécurité applicative standard

- CSRF Symfony sur tous les formulaires et actions Live Component.
- CSP stricte (`default-src 'self'`, `connect-src 'self'` — Mercure est servi sur le même domaine), `nonce` pour les scripts inline de Turbo.
- Entêtes : HSTS, `X-Content-Type-Options`, `Referrer-Policy: same-origin`.
- Validation : `symfony/validator` sur toutes les commandes ; les entités refusent les états invalides dans leurs constructeurs.
- Secrets via variables d'environnement, jamais en base ni dans le dépôt ; `symfony/secrets` pour prod.
- `composer audit` et `npm audit` en CI.

## 6. Ce que la v1 ne fait pas

- Pas de 2FA, pas d'OAuth (compte = optionnel et faible enjeu).
- Pas de chiffrement au repos spécifique (rien de sensible).
- Pas de détection automatique de match arrangé : c'est le commissaire, avec ses yeux. Une heuristique (« duel gagné 3–0 en 90 s par le 18e contre le 2e, avec 80 % des jetons sur l'outsider ») est un module futur, pas une promesse.
