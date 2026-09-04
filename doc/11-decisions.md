# 11 — Journal des décisions (ADR)

Format court : contexte → décision → conséquences. Une décision se **remplace**, elle ne s'édite pas : on ajoute une entrée qui référence celle qu'elle supplante.

---

## ADR-001 — Monolithe modulaire, pas de microservices ni de DDD intégral

**Contexte.** Un projet mené seul, 40 utilisateurs simultanés, six modules qui partagent un évènement et un temps réel.
**Décision.** Un seul déploiement Symfony, modules en namespaces (`src/Module/*`), trois couches légères par module, frontières vérifiées par Deptrac.
**Conséquences.** Zéro coût d'infrastructure inter-services ; la discipline des frontières repose sur l'outillage (CI) et non sur le réseau. Si un module devait un jour être extrait, ses évènements de domaine sont déjà sérialisables.

## ADR-002 — Les modules communiquent uniquement par évènements de domaine (Messenger sync)

**Contexte.** Un module désactivé ne doit rien casser ; un module futur doit se brancher sans toucher aux existants.
**Décision.** Bus Messenger, transport `sync://` en v1, dispatch après commit, handlers idempotents, `ModuleEnabledMiddleware` court-circuite les handlers des modules désactivés.
**Conséquences.** Un peu d'indirection (on ne « voit » pas l'appel) compensée par une convention de nommage stricte (`OnDuelSettled`). Passage à l'asynchrone = changement de routage.

## ADR-003 — Ledger append-only, pas de champ `balance`

**Contexte.** Les jetons sont la valeur du produit ; un `balance` écrasé est impossible à auditer et fragile en concurrence.
**Décision.** `bet_ledger_entry` en insertion seule (trigger interdisant UPDATE/DELETE), solde = `SUM`, clé d'idempotence par mouvement, verrou `FOR UPDATE` par participant pour les écritures.
**Conséquences.** Chaque annulation est un mouvement inverse, jamais une suppression. Le solde est une requête ; à cette échelle c'est instantané (vue matérialisée documentée mais non déployée).

## ADR-004 — Pari mutuel, arrondi au jeton supérieur, la maison n'a pas de compte

**Contexte.** Les cotes doivent venir des mises ; les gains doivent être entiers et ne jamais léser le joueur.
**Décision.** Cote = total / cagnotte du camp ; `payout = ceil(mise × cote finale)` ; l'écart d'arrondi et les amorces sont des entrées maison (`participant_id = NULL`) qui sont des faits, pas un compte à équilibrer.
**Conséquences.** La somme des jetons en circulation croît légèrement à chaque règlement — voulu (« la maison absorbe les centimes »). Pas de cash-out ni de cote fixe.

## ADR-005 — Le plafond de mise s'applique à la somme des mises actives sur un marché, sur un solde de référence figé

**Contexte.** « 20 % de ta cagnotte » doit être inviolable même en fractionnant.
**Décision.** `ref = solde courant + Σ mises actives du joueur sur ce marché` ; garde `Σ + nouvelle ≤ floor(ref × ratio)`.
**Conséquences.** Simple à expliquer (« 20 jetons max sur ce duel avec 100 en poche »), simple à tester.

## ADR-006 — L'état « paris ouverts » appartient au marché, pas au duel

**Contexte.** Le brief listait `betting_open` comme état du duel ; mais c'est Betting qui le pilote, et Duels ne doit pas dépendre de Betting.
**Décision.** `duel_duel.status ∈ {announced, running, settled, cancelled, bye}` ; le marché a son propre statut ; les écrans composent les deux.
**Conséquences.** Duels ignore l'existence de Betting. Le diagramme produit garde `betting_open` pour la lisibilité.

## ADR-007 — Sessions anonymes par cookie, reconnexion par code de reprise à 4 chiffres ou validation du commissaire

**Contexte.** Pas de compte obligatoire ; un téléphone peut mourir.
**Décision.** Jeton 256 bits hashé, cookie 30 jours ; réclamation d'un pseudo pris via code de reprise (5 essais / 15 min) ou validation humaine sur le desk ; une session active par participant par défaut.
**Conséquences.** Le code de reprise est affiché une fois en grand à l'entrée et reste dans la fiche joueur ; le commissaire est le recours de dernier ressort — il est dans la pièce.

## ADR-008 — Vite + TypeScript strict plutôt qu'AssetMapper

**Contexte.** Le brief exige TS strict sur les contrôleurs Stimulus ; AssetMapper ne compile pas le TS.
**Décision.** `pentatrion/vite-bundle`, `tsc --noEmit` et `oxlint` en CI, Vitest **non installé** tant qu'aucune logique n'est côté client.
**Conséquences.** Un `npm` en plus dans la chaîne ; HMR en dev.

