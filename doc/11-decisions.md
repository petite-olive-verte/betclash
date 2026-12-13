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

> **Supplantée sur la dernière conséquence par [ADR-031](#adr-031--un-jeu-est-1v1-ou-équipe-et-le-desk-parle-de-deux-parties)** : un jeu n'a plus qu'un format, donc il n'est que d'un scrutin, et ne paie qu'une fois le meilleur jeu.

**Contexte.** `doc/03-flow-partie.md` §7 décrit le vote 3·2·1 avec trois choses que le MVP ne peut pas tenir telles quelles : le scrutin porte sur les jeux « **joués** », l'égalité finit par « le commissaire tranche (audité) », et le classement des créateurs revient à `Titles`. Or aucun contrat de Duels ni de Teams n'expose le jeu d'un duel joué ; le MVP n'a ni écran ni commande d'arbitrage (`doc/13-tickets.md` §1) ; et `Titles` n'existe pas — quand `doc/01-architecture.md` §3.4 attribue par ailleurs à Games « votes 3·2·1, classement créateurs ». Les deux documents se contredisent sur ce dernier point.

**Décision.** Trois arbitrages, tous du côté du plus simple qui tienne le week-end :

1. **Le scrutin porte sur le catalogue retenu** des formats de sa portée (`phase.settings.scope`), et non sur les jeux effectivement joués. L'appariement puise dans ce même catalogue : l'écart porte au plus sur un jeu resté sur l'étagère, contre deux readers de plus dans deux modules. Une portée absente ou inconnue ouvre le vote au catalogue entier — un scrutin qui refuserait de s'ouvrir le dimanche à 17 h coûterait plus cher qu'un scrutin trop large.
2. **L'égalité se départage jusqu'au bout, sans arbitrage** : points, puis premières places, puis deuxièmes places, puis **nom du jeu**. Le quatrième cran remplace le commissaire. Et **une urne vide n'élit personne** : sans cette garde, un scrutin sans un bulletin couronnerait le premier jeu du départage et verserait ses 50 jetons.
3. **Le classement des créateurs vit dans Games**, derrière un contrat de lecture, calculé à la volée depuis les bulletins et sans table d'instantané — comme celui des parieurs vit auprès du livre de comptes. Il ne compte que les scrutins **dépouillés** : un scrutin ouvert deviendrait sinon un compteur de votes en direct, et chacun verrait qui mène avant d'aller voter. `Titles` le reprendra quand il existera ; MVP-24 lira ce contrat.

**Conséquences.** Un bulletin de un ou deux jeux est accepté — `doc/03-flow-partie.md` §7 en demande trois, mais un catalogue court dont on retire le sien n'en laisse pas toujours trois, et l'artboard « Joueur · Vote » montre un emplacement vide comme un état normal. Le bulletin se réécrit entier, sous verrou pessimiste de la phase : c'est ce qui ferme la course du vote posté à la seconde de la clôture. Un jeu `format: both` élu aux deux scrutins rapporte **deux fois** `rewards.best_game` à son parrain — la clé d'idempotence porte la phase, pas le jeu. Enfin, le parrain n'existe que par la commande `betclash:game:approve` : le catalogue des fixtures est celui de l'organisateur, sans proposeur donc sans parrain, et rien dans le MVP ne permet de proposer un jeu depuis un téléphone.

## ADR-017 — Le catalogue se fait au desk, avant le lancement, et un jeu s'en retire sans se supprimer

> **Amendée sur son item 1 par [ADR-041](#adr-041--lassistant-de-création-écrit-un-brouillon-et-ne-règle-que-ce-que-le-jeu-sait-faire)** : le catalogue d'une partie en brouillon est ouvert aussi, et se remplit dans l'assistant de l'organisateur (#173).

> **Supplantée sur ses items 1 et 2, pour les seuls jeux d'équipe, par [ADR-029](#adr-029--le-dimanche-se-tient-comme-le-samedi--un-jeu-déquipe-un-tour-choisi-au-desk)** : un jeu au format « équipe » s'ajoute, se retire et se remet le dimanche, tant que la phase des matchs d'équipe est active et qu'aucun tour d'équipes n'est publié. Pour tout jeu qui se joue en duel, l'entrée tient entière.

**Contexte.** MVP-23 prévoyait la validation d'un jeu « commande console **ou** desk » (`doc/13-tickets.md` §1) ; seule la commande avait été construite, et le jour J le commissaire n'a pas de terminal (#98). Reste à dire **quand** le catalogue est modifiable, et **comment** on défait un ajout. Ni `doc/03-flow-partie.md` §1 ni aucun autre document ne gèlent le catalogue : la cellule `running` du §1 bloque « modifier la config des modules actifs », ce qui n'est pas `game_game`, et sa cellule `open` autorise au contraire « proposer des jeux ».

**Décision.** Trois arbitrages.

1. **Le catalogue est figé au lancement.** On ajoute, retire et remet un jeu tant que l'évènement est `open` ; en `running`, l'écran du desk devient une liste. Le catalogue est l'entrée du samedi — **ADR-018 remplace ici la phrase sur la somme des terrains** : un jeu retiré est un tour de moins, et le desk ne propose que les jeux qu'aucun tour ne porte — et c'est la portée des scrutins, dont le dépouillement recompte depuis le catalogue retenu (ADR-016) : le bouger sous eux perdrait des voix déjà déposées, sans rien dire.
2. **La garde vit dans les services** — `AddGame`, `ApproveGame`, `RetireGame` — pour qu'elle ne dépende pas de l'écran par lequel on passe, et ses appelants la pré-vérifient pour la dire avant d'avoir rien écrit. C'est l'inverse de `ComposeTeams`, qui annonce « aucune garde de phase » pour un `Team` portant lui aussi `event_id` et pas de `phase_id` ; ce qui les sépare n'est pas le rattachement mais le livre de comptes — composer une équipe tard n'écrit rien, approuver un jeu parrainé tard verse 10 jetons dans une économie déjà lancée.
3. **Retirer est un statut, jamais une suppression** : `GameStatus::Retired`, valeur que `doc/02-base-de-donnees.md` §7 prévoyait et que rien n'employait. La ligne porte la clé d'idempotence de la prime versée à son parrain, `game_vote.game_id` la référence, et le livre est append-only (ADR-003) : rien ne se reprend. Un jeu retiré se remet au catalogue depuis l'écran, et sa remise ne le repaie pas.

**Conséquences.** Cette entrée **supplante la dernière phrase des conséquences d'ADR-016** : le parrain n'existe plus seulement par `betclash:game:approve`, l'onglet « Les jeux » du desk en crée aussi. La commande console perd en revanche son rattrapage après lancement, sur lequel le docblock d'`Event::start()` s'appuyait pour déléguer à l'appariement le prérequis « assez de jeux au catalogue » — #99 (« un tour = un jeu ») referme cette fenêtre en supprimant la contrainte de capacité. `uniq_game_game_name` réserve le nom d'un jeu retiré : corriger une faute de frappe passe donc par un autre nom, donc par un autre jeu, donc par une seconde prime au même parrain. Le statut `proposed` reste inatteignable depuis le desk — un seul `flush`, celui de l'approbation.

## ADR-018 — Un tour se joue à un jeu, choisi par le desk ; la capacité par terrain disparaît

> **Supplantée en partie par [ADR-022](#adr-022--un-jeu-donne-le-round-robin-de-ses-joueurs-et-le-joueur-sans-adversaire-affronte-un-joker) sur ses items 2 et 4**, puis **rétablie sur l'item 2 par [ADR-025](#adr-025--un-jeu-donne-un-seul-tour-et-la-rotation-avance-dun-jeu-au-suivant)** : le plafond du samedi redevient « autant de tours que de jeux ». Ce qui reste amendé par ADR-022, c'est l'item 4 — `position` n'est plus nullable par nature. Le reste de l'entrée tient.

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

> **Complétée par [ADR-030](#adr-030--le-verdict-confirmé-tient-le-mur-et-le-greffier-le-relâche)** : un **cinquième** fait pose la vue du mur, la confirmation d'un score, et il pose aussi une accroche que le greffier relâche. Aucun des quatre items de cette entrée n'est supplanté : qui la lit doit seulement compter cinq faits, pas quatre.

> **Supplantée sur une conséquence par [ADR-052](#adr-052--la-remise-des-prix-prend-le-mur-et-le-jeu-élu-attend-son-titre)** : la cérémonie ne reste plus à cliquer, l'ouverture de sa phase la met au mur.

**Contexte.** À la partie de test du 26 septembre 2026, un duel se jouait et le vidéoprojecteur montrait encore le lobby (#97). Depuis MVP-18, la vue du mur ne bouge que si le commissaire la pose depuis l'onglet « Écran » de son desk, et personne n'y a pensé : la salle n'a rien vu du match. Le jour de l'Olympiade, le commissaire a les phases, les tours, la saisie et les litiges sur les bras ; le mur ne peut pas dépendre de ce qu'il pense à cliquer. `doc/07-temps-reel.md` §6 prévoyait bien un suivi automatique, mais sous la forme d'un **mode** qu'on active et qui alterne les vues toutes les N secondes.

**Décision.** Quatre arbitrages.

1. **Piloté par les faits, pas par une horloge.** Quatre moments du programme posent la vue : un tour publié met la grille, le coup d'envoi d'un duel met le duel, la naissance des équipes met les équipes, le coup d'envoi d'un match d'équipe met le match. L'alternance temporisée du §6 reste coupée : elle demande un client qui compte le temps, et rien dans le MVP n'en a besoin. Le changement passe par le chemin du desk — la vue est écrite sur la partie, donc un vidéoprojecteur qui redémarre la retrouve, puis annoncée par `MasterScreenChanged` (doc/01-architecture.md §4.2).
2. **Le choix du commissaire tient jusqu'au fait suivant**, et il n'y a pas d'interrupteur « mur manuel ». Les quatre faits sont rares et c'est lui qui les provoque en saisissant au desk. Un écouteur qui ne change rien ne pousse rien : quinze coups d'envoi dans un tour ne republient pas quinze fois une vue que `OnRoomMoved` rafraîchit déjà sur chaque manche.
3. **Le coup d'envoi d'un duel défait l'épingle.** L'épingle est un choix manuel, posée depuis le même onglet, et elle tient donc jusqu'au fait suivant comme les autres. La garder collante laisserait le mur basculer tout seul, à chaque duel suivant, sur un duel **réglé** épinglé une heure plus tôt : la règle d'élection honore une épingle tant que le duel est projetable, et un duel réglé l'est. Le fait n'est qu'un déclencheur, pas un argument : `MasterDuelFocus` élit le duel projeté, inchangé depuis MVP-18. Conséquence acceptée : si un duel du tour n démarre pendant qu'un duel du tour n+1 tourne, le mur montre celui du tour n+1 — sa clé de tri prend l'état, puis le tour le plus récent, puis l'ordre de passage. ADR-018 permet ce chevauchement « sans garde ni avertissement », et ce fix ne le resserre pas.
4. **Un fait neuf pour la naissance des équipes.** `TeamsComposed` dit deux choses — les équipes posées, ou un joueur affecté — et sert à repeindre le mur. Le prendre pour déclencheur ferait repartir le mur sur les équipes quand le commissaire sort un absent à 15 h, en plein match. Teams lève donc `TeamsFormed` à la seule pose, comme Duels lève `DuelStarted` en plus de `LegRecorded`. Aucune garde de phase n'apparaît : ADR-015 veut que le commissaire puisse corriger le dimanche matin.

**Conséquences.** `doc/07-temps-reel.md` §6 garde son intention et perd son mécanisme ; les docblocks qui affirmaient « le commissaire pose la vue, lui seul » disent maintenant ce que fait le code. Ce qui reste à cliquer : le lobby, le classement entre deux tours, la fenêtre de paris du dimanche entre l'annonce des matchs et la première manche — `TeamMatchAnnounced` serait le cinquième déclencheur —, le scrutin, qui n'a aucune vue de mur, et la cérémonie, que MVP-24 fait piloter titre par titre. **Le code d'entrée disparaît du mur après le premier tour publié** : `doc/05-flow-invitation.md` §7 en fait le seul support du code, §4 laisse `allow_late_join` à `true`, et seule la vue `lobby` le rend. Le commissaire le reprojette, mais le coup d'envoi suivant le lui reprend. Deux remèdes si la répétition générale (#28) montre que ça gêne : un bandeau permanent portant le code dans l'enveloppe du mur, ou l'interrupteur. Enfin l'onglet « Écran » du desk n'est pas abonné à `state` : après une bascule automatique il est en retard d'une vue jusqu'au prochain chargement.

## ADR-021 — La mise en production tient dans le dépôt : un fichier d'environnement pour Compose, une sauvegarde qui est un service, et aucun déploiement par la CI

> **Supplantée sur ses items 1 et 3 par [ADR-048](#adr-048--la-production-est-un-vps-infomaniak-déployé-par-frankendeploy-à-chaque-commit-validé-de-main)** : la production est un VPS Infomaniak déployé par FrankenDeploy, et la CI déploie chaque commit validé de `main`.

**Contexte.** [`doc/09-ci-cd.md`](09-ci-cd.md) §3 décrit un `deploy.yml` qui pousse une image sur un registre, la déploie et sait revenir en arrière ; §4 confie le `pg_dump` de 15 minutes à « cron sur la machine ». [`doc/13-tickets.md`](13-tickets.md) a coupé le premier (« un `Dockerfile`, un VPS, `docker compose up -d` à la main »), et le second suppose un geste que personne ne peut relire : une crontab ne se voit pas dans le dépôt, et rien ne dit si elle tourne encore. Par-dessus, l'hébergeur retenu est une VM Oracle Cloud Always Free (Ampere A1, **arm64**), dont l'issue #26 nomme les deux risques : capacité refusée à la création, et suspension de compte.

**Décision.** Quatre arbitrages.

1. **Le fichier de secrets est lu par Docker Compose, pas par Symfony**, et s'appelle d'après cet usage plutôt que `.env.prod`. `SERVER_NAME` est prise par Caddy au démarrage du conteneur, bien avant que PHP ne boote : aucun mécanisme dotenv de Symfony ne peut la porter, et un `.env.prod.local` serait cuit dans l'image, donc inéditable depuis la machine. Les variables sont déclarées `${… :?}` : Compose refuse de démarrer tant qu'elles sont vides. Conséquence utile : le repli ACME (`SERVER_NAME=:80`) s'obtient en éditant un fichier côté hôte, sans reconstruire l'image.
2. **La sauvegarde est un service de la pile, pas une crontab** — c'est ce qui la rend relisable, versionnée et visible dans `docker compose ps`. Boucle de 15 minutes, dump écrit dans un temporaire et renommé au seul succès (jamais de fichier de 0 octet), erreur sur la sortie d'erreur donc dans `docker logs`, rétention aux 192 derniers fichiers, et `unhealthy` dès que le dump le plus récent a plus de 20 minutes. Les dumps atterrissent dans un répertoire de l'hôte, sous un uid/gid configurable, pour qu'on puisse les emporter sans `sudo` ni Docker — la seule parade à la suspension de compte. **La copie hors machine reste un geste humain** : sa destination et ses identifiants n'existent pas dans le dépôt.
3. **Rien n'est déployé par la CI.** Un workflow séparé construit l'image pour `linux/amd64` et `linux/arm64` quand un fichier d'image bouge, et ne la pousse nulle part : le seul verdict cherché est « l'image se construit », et arm64 est la cible réelle. Le registre, le déploiement et le retour en arrière de `doc/09` §3 restent coupés jusqu'après l'Olympiade.
4. **Le conteneur refuse de servir plutôt que de servir mal.** Avant les migrations et avant le serveur, une vérification compare l'environnement effectif aux valeurs d'exemple du `.env` versionné et sort en code non nul si un secret y est resté, si `APP_ENV` n'est pas `prod`, si les trois clés Mercure divergent ou si les assets n'ont pas été compilés dans l'image. La règle n'est pas une heuristique : chaque clé du `.env` est classée « doit changer » ou « peut rester », et une clé **non classée** fait elle-même échouer la vérification — c'est ce qui rattrape la variable ajoutée six mois plus tard.

**Conséquences.** `doc/09-ci-cd.md` §3 et §4 sont supplantés sur ces quatre points ; le reste du document tient. §3 décrit encore un `vite build` que MVP-01 a remplacé par AssetMapper — c'est le code qui fait foi. Le hub Mercure reste embarqué dans FrankenPHP ([ADR-009](#adr-009--une-seule-machine-frankenphp--mercure-embarqué-postgres-avec-sauvegardes-fréquentes)), donc un **seul** bloc de site dans le Caddyfile : la directive `mercure` est un handler, et deux blocs instancieraient deux hubs disjoints — les téléphones s'abonneraient à l'un, PHP publierait dans l'autre, et aucun message n'arriverait jamais, sans la moindre erreur. Ce qu'aucun test ne couvre et qui se constate à la répétition générale (#28) : que l'image **tourne** sur la VM, et que le hub embarqué délivre pour de vrai. Enfin la restauration recrée la base plutôt que de restaurer par-dessus : le trigger append-only du livre de comptes refuse `TRUNCATE`, donc `pg_restore --clean` ou `--data-only` sur une base peuplée est un piège.

---

## ADR-022 — Un jeu donne le round-robin de ses joueurs, et le joueur sans adversaire affronte un joker

> **Supplantée sur ses items 1, 4 et 5 par [ADR-025](#adr-025--un-jeu-donne-un-seul-tour-et-la-rotation-avance-dun-jeu-au-suivant)** : un jeu ne donne plus qu'un tour, le desk choisit un jeu à chaque tour, et l'unique `(event_id, game_id)` est rétabli. Ses items **2** (l'ordre du cercle est l'ordre d'arrivée) et **3** (le joker) tiennent entiers, et avec eux tout ce que ses conséquences disent du joker — sauf la promesse « exactement un joker par joueur et par jeu », que le catalogue périme quand il dépasse le cercle.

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

## ADR-025 — Un jeu donne un seul tour, et la rotation avance d'un jeu au suivant

**Contexte.** ADR-022 (#123) a lu la règle à l'envers. L'organisateur l'a reformulée le 28 septembre 2026 (#133) : sur un jeu, chaque joueur joue **un seul duel**, donc un jeu donne **un seul tour** ; d'un jeu au suivant, on préfère donner à chacun un adversaire qu'il n'a pas encore rencontré — une préférence, pas une interdiction — et cet adversaire se choisit par rotation, jamais par niveau. Le code livré par #123 faisait tout autre chose : à 24 joueurs et 8 jeux, 23 tours par jeu, donc 184 tours sur un samedi qui en tient huit.

**Décision.** Cinq arbitrages.

1. **Un jeu, un tour.** Le tour publié consomme son jeu, et le suivant se joue sur une autre épreuve que le desk choisit parmi celles qu'aucun tour ne porte. Le régime de continuation disparaît, avec les deux classes qui n'existaient que pour lui (`RoundRobinProgramme`, `RoundRobinStep`), le refus « le round-robin de ce jeu n'est pas terminé », et l'affichage « tour 2 sur 3 » du desk et de l'aperçu. `UnplayedGames` redevient la **seule** autorité sur le jeu d'un tour : `GenerateRound` le choisit par elle, et `PublishRound` relit par elle l'aperçu qui a vieilli en session. Le nombre de tours du samedi redevient celui des jeux de duel au catalogue, comme ADR-018 le posait.
2. **Le cran de la rotation se compte sur la partie, et le cercle boucle.** Le rang du tour est le nombre de tours déjà publiés, tous jeux et tous statuts confondus — un tour vidé par une clôture de phase a consommé son jeu et fait tourner le cercle comme les autres. Le catalogue peut dépasser le cercle (à quatre joueurs il compte trois tours pour huit jeux) : la rotation **boucle** alors, la revanche étant permise par la règle. Le modulo vit dans `PlayerRoundRobin::round()`, seul endroit qui connaisse la longueur du cercle, et la propriété « un rang au-delà du round-robin est refusé » meurt avec la règle qui la portait. Restent refusés, lisiblement : un rang négatif, un effectif de moins de deux joueurs — c'est cette garde qui évite le modulo par zéro — et un effectif qui nomme deux fois le même joueur.
3. **Ce qui se répète se déclare, et l'échelle passe à deux crans.** Les adversaires déjà rencontrés se comptent désormais sur toute la partie, et non plus sur un seul jeu : une paire qui revient — par le bouclage, ou parce qu'un forfait a changé la taille du cercle — porte `rematch`, et l'aperçu la dit. Un second cran s'ajoute, `repeated_joker` : le cercle ne donne un joker à chacun qu'une fois par tour de cercle, et un catalogue plus long le fait reprendre à quelqu'un. Les deux relaxations naissent de la même cause, et l'invariant d'ADR-018 item 3 vaut pour l'une comme pour l'autre — jamais en silence. Aucune migration : `duel_duel.relaxations` est un JSON de chaînes, ce que le docblock de `Relaxation` avait prévu exactement pour ce jour-là. Conséquence assumée sur une petite partie : à quatre joueurs et huit jeux, les cinq derniers tours portent tous leur avertissement — c'est la description exacte de ce qui se joue, et à l'Olympiade le cercle compte 23 tours pour 8 jeux, donc il ne boucle jamais.
4. **L'unique `(event_id, game_id)` est rétabli**, dans le mapping de `Round` et par migration. Il reste un **filet de course** : la règle se lit dans `UnplayedGames`, qui la refuse au commissaire avec ses mots, et c'est elle que les tests fonctionnels tiennent. La migration **s'arrête** si la base porte encore un jeu à deux tours, hérité de #123 — la doctrine que le `down()` de `Version20260927170000` a posée en retirant cet index : « mieux vaut que l'index refuse de se créer qu'un humain découvre la perte plus tard ». Elle ne nettoie pas d'elle-même : supprimer une partie cascade jusqu'à `bet_ledger_entry`, dont le trigger refuse tout `DELETE` (ADR-003), et supprimer les seuls tours en trop laisserait des `bet_market` pointant un `subject_id` disparu, la table n'ayant pas de clé étrangère vers le duel. Le geste qui débloque est un `DELETE` de console, et le message de la migration le nomme.
5. **Le catalogue annonce la vérité avant le lancement.** `Games\Service\CatalogueReading` recopiait l'arithmétique du round-robin pour l'afficher dans la section « Les jeux » — la frontière inter-module interdisant d'importer le domaine de Duels (doc/01 §3.4). Cette copie disparaît avec son objet : le total du samedi est le nombre de jeux de duel. Le test qui opposait la copie à son original disparaît avec elle. `betclash:simulate` suit : elle imprime la **journée** — un tour par jeu, le cran qui avance, les jokers, et les revanches que le bouclage produit — au lieu du round-robin d'un jeu.

**Conséquences.** Cette entrée **supplante ADR-022 sur ses items 1, 4 et 5**, et laisse entiers ses items 2 (l'ordre du cercle est l'ordre d'arrivée, sans seed ni classement) et 3 (le joker, duel à camp B nul dans un état terminal). Elle **rétablit ADR-018 sur son item 2**, l'item 4 restant amendé par ADR-022. Ce qu'ADR-018 gardait, elle le garde : le jeu appartient au tour, le desk le choisit, le duel en porte une copie, un tour publié consomme son jeu définitivement, et le chevauchement de deux tours reste permis sans garde ni avertissement.

Trois conséquences que le porteur du projet doit voir. **Le samedi n'a plus aucune marge** : huit jeux valent exactement huit tours, un tour vidé par une clôture de phase ou par un forfait coûte un jeu, et le catalogue étant figé au lancement (ADR-017), rien ne le rend — `cancel_replay` reste ce qu'ADR-018 en dit, une intention annoncée à la salle. **Les jokers ne se répartissent plus également** : la promesse « exactement un joker par joueur » d'ADR-022 valait pour un round-robin déroulé jusqu'au bout, et le samedi ne le déroule plus. À effectif impair N et G jeux, la charge n'est égale que si G est un multiple de N ; si `G < N`, `N − G` joueurs ne tiennent aucun joker et jouent donc un duel **compté** de plus, et le classement est une somme de points. Chiffré : à 23 joueurs et 8 jeux, 8 joueurs jouent 7 duels comptés, les 15 autres en jouent 8. Équilibrer demanderait de choisir qui saute son tour de joker, critère que personne n'a tranché — et #135 rouvre le joker de toute façon. Enfin, **une base qui porte des tours de #123 ne prendra pas l'unique tant qu'un humain ne l'aura pas nettoyée**, et la migration s'arrête plutôt que de laisser mapping et base diverger en silence.

---

## ADR-026 — Un duel se gagne en 3 manches ; un barème qui ne couvre pas son format refuse de compiler

> **Supplantée sur son item 4 par [ADR-029](#adr-029--le-dimanche-se-tient-comme-le-samedi--un-jeu-déquipe-un-tour-choisi-au-desk)** : un match d'équipe se gagne lui aussi en 3 manches, avec le barème des duels. Le reste de l'entrée tient, et la validation par section de l'item 3 en particulier.

**Contexte.** Un duel se gagnait en 2 manches, donc en 3 au plus. L'organisateur l'a tranché le 28 septembre 2026 (#134) : un duel se gagne en **3 manches**, il se joue en 5 au plus, et les seuls scores possibles sont 3–0, 3–1 et 3–2. Le réglage `duels.legs_to_win` portait déjà le format, mais le barème ne connaissait que quatre scores, et `DuelsConfig::pointsFor()` rend `0` pour un score qu'il ne trouve pas, **sans rien dire à personne**. Changer le format sans le barème donnait donc un samedi entier à zéro point : le greffier aurait lu « Alice gagne 3–1 · +0 pt », le classement serait resté plat, et rien n'aurait crié.

**Décision.** Quatre arbitrages.

1. **Le format et le barème.** `duels.legs_to_win` passe à 3, et le barème prend ses six lignes : 3–0 → 4/0, 3–1 → 3/1, 3–2 → 3/1. C'est la proposition de l'issue, retenue pour **continuité avec le barème publié** — somme constante de 4 points par duel, prime au vainqueur qui gagne sec, un point de consolation dès qu'on prend une manche. La variante 5/4/3 a été écartée : elle est elle aussi à somme constante (5), donc l'argument de somme ne départageait pas ; ce qui tranche est que la décision de l'organisateur porte sur le **nombre de manches**, pas sur ce que vaut un duel, et la repenser aurait revalorisé tous les duels sans qu'on l'ait demandé.
2. **3–1 et 3–2 valent pareil aux points, et c'est assumé.** Ils ne sont pas confondus : ils se séparent au classement par la **différence de manches**, troisième cran du départage (`doc/08-appariement-suisse.md` §6 ; `IndividualRanking` trie sur `points, buchholz, legsDiff`). Un 3–1 laisse +2, un 3–2 laisse +1. S'il fallait les départager **aux points**, c'est la variante 5/4/3 qu'il faudrait, pas un cran de départage de plus.
3. **La cohérence du barème se valide à la compilation du conteneur, et par nœud.** Un barème doit couvrir **exactement** les `2 × legs_to_win` scores que son propre format rend possibles : pour `L`, les clés `L-0 … L-(L-1)` et `0-L … (L-1)-L`. Ni clé manquante, ni clé étrangère. On préfère casser le cache du conteneur au déploiement qu'une journée de classement. La validation compare `duels.points` à `duels.legs_to_win` et `teams.points` à `teams.legs_to_win`, **chacun contre son propre nœud** — c'est ce qui laisse les deux journées porter des formats différents sans se gêner. Les valeurs par défaut de la configuration suivent chacune leur nœud, sans quoi une édition minimale se ferait refuser alors qu'elle ne demande rien.
4. **Les matchs d'équipe du dimanche ne bougent pas.** Ils restent à 2 manches gagnantes, avec leur barème à quatre lignes : la décision du 28 septembre ne parle que des duels, et les passer à 3 aurait inventé une règle. Aucune ADR antérieure n'énonçait le barème du dimanche ; ce qui l'énonçait, et que cette entrée **supplante**, sont les docblocks de `TeamsConfig` et de `Configuration` et le commentaire de `config/betclash.yaml`, selon lesquels il « vaut par défaut celui des duels, qui partagent le même nombre de manches gagnantes ». Les deux formats ont divergé : le barème du dimanche est le sien, pour de bon, et les trois commentaires sont corrigés avec.

**Conséquences.** Aucun évènement de domaine ne change : `DuelSettled` portait déjà le score en manches et les points, et ses consommateurs lisent des nombres, pas un format. **Aucune migration, aucun topic Mercure, aucune contrainte** — le format vit dans une colonne qui existe, `duel_duel.legs_to_win`, que la publication du tour remplit depuis la configuration. Les écrans suivent d'eux-mêmes, aucun ne portant de « 2 » codé en dur : le gabarit du joueur annonce « Premier à {{ duel.legsToWin }} manches gagnantes », et la saisie du greffier lit le format sur le duel pour savoir quelle manche est décisive (`Duel::isDeciding()`). Le mur, lui, ne lit aucun format — il imprime le score brut, `scoreA – scoreB` —, et c'est précisément ce qui le rend indifférent au nombre de manches.

Un écart **préexistant**, que cette décision rend observable pour la première fois et qu'elle ne corrige pas : le format est **figé sur le duel** à l'annonce, mais le barème est **relu dans la configuration vivante** au règlement. Tant que les deux barèmes coïncidaient, rien ne se voyait ; désormais, un duel annoncé sous un format et réglé sous un autre cherche une clé qui n'existe plus et rend 0 point, en silence. La validation de l'item 3 **ne couvre pas ce cas** — elle compare le barème au `legs_to_win` de la configuration, pas à celui, figé, d'un duel déjà publié. Deux réponses ont été écartées : un `throw` dans `pointsFor()`, qui ferait planter la saisie du greffier en pleine journée sans aucune sortie pour le commissaire — un point faux se corrige, un desk bloqué non ; et une colonne « barème » sur le duel, soit une migration et une entité pour un cas qu'une règle d'exploitation suffit à écarter. **La règle d'exploitation, donc : on change le format entre deux tours, jamais pendant.** Un tour se clôt quand tous ses duels sont réglés ou annulés (`doc/03-flow-partie.md` §4), et c'est la fenêtre où le changement est sûr ; pour l'Olympiade, le déploiement précède le lancement et la question ne se pose pas.

Trois conséquences que le porteur du projet doit voir. **Le samedi s'allonge** : un duel passe de 2–3 manches à 3–5, et avec un tour par jeu (ADR-025) et les duels d'un tour qui s'enchaînent sur un seul terrain, la capacité de la journée baisse d'environ un tiers à la moitié dans le pire cas. Le code ne porte aucun horaire — `doc/03` §4 arrête la phase au catalogue épuisé ou à la clôture du commissaire — donc **rien ne casse** ; simplement, moins de jeux se joueront, et le levier est le catalogue ou la durée d'une manche, pas ce ticket. **Le départage porte plus de poids qu'avant** : le barème retenu paie 3–1 et 3–2 à égalité là où l'ancien tranchait aux points (4 contre 3), or ADR-025 acte qu'à 23 joueurs et 8 jeux la charge des duels comptés est déjà inégale (8 joueurs en jouent 7, 15 en jouent 8) ; si le samedi ne tient que 4 ou 5 tours, le Buchholz se calcule sur moins de duels et devient plus bruité. **Deux artboards `design/*.dc.html` portent des libellés devenus impossibles** — « Gagné 2 – 0 · 4 pts » et « Points de duel (2–1) · +3 pts », tous deux des écrans de **duel**. Le « Confirmer · Équipe Alice 2 – 0 » de `design/Desk.dc.html` n'en fait pas partie : c'est la confirmation d'un **match d'équipe**, et le dimanche restant à 2 manches gagnantes, ce libellé reste exact. Ils n'ont pas été édités à la main, `doc/15-maquettes.md` posant que l'amont est le projet Claude Design et la voie un ré-export ; ce ré-export reste à déclencher, et `design/README.md` demandant qu'on reprenne fidèlement les libellés d'un artboard, le prochain agent y recopierait des scores qui n'existent plus.

Enfin, `doc/03-flow-partie.md` §8 et `doc/08-appariement-suisse.md` §6 énoncent le départage différemment — « points, puis Buchholz, puis manches » contre « points → Buchholz → différence de manches → confrontation directe » —, et `IndividualRanking` n'implémente pas la confrontation directe. Le code et `doc/08`, document du sujet, font foi ici ; la divergence de `doc/03` sur ce point n'est pas une coquille de barème et n'a pas été réécrite.

---

## ADR-027 — Le duel joker est un duel : deux joueurs, un marché, un vainqueur

**Contexte.** À effectif impair, un joueur par tour se retrouvait sans adversaire. ADR-022 §3 lui donnait un **duel joker** : un duel à un seul camp, né dans l'état terminal `joker`, qui ne comptait pour rien — ni manche, ni score, ni vainqueur, ni marché, et le mur ne le projetait pas. L'organisateur l'a tranché le 28 septembre 2026 (#135) : on doit pouvoir **parier sur un duel avec joker comme sur un duel normal**, le marché ayant deux camps, le joueur et le joker. Il a tranché du même geste qui tient le joker : un joueur de la partie, que l'**application** nomme, par un roulement — personne ne le choisit à la main.

**Décision.** Sept arbitrages.

1. **Le duel joker a deux joueurs, et une marque dit lequel tient le joker.** `duel_duel.joker_side` s'ajoute, nullable, valant `a` ou `b` — nul pour un duel ordinaire. C'est cette marque, et **elle seule**, qui décide de qui marque des points ; ni l'état, ni l'absence de camp B. Les deux participants sont désormais obligatoires : `Duel::announce()` n'accepte plus qu'on annonce un duel à un camp. Le camp B nul reste toléré par le schéma, pour les lignes d'hier et pour elles seules.
2. **L'état `joker` disparaît de la machine à états.** Le cycle devient celui de tout duel : `announced → running → settled`, plus `cancelled`. Un duel joker se saisit, se règle, s'annule et retient la clôture de son tour comme un autre. Les lignes déjà en base passent `cancelled` avec un motif qui les nomme : elles ne peuvent pas devenir des duels à deux camps — leur camp B est nul, personne n'a jamais tenu ce joker-là — et les laisser telles quelles ferait échouer l'hydratation dès que la valeur quitte l'énumération.
3. **La nomination est dans le domaine pur, le hasard derrière un seam.** `PlayerRoundRobin::round()` déroule le cercle comme avant ; la place vide n'est plus rendue telle quelle, `JokerAppointment` la comble par quatre critères, dans l'ordre : le joueur seul est exclu ; celui qui a tenu le joker le moins souvent ; à égalité, un joueur que le joueur seul n'a pas encore affronté ; à égalité encore, le tirage au sort. Le quatrième passe par l'interface `Duels\Domain\JokerDraw`, que `Duels\Service\RandomJokerDraw` réalise avec l'aléa ; **sans tirage fourni, le domaine prend le premier candidat**, ce qui garde la simulation et les tests reproductibles. Le reste de l'appariement reste déterministe : à effectif et ordre d'arrivée égaux, seul le nom du joker peut changer d'une génération à l'autre. L'ordre d'arrivée a été écarté comme départage : à 23 joueurs et 8 jeux, il donnerait les huit jokers du samedi aux huit premiers entrés dans la salle.
4. **Les points sont remis à zéro par le duel, pas par l'appelant.** Le barème se calcule des deux côtés comme avant ; c'est `Duel::settle()` qui annule les points du camp qui tient le joker. La règle est structurelle, sur l'entité : « le joker ne compte pour rien » est un invariant du duel, pas une consigne au greffier.
5. **Le Buchholz : le joker y entre, le joueur seul n'entre pas dans le sien.** C'est un **écart assumé à la proposition de #135**, qui suggérait de l'en écarter. Motif : le duel joker compte pour le joueur seul, qui joue donc huit duels comptés comme tout le monde ; l'écarter du Buchholz lui ferait sommer sept adversaires quand les autres en somment huit, et le Buchholz est le **premier** départage après les points. Symétriquement, celui qui tient le joker n'en tire ni point, ni victoire, ni défaite, ni manche, et ne rencontre personne à ce titre. `doc/02` §4 disait l'inverse d'un joker qui n'était pas un joueur ; cette entrée le réécrit.
6. **Les jetons suivent les points.** Le verdict qui part vers Betting nomme le camp joker, et le gain de terrain n'est pas versé quand le vainqueur tient le joker — « ni point, ni jeton ». Le marché, lui, se règle : la salle a parié, elle est payée. Aucune ligne n'étant écrite, il n'y en a aucune à reprendre si le duel est annulé après coup, et le livre reste append-only sans écriture à corriger (ADR-003). Pour le joueur d'en face, le duel compte comme un autre, jetons de victoire compris — l'issue laissait le point « à confirmer », et c'est la lecture retenue, ses points et ses jetons ne se séparant nulle part ailleurs.
7. **Le marché a deux camps, et Betting libelle le sien.** La publication annonce **tous** les duels du tour, joker compris ; l'annonce porte le camp joker, et Betting libelle ce camp « Pseudo (joker) ». Betting ne va toujours rien lire chez Duels. La garde « on ne parie pas sur son duel » couvre le porteur du joker **sans ligne nouvelle** : son identifiant est celui d'un camp du marché, et c'est déjà ce que la garde regarde.

**Conséquences.** Cette entrée **supplante ADR-022 sur son item 3** — le joker, duel à camp B nul dans un état terminal — qu'ADR-025 avait explicitement laissé entier. Elle **amende ADR-025 sur « chacun un seul duel »**, pour le seul porteur du joker : il en joue deux ce tour-là, le sien et celui qu'il tient, et seul le sien compte pour lui. L'exception est nommée plutôt que la règle abandonnée — le cercle continue de donner un duel à chacun ; c'est la place vide, et elle seule, qui appelle un deuxième joueur. Sans cette exception, il n'y a pas de joker possible : le duel joker a besoin d'un second joueur, et tous jouent déjà.

Elle **corrige au passage l'inégalité qu'ADR-025 assumait** : « à 23 joueurs et 8 jeux, 8 joueurs jouent 7 duels comptés, les 15 autres en jouent 8 ». Le duel joker comptant désormais pour le joueur seul, tout le monde joue huit duels comptés, et le classement redevient une somme comparable.

`DuelAnnounced` et `DuelSettled` gagnent le camp joker ; `DuelStarted`, `LegRecorded` et `DuelCancelled` ne changent pas de forme. **Les topics Mercure ne changent pas** : la carte du duel est poussée aux deux participants, ce qui vaut maintenant aussi pour un joker. Migration : la colonne s'ajoute nullable et sans contrainte en base, et les lignes `joker` passent `cancelled` sur un motif qui les nomme — le retour arrière les rend à `joker` sur ce **même motif**, et non sur l'état, une partie ayant pu annuler d'autres duels pour de vraies raisons.

Le **compte des jokers tenus change de sujet** : il désignait le joueur seul, il désigne maintenant celui qui tient. La relaxation `repeated_joker` suit le même sujet. Et **un duel joker est une rencontre** : il entre dans les adversaires déjà vus, donc une paire que le cercle ramènera plus tard portera sa relaxation `rematch`. Une seule histoire, et elle dit vrai — à effectif impair, un tour porte désormais `⌈N/2⌉` duels et non `⌊N/2⌋`, et les revanches arrivent un peu plus tôt qu'avant.

Trois conséquences que le porteur du projet doit voir. **La promesse « personne ne tient le joker deux fois tant que tous les autres ne l'ont pas tenu » ne tient pas absolument à petit effectif impair** : le premier critère exclut le joueur seul, qui peut être le seul candidat au compte minimal. À trois joueurs, la reprise arrive dès le troisième tour. Elle est alors **déclarée** par `repeated_joker`, jamais silencieuse ; à 23 joueurs et 8 jeux, le cas ne se présente jamais. **Le joker joue sans enjeu et peut lever le pied**, ce qui avantage le joueur d'en face et fausse les paris : la pénalité pour match arrangé du commissaire (`fixed_match_penalty`, MVP-26) existe déjà et s'applique ici sans ligne nouvelle. Enfin, **l'ordre de passage des deux duels du porteur n'est pas contraint** : #135 notait qu'ils ne devraient pas se suivre, mais le passage n'est pas opposable (`doc/08` §4), le greffier saisit dans l'ordre qu'il veut, et poser la contrainte demanderait de décider ce qu'on fait quand elle ne peut pas être tenue. À rouvrir en ticket si la salle bute dessus le jour J.

---

## ADR-028 — On règle la taille d'une équipe, pas leur nombre ; le minimum se tient à la formation

> **Supplantée sur l'annonce de son item 3 par [ADR-029](#adr-029--le-dimanche-se-tient-comme-le-samedi--un-jeu-déquipe-un-tour-choisi-au-desk)** : la section annonce les matchs d'un tour du dimanche, et le repos, au lieu des N(N−1)/2 matchs d'un round robin. Le reste de l'entrée tient.

**Contexte.** `teams.count` fixait **quatre équipes**, quel que soit le monde présent : à vingt-quatre joueurs des équipes de six, à cinq une équipe à deux et trois à un seul joueur — ce que le `README` avertissait déjà pour la répétition générale. Rien ne vérifiait qu'il y avait assez de monde, et l'écran proposait ses quatre cases de capitaine même à trois joueurs dans la salle. L'organisateur l'a tranché le 28 septembre 2026 (#137) : on choisit **combien de joueurs par équipe**, une équipe compte au moins deux joueurs, et sous cinq joueurs la phase du dimanche ne se joue pas.

**Décision.** Cinq arbitrages.

1. **La clé est renommée, pas doublée.** `teams.count` devient `teams.size`, le nombre de joueurs par équipe. Deux réglages du même objet finissent par se contredire un samedi après-midi — c'est la raison de l'item 2 d'[ADR-018](#adr-018--un-tour-se-joue-à-un-jeu-choisi-par-le-desk--la-capacité-par-terrain-disparaît), et elle vaut ici. Le fichier ne donne plus que la valeur **proposée** au commissaire.
2. **La dérivation vit en domaine pur**, dans `Teams\Domain\TeamFormation`. Pour `P` joueurs et une taille `S` : `T = min(max(⌈P/S⌉, 2), ⌊P/2⌋)`, et rien sous cinq joueurs — **quatre depuis le 1er octobre 2026 (#233)** : quatre joueurs font deux équipes de deux. Le premier terme est la règle de l'organisateur, le second son minimum de deux joueurs par équipe — c'est lui qui interdit à cinq joueurs en équipes de deux de donner trois équipes dont une à un seul. La taille proposable est bornée par ⌈P/2⌉, au-delà de laquelle il ne resterait qu'une équipe, qui n'affronterait personne.
3. **Le choix ne se range nulle part.** C'est un paramètre de la section Les équipes (`?size=n`), que le formulaire de pose renvoie tel quel ; aucune table, aucune migration. Une fois les équipes posées, il n'a plus d'objet — ce sont les équipes qui existent. La section annonce, **avant** la pose, combien d'équipes et combien de matchs du dimanche la taille produira : le commissaire lit le coût de son choix, et c'est le seul garde-fou — aucun plafond n'interdit douze équipes et soixante-six matchs à vingt-quatre joueurs en équipes de deux.
4. **La pose valide des invariants, pas la taille.** `ComposeTeams::create()` refuse sous le seuil de joueurs, sous deux capitaines, et au-delà de ⌊P/2⌋ capitaines. Il ne re-dérive pas la taille au moment de l'envoi : l'effectif bouge entre l'écran et le bouton — un forfait saisi pendant que la salle discute —, et re-dériver ferait changer l'exigence sous les doigts du commissaire. Un refus rend la page garnie de ses capitaines, comme le refus de jeton périmé.
5. **Le minimum de deux ne se refuse pas à l'affectation.** #137 le demandait « à la formation comme à l'affectation » ; appliqué à chaque geste, ce refus interdirait « en fait, Malo est chez Zoé » dès que l'équipe de départ n'a que deux joueurs, et interdirait de sortir celui qui ne s'est pas réveillé — les deux gestes pour lesquels [ADR-015](#adr-015--le-draft-se-tient-à-voix-haute--le-commissaire-saisit-les-équipes-au-desk) existe, la formation posant elle-même des équipes d'**un** membre, leur capitaine. Le minimum se tient donc là où il est tenable, à la formation, et se **signale** ensuite : la section Les effectifs marque chaque équipe qui n'a pas ses deux joueurs.

**Conséquences.** Cette entrée **complète ADR-015** et le supplante sur un seul point : « former les `teams.count` équipes d'un coup » devient « former les équipes que la taille choisie dérive ». Tout le reste d'ADR-015 tient — draft à voix haute, saisie au desk, pose non rejouable, aucune garde de phase, et un joueur qu'aucune équipe ne prend reste possible. `doc/03-flow-partie.md` §5 garde son `N = config.teams.count` : il décrit le draft en direct qu'ADR-015 a coupé, et il est périmé depuis MVP-20.

Le dimanche ne change pas de mécanique : `RoundRobin` est générique depuis MVP-21, le barème `teams.points` et `rewards.team_match_won` ne bougent pas. **L'asymétrie des primes est assumée** : une équipe de deux qui gagne injecte vingt jetons, une de quatre en injecte quarante, et rien ne se reprend (le livre est append-only, [ADR-003](#adr-003--ledger-append-only-pas-de-champ-balance)). Elle ne touche ni le Meilleur parieur ni le `rank_sum` — [ADR-023](#adr-023--lannulation-après-règlement-nomme-ses-reprises-et-la-pénalité-vit-chez-admin) arrête le net des paris aux cinq natures de pari, primes exclues — mais elle touche la cagnotte, donc le plafond de mise ([ADR-005](#adr-005--le-plafond-de-mise-sapplique-à-la-somme-des-mises-actives-sur-un-marché-sur-un-solde-de-référence-figé)).

Deux choses que le porteur du projet doit voir. **Le seuil est pris à la lettre de la décision** — cinq joueurs —, or la répétition générale se tient « à la main avec 5 téléphones » (#28) : elle est exactement sur l'arête, et à quatre personnes présentes le dimanche ne se répète plus. **Et à cinq joueurs, le dimanche n'a presque pas de public** : deux équipes de deux laissent une seule personne hors des camps, donc un seul parieur éligible sur l'unique match. Le `README` porte la réserve ; il faut huit téléphones pour répéter un vrai dimanche.

---

## ADR-029 — Le dimanche se tient comme le samedi : un jeu d'équipe, un tour, choisi au desk

> **Supplantée sur la justification de son item 2 par [ADR-031](#adr-031--un-jeu-est-1v1-ou-équipe-et-le-desk-parle-de-deux-parties)** : un jeu n'a plus qu'un format, et les jeux « Les deux » ont été convertis. Le reste de l'entrée tient.

> **Supplantée en partie par [ADR-057](#adr-057--chaque-jeu-choisit-son-mode-de-score-et-sil-ouvre-des-paris)** : un match d'équipe se joue au format de son jeu (manches gagnantes, points ou dernier survivant), et un jeu sans paris n'ouvre aucun marché. Pour un jeu en manches gagnantes avec paris, l'entrée tient.

**Contexte.** Depuis MVP-21, activer la phase des matchs d'équipe posait d'un coup tout un round robin, 6 matchs pour 4 équipes, et tirait le jeu de chaque match dans le catalogue d'équipe à tour de rôle. Le desk ne choisissait ni le jeu ni le moment, ne relisait rien avant l'ouverture des marchés, et un jeu se retrouvait éparpillé sur quelques matchs au lieu de faire jouer tout le monde. Un match se gagnait en 2 manches, quand les duels sont passés à 3 avec #134. L'organisateur l'a tranché le 29 septembre 2026 (#148) : le dimanche se tient comme le samedi. Le desk génère les tours, un jeu donne un seul tour où chaque équipe joue une fois, et un match se joue au format d'un duel.

**Décision.** Six arbitrages.

1. **Un tour d'équipes est un objet de Teams.** `team_round` a la forme de `duel_round` : une phase, un numéro, un jeu, et deux uniques, `(phase_id, number)` et `(event_id, game_id)`. `team_match` gagne `round_id`, nullable pour les matchs du round robin d'avant, et `relaxations`, la liste de ce que la rotation a relâché. Le desk compose un aperçu (`GenerateTeamRound`), le commissaire le relit, puis le publie (`PublishTeamRound`), qui écrit le tour et ses matchs dans une transaction et annonce chacun par `TeamMatchAnnounced`. Les marchés d'un tour s'ouvrent ensemble et se ferment un par un au coup d'envoi. `number` reste l'ordre de passage sur la phase, continu d'un tour au suivant : `TeamMatchFocus` n'a pas bougé.
2. **Un jeu est consommé par format.** Le samedi consomme dans `duel_round`, le dimanche dans `team_round`, et aucune colonne ne s'ajoute pour le dire. Un jeu « les deux » joué en duel le samedi reste jouable en équipe le dimanche. C'est aussi la seule lecture qui laisse un dimanche au catalogue de l'Olympiade, qui compte six jeux « les deux » et aucun jeu « équipe ». `UnplayedTeamGames` est la seule autorité sur le jeu d'un tour d'équipes, comme `UnplayedGames` l'est le samedi.
3. **La rotation est celle du cercle, et elle boucle.** `Teams\Domain\RoundRobin::round()` rend le tour d'un rang, le rang valant le nombre de tours d'équipes déjà publiés, dans l'ordre des rangs d'équipe. Le cercle boucle au-delà de sa longueur, et une paire qui revient porte `rematch`, en base et dans l'aperçu (ADR-018 item 3). Un match annulé n'est pas une rencontre.
4. **À nombre impair, une équipe se repose, et le repos tourne.** Le match de l'équipe fantôme est omis, comme `RoundRobin` le faisait déjà. L'aperçu nomme l'équipe au repos. Il n'y a pas d'équipe joker : le joker du samedi est un joueur qui joue deux fois, et une équipe joker demanderait de dire qui la compose.
5. **La phase doit être active, pour générer comme pour publier.** C'est la garde qu'avait `GenerateTeamMatches`, et sa raison tient : les équipes se saisissent le samedi soir, et publier sur une phase au programme laisserait les guichets ouverts toute la nuit. C'est plus strict que `PublishRound`, qui accepte une phase `pending`. Une phase close ne reçoit plus de tour.
6. **Le catalogue s'ouvre le dimanche, pour les jeux d'équipe seulement.** Un jeu au format « équipe » s'ajoute, se retire et se remet quand la phase des matchs d'équipe est active et qu'aucun tour d'équipes n'est publié. Un jeu « duel » ou « les deux » reste figé depuis le lancement : il entre au catalogue des duels et à la portée du scrutin du samedi. Le parrain d'un jeu ajouté le dimanche touche sa prime comme un autre. La règle vit dans `Games\Service\CatalogueWindow`, que `AddGame`, `ApproveGame` et `RetireGame` posent tous les trois, et Games apprend qu'un tour d'équipes est publié par `Teams\Contract\TeamRoundReaderInterface`. La commande `betclash:game:approve` garde sa règle d'avant, plus stricte : ce geste passe par le desk.

**Conséquences.** Cette entrée **supplante, pour les seuls jeux d'équipe, les items 1 et 2 d'ADR-017** : le gel au lancement, et la garde des trois services avec son argument de la prime versée dans une économie lancée. Elle **supplante l'item 4 d'ADR-026** : `teams.legs_to_win` passe à 3 et `teams.points` prend les six lignes du barème des duels, 3–0 → 4, 3–1 → 3, 3–2 → 3, 2–3 → 1, 1–3 → 1, 0–3 → 0. Chaque barème se valide toujours contre sa propre section. Elle **supplante l'item 3 d'ADR-028** sur ce que la section Les équipes annonce : « T équipes, donc ⌊T/2⌋ matchs par tour du dimanche », et le repos quand T est impair. Le nombre de tours vient du catalogue d'équipe, il ne dépend plus de la taille. Elle met fin au round robin posé à l'activation de la phase (MVP-21) : `GenerateTeamMatches` et le bouton de rattrapage « Générer les matchs » disparaissent, et la section Les tours montre les tours d'équipes dès que la phase du dimanche a commencé. Le menu du desk garde ses neuf sections.

Quatre conséquences que le porteur du projet doit voir. **Le repos rétablit le dimanche l'écart qu'ADR-027 a supprimé le samedi** : à nombre impair d'équipes, celle qui se repose perd une occasion de points et de `team_match_won`, et le classement reste une somme. L'égalité ne tient que si le nombre de jeux joués est un multiple du nombre d'équipes ; à l'Olympiade, 21 à 24 joueurs en équipes de 4 donnent 6 équipes, donc aucun repos. **Une partie dont le dimanche est déjà posé perd ses points d'équipe au déploiement** : ses matchs restent jouables à leur `legs_to_win` copié, mais le classement relit le barème dans la configuration vivante, qui ne connaît plus « 2-0 » ni « 2-1 ». C'est l'écart qu'ADR-026 décrit pour les duels, et la même règle d'exploitation le ferme : on change le format avant le lancement. **Le téléphone et le mur ne connaissent qu'un match du moment** : un tour d'équipes ouvre plusieurs marchés, et seul celui du match élu a un lien. **Le mur ne bouge pas à la publication d'un tour d'équipes** : ADR-020 range la fenêtre de paris du dimanche dans ce qui reste à cliquer, et le coup d'envoi du premier match met toujours la vue « match ».

---

## ADR-030 — Le verdict confirmé tient le mur, et le greffier le relâche

**Contexte.** Au retour de test du 29 septembre 2026 (#146), le greffier confirme le score d'un match au desk, annonce le vainqueur à la salle — et le vidéoprojecteur montre déjà le match suivant. `MasterDuelFocus` et `TeamMatchFocus` classent par état, en cours d'abord, puis annoncé, puis réglé : un duel qu'on vient de régler perd la place au profit du duel annoncé suivant, à la seconde où il la mériterait. Le verdict ne prend le mur que lorsqu'il ne reste plus rien à jouer, donc en fin de tour, quand plus personne ne le regarde. Au desk, « Duel suivant » et « Match suivant » sont des liens vers la liste : ils ne commandent rien. [ADR-020](#adr-020--le-mur-suit-la-partie-piloté-par-les-faits--le-choix-du-commissaire-tient-jusquau-fait-suivant) a donné quatre faits au mur ; il lui en manquait un.

**Décision.** Cinq arbitrages.

1. **La confirmation d'un score est le cinquième fait**, et il pose la vue **et** l'accroche en une écriture. Poser la seule vue ne servirait à rien : c'est la règle d'élection qu'il faut court-circuiter, pas l'onglet. Le mur reste sur le verdict jusqu'à « Duel suivant », ou jusqu'au coup d'envoi qui suit. Le chemin est celui des quatre autres faits — écrit sur la partie, donc retrouvé par un vidéoprojecteur qui redémarre, puis annoncé par `MasterScreenChanged`.
2. **Le verdict tenu et l'épingle du commissaire sont le même concept, et se disputent le même emplacement.** Le mur est accroché à un duel ; qui l'y a accroché ne change ni sa durée de vie, ni sa lecture. `core_event.master_focus_duel_id` sert donc aux deux, **sans migration**, et le dernier écrivain gagne. C'est la lecture littérale d'ADR-020 item 2 — « le choix du commissaire tient jusqu'au fait suivant » — dans les deux sens : un fait postérieur à son choix reprend le mur, un choix postérieur au fait le reprend. Les deux demandes de #146, « la confirmation pose la vue » et « le choix du commissaire passe avant le verdict tenu », sont donc vraies en même temps : elles parlent d'instants différents. ADR-020 item 3 s'applique tel quel — l'accroche est honorée tant que le duel reste projetable, et un duel réglé l'est ; le coup d'envoi suivant la défait.
3. **Le dimanche reçoit l'emplacement qu'il n'avait pas.** `core_event.master_focus_match_id` s'ajoute, nullable et sans clé étrangère, jumelle de celle du duel. `ProjectedTeamMatchReaderInterface` refusait toute épingle au match — « quinze duels se jouent en même temps, un seul match d'équipe, l'élection n'a donc pas d'arbitrage à recevoir du desk » : cette raison porte sur l'arbitrage **entre matchs simultanés**, pas sur la **durée** pendant laquelle la salle reste sur l'un d'eux, et elle ne s'oppose pas au verdict tenu. Elle reste vraie de ce qu'elle visait — le commissaire n'épingle toujours pas de match, et la section L'écran ne liste que des duels. Le coup d'envoi d'un match relâche l'accroche, ce que le samedi faisait déjà et que le dimanche ne faisait pas.
4. **Relâcher n'est pas projeter.** « Duel suivant » et « Match suivant » deviennent des formulaires, parce qu'ils écrivent, et ils n'effacent que l'accroche : la vue ne bouge pas. Sans cette séparation, relâcher reposerait la vue « duel » et arracherait le mur au classement que le commissaire vient d'afficher — ce qui contredirait l'item 2. Le geste ne relâche **que** l'accroche qui désigne le duel de sa fiche : une fiche restée ouverte, un second desk, un double appui postent un identifiant qui n'est plus celui tenu, et le geste ne fait alors rien plutôt que de voler le mur à un verdict plus frais. Il n'emporte pas de version — rien ne s'écrit sur le duel.
5. **Entre deux verdicts, le mur garde le dernier joué.** `MasterDuelFocus` triait ses duels réglés par passage **croissant** : un tour entièrement joué laissait le mur sur le verdict du **premier** passage, quand `doc/12-glossaire.md` promet « le dernier verdict » depuis MVP-18. Le sens s'inverse pour les seuls duels réglés, comme `TeamMatchFocus` le fait déjà et l'explique : « le prochain à jouer » et « le dernier joué » sont les deux bouts du même ordre. Sans cet alignement, relâcher le verdict du dernier duel d'un tour renverrait le mur au premier duel de ce tour.

**Conséquences.** Cette entrée **complète ADR-020** : elle lui ajoute un cinquième fait et ne supplante aucun de ses quatre items. Le glossaire corrige « Duel projeté », complète « Duel épinglé » et « Match du moment », et gagne « Verdict tenu ». `doc/02-base-de-donnees.md` §3 prend la colonne neuve.

**Les téléphones du dimanche suivent le mur**, parce qu'ils lisent la même règle d'élection — c'est un invariant nommé au glossaire et dans le docblock de `ProjectedTeamMatchReader`, et le rompre ferait dire deux choses différentes à la salle et aux écrans. Conséquence assumée : si le greffier n'appuie pas et qu'aucun match ne démarre, la carte « ton match » des deux équipes attendues et la carte « tu es public : parie » de toute la salle restent sur le verdict précédent. C'est exactement la fenêtre de paris du dimanche qu'ADR-020 range déjà dans « ce qui reste à cliquer ».

Trois choses que le porteur du projet doit voir. **Le samedi ne tient pas le verdict aussi longtemps que le titre de #146 le promet** : le filet est le coup d'envoi, et il se déclenche sur **n'importe quel** coup d'envoi, pas seulement celui du duel suivant de la file. Un tour du samedi fait jouer toutes les tables en même temps ([ADR-025](#adr-025--un-jeu-donne-un-seul-tour-et-la-rotation-avance-dun-jeu-au-suivant)), donc un verdict tenu à la table 3 peut tomber au coup d'envoi de la table 7. C'est ce que #146 propose, mot pour mot ; le séparer demanderait un second emplacement et amenderait ADR-020 item 3. **Le mur cesse d'afficher des cotes tant qu'un verdict est tenu** : c'est le seul écran où la salle en lit une sans naviguer, et il faut désormais ouvrir la grille puis la page marché sur son téléphone. Le marché, lui, reste ouvert jusqu'au coup d'envoi — c'est du spectacle perdu, pas de la fenêtre de pari. **Et l'onglet L'écran affichera une accroche en retard plus souvent qu'avant**, n'étant abonné à aucun topic : ADR-020 le disait déjà en conséquence, et il y a maintenant deux mains qui écrivent cette accroche.

---

## ADR-031 — Un jeu est 1v1 ou équipe, et le desk parle de deux parties

**Contexte.** Le format « Les deux » mettait le même jeu des deux côtés du desk. À la partie de test du 30 septembre 2026, six des huit jeux l'avaient : le commissaire ne voyait pas quels jeux restaient pour le dimanche, et Les jeux rangeait tout dans une seule liste. L'organisateur a demandé le même jour de séparer les jeux 1v1 des jeux en équipe, jusque dans le catalogue, et a tranché que le format « Les deux » disparaît (#149). Le même ticket sépare « Duel 1v1 » et « Duel équipes » sur Les tours, Les duels et Les matchs, avec des glyphes qui aident à choisir.

**Décision.** Cinq arbitrages.

1. **Un jeu n'a qu'un format**, `duel` ou `team`. Un jeu qui se joue les deux jours est deux jeux. `GameFormat` porte le libellé et le glyphe de sa partie du desk : 🎯 « Duel 1v1 », ⚔️ « Duel équipes ».
2. **Une migration convertit l'existant.** Chaque jeu `both` devient `duel`. Ceux qui étaient approuvés reçoivent un jumeau `team`, « <nom> en équipe », qui garde parrain et proposeur, puisque c'est par le parrain qu'un jeu est « le sien » et qu'on ne vote pas pour le sien (doc/10 §2). Il entre par SQL, sans `GameApproved` : aucune prime de validation. Le côté équipe suit le jumeau, c'est-à-dire les tours et matchs d'équipe et les bulletins des scrutins `team_games`. Le côté duel et les scrutins sans portée restent au jeu d'origine. Un nom de jumeau déjà pris ou trop long arrête la migration avant qu'elle écrive (doctrine d'ADR-025 item 4). Le retour arrière est refusé : rien ne dit plus quels jeux étaient des jumeaux.
3. **Les deux parties sont les mêmes partout.** Les jeux en fait deux sections, Les tours deux onglets, et Les duels comme Les matchs portent le titre de la leur et un lien de tête vers l'autre. L'onglet de Les tours s'ouvre sur « Duel équipes » dès que la phase des matchs d'équipe a commencé, sur « Duel 1v1 » avant. Le libellé vient de `GameFormat` par la fonction Twig `desk_part()`, pour que Duels et Teams l'écrivent sans importer le domaine de Games (doc/01 §3.4).
4. **Un glyphe est fonctionnel, en tête d'un élément, et suivi de son mot.** Titres de partie, états, boutons qui agissent, blocs vides et refus. Les glyphes d'état vivent dans leur énumération, à côté du libellé.
5. **Un glyphe par jeu n'est pas fait.** Il demanderait une colonne et un champ, pour des jeux qui afficheraient tous le même.

**Conséquences.** Cette entrée **supplante la justification d'ADR-029 item 2** : « un jeu est consommé par format » reste vrai, mais un jeu n'ayant plus qu'un format, il ne se consomme que d'un côté, et l'argument des six jeux « Les deux » de l'Olympiade tombe. Elle **supplante la conséquence d'ADR-016** selon laquelle un jeu `both` élu aux deux scrutins paie deux fois son parrain : chaque jumeau est élu dans son scrutin. Elle **supplante `doc/15-maquettes.md` §3** sur les glyphes : ils ne se limitent plus aux titres, et ⚔️ désigne les matchs d'équipe, 👥 restant aux équipes comme dans le menu du desk (#124).

Trois conséquences que le porteur du projet doit voir. **Retirer puis remettre un jumeau le dimanche verse une prime de validation une fois**, sous la clé du jumeau : il a un parrain, et `game_approved` porte l'identifiant du jeu. **Un jeu « Les deux » retiré, proposé ou refusé n'a pas de jumeau** : s'il doit revenir le dimanche, le commissaire en crée un. **La commande `betclash:game:approve` ne connaît plus que `duel` et `team`**.

## ADR-032 — Le desk lit les classements, et le total se lit avant la cérémonie

**Contexte.** L'organisateur a demandé le 28 septembre 2026 que le desk affiche les classements des duels, des paris, des équipes, et un total « tous classements confondus » (#138). Le desk n'en montrait aucun, et le total n'existait que dans le calcul du Champion absolu, fait une fois à l'ouverture de la cérémonie.

**Décision.** Quatre arbitrages.

1. **Le total est le classement du Champion absolu**, `rank_sum` tel que doc/03-flow-partie.md §8 le définit. Une somme de points est écartée : elle additionnerait des points, des jetons et des voix, que le glossaire sépare. Le calcul ne change pas.
2. **Il n'y a qu'un assemblage du total.** Il sort de `ComputeTitles` pour un lecteur de Titles, `RankSumReaderInterface`. La cérémonie le fige, le desk le lit en cours de partie. Ce lecteur est le seul chemin : un second calcul finirait par mettre en tête du desk un autre joueur que celui que le mur couronne.
3. **Classements est une dixième section du desk**, en lecture seule, seule sur une quatrième rangée du menu, après « L'écran · Direction · Les jeux ». Elle n'entre pas dans Cérémonie, qui garde son seul bouton (doc/14 §6.5). Elle montre les quatre classements du téléphone, puis le total, avec pour chaque joueur la somme et les quatre rangs qui la composent.
4. **Le desk ne cache aucun classement vide**, alors que le téléphone le fait. Le total compte déjà les équipes et les créateurs, et une colonne dont on ne voit pas le tableau ne se vérifie pas. Chaque tableau vide dit pourquoi.

**Conséquences.** Cette entrée **supplante la phrase d'ADR-029** « Le menu du desk garde ses neuf sections ». La page date de son chargement, comme le reste du desk (ADR-020), et elle imprime l'heure de sa lecture. Le total vivant peut s'écarter du total figé si la console change un classement après l'ouverture de la cérémonie (une annulation après règlement, une pénalité) : la page dit que c'est la Cérémonie qui fait foi, et aucun geste de recalcul n'est ajouté. Deux points restent ouverts pour le porteur du projet (voir #138). **Le total ne va ni sur le mur ni sur les téléphones** : ce ticket ne l'ajoute nulle part ailleurs, et les quatre classements qui le composent sont déjà publics. **Le greffier le lit aussi** : doc/04 §2 distingue greffier et commissaire, mais le code n'a qu'un drapeau de staff.

## ADR-033 — Le mode d'affichage se lit à l'heure de la partie, et se résout par surface

**Contexte.** Les deux palettes existaient dans les tokens, mais aucun gabarit ne posait `data-theme` : la claire n'avait jamais été servie, et tout était sombre — au soleil d'octobre comme au mur en plein après-midi. L'organisateur l'a tranché le 28 septembre 2026 (#139) : tous les écrans, le mur compris, sont **clairs le jour et sombres la nuit** ; le joueur choisit autrement depuis sa page « Moi ». Cette décision remplace les deux règles du §5.6 du brief de design — écran joueur clair par défaut, maître toujours sombre — et rouvre la coupe « Thème clair/sombre → v1 » de `doc/13-tickets.md` §1.

**Décision.** Cinq arbitrages.

1. **Le jour et la nuit sont deux bornes de configuration, lues dans le fuseau de l'édition.** `betclash.display.light_from` et `light_until`, en `HH:MM`, lues dans `betclash.event.timezone` — le fuseau déclaré pour l'édition, celui-là même que la partie recopie dans `core_event.timezone` à sa création. C'est la configuration et non la ligne en base qui est lue, parce que les pages d'avant l'entrée n'ont pas de partie sous la main et que le MVP n'en fait tourner qu'une (`doc/13-tickets.md` §2) ; refusées à la compilation si elles ne se lisent pas, si elles sont égales ou si la plage croise minuit. Ni `prefers-color-scheme` ni l'heure du soleil n'entrent en compte : c'est cette indifférence qui fait basculer trente téléphones et le mur **au même moment**. Le calcul vit en domaine pur (`Core\Domain\Daylight`), et l'horloge lui est fournie par `Psr\Clock\ClockInterface`, que le conteneur expose en alias de `clock` — premier usage de ce seam dans le dépôt. Le contrat de PSR plutôt que celui de Symfony : `now()` suffit, et une horloge de test n'a alors ni `sleep()` ni `withTimeZone()` à feindre.
2. **La résolution est faite par surface, et il faut qu'elle le reste.** `ScreenTheme::onDevice()` lit la requête — le cookie du joueur d'abord, l'heure ensuite. `ScreenTheme::onWall()` ne lit **aucune** requête : le forçage écrit sur la partie d'abord, l'heure ensuite. La raison n'est pas esthétique : le fragment du mur est rendu **dans la requête HTTP de quelqu'un d'autre** — `messenger.yaml` n'a qu'un transport `sync`, donc le POST du greffier qui saisit une manche republie la vue en ligne, et cette requête porte le cookie de **son** téléphone. Une résolution unique donnerait au mur le réglage du dernier téléphone qui a écrit.
3. **L'attribut se pose sur `<body>`, jamais sur `<html>`.** Turbo Drive remplace l'élément `body` entier du nouveau document (`document.body.replaceWith`) et ne touche pas aux attributs de `documentElement`. Posé plus haut, le choix du joueur ne prendrait qu'au prochain rechargement dur — et Turbo intercepte aussi la redirection qui suit le POST du réglage, donc jamais.
4. **La bascule en cours de partie ne passe pas par Mercure.** Le serveur rend les prochains instants de bascule, déjà calculés dans le fuseau de la partie ; un contrôleur Stimulus arme un minuteur. [ADR-020](#adr-020--le-mur-suit-la-partie-piloté-par-les-faits--le-choix-du-commissaire-tient-jusquau-fait-suivant) interdit un `refresh` sur le canal `state`, qui emporterait les téléphones abonnés et détruirait une mise en cours de saisie ; un minuteur local ne dérange personne. Le même contrôleur vit **dans** le fragment `master-view`, hors duquel un forçage n'atteindrait jamais un vidéoprojecteur déjà allumé.
5. **Le commissaire peut forcer le mur, et ça coûte une colonne.** `core_event.master_theme`, nullable, à côté de `master_view` et pour la même raison qu'elle : le vidéoprojecteur est un autre navigateur, sans cookie ni participant, et le réglage doit survivre à une coupure. `NULL` veut dire « l'heure de la partie ». C'est le garde-fou d'un mur clair dans une salle tamisée — et de la palette claire du mur, qui n'a jamais été relue sur un vrai vidéoprojecteur.

**Conséquences.** La palette claire n'était pas prête et ce ticket l'a construite : douze tokens de rôle qui portent du texte ont désormais leur valeur sous `[data-theme="light"]`, calculée pour **4,5:1 sur `--surface-2`** et mesurée en commentaire dans `assets/styles/tokens/colors.css` — `--market-down` restant à 4,05, en gros caractères et toujours flanqué de sa flèche comme le brief §4 l'exige. `--focus-ring` en fait partie : à sa valeur sombre il tombait à 1,18:1 sur blanc, et le focus clavier du champ de mise aurait purement disparu. Au passage, `--jeton-wash` en clair portait le RVB de `--success` — la confusion que `doc/15-maquettes.md` §3 classe parmi les règles non négociables ; elle n'avait jamais été vue parce que la palette ne l'avait jamais été. `--success-wash`, lui, n'était pas redéfini du tout et gardait donc le turquoise du mode sombre pendant que son encre passait au vert-de-gris : chaque voile porte désormais le RVB de son encre. Un seul y échappe, `--gold-wash`, qui garde la valeur claire du design system — c'est une surface **sous** du texte dont les contrastes sont publiés contre la carte, et la déplacer sans maquette invaliderait la mesure.

Le registre « moment » gagne cinq tokens qui n'existaient pas — `--moment-ink`, `--moment-ring`, `--moment-ring-strong`, `--moment-rule`, `--moment-veil` — parce que la feuille du mur écrivait ces couleurs **en dur** et qu'un fond clair les rendait invisibles. Le fond blanc de la zone de silence du QR est le seul littéral conservé : `qr_svg` dessine ses modules en noir, et un QR sombre sur fond sombre n'est plus un QR.

**Révisé le 30 septembre 2026 : le téléphone et le desk reviennent au design system.** Les douze valeurs claires ci-dessus avaient changé les tokens de rôle pour tous les écrans — l'or devenu ambre brun, le texte des boutons passé au blanc, les ombres et l'anneau de focus retouchés — alors que `design/Écran Joueur.dc.html` est dessiné **clair par défaut** et garde l'or vif, le texte `#181205` sur les boutons, les ombres du design system. Les maquettes lisent les chiffres colorés avec les encres `--ink-*` que le brief §4 liste déjà ; ce sont elles qui entrent dans `assets/styles/tokens/colors.css`, avec leurs valeurs claires, et le bloc `[data-theme="light"]` redevient celui du design system à l'identique. La palette calculée survit **sur les vues denses du mur seules** — grille, draft, classement —, sous `[data-theme="light"] .master--dense` dans `assets/styles/master.css` : ce sont les seules surfaces sans artboard clair. Le registre « moment » (lobby, duel, match, cérémonie) reste violet sombre dans les deux modes, comme les maquettes le dessinent : sa vue porte `data-theme="dark"`, et `:root, [data-theme="dark"]` en reprend la palette sous un `<body>` clair (#158). Le champ clair décrit ci-dessous n'est donc plus servi.

Deux choses que le porteur du projet doit voir. **Le champ clair du registre « moment » est dessiné ici, pas maquetté**, et il est moins profond qu'on ne le voudrait : `design/Écran Maître.dc.html` ne connaît que le sombre, le conteneur n'a pas le MCP Claude Design, et surtout les vues du mur peignent leur texte avec les encres **ordinaires** — `--text`, `--gold`, `--jeton` —, calibrées pour les cartes. En sombre ça passe parce que le champ y est aussi sombre que `--bg` ; en clair, son stop le plus sombre est donc calé sur la clarté de `--surface-2`, sans quoi l'or du vainqueur tomberait à 3,57:1 sur un écran lu à 3 m. Le registre garde sa teinte et son échelle, et troque de la profondeur contre de la lisibilité — c'est le premier point à regarder quand la maquette claire sera dessinée : rendre le champ plus saturé demanderait de donner au registre ses propres encres, et pas seulement son propre fond. **Et aucune de ces valeurs n'a été vue sur un vrai écran** : ni un téléphone au soleil, ni un vidéoprojecteur. La première répétition en salle est leur relecture ; le forçage du mur est là pour le jour où elle dirait non.

---

## ADR-034 — Relancer, c'est monter une partie neuve qui prend le code de l'ancienne

**Contexte.** Une partie n'avait qu'un sens de marche, et rejouer imposait d'en monter une autre depuis un terminal : autre code, et chaque téléphone qui retape pseudo, avatar et camp. Le jour J, le commissaire n'a pas de terminal. L'organisateur l'a tranché le 29 septembre 2026 (#147) : la relance se fait depuis le desk, les joueurs restent, tout le reste repart de zéro. L'issue laissait ouverte la forme — une partie neuve, ou la même partie soldée par des écritures inverses.

**Décision.** Cinq arbitrages.

1. **Une partie neuve, pas la même partie soldée.** La raison n'est pas dans l'issue : le classement des parieurs se calcule **depuis le livre de comptes** (`BettorBoard` → `LedgerEntryRepository::bettingNets`, requête de référence de [02-base-de-donnees.md](02-base-de-donnees.md) §10), et non depuis les mises. Solder la même partie laisserait les nets d'avant dans le classement, et il faudrait apprendre à *chaque* lecture du livre à ignorer une génération — une colonne de plus sur `bet_ledger_entry` et un filtre dans toutes les requêtes. Une partie neuve est partitionnée par `event_id`, déjà clé de partition de toute la base (§1) : aucune requête de lecture ne change, rien n'est supprimé — le livre reste append-only sans qu'on ait à le défendre — et Duels, Teams, Titles et Admin n'ont **rien** à faire, n'ayant pas de données dans la partie neuve.
2. **La partie neuve prend le code de partie, et l'archive en reçoit un autre.** C'est ce qui tient la promesse « personne ne retape rien » : téléphones, mur et desk gardent leur adresse, et le filet de MVP-28 les y ramène tout seuls. `join_code` reste donc **unique total**, contre le partiel (`WHERE status <> 'archived'`) que [02-base-de-donnees.md](02-base-de-donnees.md) §3 décrit et que la migration initiale n'a jamais posé : le partiel laisserait deux parties porter le même code, or la recherche par code n'a aucun ordre, et le chemin joueur résoudrait tantôt l'archive — « code inconnu » en pleine salle. Le **slug canonique**, lui, reste sur la partie vivante, l'archive étant suffixée `-rN` : `betclash:seed` et la préparation des tests de bout en bout résolvent la partie par le slug de la configuration.
3. **L'archive n'est pas soldée, et c'est délibéré.** Ses duels en suspens restent en suspens, ses marchés ouverts, ses mises non rendues. [03-flow-partie.md](03-flow-partie.md) §2 règle ce qu'emporte la fermeture d'une phase dans une partie *vivante*, pas l'abandon d'une partie, et l'issue veut l'ancienne « intacte ». Fermer sa phase aurait mis autant d'annulations que de duels sur le chemin critique du geste, aurait pu laisser la partie `running` **sans phase active** — un état que rien ne produit, et où la section Direction ne propose qu'un refus définitif — si la suite échouait, et, sur une phase de vote, aurait fait dépouiller un bulletin incomplet et verser la prime du meilleur jeu dans la partie qu'on jette. Écart assumé à [03-flow-partie.md](03-flow-partie.md) §1, qui ne déclare `archived` que depuis `finished` : rien ne rend une partie `finished` aujourd'hui, et ouvrir ce chemin rendrait desk, mur et téléphones introuvables.
4. **Un seul message après le commit, `EventRestarted`, et chaque module s'occupe du sien.** Core recopie ce qui est à lui — programme, participants, sessions repointées — et s'arrête là ; Betting rend la cagnotte de départ, Games recopie son catalogue et repaie la prime du parrain, par le service de validation et non par l'entité, qui n'annonce rien. Réémettre `ParticipantJoined` aurait crédité les mêmes jetons sans une ligne de code, mais aurait réveillé la poussée du lobby : autant de fragments temps réel que de joueurs, sur un topic auquel personne n'est encore abonné, sans filet autour de l'appel au hub, et sur le chemin du geste du commissaire.
5. **Un geste qui engage passe par un écran, et son premier appui est un `GET`.** Six gestes du desk le partagent — relancer, lancer, changer de phase, un forfait, un nouveau lien, annuler un duel. La forme n'est pas un choix de style : **Turbo Drive exige une redirection** d'un envoi de formulaire, et avale une réponse `200` rendue depuis un `POST` — l'écran ne bouge pas, et le commissaire croit que son appui n'a rien fait. Désactiver Turbo sur ces formulaires aurait rendu l'écran, mais son rechargement aurait ouvert la boîte de dialogue « renvoyer les données » du navigateur, que l'issue exclut explicitement. Le premier appui est donc un lien — ou un formulaire `GET` aux Litiges, dont le geste emporte un motif saisi et public — vers l'écran qui annonce ; le second est le `POST` d'origine, avec son jeton et un marqueur `engage` qui dit ce qui a été **montré**. La relance y fait retaper le code de partie.

**Conséquences.** Le geste a mis au jour un bug antérieur : « Nouveau lien pour un joueur » rendait lui aussi un `200` depuis un `POST`, délibérément, pour que le QR ne survive pas au rechargement — il n'affichait donc **rien** dans un navigateur depuis MVP-19, et aucun test fonctionnel ne pouvait le voir, BrowserKit n'exécutant pas Turbo. Le geste étant l'un des six, il est réparé ici : l'écriture range le lien dans la session, redirige, et la page le lit **et l'efface**. Aucune autre route `POST` du dépôt ne rend une page de succès, vérifié route par route ; rien n'empêche que la suivante le fasse, et seul un test de bout en bout le dirait.

Deux limites déclarées. **L'archive n'est adressable que par sa lignée** : `core_event.restarted_from_id` la garde, la section Direction affiche son code, et les commandes de secours acceptent désormais un **slug** en repli du code — sans quoi la proposition de l'issue, « l'ancienne reste consultable par l'export », serait fausse, son ancien code désignant maintenant la partie neuve. **Et la salle regarde jusqu'à une minute une partie archivée qui a l'air vivante** : le filet de MVP-28 attend soixante secondes de silence avant de recharger, et s'abstient tant qu'une mise est en vol ou qu'un curseur dort dans un champ. Rien n'est poussé sur les topics morts — ça ne se vérifierait pas dans le conteneur, qui n'a pas de hub.

---

## ADR-035 — Un jeu par joueur, un seul vote, et il ne rapporte pas de jetons

> **Supplantée sur la fin de l'item 3 par [ADR-052](#adr-052--la-remise-des-prix-prend-le-mur-et-le-jeu-élu-attend-son-titre)** : à la clôture, le mur et le téléphone ne nomment plus le jeu élu, qui attend le titre Meilleur créateur.

**Contexte.** L'organisateur l'a tranché le 30 septembre 2026. Chaque joueur n'amène **qu'un** jeu, 1v1 ou équipe. Le programme votait deux fois, le samedi soir sur les jeux 1v1 et le dimanche sur les jeux d'équipe : avec un jeu par tête, deux scrutins ne départageaient plus rien. Et le jeu élu payait 50 jetons à son parrain, alors que le vote doit seulement faire le classement des créateurs. Enfin, le jeu élu ne s'affichait nulle part : seul Betting écoutait l'élection.

**Décision.** Quatre arbitrages.

1. **Un jeu par parrain, gardé dans `ApproveGame`.** C'est le passage commun à l'ajout au desk, à la remise d'un jeu retiré et à la commande de secours. `AddGame` et `ApproveGameCommand` pré-vérifient, pour refuser avant d'avoir rien construit, ou avant le `flush()` d'un jeu fantôme. Seul un jeu **au catalogue** compte : retirer son jeu libère la place, mais on ne remet plus le premier à côté du second. Le desk grise dans la liste des parrains ceux qui apportent déjà un jeu, avec le nom de ce jeu. La règle ne descend pas en contrainte SQL : un index unique sur `(event_id, sponsor_id)` compterait aussi les jeux retirés.
2. **Un seul scrutin, le dimanche soir, sur tout le catalogue.** Les fixtures posent cinq phases et le vote passe en quatrième, `all_games`, juste avant la remise des prix. `Version20260930180000` réécrit les programmes dont le vote du samedi est encore à venir. Une partie qui l'a déjà ouvert garde son programme : des bulletins y sont peut-être déjà. `VoteScope` garde `duel_games` et `team_games` pour ces parties-là.
3. **Le mur montre le vote, puis le jeu élu.** La vue `vote` (`MasterView::Vote`) prend le mur à l'ouverture de la phase (`OnMomentOpened`). Pendant le scrutin, elle montre les jeux en lice et le nombre de votants, jamais qui mène (ADR-016). Le compteur avance à chaque `VoteCast` (`OnRoomMoved`). À la clôture, le mur reste sur la vue et montre le jeu élu, recompté par `TallyVotes::elect()`, le calcul même du dépouillement. Il n'y a pas d'artboard : la vue reprend la mise en page de la cérémonie, dans le registre « moment ». La page de vote du téléphone montre aussi le jeu élu une fois le scrutin fermé.
4. **Le vote ne rapporte pas de jetons.** `rewards.best_game` passe à 0. Le réglage reste, et `OnBestGameElected` ne verse rien à zéro : remettre une prime ne demanderait que la configuration. Retirer l'écouteur aurait laissé `BestGameElected` sans handler, ce que le bus refuse.

**Conséquences.** Le classement des créateurs devient celui d'un seul scrutin : avec un jeu par tête, le Meilleur créateur est le parrain du jeu élu. La page publique de l'évènement a été alignée le même jour (format des manches, vote unique, pas de prime).

---

## ADR-036 — Le desk se tient d'une main : une barre en bas, et le premier geste sans défiler

> **Amendée sur ses points 1 et 2 par [ADR-054](#adr-054--lespace-commissaire-ramène-à-la-partie-depuis-son-en-tête-et--plus--ne-montre-que-les-sections-du-moment)** : « Plus » ne montre que les sections du jour, la sortie monte dans l'en-tête, et la ligne d'état de l'en-tête passe sous le titre.

**Contexte.** Retour de l'organisateur le 30 septembre 2026 : l'interface du desk « n'est pas folle ». Sur une partie lancée, à 390 px, le constat était net. Le menu (#124) vivait en pied de chaque section — dix tuiles qu'on n'atteignait qu'en défilant jusqu'en bas. Chaque page s'ouvrait sur un surtitre, un titre et une phrase d'accroche. Les gestes s'empilaient en boutons pleine largeur, et les Litiges montraient un formulaire entier par duel, avec une case à cocher sans style et un bouton **or** pour arrêter un duel.

**Décision.** Quatre arbitrages (#163).

1. **Une barre fixe en bas, par phase.** Quatre onglets — Tours, Saisie, Écran, Direction — et « Plus ». La saisie suit la phase : les duels, puis les matchs à partir du draft ; le greffier n'a qu'un onglet à connaître. « Plus » est un `<details>` : il ouvre en feuille les dix sections, l'état de la partie et la sortie, sans JavaScript. Les écrans de geste n'ont toujours pas de barre (#125).
2. **Le premier geste visible sans défiler.** Plus de surtitre « Desk » ni de phrase d'accroche ; le titre et une ligne d'état sur la même ligne, comme l'artboard « Desk · Liste greffier ». Les explications deviennent une ligne d'état (`desk-stat`), plus un encart centré.
3. **Les artboards Direction et Litiges.** Direction : la carte de phase avec son bouton dedans, le programme en frise, une ligne par participant et ses deux gestes en pastilles courtes, la relance à l'écart. Litiges : on choisit un duel, seul son formulaire s'ouvre, le rejeu est un interrupteur. L'écran devient une télécommande : les vues en grille, le mode du mur en interrupteur.
4. **Un geste qui détruit est rouge.** Arrêter un duel, déclarer un forfait, relancer la partie : `button--danger`, le rouge du design system. L'or reste au geste qui fait avancer.

**Conséquences.** Les libellés complets restent dans le texte des liens et des boutons, en partie pour les seuls lecteurs d'écran (« Forfait » à l'œil, « Forfait de Alice » lu) : les tests, qui cliquent par libellé, n'ont pas changé de geste. Les classements larges défilent seuls à l'horizontale, sur le téléphone comme au desk, et la page ne déborde plus.

---

## ADR-037 — Les icônes sont celles de Lucide, par clé sémantique, comme la page de l'évènement

**Contexte.** doc/15 §3 et ADR-031 imposaient l'emoji natif comme seule icône, « pas de Lucide ». La page publique de l'évènement, elle, dessine avec Lucide, et le brief (doc/14 §4) le prévoyait déjà. Le 30 septembre 2026, l'organisateur a demandé la même chose pour l'appli, « avec la même cohérence » (#165).

**Décision.**

1. **`icon('clé')`**, une fonction Twig (`Shared\Twig\IconExtension`), rend le SVG Lucide **inline** avec les réglages de la page : trait de 1,75 en épaisseur absolue, `currentColor`, `aria-hidden`. Ni police, ni requête de plus, et la couleur suit le texte, états compris.
2. **Une clé sémantique par notion**, comme `icons.jsx` sur la page : un gabarit écrit `icon('duel')`, jamais `icon('target')`. Les clés de la page gardent leur dessin — `duel` la cible, `team` le groupe, `game` les dés, `medal`, `trophy`, `rules`, `settings`, `clock`. Les énumérations (phases, formats, états de duel, de tour, de match) exposent `icon()` au lieu de `glyph()`.
3. **Les dessins sont ceux de `lucide-static` 1.34.0**, la version de `lucide-react` de la page, copiés dans `assets/icons/lucide/` avec leur licence ISC. Une clé inconnue lève, plutôt que de laisser un bouton sans icône.
4. **Les avatars restent des emoji** : ce sont des identités choisies par le joueur, pas des icônes.

**Conséquences.** Cette entrée **supplante la règle « emoji natif, pas de Lucide » de doc/15 §3 et d'ADR-031**. Le reste d'ADR-031 item 4 tient : une icône est fonctionnelle, en tête d'un élément, et suivie de son mot. Le favicon devient la cible, en or sur le fond sombre.

---

## ADR-038 — L'organisateur a un compte, et il se connecte par lien magique

**Contexte.** doc/13-tickets.md §1 coupait les comptes jusqu'à l'édition 3 : l'organisateur était un mot de passe dans `.env`, et une partie naissait par `betclash:seed`. Le 30 septembre 2026, l'organisateur a demandé que n'importe qui puisse monter sa propre partie, sur le modèle de la maquette « Organisateur Web » (#169 à #175). Il faut donc un compte, et un moyen d'y entrer.

**Décision.**

1. **Un compte, c'est une adresse.** `core_user` porte l'adresse, en minuscules, et la date de dernière connexion. Pas de mot de passe, pas de nom, pas d'avatar : l'avatar reste au participant.
2. **Le lien magique de Symfony** (`login_link`), valable 15 minutes. Sa signature porte l'adresse et la date de dernière connexion : dès qu'un lien sert, la date bouge et tous les liens émis avant lui cessent de correspondre. C'est ce qui le rend à usage unique, sans table de jetons.
3. **Le compte naît au premier lien suivi.** Demander un lien ne crée rien : le fournisseur rend un compte neuf non enregistré, le lien se signe sur lui, et `OnOrganizerLogin` ne l'écrit qu'à la connexion. La réponse est la même qu'on ait un compte ou non.
4. **Deux pare-feu.** `main` reste sans état, sur le cookie de la salle. `organizer` couvre `/connexion`, `/deconnexion` et `/evenements`, avec une session PHP. Un organisateur qui rejoint sa partie par code y est un participant comme un autre.
5. **Le lien part par `symfony/mailer`**, Mailpit en dev. En production, sans relais (`MAILER_DSN` resté à `null://`), `betclash:prod:check` avertit sans refuser : la salle joue sans e-mail.
6. **Pas de « Continuer avec Google »** dans cette passe, malgré la maquette.

**Conséquences.** La ligne « Comptes utilisateurs » de doc/13-tickets.md §1 est rouverte. Les pages de l'organisateur ne suivent pas l'heure de la partie (#139) : la connexion est en clair, le produit connecté en sombre, comme la maquette le dessine. Le mot de passe staff de `.env` reste la porte du desk des parties sans propriétaire (#174).

---

## ADR-039 — Les règles de la partie vivent sur la partie

**Contexte.** L'assistant de l'organisateur (#172) règle le barème, les manches, les jetons et le plafond de chaque partie. Jusqu'ici, ces règles vivaient dans `config/betclash.yaml` et valaient pour toutes les parties de l'instance : vingt lecteurs les tiraient de `BetclashConfig`.

**Décision.** (#171)

1. **`EventRules`**, un objet de valeur de `Shared\Config` à côté des sections qu'il regroupe, réunit les quatre sections de règles du YAML (`duels`, `teams`, `betting`, `titles`). Il se valide à la construction : un barème qui ne couvre pas exactement les scores de son format se refuse, comme la configuration le refuse à la compilation. La règle est partagée par `Shared\Config\Scale`.
2. **Il s'écrit en JSON dans `core_event.rules`**, aux clés du YAML. L'export reprend ces valeurs.
3. **`betclash.yaml` ne donne plus que le défaut** (`BetclashConfig::$defaultRules`). Fixtures, `seed`, `playtest` et l'assistant en partent. La relance recopie les règles de la partie qu'elle remplace.
4. **Les règles changent tant que personne n'est entré dans la partie** (`Event::changeRules()`) : un barème qui bouge en cours de partie fausserait des points déjà versés, et une cagnotte de départ changée après les premières entrées en ferait deux dans la même salle.
5. **La migration écrit les valeurs du 30 septembre 2026 en dur**, et non relues du YAML, pour qu'un rejeu rende la même chose.

**Conséquences.** Les règles de Duels, Teams et Betting ne vivent pas dans leur module, comme doc/01 §3.2 le voudrait d'une configuration de module : le MVP n'a pas de `ModuleConfig`, et une partie les porte d'un bloc. Ce qui reste global dans `betclash.yaml` : l'identité de l'édition que `seed` crée, son fuseau, les bornes jour et nuit (#139). Tout lecteur de règles passe par l'évènement qu'il traite.

---

## ADR-040 — Le vote demande trois jeux, et l'onglet Vote se signale

> **Amendée sur son item 1 par [ADR-043](#adr-043--le-récap-ouvre-le-lobby-et-le-tableau-de-bord-lance-la-partie)** : le minimum de trois jeux ne vaut que pour une partie qui a un vote. Sans vote, l'organisateur a choisi la liste (#173), et le lancement ne le demande pas.

**Contexte.** Décisions de l'organisateur du 30 septembre 2026 (#179) : « il doit y avoir au moins 3 jeux pour le vote », et « quand c'est le moment du vote, montrer qu'un nouveau menu est accessible, puis enlever l'info ».

**Décision.**

1. **Trois jeux, gardés par `ChangePhase`.** Le lancement est refusé sous trois jeux au catalogue — c'est là qu'on peut encore en ajouter —, et l'ouverture du vote aussi, au cas où des jeux d'équipe retirés le dimanche l'auraient fait retomber. La Direction et Les jeux le disent avant l'appui, avec le chemin vers le catalogue.
2. **L'onglet neuf se signale, puis se tait.** Pendant le vote, tant que ce téléphone n'a pas ouvert la page de vote de **ce** scrutin, l'onglet porte « Nouveau » et une bulle posée au-dessus de la barre y mène. La page de vote pose le cookie `bc_vote_seen` à l'identifiant du scrutin : un réglage du téléphone, comme le thème, et rien à garder en base.

**Conséquences.** Un téléphone resté sur une page au moment de l'ouverture ne voit l'onglet qu'à sa navigation suivante : le passage de phase ne pousse rien aux téléphones (ADR-020).

---

## ADR-041 — L'assistant de création écrit un brouillon, et ne règle que ce que le jeu sait faire

**Contexte.** La maquette « Organisateur Web » dessine un assistant en six étapes (#172 à #175). Plusieurs de ses réglages ne correspondent plus à ce que le jeu fait : un nombre de terrains, un nombre de tours, des capitaines tirés du classement, un round robin d'équipes, un barème au meilleur des trois.

**Décision.** (#172)

1. **Le brouillon naît au premier « Continuer ».** Il est en `draft`, à son organisateur, avec un code de partie, les règles par défaut (ADR-039) et le programme de l'Olympiade calé sur ses dates. `core_event.setup_step` retient l'étape atteinte.
2. **On ne règle que ce qui agit.**
   - Pas de nombre de terrains : les duels d'un tour passent l'un après l'autre.
   - Pas de nombre de tours : un tour, c'est un jeu (#99, #133).
   - Pas de réglage du draft : il se fait à voix haute (ADR-015).
   - Les matchs d'équipe tournent comme les duels (#148).
   - Ce qui se règle : les manches gagnantes des duels et des matchs, les barèmes (celui des matchs aussi, quand le programme en compte), les jetons et le plafond.
   - Les manches gagnantes valent pour toute la partie et non pour une phase : deux phases de duels jouent au même format, puisque les règles portent un seul barème de duel (ADR-039).
3. **Changer le nombre de manches redonne le barème par défaut de ce format** (`Scale::byDefault`) : 4 points pour une victoire sans perdre une manche, 3 pour les autres, 1 au perdant qui en a pris une, 0 sinon. À trois manches, c'est celui de `betclash.yaml`.
4. **Le programme se remplace d'un bloc.** Aucune phase n'a servi avant le lancement, donc rien ne dépend d'elles. La cérémonie reste dernière et ne se retire pas. Les phases montent et descendent par des boutons, sans glisser-déposer.
5. **Tout se modifie tant que personne n'est entré dans la partie**, comme ses règles (ADR-039). C'est plus étroit que « tant que la partie n'est pas lancée », la formulation de l'issue : une cagnotte déjà créditée ne se change plus. Au-delà, l'assistant renvoie à la fiche de la partie, et un envoi de formulaire n'y change rien.

**Conséquences.** L'organisation et le récap arrivent avec #174 et #175. D'ici là, « Continuer » à la dernière étape ouverte rend la fiche.

**Les jeux (#173).** Le mode « les joueurs proposent » ou « je choisis la liste » ne se stocke pas : il se lit sur le programme. Un vote du meilleur jeu, c'est que les joueurs proposent ; sans vote, c'est l'organisateur, et le titre de meilleur créateur sort des règles. Choisir l'un ou l'autre ajoute ou retire la phase de vote et le titre. Le catalogue d'un brouillon est ouvert (`CatalogueWindow`) et se remplit par les mêmes services que le desk, derrière `Games\Contract\CatalogueEditorInterface`. Sans vote, le desk n'inscrit plus de parrain (`AddGame::playersBringGames()`) : c'est ce qui ferme la proposition côté joueur, puisque les joueurs proposent leur jeu au desk. Les « contraintes affichées aux joueurs » de la maquette ne sont pas construites : aucun écran joueur ne les montrerait. Reprendre les jeux de l'Olympiade remet aussi ceux qu'on avait retirés. Postgres range les clés d'un `jsonb` à sa façon : un barème relu repasse par `Scale::inReadingOrder()` pour garder son ordre de lecture.

---

## ADR-042 — L'équipe d'organisation s'invite par e-mail, et prend le desk sans mot de passe

> **Supplantée sur son item 5 par [ADR-049](#adr-049--le-mot-de-passe-commissaire-se-règle-dans-la-partie)** : une partie qui a son mot de passe commissaire ne s'ouvre plus avec celui de `.env`, qui ne sert plus qu'aux parties sans mot de passe. ADR-049 corrige aussi son item 3 : `/e/{code}/staff` garde son formulaire.

**Contexte.** Le desk s'ouvrait avec un mot de passe unique posé dans `.env`, le même pour toutes les parties (doc/13-tickets.md §1). Un organisateur qui monte sa partie depuis le web ne peut ni le choisir, ni le connaître (#174).

**Décision.**

1. **On invite une adresse**, avec un rôle : commissaire ou greffier (`core_event_staff`). L'invité reçoit un lien de connexion (ADR-038). Le suivre connecte son compte et accepte l'invitation. La partie apparaît alors dans ses évènements, avec son rôle. Toute connexion de cette adresse accepte ce qui l'attend, pas seulement le lien de l'invitation : un lien périmé ne fait pas perdre l'invitation.
2. **Les deux rôles donnent le desk entier**, dans cette passe : le MVP n'a qu'un droit, `staff` (`EventVoter`). Séparer les droits du greffier touche tous les contrôleurs du desk. Ce sera une issue à part.
3. **Le desk se tient toujours depuis un téléphone entré dans la partie.** « Prendre le desk sur cet appareil » (`/evenements/{code}/desk`) vit du côté organisateur, où l'on sait qui est connecté. La route lit le cookie de la salle et promeut cette session. Elle remplace la proposition de l'issue, qui passait par `/e/{code}/staff` : ce pare-feu-là ne connaît pas le compte. `/e/{code}/staff` renvoie au pont. C'est un geste qui engage (ADR-034) : le GET montre, seul le POST avec son jeton promeut. Le compte et la salle doivent partager le navigateur : un lien de connexion ouvert depuis l'application de messagerie peut atterrir ailleurs, et l'écran le dit.
4. **La session promue retient l'invitation qui l'a ouverte** (`core_session.staff_member_id`). Retirer l'invitation rétrograde ce téléphone : un greffier retiré le jour J ne garde pas la main. Un desk ouvert par le mot de passe n'a pas d'invitation à retirer.
5. **Le mot de passe de `.env` reste**, pour toutes les parties, et non seulement pour celles sans propriétaire comme l'issue le proposait : c'est la porte de secours d'une salle dont le réseau ne laisse pas passer les e-mails.
6. **L'équipe se compose même quand la salle est pleine** : elle ne touche ni aux points ni aux jetons. L'étape 5 échappe donc au gel de l'assistant (ADR-041).

**Conséquences.** doc/02 §3 : `core_event_staff` rattache une adresse et non un participant. doc/01 §3 : la délégation passe d'Admin à Core (l'équipe) et Organizer (l'écran). La colonne « joue » de la maquette, que l'issue proposait en lecture seule, n'est pas construite : un participant n'est pas relié à un compte, rien ne dirait qui joue.

---

## ADR-043 — Le récap ouvre le lobby, et la vue d'ensemble lance la partie

**Contexte.** La fin du parcours de l'organisateur (#175) : relire, ouvrir le lobby, suivre la salle, lancer. `betclash:seed` ouvrait le lobby dès la création, et le lancement se faisait au desk.

**Décision.**

1. **Le récap** (étape 6) rend une ligne par étape, chacune avec son « Modifier », et le code de la partie avec son QR, son lien et « Copier le lien d'invitation ». « Ouvrir le lobby » passe la partie en `open`.
2. **Ce qui empêche d'ouvrir dépend du mode des jeux.** C'est un écart à l'issue, qui refusait tout brouillon « sans jeu de duel ». Quand l'organisateur choisit la liste, une phase de duels sans jeu de duel, ou de matchs sans jeu d'équipe, bloque l'ouverture. Quand les joueurs proposent, leurs jeux arrivent au desk pendant le lobby : rien ne bloque encore, et c'est le lancement qui dira ce qui manque. Un brouillon sans nom ou sans phase n'existe pas : l'assistant les refuse à la saisie.
3. **La vue d'ensemble** (`/evenements/{code}`) remplace la fiche d'une partie ouverte : le nombre dans la salle, les jeux au catalogue, le temps avant le début, les derniers arrivés avec leur heure, l'écran maître, la prochaine phase. La maquette l'appelle « Tableau de bord ». Le mot désigne le desk dans ce dépôt (doc/12), d'où « vue d'ensemble », comme l'onglet de la maquette.
4. **La salle se recharge toutes les quinze secondes** (`organizer_event_room`, un cadre Turbo), au lieu d'écouter le flux du lobby comme l'issue le proposait. Un abonnement Mercure réécrit le cookie d'abonnement du navigateur. Or le compte et le desk partagent ce navigateur (ADR-042) : le desk y perdrait ses canaux privés.
5. **« Lancer la partie »** passe par un écran qui engage (ADR-034), côté organisateur, avec son marqueur `engage`. La vue d'ensemble dit d'avance ce qui refuserait le lancement. Le propriétaire et l'équipe lancent, greffier compris, puisque ses deux rôles donnent le desk entier (ADR-042). Ensuite, le pilotage passe au desk, par le pont.
6. **Le minimum de trois jeux ne vaut que pour une partie qui vote.** Cette décision amende ADR-040 : sans phase de vote, l'organisateur a choisi la liste, et il n'y a pas de scrutin à remplir (`Event::hasPhase()`).

**Conséquences.**

- La maquette annonçait qu'au lancement « le premier tour est tiré au hasard ». C'est faux ici : le desk génère les tours, et l'écran le dit.
- Les onglets de la maquette : « Réglages » et « Jeux » mènent aux étapes de l'assistant tant que personne n'est entré dans la partie (ADR-041), une règle plus étroite que le « tant que la partie n'est pas lancée » de l'issue ; « L'organisation » reste toujours ; « Joueurs » n'existe pas, puisque la salle est sur la vue d'ensemble et qu'il n'y a rien à y régler.
- Le module Organizer lit des services et dépôts du Core (`ChangePhase`, `ParticipantRepository`), comme les autres modules le font déjà. La lettre de doc/01 §3.4 ne l'autorise pas, et aucune règle ne le vérifie en CI.

## ADR-044 — Le code de reprise à 4 chiffres revient à côté du lien du commissaire

**Contexte.** ADR-014 avait remplacé le code de reprise d'ADR-007 par le lien signé que le commissaire montre en QR. Le 30 septembre 2026, Oli a demandé que le téléphone ressemble aux maquettes, qui dessinent ce code : « Joueur · Entrée, pseudo pris », « Joueur · Moment code de reprise », et la ligne « Code de reprise » de « Joueur · Paramètres » (#192). Le jour J, le commissaire a autre chose à faire que reconnecter les téléphones à plat.

**Décision.**

1. **Le code naît avec le participant**, quatre chiffres tirés au hasard, gardés hachés (`RecoveryCode`, `core_participant.recovery_code_hash`). Il est montré une fois, en plein écran, sur la page qui suit l'entrée.
2. **« C'est toi ? »** : quand le pseudo est pris, la page d'entrée propose de taper le code. Le bon code ouvre une session neuve sur ce participant et révoque les autres, par le même geste que le lien (`RecoveryLink::reopen()`). La session n'est pas staff.
3. **Cinq essais par pseudo et par quart d'heure** (`limiter.code_de_reprise`, compté par participant). C'est la limite qui protège quatre chiffres, pas le hachage. Le bon code remet le compteur à zéro.
4. **« Afficher » tire un nouveau code** dans les paramètres : l'empreinte ne se relit pas, et l'ancien code ne vaut plus.
5. **Le lien du commissaire reste**, pour qui a perdu son code ou s'est fait verrouiller.

**Conséquences.** Cette décision **amende ADR-014** sans le supplanter : les deux chemins coexistent. Un participant entré avant la migration n'a pas de code ; « Afficher » lui en donne un. Un spectateur malveillant qui connaît un pseudo peut verrouiller sa reprise par code un quart d'heure en tapant cinq faux codes ; le lien du commissaire reste alors le recours, et c'est un abus qui se voit dans la salle.

## ADR-045 — Le capitaine choisit ses joueurs depuis son téléphone, en serpent

**Contexte.** doc/13 §1 faisait faire le draft à voix haute, le commissaire saisissant les équipes sur le desk. L'artboard « Joueur · Draft capitaine » donne la main au capitaine (#193).

**Décision.**

1. **Le commissaire nomme toujours les capitaines** sur le desk. Pendant la phase `draft`, chaque capitaine choisit à son tour depuis `/e/{code}/draft`, parmi les joueurs libres rangés par classement ; un toucher, une confirmation.
2. **L'ordre est un serpent, le dernier capitaine d'abord** (`SnakeDraft`) : du rang de capitaine le plus élevé au plus bas, puis retour. Il ne se stocke pas : le nombre de joueurs déjà placés dit à quel choix on en est. Une équipe pleine passe son tour.
3. **Le commissaire garde la main.** Son affectation manuelle reste ; un joueur qu'il place compte comme un choix.
4. **Le téléphone recharge un cadre** (`turbo-frame#draft`) rendu pour celui qui regarde, sur un simple signal du canal `state`, envoyé seulement pendant la phase de draft. Un fragment public ne saurait ni à qui c'est le tour, ni signer un formulaire.

**Conséquences.** Une affectation manuelle du commissaire peut déplacer le tour d'un capitaine : c'est voulu, l'ordre se relit sur les équipes réelles. Le mur ne dit pas encore « au tour de » ; il montre les équipes se former, comme avant.

## ADR-046 — Le joueur peut rattacher sa partie à un compte, sans en tirer de droit

**Contexte.** doc/13 §1 laissait les joueurs à la session anonyme jusqu'à l'édition 3. Les artboards « Joueur · Moi » et « Joueur · Paramètres » proposent « Garder mon historique » (#194).

**Décision.**

1. **Une adresse, un lien signé par e-mail** (`KeepHistory`, `UriSigner`, valable un jour, cinq demandes par adresse et par quart d'heure). Le lien n'est pas celui de l'organisateur : il ne connecte personne, il rattache.
2. **Le lien se confirme d'un `POST`** : le `GET` dit ce qu'on rattache, et un client de messagerie qui précharge les liens ne rattache rien.
3. **Le compte est celui de l'adresse**, créé au besoin (`core_user`) : la même adresse sur deux éditions, c'est le même compte. `core_participant.user_id` le porte, et un compte supprimé laisse le participant intact.
4. **Le compte ne donne aucun droit dans la partie** : ni desk, ni reprise de session. La reprise passe par le code (ADR-044) ou le lien du commissaire (ADR-014).

**Conséquences.** Le compte d'un joueur est un `User` comme celui d'un organisateur : il peut se connecter à `/evenements`, où il ne trouve aucune partie à lui. La page « mes parties » d'un joueur n'existe pas encore ; on garde aujourd'hui, on montrera plus tard.

## ADR-047 — Le draft fait partie de la phase des équipes

**Contexte.** Le draft était une phase à part (`draft`), que l'assistant laissait monter, descendre et retirer comme les autres. Rien n'empêchait de le ranger après les matchs d'équipe, ou de garder les matchs sans lui. Un draft qui vient après les matchs n'a pas de sens : il constitue les équipes qui les jouent.

**Décision.**

1. **Le type de phase `draft` disparaît.** Le programme compte une phase d'équipes, `team_matches`, et le draft en est le début.
2. **Le draft est ouvert dès que la phase d'équipes est active, et le premier tour d'équipes publié le ferme** (`CaptainDraft::isOpen`). Les capitaines choisissent depuis leur téléphone dans cet intervalle (ADR-045), et le commissaire garde la main sur les équipes après, comme avant (ADR-015).
3. **Le guide du desk enchaîne** dans la même phase : taille, équipes, joueurs, puis les tours.
4. **Les parties existantes sont migrées** : la phase `draft` est retirée quand une phase d'équipes la suit ou la précède, et lui passe la main si elle était active ; seule de son espèce, elle devient la phase d'équipes.

**Conséquences.** ADR-045 dit « pendant la phase `draft` » : lire « tant que le draft est ouvert ». Passer des duels aux équipes ne demande plus qu'un changement de phase, et la saisie du desk bascule sur les matchs dès le draft, comme ADR-036 le posait déjà.

## ADR-048 — La production est un VPS Infomaniak, déployé par FrankenDeploy à chaque commit validé de `main`

**Contexte.** ADR-021 visait une VM Oracle Always Free et un `docker compose up -d` à la main. Le 5 octobre, six jours avant l'Olympiade, aucune VM Oracle n'existait, aucun nom de domaine n'était acheté, et le premier build de `docker/prod` a cassé sur une image flottante : FrankenPHP 1.13.0, publié la veille, embarque un Mercure qui refuse `publisher_jwt` hors mode de compatibilité et un second hub anonyme.

**Décision.**

1. **Un VPS Lite Infomaniak** (Debian 13, x86_64, 1 vCPU, 2 Go et 2 Go de swap), servi sur **`https://betclash.olivier-petit.dev`** : un enregistrement `A` chez Cloudflare, en *DNS only*. Le proxy Cloudflare reste coupé : Caddy obtient lui-même son certificat Let's Encrypt, et rien ne met en tampon le flux SSE de Mercure. Le premier déploiement est parti sans domaine, sur `179-237-126-206.sslip.io`, un nom qui encode l'IP.
2. **[FrankenDeploy](https://github.com/yoanbernabeu/frankendeploy)** remplace `compose.prod.yaml` : un Caddy frontal tient TLS, l'application tourne derrière lui sur `:8080`, la base est un conteneur Postgres 16 géré, chaque déploiement démarre la nouvelle version à côté de l'ancienne et ne bascule qu'après `betclash:prod:check`, les migrations et un `/health` vert. Les secrets vivent dans `.env.local` sur le serveur (`frankendeploy env`), jamais dans le dépôt.
3. **Le hub Mercure reste dans FrankenPHP** (ADR-009) : le `Dockerfile` généré reçoit `docker/prod/Caddyfile`, et l'entrypoint exporte les deux clés du hub depuis `.env.local`, puisque Caddy ne voit que l'environnement du conteneur. `SERVER_NAME` vaut `:8080`, une seule adresse, donc un seul hub.
4. **FrankenPHP est figé en 1.12.7**, la dernière version que la CI a vue construire, et FrankenDeploy en 0.17.0 : on monte de version exprès, pas un matin de build.
5. **La CI déploie** (`deploy.yml`), contrairement à ADR-021 §3 : quand `CI` réussit sur `main`, l'image se construit sur le runner et part par SSH avec une clé dédiée. Le mode worker de FrankenPHP reste coupé : rien n'a été éprouvé avec le noyau gardé en mémoire.

**Conséquences.** ADR-021 est supplantée sur ses items 1 et 3 ; ses items 2 et 4 tiennent en esprit, mais `compose.prod.yaml` et `docker/prod/Dockerfile` ne servent plus. La sauvegarde toutes les 15 minutes n'existe plus : FrankenDeploy ne dumpe la base qu'avant chaque migration, sur le même disque. Le gel des déploiements de doc/09 §4 passe par `main` : rien n'y est mergé pendant l'évènement.

## ADR-049 — Le mot de passe commissaire se règle dans la partie

**Contexte.** « Prendre le desk » comparait à un seul mot de passe, `BETCLASH_STAFF_PASSWORD`, le même pour toutes les parties du serveur (ADR-042 §5). L'organisateur ne pouvait ni le choisir ni le changer, et une fuite ouvrait le desk de toutes les parties (#246).

**Décision.**

1. **Chaque partie a son mot de passe**, que l'organisateur règle et relit à l'étape « L'organisation » (`core_event.staff_password`). Il vit hors des règles, qui gèlent à la première entrée (ADR-039 §4, ADR-041 §5) : comme l'équipe, il se change même partie lancée (ADR-042 §6). La relance le garde.
2. **En clair**, parce qu'un mot de passe de salle se dicte. Le hacher n'empêcherait aucune fuite, et empêcherait seulement de le relire. **Le propriétaire seul** le voit : l'assistant lui est réservé, et l'équipe invitée passe par le pont.
3. **Celui de la partie, sinon celui du serveur.** Une partie qui a son mot de passe ne s'ouvre plus avec `BETCLASH_STAFF_PASSWORD` : ce point supplante ADR-042 §5. La variable reste pour les parties qui n'en ont pas (seed, playtest, parties sans propriétaire).
4. **Le changer retire le desk** aux téléphones entrés par mot de passe (`core_session.staff_by_password`), et à eux seuls : ceux du pont restent. C'est ce qui reprend la main après une fuite.
5. **8 caractères au moins, et deux limiteurs** : 5 essais par quart d'heure et par identité, comme avant, plus 20 échecs par quart d'heure et par adresse IP. Ce second limiteur ne se compte pas par partie : vingt échecs envoyés depuis des pseudos neufs fermeraient le formulaire à toute la salle, y compris à celle qui n'a pas d'e-mail pour passer par le pont.

**Conséquences.** ADR-042 §3 disait que `/e/{code}/staff` renvoie au pont : la page garde son formulaire, et c'est lui que ce mot de passe ouvre. Un desk ouvert au mot de passe avant cette migration est réputé ouvert autrement, faute de pouvoir le savoir : changer le mot de passe ne le lui retire pas. Le mot de passe commissaire reste un mot de passe de salle : 80 échecs par heure et par adresse ne résistent pas à un mot du dictionnaire attaqué pendant des jours, ce qu'on accepte pour un week-end entre amis.

## ADR-050 — Un retour de joueur devient un ticket du dépôt privé, déposé pendant la requête

**Contexte.** Le canvas « Écran Joueur » gagne « Un bug, une idée ? » (#249) : une feuille « Dis-nous » qui crée un ticket GitHub. Le dépôt est privé, Messenger n'a que `sync://` et la production n'a qu'un vCPU sans mode worker (ADR-048). Le même dépôt est celui où Sandcastle lit ses issues.

**Décision.**

1. **Le ticket va dans ce dépôt**, au nom du jeton `BETCLASH_FEEDBACK_GITHUB_TOKEN` (fine-grained, Issues en écriture). **Pas de « Suivre sur GitHub »** (un joueur ne verrait rien), **pas de capture d'écran** : deux décisions d'Oli. Sans jeton, la fonction est éteinte, aucune entrée ne s'affiche, et `betclash:prod:check` avertit.
2. **Le serveur choisit tout ce qui n'est pas le texte** : les labels (`bug` ou `enhancement`, plus `retour joueur`), le titre préfixé « [Retour] » et tronqué à 120 caractères. Le texte du joueur et le contexte (partie, phase, pseudo, rôle, user-agent tronqué, heure) partent dans des blocs de code : GitHub n'y rend rien, n'y notifie aucune mention et n'y crée aucune référence croisée.
3. **Sandcastle ne lit jamais un retour** : sa requête exclut `-label:"retour joueur"`. Pour lui confier un retour, on ouvre une issue neuve, réécrite, qui ne recopie pas le texte du joueur.
4. **L'appel part pendant la requête du joueur, borné** : une durée totale de 4 s, un seul appel en vol pour toute l'application (verrou de fichier non bloquant), 3 envois par quart d'heure et par participant, 10 par minute en tout. Une erreur de GitHub rend la feuille, texte intact. Un délai dépassé sans réponse dit « C'est noté » sans numéro et journalise le texte : le ticket est peut-être créé, on ne fait pas renvoyer.
5. **Pas d'e-mail** à l'organisateur ni au commissaire : un envoi SMTP dans la même requête rallongeait l'attente sans borne, pour une promesse conditionnelle.

**Conséquences.** GitHub ne notifie pas l'auteur de ses propres tickets : avec le jeton d'Oli, personne n'est prévenu, et il faut regarder les tickets `retour joueur`. Un compte GitHub dédié ou un e-mail asynchrone le régleraient (#249, « À trancher »). Un texte de joueur sort de l'application et ne s'efface qu'à la main (doc/10 §4).

## ADR-051 — Supprimer une partie la retire de la circulation, sans rien effacer

**Contexte.** Oli veut pouvoir supprimer une partie d'essai (#253) : deux « Le Pilat à vélo » encombrent « Mes évènements » en production. Or la cagnotte de départ s'écrit au livre de comptes dès qu'un joueur entre, et le trigger du livre refuse tout `DELETE` (doc/02 §7). Une suppression physique obligerait à contourner ce trigger, et le contournement vaudrait pour n'importe quelle session SQL, donc pour une partie vivante.

**Décision.**

1. **« Supprimer » archive la partie** (`Event::discard()`) : statut `archived`, que « Mes évènements » cache déjà et que `EventFinder::joinable()` refuse déjà (« code inconnu »). Rien n'est effacé : livre de comptes, pénalités et historique restent.
2. **La partie garde son code.** En prendre un neuf libérerait l'ancien, et un vieux QR mènerait dans la partie d'un autre.
3. **Seules les parties en brouillon ou ouvertes** se suppriment. Une partie lancée, même terminée, est refusée avant toute écriture : l'Olympiade ne disparaît pas sur une fausse manœuvre.
4. **Les sessions des téléphones de la partie sont révoquées**, comme doc/03 §1 le veut pour `archived`.
5. **Le propriétaire seul**, derrière un écran qui engage (ADR-034) où l'on retape le code de partie, comme pour la relance. Le journal dit qui a supprimé quelle partie.

**Conséquences.** doc/03 §1 ne faisait entrer en `archived` que depuis `finished`. Deux transitions s'ajoutent, `draft → archived` et `open → archived`, réservées à ce geste. Annuler une suppression n'a pas d'écran : la ligne reste en base. Les parties sans propriétaire (`playtest`, `seed`) restent hors de ce geste.

## ADR-052 — La remise des prix prend le mur, et le jeu élu attend son titre

**Contexte.** Oli l'a demandé le 5 octobre 2026 (#255). À l'ouverture de la remise des prix, le mur restait sur le vote : ADR-020 rangeait la cérémonie parmi les moments à cliquer, et le README en faisait « le seul geste que rien ne déclenche ». Et ADR-035 (item 3) montrait le jeu élu dès la fermeture du scrutin, au mur et sur le téléphone : la salle connaissait le Meilleur créateur avant son titre.

**Décision.**

1. **L'ouverture de la phase `ceremony` projette `MasterView::Ceremony`**, par `OnMomentOpened`, comme celle du vote projette `vote`. Un mur déjà sur la cérémonie n'est pas reprojeté. Le commissaire peut toujours changer de vue, et l'étape du guide le lui rappelle. Cela supplante la conséquence d'ADR-020 qui laissait la cérémonie à cliquer.
2. **Le jeu élu n'est nommé qu'au titre Meilleur créateur.** Scrutin fermé, la vue `vote` et la page de vote du téléphone disent que le vote est clos et combien ont voté, rien d'autre. Cela supplante la fin de l'item 3 d'ADR-035.
3. **Le classement des créateurs se tait jusqu'à ce titre**, au mur et sur le téléphone. Avec un jeu par joueur, son premier est le parrain du jeu élu. `CeremonyReaderInterface::withholdsTheBestCreator()` dit si ce titre est encore un secret : au programme et pas révélé, ou cérémonie pas encore calculée.
4. **Le commissaire, lui, le lit** dans son onglet Cérémonie, pour préparer la remise. L'onglet Classements du commissaire ne change pas.

**Conséquences.** `BestGameBoard` calcule toujours le jeu élu : ce sont les gabarits du mur et du téléphone qui le taisent. Le calcul des titres lit le classement des créateurs sans filtre.

## ADR-053 — Le tableau du champion absolu montre toute la salle

**Contexte.** Oli l'a demandé le 5 octobre 2026 (#256) : le Champion absolu se révèle en tableau, une ligne par trophée et le total en pied, pour que la salle comprenne d'où vient le titre. Le ticket proposait trois à cinq colonnes ; Oli a choisi d'y mettre tous les joueurs classés. doc/14 §3 veut que le mur se lise du fond de la salle en deux secondes.

**Décision.**

1. **Une colonne par joueur classé**, dans l'ordre du total, le vainqueur cerclé d'or. Seul ce titre fige toute la salle ; les autres gardent leur top 5.
2. **La place prime sur le score.** La taille suit le nombre de colonnes. La place ne descend pas sous 22 px, le score sous 14 px : au-delà d'une quinzaine de joueurs, les scores ne se lisent que des premiers rangs. C'est l'écart à doc/14 §3, accepté parce que la place, qui fait le total, reste lisible.
3. **Les scores sont mis en mots au calcul** (`ScoreLabel`) et figés avec le titre, jamais relus des classements vivants. Le calcul du champion ne change pas (`RankSum`).
4. **La ligne de départage ne paraît que si les duels ont tranché** : deux totaux égaux à des rangs différents. Une égalité que les duels ne tranchent pas couronne les deux, sans cette ligne.

**Conséquences.** Une ligne figée avant #256 n'a pas de cases : elle garde le podium. Si une salle de vingt joueurs trouve les scores trop petits, il faudra limiter les colonnes ou abréger les libellés.

---

## ADR-054 — L'espace commissaire ramène à la partie depuis son en-tête, et « Plus » ne montre que les sections du moment

**Contexte.** Le commissaire joue aussi (#257). Pour revenir à sa partie, il ouvrait « Plus », passait la ligne d'état et dix tuiles, puis touchait « Revenir à la partie » en bas de la feuille. Ce geste revient entre deux saisies. La feuille montrait aussi le dimanche des sections qui ne servent que le samedi, et l'inverse.

**Décision.** Elle amende les points 1 et 2 d'ADR-036.

1. **« Ma partie » en haut à droite de l'en-tête** de chaque section, un lien vers l'écran joueur. La barre du bas garde ses cinq cases. La porte du commissaire (`/staff`), qui n'a pas d'en-tête de section, garde « Revenir à la partie ». L'en-tête passe en grille : le titre et « Ma partie » sur la première ligne, la ligne d'état dessous, et non plus à côté du titre comme le voulait le point 2 d'ADR-036.
2. **La feuille de « Plus » suit le moment.** Avant le lancement : l'écran, la direction, les jeux. Le samedi : sans les équipes ni les matchs. Le dimanche : sans les duels ni les litiges. La cérémonie s'ajoute à partir du vote.
3. **Le jour se lit sur les phases atteintes** (`Event::deskDay()`, `DeskDay`), pas sur la seule phase active. Pendant le vote, la phase des équipes est close et c'est toujours dimanche. L'onglet Saisie suit le même calcul : il mène aux matchs à partir de la phase des équipes, vote et cérémonie compris.
4. **Une section masquée garde son adresse**, et reste dans la feuille quand on s'y trouve, pour qu'on voie où l'on est.
5. **La feuille perd la ligne d'état et la sortie.** Direction montre la phase en tête, et la sortie est montée dans l'en-tête.

**Conséquences.** Les tests du menu nomment les sections de chaque moment. Une partie dont le programme n'a pas de phase des équipes reste au samedi jusqu'au bout ; la cérémonie s'ajoute à la feuille à partir du vote.

## ADR-055 — Le retardataire demande à jouer, et le greffier valide son entrée

**Contexte.** Le 10 octobre 2026, Oli demande que des joueurs puissent rejoindre une partie en cours (#264). `JoinController` forçait le rôle « Public » dès le lancement, sans le dire : le retardataire choisissait « Je joue » et regardait. Personne au desk ne pouvait le faire jouer, alors que doc/05 §4 et doc/08 §6 prévoyaient la promotion.

**Décision.**

1. **La règle vit dans `JoinEvent`, plus dans le contrôleur.** Partie lancée, « Je joue » crée un spectateur qui porte une demande (`play_requested_at`). « Je regarde » reste un choix. Avant le lancement, rien ne change.
2. **Le greffier valide, au desk.** La barre de chaque section passe la demande devant le guide (« Zoé veut jouer ») et mène à la Direction, qui liste les demandes avec « Faire jouer » et « Refuser ». Les deux passent par l'écran qui dit ce qu'il engage (ADR-034), comme le forfait. Les deux rôles donnant le desk entier (ADR-042), commissaire et greffier peuvent répondre.
3. **Faire jouer ne change que le rôle.** Le nouveau joueur entre au cercle du prochain tour généré ; un tour publié ne bouge pas. Il part de zéro point et garde ses jetons. Le commissaire peut aussi faire jouer un spectateur qui n'a rien demandé.
4. **Le téléphone apprend la réponse par son canal privé** (`PlayRequestAnswered` → `PlayRequestPublisher`). Le fragment ne porte aucun formulaire : il se rend dans la requête du desk.
5. **Un aperçu composé avant la validation ne se publie pas.** `PublishRound` refusait déjà un aperçu dont un joueur est parti ; il refuse aussi celui qui oublie un joueur arrivé depuis (« Zoé a rejoint la partie depuis l'aperçu. Régénère le tour. »). Sans ce refus, le retardataire sauterait le tour sans que le desk le voie.
6. **Un aperçu refusé quitte la session.** Il ne se publiera plus, et le garder ne laissait au desk que « Reprendre l'aperçu », refusé à nouveau : le greffier était coincé. Le piège existait déjà pour un forfait ; la traversée de #264 l'a trouvé. La liste des tours repropose « Générer ».

**Conséquences.** Une colonne nullable, une migration, aucun topic nouveau. Le dimanche, si les équipes sont formées, le nouveau joueur n'en a pas : l'écran de validation le dit, et « Les équipes » le place, ou le draft s'il est encore ouvert. Une relance garde la demande en attente. Le joueur admis n'apparaît au classement qu'au verdict suivant, qui le recalcule. Le réglage `allow_late_join` de doc/02 reste sans code, comme avant.

## ADR-056 — Des équipes nommées, sans capitaine, et une couleur par rang

**Contexte.** Le 11 décembre 2026, Oli prépare l'Olympiade de Noël (#275) : aucun duel, quatre équipes qui se forment entre joueurs et choisissent leur nom (#283). Une équipe ne naissait qu'avec un capitaine tiré du classement des duels, et portait son nom. MVP-20 avait refusé toute couleur d'équipe, faute de token.

**Décision.**

1. **Une équipe peut naître nommée, sans capitaine** (`Team::named()`, `team_team.captain_id` nullable). Le desk tape le nom, l'équipe prend le rang suivant, et il y place ses joueurs avec le sélecteur existant. Le nom est nettoyé, non vide, de 60 caractères au plus, et libre dans la partie sans tenir compte de la casse.
2. **Elle s'ajoute à côté des autres**, y compris après un draft, ce qui amende ADR-015 (une pose unique) et ADR-028 (on règle une taille, pas un nombre) pour ce seul chemin. La borne est le premier tour d'équipes publié : au-delà, la rotation a commencé sur un nombre d'équipes.
3. **`TeamsFormed` part aussi à la deuxième équipe nommée**, ce qui amende ADR-020 item 4 : c'est là qu'il y a deux camps à montrer.
4. **Une équipe nommée ferme le draft des capitaines** : elle n'a personne pour choisir à son tour, et le serpentin compte un capitaine par équipe.
5. **La couleur se déduit du rang** (`TeamHue`, de 1 à 4 puis en boucle), sur quatre tokens nouveaux, `--team-1` à `--team-4`, choisis hors des teintes qui ont déjà un sens (or, jeton, succès, erreur, info, rangs). Elle marque une pastille ou un filet, jamais un texte. Pas de colonne `color`.

**Conséquences.** Une migration. Le mur titre « Les équipes » quand aucune équipe n'a de capitaine. Le téléphone nomme l'équipe telle quelle, sans « Équipe » devant, ce qui corrige aussi « Équipe Équipe Alice ». Les quatre tokens sont à reporter dans le projet Claude Design avant un ré-export.

## ADR-057 — Chaque jeu choisit son mode de score, et s'il ouvre des paris

Supplante en partie [ADR-029](#adr-029--le-dimanche-se-tient-comme-le-samedi--un-jeu-déquipe-un-tour-choisi-au-desk) : « un match se joue au format d'un duel » et « les marchés d'un tour s'ouvrent ensemble » ne valent plus que pour un jeu en manches gagnantes avec paris.

**Contexte.** L'Olympiade de Noël (#275) mélange un jeu aux points (le pong-œuf), un autre jeu aux points (le car-ton palet) et une bataille des ballons au dernier survivant, sans paris. Le format d'un match était fixé pour toute la partie (`EventRules::$teams`), et chaque match ouvrait son marché (#276).

**Décision.**

1. **Le mode de score est un réglage du jeu** (`ScoringMode` : `legs`, `points`, `last_standing`), dans les contrats de Games, parce que le catalogue l'expose et que Teams le lira pour saisir un score (#277). Par défaut, manches gagnantes : les jeux existants et ceux qu'un joueur propose ne changent pas.
2. **Points et dernier survivant se jouent en équipe.** `Game::configure()` refuse un mode d'équipe sur un jeu en 1v1, et des `CHECK` posent la même règle sur la ligne. L'assistant ne propose le choix du mode qu'aux jeux d'équipe.
3. **Les paris sont un réglage du jeu**, oui par défaut. Le dernier survivant n'en ouvre jamais : un marché à deux camps n'y désignerait rien.
4. **La publication lit le réglage dans le catalogue**, qui en est la source, et le passe dans l'annonce (`opensBets`, sans valeur par défaut : un fait oublié ne doit pas ouvrir de marché). Betting n'ouvre aucun marché quand il vaut `false`.
5. **Les réglages se posent à l'ajout**, dans l'assistant comme au desk, et se changent dans l'assistant tant que la partie se prépare. Ils ne se modifient pas au desk : le corps de #276 le prévoyait, l'écart est assumé. Un jeu proposé par un joueur garde le défaut. Une relance recopie les réglages, et l'export les écrit.

**Conséquences.** Deux colonnes, trois `CHECK`, une migration. La saisie aux points est #277, le dernier survivant #278.

## ADR-058 — Un match aux points se saisit en un geste, et l'égalité se tranche au départage

Amende [ADR-029](#adr-029--le-dimanche-se-tient-comme-le-samedi--un-jeu-déquipe-un-tour-choisi-au-desk) après ADR-057 : un match aux points ne se joue pas « au format d'un duel ». Lève aussi le refus de l'égalité dans `TeamMatchOutcome` (MVP-21), pour le seul match gagné au départage.

**Contexte.** À l'Olympiade de Noël (#275), le pong-œuf et le car-ton palet se jouent aux points : chaque équipe marque un total, 23–17. Un match d'équipe ne savait que compter des manches, une à une, et n'admettait pas l'égalité (#277).

**Décision.**

1. **Un match copie le mode de score de son jeu à l'annonce** (`team_match.scoring`), comme il copie `legs_to_win` : il reste juste si le catalogue change ensuite.
2. **Le coup d'envoi ferme le guichet.** Un match aux points n'a pas de première manche pour fermer les paris : le desk appuie « Coup d'envoi » quand le jeu commence, et le match passe en cours. Sans lui, on parierait jusqu'à la saisie, sur un résultat connu.
3. **Le desk saisit les deux totaux en un geste.** Le premier appui est un `GET` vers l'écran qui dit ce que le verdict engage (ADR-034), et la confirmation écrit et règle. Une saisie sans coup d'envoi démarre le match au passage. Un total va de 0 à 999.
4. **À égalité, le desk désigne le vainqueur du départage.** Le score reste 18–18, et la différence compte 0. Sans départage, rien ne se règle, et la feuille garde les totaux tapés.
5. **Le barème se lit en manches.** Hors manches, une victoire vaut le meilleur gain du barème et une défaite rien (`TeamsConfig::pointsForAWin()`). Une partie qui ne joue qu'aux points se classe donc aux victoires, puis à la différence de points, puis aux points marqués, comme Oli l'a demandé. Un week-end en manches garde son barème. Dans une partie qui mêle les deux modes, la différence additionne des manches et des points : c'est assumé.
6. **Le mur et les téléphones disent l'unité** (`ScoringMode::unit()`) et « au départage ». Le classement du desk titre sa colonne « Écart ».

**Conséquences.** Une colonne, un `CHECK`, une migration. `TeamMatchOutcome` admet l'égalité, que seul un départage produit. Le verdict se construit au même endroit pour les deux saisies (`TeamMatchSettled::of()`), et `TeamMatchLegRecorded` devient `TeamMatchScoreChanged`, qui dit aussi un score aux points. Les champs `legs`, `legsFor` et `legsDiff` des lectures portent des points pour un match aux points. Un jeu au dernier survivant publié avant #278 retombe en manches : #278 le traite.

## ADR-059 — Le dernier survivant se joue en bataille, toutes les équipes ensemble

**Contexte.** La bataille des ballons de l'Olympiade de Noël (#275) met toutes les équipes dans une seule partie : le dernier ballon intact fait gagner son équipe. Un tour d'équipes ne savait qu'apparier des équipes deux à deux (#278).

**Décision.**

1. **Un tour sur un jeu au dernier survivant publie une bataille** (`TeamBattle`) au lieu de matchs. Elle réunit toutes les équipes de la partie, n'ouvre aucun marché, et l'aperçu le dit. Le tour reste un tour : il consomme son jeu. Il n'avance pas la rotation, dont le cran compte les seuls tours à matchs : sinon, des paires sauteraient.
2. **Le desk désigne le survivant** parmi les joueurs des équipes, par un `GET` vers l'écran du verdict puis une confirmation (ADR-034). Un joueur sans équipe est refusé. La confirmation porte la version de la bataille et l'équipe annoncée : un autre téléphone qui a réglé entre-temps mène à l'écran de conflit, un joueur changé d'équipe à un refus.
3. **Une bataille gagnée compte une victoire**, au meilleur gain du barème (ADR-058), sans écart et sans défaite pour les autres équipes. Elle paie la prime d'un match gagné à chaque joueur de l'équipe.
4. **Le mur la montre** dans la vue des matchs : les équipes en lice, puis le survivant et son équipe. À sa publication, elle prend le mur si plus aucun match n'est à jouer ; sinon elle vient quand le dernier se règle. Son verdict tient le mur comme celui d'un match (ADR-030), jusqu'à « Match suivant » ou au coup d'envoi suivant. Annulée, elle ne retient jamais l'écran.
5. **La phase qui se ferme annule** une bataille sans survivant, comme un match en attente, et la page Direction la compte dans ce que la clôture annulera.

**Conséquences.** Une table, une migration. Le téléphone ne montre pas encore la bataille : le mur et la voix du desk suffisent pour une soirée. Le survivant est relu par #281 pour le titre « Gagnant des gagnants ».

## ADR-060 — Le slogan appartient à l'équipe, et tout membre l'écrit

**Contexte.** L'Olympiade de Noël (#275) s'ouvre sur une manche de slogans : chaque équipe trouve le sien en cinq minutes, puis la salle les départage par un vote (#280). Les équipes n'ont pas de capitaine (ADR-056).

**Décision.**

1. **Une phase Slogans** (`slogans`) s'ajoute au programme dans l'assistant. À son ouverture, le mur passe sur la vue Les slogans, et le desk passe au jour des équipes : il compose les équipes et lit les slogans.
2. **Le slogan est une colonne de l'équipe** (`team_team.slogan`, 140 caractères), pas une proposition par joueur : il n'y a qu'un slogan par équipe à voter.
3. **Tout membre l'écrit ou le remplace**, depuis l'onglet Slogan de son téléphone, et la dernière version gagne. Il n'y a pas de capitaine pour trancher, et l'équipe est autour de la même table. Un joueur sans équipe est refusé.
4. **Le desk le corrige**, sous les mêmes règles (une faute, un slogan déplacé).
5. **Le mur ne montre qu'une coche** par équipe, jamais le texte, qui se découvre au vote.
6. **Il s'écrit dès l'ouverture de la phase**, tant que la partie tourne. Le vote du slogan (#280) le fige à son ouverture.

**Conséquences.** Une migration de deux colonnes. Les autres membres voient le slogan en ouvrant l'onglet : il n'y a pas de poussée en direct vers les téléphones, le mur seul se repeint.

---

## ADR-061 — Le vote du slogan : 3 · 2 · 1 sur les slogans des autres, résultat secret

**Contexte.** Après les matchs d'équipe, la salle élit le meilleur slogan (#275, #280). Le vote du meilleur jeu (ADR-034) a déjà un bulletin 3 · 2 · 1 que les joueurs connaissent.

**Décision.**

1. **Une phase Vote du slogan** (`slogan_vote`) s'ajoute au programme dans l'assistant. À son ouverture, le mur passe sur la vue Le vote du slogan, et l'onglet Vote du téléphone mène au bulletin.
2. **Chaque joueur actif classe les slogans des autres équipes**, 3 points, 2, puis 1. Le bulletin est complet : trois slogans, ou tous ceux en lice s'il y en a moins. Le slogan de son équipe est refusé, et une équipe sans slogan n'est pas en lice. Un joueur sans équipe vote ; un spectateur ne vote pas : c'est la salle des équipes qui élit son slogan, et le mur compte « N votes sur M joueurs ».
3. **Le bulletin se réécrit** tant que la phase est ouverte (`CastSloganVote`). Le dépôt verrouille la phase (`PESSIMISTIC_WRITE`) : un bulletin ne passe pas sous une clôture. Réécrire efface les lignes du bulletin et les repose : comme pour `game_vote`, l'append-only est la règle du livre de comptes, pas du bulletin (exception assumée au principe 4 de doc/02).
4. **Le dépouillement** (`SloganTally`, pur) additionne les points ; à égalité, le plus de premières places, puis de deuxièmes. Une égalité parfaite partage la place ; le rang de l'équipe ne fixe que l'ordre d'affichage. Il ne se lit qu'à la cérémonie (#281), par `SloganVoteReaderInterface::ranking()`.
5. **Le mur montre les slogans et « N votes sur M »**, jamais qui mène. Avant l'ouverture du vote, la vue reste muette, même choisie par le desk : le texte se découvre au vote (ADR-060).
6. **À l'ouverture du vote, les slogans et les équipes sont figés** (`Event::slogansAreFrozen()`) : ni un membre ni le desk ne changent un slogan, et le desk ne déplace plus un joueur, dont les points iraient sinon à son nouveau slogan. L'écriture d'un slogan verrouille la phase du vote, comme le dépôt d'un bulletin.
7. **Le programme impose l'ordre** : un seul vote du slogan, après une phase Slogans. Le vote ne s'ouvre qu'avec au moins deux slogans déposés.
8. **Une table à part** (`team_slogan_vote`), dans le module Teams, et non le `game_vote` du meilleur jeu : le bulletin y pointe une équipe, pas un jeu, et les gardes ne sont pas les mêmes.

**Conséquences.** Une migration d'une table. L'export garde le dépouillement par équipe, sans les votants, comme pour le meilleur jeu.

---

## ADR-062 — Les titres de Noël, et l'ordre de la cérémonie choisi dans l'assistant

**Contexte.** L'Olympiade de Noël (#275) remet quatre titres, dans cet ordre : Meilleur slogan, Meilleur parieur, Équipe championne, Gagnant des gagnants (#281). Les règles d'une partie portent déjà la liste ordonnée de ses titres (`rules.titles`), mais seul le choix du mode du catalogue y touchait (#173).

**Décision.**

1. **Deux clés de plus** dans `TitleKey` : `best_slogan` lit le dépouillement du vote du slogan (#280), `winner_of_winners` le survivant de la dernière bataille réglée (#278), par un contrat Teams (`BattleSurvivorReaderInterface`). Leur règle est câblée dans l'enum, comme les cinq autres.
2. **Un titre de Noël sans son jeu n'est pas remis** : sans bulletin ou sans bataille réglée, `ComputeTitles` ne l'enregistre pas, et la cérémonie compte un titre de moins. Un « Non décerné » n'aurait pas de sens dans une partie qui n'a jamais eu ce jeu. Les cinq autres titres gardent leur « Non décerné ».
3. **L'organisateur choisit les titres et leur ordre** à l'étape des points de l'assistant : une case et un rang par titre. Les cases cochées s'enregistrent dans l'ordre des rangs ; un rang vide, non entier ou en double se refuse, et il faut au moins un titre.
4. **Le meilleur slogan a sa chorégraphie** : ses marches (chacune avec son slogan et ses joueurs) arrivent 3e, 2e, puis 1re, par des délais d'animation CSS posés par le gabarit. Un seul appui du desk, aucun état de plus côté serveur, et la page comme le fragment poussé se rendent pareil. doc/13-tickets.md §1 avait coupé cette chorégraphie pour les titres du week-end ; elle revient pour celui-ci seulement, parce que le slogan se lit à voix haute.
5. **Une égalité parfaite au slogan partage la marche** : toutes les équipes classées dans les trois premiers montent, et deux slogans premiers s'écrivent en grand, « ex æquo ». Le titre, lui, garde un seul vainqueur enregistré, la première équipe par rang de création : le palmarès et l'export la nomment. L'épique ne tranche pas au-delà des deuxièmes places.
6. **Le gagnant des gagnants a son écran** : son avatar, son nom, son équipe, le jeu. S'il y a eu plusieurs batailles réglées, la dernière désignée couronne.

**Conséquences.** Pas de migration : la clé de titre est un `varchar(32)`. Le choix du mode du catalogue remet toujours le titre de meilleur créateur quand les joueurs votent (#173) : un organisateur qui le décoche à l'étape 3 le retrouve s'il choisit ce mode à l'étape 4.

---

## ADR-063 — Le moment des paris : le desk ouvre les paris d'un match au mur, puis les ferme en le lançant

Supplante en partie [ADR-029](#adr-029--le-dimanche-se-tient-comme-le-samedi--un-jeu-déquipe-un-tour-choisi-au-desk) §1 (« les marchés d'un tour s'ouvrent ensemble ») et [ADR-057](#adr-057--chaque-jeu-choisit-son-mode-de-score-et-sil-ouvre-des-paris) §4 (le réglage passe dans l'annonce).

**Contexte.** Jusqu'ici, publier un tour d'équipes ouvrait d'un coup les marchés de tous ses matchs (ADR-029 §1). Au premier essai de l'Olympiade de Noël, la salle ne savait pas quand parier : rien ne l'y appelait, et le mur montrait le match du moment sans dire que son guichet était ouvert. Olivier veut un temps dédié avant chaque match : le mur affiche le moment des paris, chacun parie depuis son téléphone, puis le desk ferme les paris et lance le match (#294).

**Décision.**

1. **Le marché d'un match n'ouvre plus à la publication**, mais au moment des paris, quand le desk appuie sur « Ouvrir les paris au mur » (`OpenTeamMatchBets`, évènement `TeamMatchBetsOpened`). Betting écoute ce fait au lieu de `TeamMatchAnnounced`. `team_match` retient si son jeu ouvre des paris (`opens_bets`, figé à la publication) et quand le desk les a ouverts (`bets_opened_at`).
2. **Le moment des paris pose le mur** : Core accroche le mur à ce match (`followMatch`), qui devient le match que les téléphones mettent en tête. Le mur affiche « Paris ouverts » et « Pariez sur vos téléphones ! » ; la carte du public porte un badge « Paris ouverts » et son bouton « Parie sur ce match ». C'est le cinquième déclencheur qu'ADR-020 envisageait.
3. **Un seul geste ferme et lance** : « Fermer les paris et lancer le match » (le coup d'envoi, `KickOffTeamMatch`). Il vaut désormais pour tout match, en manches comme aux points ; un match en manches démarre toujours aussi à sa première manche.
4. **Un jeu sans paris n'a pas de moment des paris** : le desk propose directement « Lancer le match », et l'ouverture se refuse.
5. Les paris d'un match ne s'ouvrent **qu'une fois**, plus une fois le match lancé, et **pas pendant qu'un autre match se joue** : le mur quitterait son score, et son verdict reprendrait le mur en faisant tomber l'appel à parier des téléphones.
6. **Un match avec paris ne se saisit qu'une fois lancé** : la feuille cache la saisie jusqu'à « Fermer les paris et lancer le match ». Une première manche saisie trop tôt lancerait un match sur lequel personne n'a pu parier.

**Conséquences.** La migration marque comme ouverts les matchs déjà publiés qui ont un marché : une partie en cours ne se voit pas proposer d'ouvrir des paris qui le sont. Le coup d'envoi rend le mur à la file (`followMatch(null)`), comme avant. Le réglage « avec paris » du jeu se fige sur le match à la publication (`team_match.opens_bets`) au lieu de voyager dans `TeamMatchAnnounced`, qui le perd. Le guide du desk ajoute deux étapes à la phase des matchs : « Ouvrir les paris au mur », puis « Fermer les paris et lancer le match ».

---

## ADR-064 — Les équipes se composent en cartes et en touches

Supplante en partie [ADR-015](#adr-015--le-draft-se-tient-à-voix-haute--le-commissaire-saisit-les-équipes-au-desk) (« un sélecteur d'équipe par joueur »).

**Contexte.** Au premier essai de l'Olympiade de Noël, composer quatre équipes nommées avec une liste déroulante par joueur et un bouton « Affecter » était lent et peu lisible : on ne voyait pas les équipes se remplir. Olivier a choisi l'option « Cartes et touches », plutôt qu'un glisser-déposer ou qu'une liste simplifiée (#295).

**Décision.**

1. **« Sans équipe » en haut, puis une carte par équipe**, à sa couleur, avec son effectif et une puce par joueur. On touche un joueur (un lien qui le sélectionne, `?player=`), puis la cible « Placer X ici » de la carte où il va, ou de « Sans équipe » pour l'en sortir. Sans JavaScript : chaque touche est un lien ou un formulaire. Un capitaine ne se propose que vers son équipe, ou la sortie.
2. **« Répartir au hasard »** place les joueurs actifs encore sans équipe : un par un, dans un ordre tiré au sort, chacun dans l'une des plus petites équipes (`TeamSpread`). Les effectifs finissent à un joueur près quand il y a de quoi combler l'écart. Un capitaine sorti retourne d'abord dans la sienne.
3. **Une équipe se renomme sur sa carte** et garde ses joueurs, son rang et sa couleur. Un nom pris, casse comprise, se refuse. Le premier tour publié, les noms ne changent plus : les matchs, leurs marchés et le mur les portent.
4. **Les sections du draft** (taille d'équipe, capitaines tirés du classement) ne s'affichent que dans une partie qui a des duels et dont aucune équipe n'est nommée.
5. **Le même écran sert le week-end et Noël.** Pendant le vote du slogan, rien ne bouge : les puces ne se touchent plus, et la répartition comme le renommage se refusent.

**Conséquences.** Le sélecteur par joueur disparaît, et la contrainte `uniq_team_member_participant` reste le filet contre deux desks en même temps. Le guide de la phase Slogans décrit le geste. Pas de migration.

---

## ADR-065 — Le mode de partie « Jeux de Noël Lyve »

**Contexte.** L'Olympiade de Noël de la formation Lyve-in (#275) ne se montait que par la partie de test (`ChristmasFixtures`). Créée par l'assistant, une soirée de Noël demandait de défaire le programme de l'Olympiade, de saisir trois jeux et quatre titres, et elle gardait partout les mots des duels : la grille, le joker, les manches, le draft. Olivier a demandé un mode de partie qui porte tout cela, avec un tuto et une interface à sa mesure (#298).

**Décision.**

1. **Un mode par partie**, `Event::$mode` (`EventMode`) : l'Olympiade, par défaut, ou les Jeux de Noël Lyve. Il se choisit sur le formulaire de création, puis se lit à l'étape 1 et ne change plus. Pour changer de mode, on crée une autre partie.
2. **Le mode règle le départ et ce qui s'y refuse.** Une partie de Noël naît avec son programme (`Programme::christmas()`, calé sur ses dates), ses trois jeux réglés (`ChristmasCatalogue`, repris par `CatalogueEditorInterface::takeOverTheChristmasGames()`) et ses quatre titres (`ChristmasTitles::KEYS`). Les étapes suivantes restent modifiables, dans les limites du mode, tenues par les services et pas seulement par l'interface : les phases Duels et Vote du meilleur jeu ne s'y ajoutent pas (`Programme::refuseUnlessFitFor()`), un jeu en duel ou en manches ne s'y pose pas (`AddGame`), les joueurs n'y proposent pas de jeux (`EventSetup::chooseGamesMode()`), et seuls les titres qu'elle peut remettre s'y cochent (`EventSetup::titlesFor()`). Une partie relancée garde son mode.
3. **L'interface suit le programme.** Les écrans du desk, du mur et du téléphone lisent `Event::playsDuels()` et `Event::votesForBestGame()`. Sans duels : ni grille, ni joker, ni classement individuel, ni total, ni bascule 1v1, ni draft, ni vue de duel au mur (`MasterView::offered()`, refusée aussi en envoi), et « l'essentiel » du téléphone tient en trois cartes (points des équipes, jetons, programme). Sans vote du meilleur jeu : ni créateurs, ni minimum de trois jeux. Le mode ne se lit qu'où il dit autre chose que le programme : les mots et les choix de l'assistant, et la victoire d'équipe en un seul nombre (récap, « l'essentiel »).
4. **Une victoire d'équipe se règle en un nombre** à l'étape des points d'une partie de Noël : chaque score gagnant du barème des matchs le prend, chaque score perdant vaut 0, et `TeamsConfig::pointsForAWin()` le rend.
5. **Le guide du desk** ne propose le draft (taille, capitaines) qu'avec des duels. Sans duels, il fait vérifier les équipes, et il ne parle de manches que si un jeu d'équipe s'y joue.

**Conséquences.** Une migration (`core_event.mode`, `olympiade` pour les parties d'avant). La partie de test de Noël est en mode Jeux de Noël Lyve, et prend son programme (sans les heures), ses jeux et ses titres aux mêmes sources que l'assistant ; sa dernière phase s'appelle « Cérémonie ». Une Olympiade garde ses écrans, à des mots près :

- devenus neutres : « les matchs d'équipe sont terminés », « le classement des équipes s'ouvrira au premier match réglé », « Les matchs d'équipe » et « Générer les tours d'équipes » sur la page des équipes, « Demande au commissaire de te placer », et les aides des vues Classement (« les dix premiers de chaque classement ») et Draft (« les équipes, et qui reste à placer ») ;
- le récap de l'assistant gagne une ligne « Mode » ;
- une Olympiade où l'organisateur choisit les jeux, donc sans vote du meilleur jeu, ne montre plus aux joueurs « les cinq contraintes » d'un jeu à apporter, ni « Créateurs » au classement du desk.

---

## À trancher (décisions ouvertes)

| Sujet | Options | Échéance |
|---|---|---|
| `Buchholz` vs `Sonneborn-Berger` pour le départage | Buchholz (recommandé, plus simple à expliquer) | Étape 3 |
| Sentry ou équivalent auto-hébergé | Sentry SaaS (gratuit à ce volume) | Étape 6 |
