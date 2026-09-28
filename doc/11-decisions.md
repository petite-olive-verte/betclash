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
**Conséquences.** Pas de solveur externe ; explicable à voix haute. Le simulateur CLI sert à dimensionner l'édition. **Supplantée en partie par ADR-018** : la contrainte de jeu et la capacité des terrains sortent de l'algorithme, qui ne choisit plus que les adversaires.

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

## ADR-017 — Le catalogue se fait au desk, avant le lancement, et un jeu s'en retire sans se supprimer

**Contexte.** MVP-23 prévoyait la validation d'un jeu « commande console **ou** desk » (`doc/13-tickets.md` §1) ; seule la commande avait été construite, et le jour J le commissaire n'a pas de terminal (#98). Reste à dire **quand** le catalogue est modifiable, et **comment** on défait un ajout. Ni `doc/03-flow-partie.md` §1 ni aucun autre document ne gèlent le catalogue : la cellule `running` du §1 bloque « modifier la config des modules actifs », ce qui n'est pas `game_game`, et sa cellule `open` autorise au contraire « proposer des jeux ».

**Décision.** Trois arbitrages.

1. **Le catalogue est figé au lancement.** On ajoute, retire et remet un jeu tant que l'évènement est `open` ; en `running`, l'écran du desk devient une liste. Le catalogue est l'entrée du samedi — **ADR-018 remplace ici la phrase sur la somme des terrains** : un jeu retiré est un tour de moins, et le desk ne propose que les jeux qu'aucun tour ne porte — et c'est la portée des scrutins, dont le dépouillement recompte depuis le catalogue retenu (ADR-016) : le bouger sous eux perdrait des voix déjà déposées, sans rien dire.
2. **La garde vit dans les services** — `AddGame`, `ApproveGame`, `RetireGame` — pour qu'elle ne dépende pas de l'écran par lequel on passe, et ses appelants la pré-vérifient pour la dire avant d'avoir rien écrit. C'est l'inverse de `ComposeTeams`, qui annonce « aucune garde de phase » pour un `Team` portant lui aussi `event_id` et pas de `phase_id` ; ce qui les sépare n'est pas le rattachement mais le livre de comptes — composer une équipe tard n'écrit rien, approuver un jeu parrainé tard verse 10 jetons dans une économie déjà lancée.
3. **Retirer est un statut, jamais une suppression** : `GameStatus::Retired`, valeur que `doc/02-base-de-donnees.md` §7 prévoyait et que rien n'employait. La ligne porte la clé d'idempotence de la prime versée à son parrain, `game_vote.game_id` la référence, et le livre est append-only (ADR-003) : rien ne se reprend. Un jeu retiré se remet au catalogue depuis l'écran, et sa remise ne le repaie pas.

**Conséquences.** Cette entrée **supplante la dernière phrase des conséquences d'ADR-016** : le parrain n'existe plus seulement par `betclash:game:approve`, l'onglet « Les jeux » du desk en crée aussi. La commande console perd en revanche son rattrapage après lancement, sur lequel le docblock d'`Event::start()` s'appuyait pour déléguer à l'appariement le prérequis « assez de jeux au catalogue » — #99 (« un tour = un jeu ») referme cette fenêtre en supprimant la contrainte de capacité. `uniq_game_game_name` réserve le nom d'un jeu retiré : corriger une faute de frappe passe donc par un autre nom, donc par un autre jeu, donc par une seconde prime au même parrain. Le statut `proposed` reste inatteignable depuis le desk — un seul `flush`, celui de l'approbation.

## ADR-018 — Un tour se joue à un jeu, choisi par le desk ; la capacité par terrain disparaît

> **Supplantée en partie par [ADR-022](#adr-022--un-jeu-donne-le-round-robin-de-ses-joueurs-et-le-joueur-sans-adversaire-affronte-un-joker) sur ses items 2 et 4** : le plafond du samedi n'est plus « autant de tours que de jeux » mais « autant de jeux que le catalogue en compte », et `position` n'est plus nullable par nature. Le reste de l'entrée tient.

**Contexte.** ADR-010 pose un appariement « à double contrainte » : l'algorithme attribue **un jeu par duel**, neuf pour les deux joueurs, dans la limite de la capacité `game.tables`. La partie de test du 26 septembre 2026 a montré que la salle ne joue pas comme ça : le commissaire annonce un jeu, tout le monde y joue, les duels passent l'un après l'autre sur le terrain, et au tour suivant on change de jeu (#99). Le nombre de tours, lui, venait d'une clé de configuration (`duels.rounds: 5`) sans rapport avec les huit jeux du catalogue.

**Décision.** Quatre arbitrages.

1. **Le jeu appartient au tour** (`duel_round.game_id`), et le desk le choisit au moment de générer, parmi ceux qu'aucun tour ne porte encore. Le duel garde un `game_id`, **copié** du tour comme `legs_to_win` l'est de la config : les marchés et les écrans le lisent là, et il reste juste quand on relit le tour plus tard. Un tour publié consomme son jeu **définitivement**, même si tous ses duels finissent annulés — c'est la seule lecture qui rende vraie la limite « autant de tours que de jeux ».
2. **`duels.rounds` disparaît.** Le plafond devient « plus aucun jeu non joué », et le desk affiche ce qui reste. Deux réglages du même nombre auraient fini par se contredire un samedi après-midi.
3. **L'appariement ne choisit plus que les adversaires**, et sa relaxation se réduit à une seule, le rematch — donc à deux passes, l'une qui le refuse et l'autre qui l'accepte en le déclarant. Ce qui l'appelle n'est plus un catalogue trop court mais un petit effectif : à trois joueurs il n'existe que trois paires. Le contrat ne change pas — une contrainte relâchée est déclarée, jamais silencieuse (`duel_duel.relaxations`).
4. **La capacité par jeu meurt entièrement** : `game_game.tables`, le champ du contrat de catalogue, l'option `--tables` de la commande d'approbation. `duel_duel.table_label` (« Terrain 3 ») devient `position`, le rang du duel dans la file, nullable pour l'exempt. Un jeu porte un duel à la fois : le compter n'apprend plus rien, et laisser le chiffre inviterait à ressusciter la contrainte.

**Conséquences.** Cette entrée **supplante ADR-010** sur la contrainte de jeu et la capacité des terrains ; ce qu'ADR-010 garde, c'est le glouton avec retour arrière et les relaxations déclarées. Elle répond aussi à la ligne « À trancher » sur le tour n+1 généré avant la fin du tour n : **pas de garde, pas d'avertissement** — le chevauchement reste permis, il n'est simplement plus la source de la fenêtre de paris, qui vient maintenant de la file des duels du tour. La recommandation par défaut de `doc/08-appariement-suisse.md` §6 devient « générer quand le tour est clos, ou que son dernier duel est en cours » : sous une file, « tous les duels du tour sont en route » ne se produit qu'à la fin. Un tour dont la phase se clôt, ou qu'un forfait vide, perd son jeu sans retour : rien dans le MVP ne le rend, et `cancel_replay` reste ce qu'il était, une intention annoncée à la salle. Enfin, le nombre de tours n'est plus garanti par la check-list de lancement : il se lit au desk, avant, dans l'onglet « Les jeux ».

---

## ADR-019 — Un parieur ne tient qu'un camp par marché, et la règle passe avant l'argent

**Contexte.** La partie de test du 26 septembre 2026 a montré qu'on pouvait miser sur **les deux** camps d'un même duel (#94) : le plafond compte la somme des mises actives sur un marché (ADR-005) sans jamais regarder sur quel camp elles portent. Se couvrir des deux côtés vide le marché du seul geste qu'il demande — choisir.

**Décision.** Quatre arbitrages.

1. **Un seul camp, pas une seule mise.** Renforcer son camp reste permis dans la limite du plafond ; c'est **l'autre** camp qui se ferme. La règle s'énonce « aucun autre camp tenu », formulation qui répond juste aussi bien pour zéro camp tenu que pour deux — un état qu'aucun chemin de l'application ne produit plus, où plus rien ne se pose et où seul un retrait ramène vers la règle. La lecture concurrente (« une seule mise par marché, point ») a été écartée : elle rendrait le plafond, son bouton « max » et sa ligne d'écran sans objet, pour un gain de jeu nul.
2. **Changer d'avis passe par le retrait**, tant que le marché est ouvert : une mise `withdrawn` ne tient plus de camp. Rien de neuf — c'est « modifier = retirer + reposer » (doc/06 §6).
3. **Le camp passe avant l'argent** dans l'ordre des gardes de `PlaceBet` : à plafond épuisé, deux refus s'appliquent, et c'est celui du camp qui dit quoi faire, puisque retirer sa mise rouvre l'autre camp **et** rend la marge. Ce qui passe avant lui ne se discute pas — es-tu encore là, le guichet est-il ouvert, ta mise a-t-elle une forme, est-ce ton propre duel : des faits, pas des choix.
4. **Pas de contrainte en base.** « Un seul camp » n'a pas de forme d'unicité : un index unique partiel interdirait de renforcer son camp, et l'exprimer demanderait un trigger. L'invariant tient dans `PlaceBet`, sous le `FOR UPDATE` de la ligne participant — le même verrou que le plafond et que `WithdrawBet`, donc deux téléphones du même parieur ne peuvent pas s'y glisser.

**Conséquences.** ADR-005 ne bouge pas : ni le solde de référence, ni le plafond, ni ce qui reste à miser. La phrase montrée au parieur vit dans le domaine, une seule fois, et sert les deux surfaces — le bulletin la dit avant l'essai, le refus la répète après. Les marchés annexes (`exact_score`, `margin`, `best_player`, doc/06 §9) devront qualifier la règle le jour où ils s'ouvriront : sur quatre camps, « un seul camp » est une autre promesse produit. Les paires posées avant la garde ne sont pas migrées : il n'existe pas de données déployées, et le règlement reste juste sur un parieur présent des deux côtés — il gagne d'un côté, perd de l'autre.

---

## ADR-020 — Le mur suit la partie, piloté par les faits ; le choix du commissaire tient jusqu'au fait suivant

**Contexte.** À la partie de test du 26 septembre 2026, un duel se jouait et le vidéoprojecteur montrait encore le lobby (#97). Depuis MVP-18, la vue du mur ne bouge que si le commissaire la pose depuis l'onglet « Écran » de son desk, et personne n'y a pensé : la salle n'a rien vu du match. Le jour de l'Olympiade, le commissaire a les phases, les tours, la saisie et les litiges sur les bras ; le mur ne peut pas dépendre de ce qu'il pense à cliquer. `doc/07-temps-reel.md` §6 prévoyait bien un suivi automatique, mais sous la forme d'un **mode** qu'on active et qui alterne les vues toutes les N secondes.

**Décision.** Quatre arbitrages.

1. **Piloté par les faits, pas par une horloge.** Quatre moments du programme posent la vue : un tour publié met la grille, le coup d'envoi d'un duel met le duel, la naissance des équipes met les équipes, le coup d'envoi d'un match d'équipe met le match. L'alternance temporisée du §6 reste coupée : elle demande un client qui compte le temps, et rien dans le MVP n'en a besoin. Le changement passe par le chemin du desk — la vue est écrite sur la partie, donc un vidéoprojecteur qui redémarre la retrouve, puis annoncée par `MasterScreenChanged` (doc/01-architecture.md §4.2).
2. **Le choix du commissaire tient jusqu'au fait suivant**, et il n'y a pas d'interrupteur « mur manuel ». Les quatre faits sont rares et c'est lui qui les provoque en saisissant au desk. Un écouteur qui ne change rien ne pousse rien : quinze coups d'envoi dans un tour ne republient pas quinze fois une vue que `OnRoomMoved` rafraîchit déjà sur chaque manche.
3. **Le coup d'envoi d'un duel défait l'épingle.** L'épingle est un choix manuel, posée depuis le même onglet, et elle tient donc jusqu'au fait suivant comme les autres. La garder collante laisserait le mur basculer tout seul, à chaque duel suivant, sur un duel **réglé** épinglé une heure plus tôt : la règle d'élection honore une épingle tant que le duel est projetable, et un duel réglé l'est. Le fait n'est qu'un déclencheur, pas un argument : `MasterDuelFocus` élit le duel projeté, inchangé depuis MVP-18. Conséquence acceptée : si un duel du tour n démarre pendant qu'un duel du tour n+1 tourne, le mur montre celui du tour n+1 — sa clé de tri prend l'état, puis le tour le plus récent, puis l'ordre de passage. ADR-018 permet ce chevauchement « sans garde ni avertissement », et ce fix ne le resserre pas.
4. **Un fait neuf pour la naissance des équipes.** `TeamsComposed` dit deux choses — les équipes posées, ou un joueur affecté — et sert à repeindre le mur. Le prendre pour déclencheur ferait repartir le mur sur les équipes quand le commissaire sort un absent à 15 h, en plein match. Teams lève donc `TeamsFormed` à la seule pose, comme Duels lève `DuelStarted` en plus de `LegRecorded`. Aucune garde de phase n'apparaît : ADR-015 veut que le commissaire puisse corriger le dimanche matin.

**Conséquences.** `doc/07-temps-reel.md` §6 garde son intention et perd son mécanisme ; les docblocks qui affirmaient « le commissaire pose la vue, lui seul » disent maintenant ce que fait le code. Ce qui reste à cliquer : le lobby, le classement entre deux tours, la fenêtre de paris du dimanche entre l'annonce des matchs et la première manche — `TeamMatchAnnounced` serait le cinquième déclencheur —, le scrutin, qui n'a aucune vue de mur, et la cérémonie, que MVP-24 fait piloter titre par titre. **Le code d'entrée disparaît du mur après le premier tour publié** : `doc/05-flow-invitation.md` §7 en fait le seul support du code, §4 laisse `allow_late_join` à `true`, et seule la vue `lobby` le rend. Le commissaire le reprojette, mais le coup d'envoi suivant le lui reprend. Deux remèdes si la répétition générale (#28) montre que ça gêne : un bandeau permanent portant le code dans l'enveloppe du mur, ou l'interrupteur. Enfin l'onglet « Écran » du desk n'est pas abonné à `state` : après une bascule automatique il est en retard d'une vue jusqu'au prochain chargement.

## ADR-021 — La mise en production tient dans le dépôt : un fichier d'environnement pour Compose, une sauvegarde qui est un service, et aucun déploiement par la CI

**Contexte.** [`doc/09-ci-cd.md`](09-ci-cd.md) §3 décrit un `deploy.yml` qui pousse une image sur un registre, la déploie et sait revenir en arrière ; §4 confie le `pg_dump` de 15 minutes à « cron sur la machine ». [`doc/13-tickets.md`](13-tickets.md) a coupé le premier (« un `Dockerfile`, un VPS, `docker compose up -d` à la main »), et le second suppose un geste que personne ne peut relire : une crontab ne se voit pas dans le dépôt, et rien ne dit si elle tourne encore. Par-dessus, l'hébergeur retenu est une VM Oracle Cloud Always Free (Ampere A1, **arm64**), dont l'issue #26 nomme les deux risques : capacité refusée à la création, et suspension de compte.

**Décision.** Quatre arbitrages.

1. **Le fichier de secrets est lu par Docker Compose, pas par Symfony**, et s'appelle d'après cet usage plutôt que `.env.prod`. `SERVER_NAME` est prise par Caddy au démarrage du conteneur, bien avant que PHP ne boote : aucun mécanisme dotenv de Symfony ne peut la porter, et un `.env.prod.local` serait cuit dans l'image, donc inéditable depuis la machine. Les variables sont déclarées `${… :?}` : Compose refuse de démarrer tant qu'elles sont vides. Conséquence utile : le repli ACME (`SERVER_NAME=:80`) s'obtient en éditant un fichier côté hôte, sans reconstruire l'image.
2. **La sauvegarde est un service de la pile, pas une crontab** — c'est ce qui la rend relisable, versionnée et visible dans `docker compose ps`. Boucle de 15 minutes, dump écrit dans un temporaire et renommé au seul succès (jamais de fichier de 0 octet), erreur sur la sortie d'erreur donc dans `docker logs`, rétention aux 192 derniers fichiers, et `unhealthy` dès que le dump le plus récent a plus de 20 minutes. Les dumps atterrissent dans un répertoire de l'hôte, sous un uid/gid configurable, pour qu'on puisse les emporter sans `sudo` ni Docker — la seule parade à la suspension de compte. **La copie hors machine reste un geste humain** : sa destination et ses identifiants n'existent pas dans le dépôt.
3. **Rien n'est déployé par la CI.** Un workflow séparé construit l'image pour `linux/amd64` et `linux/arm64` quand un fichier d'image bouge, et ne la pousse nulle part : le seul verdict cherché est « l'image se construit », et arm64 est la cible réelle. Le registre, le déploiement et le retour en arrière de `doc/09` §3 restent coupés jusqu'après l'Olympiade.
4. **Le conteneur refuse de servir plutôt que de servir mal.** Avant les migrations et avant le serveur, une vérification compare l'environnement effectif aux valeurs d'exemple du `.env` versionné et sort en code non nul si un secret y est resté, si `APP_ENV` n'est pas `prod`, si les trois clés Mercure divergent ou si les assets n'ont pas été compilés dans l'image. La règle n'est pas une heuristique : chaque clé du `.env` est classée « doit changer » ou « peut rester », et une clé **non classée** fait elle-même échouer la vérification — c'est ce qui rattrape la variable ajoutée six mois plus tard.

**Conséquences.** `doc/09-ci-cd.md` §3 et §4 sont supplantés sur ces quatre points ; le reste du document tient. §3 décrit encore un `vite build` que MVP-01 a remplacé par AssetMapper — c'est le code qui fait foi. Le hub Mercure reste embarqué dans FrankenPHP ([ADR-009](#adr-009--une-seule-machine-frankenphp--mercure-embarqué-postgres-avec-sauvegardes-fréquentes)), donc un **seul** bloc de site dans le Caddyfile : la directive `mercure` est un handler, et deux blocs instancieraient deux hubs disjoints — les téléphones s'abonneraient à l'un, PHP publierait dans l'autre, et aucun message n'arriverait jamais, sans la moindre erreur. Ce qu'aucun test ne couvre et qui se constate à la répétition générale (#28) : que l'image **tourne** sur la VM, et que le hub embarqué délivre pour de vrai. Enfin la restauration recrée la base plutôt que de restaurer par-dessus : le trigger append-only du livre de comptes refuse `TRUNCATE`, donc `pg_restore --clean` ou `--data-only` sur une base peuplée est un piège.

---

## ADR-022 — Un jeu donne le round-robin de ses joueurs, et le joueur sans adversaire affronte un joker

**Contexte.** ADR-018 a posé « un tour = un jeu » (#99). Le retour de test du 27 septembre 2026 (#122) a montré ce que cette règle coûtait : à quatre joueurs, Alice affronte Bob au molkky, et les deux autres duels possibles ne se jouent jamais — on passe au jeu suivant. Personne ne joue un jeu contre tout le monde, et le classement se fait sur un seul adversaire par jeu. À effectif impair, le joueur restant **se repose** : son écran lui dit « Tu es exempt ce tour-ci », et son tour n'existe pas.

**Décision.** Cinq arbitrages.

1. **Un jeu donne plusieurs tours**, autant qu'il en faut pour que chaque joueur affronte tous les autres dessus. C'est la **méthode du cercle** appliquée aux joueurs, celle que `Teams\Domain\RoundRobin` déroule déjà pour les équipes le dimanche : N−1 tours à effectif pair, N à effectif impair. `Duels\Domain\SwissPairing` disparaît, avec tout ce qui n'existait que pour lui — l'entrée d'appariement, la ligne de classement qu'elle transportait, l'échec d'appariement impossible (un round-robin aboutit toujours), la simulation d'édition et son rapport.
2. **L'ordre du cercle est l'ordre d'arrivée**, pas le classement. Plus de seed, plus de tirage : même effectif, même ordre, même round-robin. Le rang ne pilote plus l'appariement, donc rien de mouvant ne le fait bouger sous les yeux du commissaire.
3. **Le joueur sans adversaire affronte un joker**, pas un repos. C'est un duel à camp B nul — ce que le schéma permettait déjà — avec sa **position** et le **jeu du tour**, dans l'état terminal `joker` qui remplace `bye` (migration `UPDATE`). L'état terminal fait le reste tout seul : aucune manche ne s'y saisit, donc aucun verdict, aucun point, aucune prime, aucune écriture au livre append-only ; aucun marché, la publication n'annonçant qu'un duel à deux camps ; aucun Buchholz, le joker n'étant pas un adversaire. Le tour se clôt quand même, l'état comptant déjà comme joué. Le mur ne **projette** pas un joker — rien à montrer en grande carte — mais il reste dans la grille, à son passage.
4. **La publication reste tour par tour**, et le desk n'a pas de jeu à choisir tant que le round-robin courant n'est pas **publié** jusqu'au bout. Publier tout le round-robin d'un coup a été écarté : la fenêtre de paris est la file des duels d'**un** tour et le plafond de mise se compte par marché ; le mur et l'écran « ton duel » élisent sur le tour le plus récent (ADR-020 §3), donc un round-robin publié d'un bloc mettrait le mur sur le dernier tour pendant qu'on joue le premier ; et l'effectif du moment s'absorbe au lieu d'être figé dans un calendrier que le premier forfait périmerait. « Publié », et non « joué » : un duel resté annoncé — joueur sorti de la salle, joker — ne bloque jamais le catalogue.
5. **L'unique `(event_id, game_id)` de `duel_round` saute sans remplaçant.** Un index `(event_id, game_id, number)` serait décoratif : le numéro est déjà unique par phase, et deux publications concurrentes calculent forcément le **même** numéro — c'est cet unique-là qui tient la course que la migration de #99 visait, et il est inchangé.

**Conséquences.** Cette entrée **supplante ADR-018 sur ses items 2 et 4** : le plafond du samedi n'est plus « autant de tours que de jeux » mais « autant de **jeux** que le catalogue en compte », et `position` cesse d'être nullable par nature — elle l'est par héritage, les exempts d'avant n'en ayant pas. Ce qu'ADR-018 garde : le jeu appartient au tour, le desk le choisit, le duel en porte une copie, un tour publié consomme son jeu définitivement, et le chevauchement de deux tours reste permis sans garde ni avertissement. Le round-robin se recalculant sur l'effectif du moment, trois conséquences sont assumées et écrites dans `doc/08-appariement-suisse.md` §6 : un forfait peut **terminer** un jeu par le bas, un retardataire promu joueur peut le **rouvrir**, et une paire peut alors se répéter dans le même jeu — jamais en silence, le duel portant la relaxation « revanche » et l'aperçu la disant au commissaire. La promesse de `doc/08` §1.3 (« le bye compte comme une victoire 2–0 », « le bye compte comme un adversaire à la moyenne ») meurt, et la doc se retrouve d'accord avec le classement, qui ne l'a jamais comptée ; « jamais deux byes pour le même joueur » n'a plus d'objet, le cercle donnant exactement un joker par joueur et par jeu. `betclash:simulate` est réécrit sur le round-robin. Deux gestes qu'aucun écran n'offre, et que l'issue ne demandait pas : **abandonner un round-robin en cours** pour passer au jeu suivant — les deux sorties sont d'aller au bout des tours ou de clore la phase, qui annule ce qui reste — et **saisir un joker**, qui demanderait un duel scorable dont le règlement ne paie rien, donc une autre machine à états.

## ADR-023 — L'annulation après règlement nomme ses reprises, et la pénalité vit chez Admin

**Contexte.** MVP-26 (#27) livre les commandes de secours du commissaire. Deux d'entre elles se heurtent à des décisions déjà prises. `doc/06-paris-et-cotes.md` §7 décrit l'annulation d'un marché **réglé** en deux gestes — un `bet_payout` négatif, puis le remboursement de toutes les mises — et le code refuse les deux : `LedgerEntry` rejette un montant contraire au signe de sa nature (ADR-003), et `Bet::leavesPool()` interdit qu'une mise `won` devienne `refunded`. Par ailleurs, la pénalité de référence du match arrangé (−3 points, `duels.fixed_match_penalty`) n'était lue par personne : ni table, ni lecteur.

**Décision.** Quatre arbitrages.

1. **On nomme la reprise, on ne signe pas le gain.** Deux natures nouvelles au livre : `payout_clawback` (négative, rattachée à la mise) pour reprendre un gain versé, `reward_clawback` (négative, rattachée au duel) pour reprendre le gain de terrain du vainqueur. Une nature dont le signe varierait rendrait ambiguë toute somme du livre, et le livre ne se lit que par sommes. Aucune migration : `bet_ledger_entry.kind` est un `VARCHAR(32)`.
2. **Le net des paris compte cette reprise.** Cette entrée **supplante ADR-011** : `best_bettor = Σ ledger WHERE kind IN (bet_stake, bet_withdrawn, bet_payout, bet_refund, payout_clawback)`. Sans le cinquième terme, un duel annulé après règlement laisserait le gain dans le net du parieur, et le titre récompenserait un duel qui n'a pas eu lieu. La requête de référence de `doc/02-base-de-donnees.md` §10 en diverge donc, pour la même raison qui fait céder §7 : elle suppose un `bet_payout` négatif que l'entité refuse.
3. **La mise réglée se rend par un geste distinct**, qui n'accepte que `won` et `lost`. La garde de `leavesPool()` reste entière : elle empêche un règlement rejoué de repayer, et cette raison-là vaut toujours. Pas de sixième statut de mise — une mise rendue est `refunded`, et `doc/02` §6 en fige cinq. Même forme côté duel : `Duel::cancel()` continue de refuser un duel réglé au desk, et un second geste, réservé à la console, l'accepte. Les mises `withdrawn` ne sont **pas** rendues : elles ont quitté la cagnotte avant le coup d'envoi et ont déjà été recréditées.
4. **La pénalité vit chez Admin, et se voit.** Table `admin_penalty` (`doc/02` §9), lue par `Duels\Service\RecomputeRanking` via `Admin\Contract\PenaltyReaderInterface`. Les points se retranchent **après** la somme du Buchholz : celui-ci mesure la force des adversaires croisés (`doc/08` §6), et une sanction disciplinaire n'a pas à déplacer le rang de joueurs qui n'ont rien fait. `duel_ranking_snapshot` gagne une colonne `penalty` pour que le classement affiche « 4 (−3) » : le feed des décisions est coupé du MVP, et fondre la sanction dans le total l'effacerait, quand `doc/12-glossaire.md` la veut publique.

**Conséquences.** `doc/06-paris-et-cotes.md` §7, `doc/02-base-de-donnees.md` §6 (table des `kind`), §4 (`duel_ranking_snapshot`) et §10 (requête du net) décrivent désormais un état antérieur au code ; cette entrée fait foi jusqu'à leur mise à jour, que MVP-26 n'a pas faite faute de mandat. Le solde d'un parieur peut passer **négatif** le temps d'une annulation tardive — §7 l'accepte déjà, et un solde négatif bloque les mises. Deux écarts assumés que le porteur du projet doit voir : `Admin\Service\ExportEvent` importe les entités et dépôts des six modules, là où `doc/01` §3.4 ne laisse franchir que `Event\*` et `Contract\*` — un export traverse tout par nature, et lui faire un contrat par module aurait doublé le ticket ; et les écritures de reprise partent **sans** `created_by`, comme les remboursements automatiques qui les précèdent — seuls les deux gestes discrétionnaires du commissaire, la pénalité et l'ajustement, sont signés.

## ADR-024 — La pose relit le marché sous verrou partagé ; le filet du règlement reste tendu dessous

**Contexte.** `doc/06-paris-et-cotes.md` §5 dit deux choses qui ne tiennent pas ensemble. Son diagramme de séquence prescrit, **dans** la transaction de pose et entre le verrou sur le parieur et les gardes, une étape `SELECT market (version) — status = open ?` ; sa prose, trois lignes plus bas, écrit « Pas de verrou sur le marché à la pose (il y aurait contention entre 30 parieurs) », et confie la course au seul remède d'après coup : « `closed_at` comparé à `placed_at` dans la transaction de règlement — une mise postérieure à la fermeture est remboursée, pas réglée ». Ni l'étape du diagramme ni le remède n'avaient été écrits. #130 a montré que le remède, pris seul, ne peut pas tenir la course : `placed_at` est estampillé par PHP à la construction de la mise, donc **avant** le `COMMIT`, et le type `datetimetz_immutable` sérialise au format `Y-m-d H:i:sO` — les microsecondes sont coupées par PHP avant d'atteindre la colonne, si bien que deux instants de la même seconde sont égaux en base. Comparer deux horodatages applicatifs n'ordonne pas deux transactions.

**Décision.** Trois arbitrages.

1. **La course se tient par un verrou, pas par une horloge.** La fermeture prend un verrou **exclusif** sur la ligne du marché — ce que §5 demandait déjà — et la pose prend la même ligne en **partagé**, juste après le verrou sur le parieur et avant ses gardes, en relisant le marché sous ce verrou. Les deux gestes vont ensemble : le verrou sans relecture déciderait encore sur une entité chargée avant, et la relecture sans verrou lirait « ouvert » juste avant que la fermeture s'engage. Ou bien le parieur tient le partagé le premier et la fermeture attend son `COMMIT` — la mise était authentiquement antérieure —, ou bien la fermeture tient l'exclusif le premier et le parieur, réveillé, relit `closed` et sort en `BetRefused::marketClosed()`, sans débit. Cette entrée **supplante la prose de `doc/06` §5 sur ce point** et implémente son diagramme : un verrou partagé est compatible avec lui-même, donc trente parieurs ne s'attendent pas entre eux, et la contention qu'invoquait la prose visait un verrou exclusif qu'on ne prend pas.
2. **L'ordre des verrous est parieur puis marché, partout.** La pose verrouille le parieur puis le marché ; le règlement et l'annulation écrivent au livre — donc prennent le parieur par leur clé étrangère — avant de modifier la ligne du marché ; la fermeture ne touche aucun parieur. Aucun cycle, donc aucun interblocage. C'est pour cette raison qu'on **n'ajoute pas** de verrou sur le marché en tête du règlement : il inverserait l'ordre et créerait le cycle.
3. **La garde d'idempotence de la fermeture passe sous le verrou.** Quatre chemins ferment un marché — le coup d'envoi d'un duel ou d'un match d'équipe, et le verdict de l'un ou de l'autre quand il trouve le guichet encore ouvert. Sans relecture sous verrou, le second arrivé se prenait un échec de verrou optimiste en pleine salle, là où le docblock promettait que « fermer un marché déjà fermé ne coûte rien ». `MarketClosed` n'est annoncé que si cette fermeture-ci a fermé.

**Conséquences.** Le remède de §5 n'est pas retiré pour autant : une mise que le guichet n'admet pas ne pèse dans aucune cagnotte — la règle vit sur `Bet::countsInPool()`, appliquée par `Betting\Service\MarketPools`, donc la cote affichée et celle qui paie sortent du même calcul — et le règlement la **rend** au lieu de la régler, par la même écriture `bet_refund` et la même clé d'idempotence que l'annulation. C'est désormais un filet, et non le correctif : aucun chemin de code ne devrait plus l'atteindre, et il ne voit qu'à la seconde près. Il reste tendu parce que le règlement ne peut pas, lui, se permettre de découvrir une telle mise et de la payer ; la seule autre issue serait de lever une exception en pleine salle. La frontière d'admission accepte l'égalité, pour que l'arrondi à la seconde se trompe du côté qui ne dépossède personne. `doc/06-paris-et-cotes.md` §5 décrit donc un état antérieur au code sur sa première moitié ; cette entrée fait foi jusqu'à sa mise à jour, que #130 n'a pas faite faute de mandat. Deux conséquences assumées que le porteur du projet doit voir : `lock_timeout` n'est pas posé en production — si Postgres se bloquait sur la ligne d'un marché, les parieurs attendraient au lieu d'échouer vite, et le poser transformerait une attente de quelques millisecondes en erreur pour un joueur —, et la clé `refund:bet:{id}` nomme désormais deux faits, l'annulation et la mise tardive, ce qui reste juste puisqu'une mise ne se rend qu'une fois.

---

## À trancher (décisions ouvertes)

| Sujet | Options | Échéance |
|---|---|---|
| Lien magique vs mot de passe pour le compte optionnel | lien magique (recommandé) / les deux | Étape 1 |
| `Buchholz` vs `Sonneborn-Berger` pour le départage | Buchholz (recommandé, plus simple à expliquer) | Étape 3 |
| Hébergeur | VPS + compose (recommandé) / Fly.io / Clever Cloud | Étape 0 |
| Sentry ou équivalent auto-hébergé | Sentry SaaS (gratuit à ce volume) | Étape 6 |