## ADR-009 — Une seule machine, FrankenPHP + Mercure embarqué, Postgres avec sauvegardes fréquentes

**Contexte.** 40 utilisateurs, un week-end, un mainteneur.
**Décision.** Image FrankenPHP (Caddy + hub Mercure intégré) en dev et en prod ; Postgres 16 ; `pg_dump` toutes les 15 min pendant un évènement ; gel des déploiements 48 h avant.
**Conséquences.** Parité dev/prod, un seul port, TLS automatique. Pas de haute disponibilité — un redémarrage prend 10 s et Turbo/Mercure reconnectent seuls.

## ADR-010 — Appariement suisse glouton avec retour arrière et relaxations déclarées

**Contexte.** Double contrainte adversaire + jeu, plus capacité des terrains, sur ≤ 40 joueurs.
**Décision.** Heuristique `SwissPairing` pure, reproductible par seed, relaxations explicites remontées au commissaire, correction manuelle possible avant publication.
**Conséquences.** Pas de solveur externe ; explicable à voix haute. Le simulateur CLI sert à dimensionner le catalogue.

## ADR-011 — Le classement « Meilleur parieur » mesure le net des paris, pas la cagnotte

**Contexte.** Le champion des duels gagne 50 jetons de terrain ; s'il était classé sur sa cagnotte, il serait aussi meilleur parieur.
**Décision.** `best_bettor = Σ ledger WHERE kind IN (bet_stake, bet_withdrawn, bet_payout, bet_refund)`.
**Conséquences.** Deux talents, deux classements — cohérent avec la règle d'or. Affiché dans la fiche joueur comme « bilan paris ».

## ADR-012 — Pas de paris combinés, pas de cash-out, pas de notifications push en v1

**Contexte.** Brief §3.3 (tableau Winamax).
**Décision.** Combinés et bet builder en v2 derrière un plafond dédié ; cash-out écarté (pas de sens en mutuel) ; notifications v2. Le ticket est conçu pour accueillir plusieurs sélections.
**Conséquences.** La v1 tient dans le calendrier du 10 octobre 2026.

## ADR-013 — Documentation en français, code et identifiants en anglais

**Contexte.** Le produit, l'équipe et les utilisateurs sont francophones ; l'écosystème Symfony est anglophone.
**Décision.** Prose, commits, UI en français ; entités, évènements, topics, clés de config en anglais.
**Conséquences.** Le [glossaire](12-glossaire.md) fait le pont.

## ADR-014 — La reprise de session se fait par lien signé à usage unique, et remplace le code de reprise d'ADR-007

**Contexte.** [ADR-007](#adr-007--sessions-anonymes-par-cookie-reconnexion-par-code-de-reprise-à-4-chiffres-ou-validation-du-commissaire) prévoyait un code de reprise à 4 chiffres. `doc/13-tickets.md` §1 le coupe du MVP : un code à saisir suppose un écran d'entrée, une limitation d'essais et une fiche joueur qui l'affiche, pour un cas qui arrive une fois par week-end.
**Décision.** Le commissaire donne un lien : URL signée par `UriSigner`, valable 10 minutes, portant un **nonce à usage unique** écrit sur le participant et effacé à la consommation. Il est montré en QR sur le desk, sans lien cliquable. Le `GET` ne fait qu'annoncer de qui on reprend la place ; seul le `POST` révoque les sessions existantes et en ouvre une neuve. La session ainsi ouverte n'est pas staff.
**Conséquences.** Remplace le code de reprise d'ADR-007 ; la validation humaine du commissaire disparaît avec la file de demandes, le bouton la rendant inutile. Une signature valide dont le nonce a changé ou disparu est refusée : une photo du QR prise par-dessus l'épaule ne vaut plus rien après le premier usage. Le drapeau staff vivant sur la session, un commissaire qui confirmerait la reprise sur son propre téléphone perdrait le desk jusqu'à ressaisir le mot de passe.

## ADR-015 — Le draft se tient à voix haute ; le commissaire saisit les équipes au desk

**Contexte.** `doc/03-flow-partie.md` §2 fait naître les équipes d'un listener à l'activation de la phase `draft`, puis les capitaines choisissent tour à tour depuis leur téléphone. `doc/13-tickets.md` §2 coupe ce draft en direct : « le draft se fait à voix haute ; le commissaire saisit les équipes sur le desk ». Le MVP gagne jusqu'au 11 octobre 2026.
**Décision.** Un onglet « Équipes » au desk, en deux gestes : former les `teams.count` équipes d'un coup, capitaines pré-remplis depuis le classement individuel et corrigibles ; puis un sélecteur d'équipe par joueur, « — » valant « aucune équipe ». Pas de listener de phase, pas de `team_draft`, pas de canal Mercure `draft` — les équipes se repeignent sur le canal `state`, déjà celui du mur. Le pré-remplissage ne se rejoue jamais par-dessus une équipe existante : un duel réglé en retard ne défait pas ce que le commissaire a écrit.
**Conséquences.** L'artboard « Joueur · Draft capitaine » n'est pas repris, et l'indicateur « au tour de : Alice » du mur non plus — il n'a plus d'objet quand le tour de parole se tient dans la salle. `team_draft`, `team_draft_pick` et `team_member.picked_at_round` ne sont pas créées, ni les modes `random` et `free`. Aucune garde de phase ne protège la saisie : une équipe porte `event_id` et pas de `phase_id`, et le commissaire doit pouvoir corriger le dimanche matin. Un joueur qu'aucune équipe ne prend reste possible, et le desk l'affiche sans l'interdire.

## ADR-016 — Le scrutin porte sur le catalogue, se départage tout seul, et son classement vit dans Games

**Contexte.** `doc/03-flow-partie.md` §7 décrit le vote 3·2·1 avec trois choses que le MVP ne peut pas tenir telles quelles : le scrutin porte sur les jeux « **joués** », l'égalité finit par « le commissaire tranche (audité) », et le classement des créateurs revient à `Titles`. Or aucun contrat de Duels ni de Teams n'expose le jeu d'un duel joué ; le MVP n'a ni écran ni commande d'arbitrage (`doc/13-tickets.md` §1) ; et `Titles` n'existe pas — quand `doc/01-architecture.md` §3.4 attribue par ailleurs à Games « votes 3·2·1, classement créateurs ». Les deux documents se contredisent sur ce dernier point.

**Décision.** Trois arbitrages, tous du côté du plus simple qui tienne le week-end :

1. **Le scrutin porte sur le catalogue retenu** des formats de sa portée (`phase.settings.scope`), et non sur les jeux effectivement joués. L'appariement puise dans ce même catalogue : l'écart porte au plus sur un jeu resté sur l'étagère, contre deux readers de plus dans deux modules. Une portée absente ou inconnue ouvre le vote au catalogue entier — un scrutin qui refuserait de s'ouvrir le dimanche à 17 h coûterait plus cher qu'un scrutin trop large.
2. **L'égalité se départage jusqu'au bout, sans arbitrage** : points, puis premières places, puis deuxièmes places, puis **nom du jeu**. Le quatrième cran remplace le commissaire. Et **une urne vide n'élit personne** : sans cette garde, un scrutin sans un bulletin couronnerait le premier jeu du départage et verserait ses 50 jetons.
3. **Le classement des créateurs vit dans Games**, derrière un contrat de lecture, calculé à la volée depuis les bulletins et sans table d'instantané — comme celui des parieurs vit auprès du livre de comptes. Il ne compte que les scrutins **dépouillés** : un scrutin ouvert deviendrait sinon un compteur de votes en direct, et chacun verrait qui mène avant d'aller voter. `Titles` le reprendra quand il existera ; MVP-24 lira ce contrat.

**Conséquences.** Un bulletin de un ou deux jeux est accepté — `doc/03-flow-partie.md` §7 en demande trois, mais un catalogue court dont on retire le sien n'en laisse pas toujours trois, et l'artboard « Joueur · Vote » montre un emplacement vide comme un état normal. Le bulletin se réécrit entier, sous verrou pessimiste de la phase : c'est ce qui ferme la course du vote posté à la seconde de la clôture. Un jeu `format: both` élu aux deux scrutins rapporte **deux fois** `rewards.best_game` à son parrain — la clé d'idempotence porte la phase, pas le jeu. Enfin, le parrain n'existe que par la commande `betclash:game:approve` : le catalogue des fixtures est celui de l'organisateur, sans proposeur donc sans parrain, et rien dans le MVP ne permet de proposer un jeu depuis un téléphone.

---

## À trancher (décisions ouvertes)

| Sujet | Options | Échéance |
|---|---|---|
| Lien magique vs mot de passe pour le compte optionnel | lien magique (recommandé) / les deux | Étape 1 |
| `Buchholz` vs `Sonneborn-Berger` pour le départage | Buchholz (recommandé, plus simple à expliquer) | Étape 3 |
| Le tour n+1 se génère-t-il par défaut avant la fin du tour n ? | oui (rythme) / non (justesse) — recommandé : bouton avec avertissement | Étape 3 |
| Hébergeur | VPS + compose (recommandé) / Fly.io / Clever Cloud | Étape 0 |
| Sentry ou équivalent auto-hébergé | Sentry SaaS (gratuit à ce volume) | Étape 6 |
