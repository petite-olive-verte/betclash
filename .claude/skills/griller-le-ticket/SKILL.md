---
name: griller-le-ticket
description: Fait interroger le ticket par un sous-agent adversarial avant d'écrire quoi que ce soit. Utiliser au début d'une itération sandcastle, juste après avoir ouvert la branche liée, et avant `rediger-la-spec`.
---

# Griller le ticket

Adapté de la skill `grilling` de Matt Pocock (MIT — voir `.claude/skills/NOTICE`).

L'originale interroge **un humain** : elle pose une question, attend la réponse, et
n'agit qu'une fois l'accord obtenu. Dans le conteneur sandcastle il n'y a personne
en face. Cette version-ci retourne le dispositif : **un sous-agent pose les
questions, tu y réponds**, ancré dans `doc/`. Ce que tu ne peux pas trancher seul
ne disparaît pas — ça devient un angle mort déclaré, que `rediger-la-spec` remonte
à l'humain.

L'intérêt du sous-agent est qu'il ne voit pas ton plan. Une auto-interrogation dans
un seul contexte produit les questions dont on a déjà la réponse ; celui-ci attaque
le ticket, pas ta solution.

## Ce que ça produit

Deux listes, gardées en contexte pour l'étape suivante. Rien n'est écrit sur le
disque, rien n'est publié ici.

1. **Les décisions tranchées** — chacune avec sa raison et, quand elle existe, la
   ligne de `doc/` qui la fonde.
2. **Les angles morts** — ce que tu as dû supposer parce que ni l'issue ni `doc/`
   ne le disent, ou parce que deux documents se contredisent.

## Déroulé

### 1. Charge le terrain

Lis l'issue en entier, commentaires compris (`gh issue view <n> --comments`), puis
les documents `doc/` que son sujet touche — la table de correspondance est dans
`.sandcastle/prompt.md`. `doc/13-tickets.md` toujours, `doc/12-glossaire.md` dès
qu'il faut nommer quelque chose.

**Un fait ne se demande pas, il se lit.** Toute question à laquelle `doc/` ou le
code répondent n'est pas une question : c'est une lecture que tu n'as pas faite.

### 2. Premier tour — laisse-toi attaquer

Lance **un** sous-agent `general-purpose` avec ce brief :

> Tu es l'avocat du diable sur un ticket de développement. On ne te demande ni
> solution, ni plan, ni encouragement : seulement les questions qui feraient mal.
>
> Voici l'issue : `<corps de l'issue + commentaires>`
>
> Le dépôt est BetClash — tournoi entre amis, duels, paris à cotes mutuelles en
> jetons virtuels. Sa documentation fait autorité et vit dans `doc/` ; lis ce qui
> touche à ce ticket, en commençant par `doc/13-tickets.md` (le plan MVP) et
> `doc/12-glossaire.md` (le vocabulaire).
>
> Rends **5 à 8 questions**, classées de la plus coûteuse à ignorer à la moins
> coûteuse. Cherche en priorité :
> - l'hypothèse que le ticket tient pour acquise sans la dire ;
> - le cas limite qui casse la règle métier (annulation en cours, égalité,
>   joueur qui se déconnecte, mise posée à la seconde où le marché ferme) ;
> - l'invariant menacé — le ledger est append-only, avec clé d'idempotence ;
> - la contradiction entre l'issue et `doc/`, ou entre deux documents ;
> - ce que le ticket laisserait dans un état à moitié fait s'il s'arrêtait au
>   milieu.
>
> Une question par ligne, sans préambule. Ne propose pas de réponse. N'invente pas
> de fonctionnalité que le MVP a coupée.

### 3. Réponds, par écrit

À chaque question, une réponse courte et **ancrée** : la ligne de `doc/` qui
tranche, ou le fichier source qui montre l'état des choses. Quand rien ne tranche,
écris-le franchement — « rien dans `doc/` ne le dit ; je suppose X parce que Y ».
C'est ça, un angle mort, et c'est plus utile qu'une réponse inventée.

Ta réponse peut être « hors périmètre » : le MVP coupe beaucoup de choses, et un
cas limite que `doc/13-tickets.md` renvoie à plus tard se ferme en une ligne.

### 4. Deuxième tour — fais attaquer tes réponses

Lance un **nouveau** sous-agent `general-purpose`, avec les questions **et** tes
réponses, et ce brief :

> Voici un échange de questions-réponses sur un ticket. Attaque les **réponses**,
> pas les questions.
>
> `<le tour 1, questions et réponses>`
>
> Repère : les réponses qui esquivent la question posée ; celles qui affirment
> sans citer `doc/` alors que `doc/` aurait pu trancher ; celles qui supposent
> quelque chose sans le dire ; celles qui se contredisent entre elles.
>
> Rends soit **1 à 4 questions de relance**, soit exactement `rien à ajouter`.

Réponds aux relances comme au tour 1.

### 5. Arrête-toi

Le grill s'arrête quand le sous-agent rend `rien à ajouter`, ou **au troisième
tour** — le plus tôt des deux. Trois tours suffisent : au-delà, les questions
portent sur des cas que le MVP a coupés.

Puis récapitule les deux listes de la section « Ce que ça produit ».

## Les règles

- **Tu n'écris pas de code pendant le grill.** Pas un fichier, pas un test. Le
  grill sert à savoir quoi construire ; l'écrire vient après la spec.
- **Un angle mort assumé vaut mieux qu'une certitude inventée.** Tu es seul à
  décider, mais tu n'es pas obligé de faire semblant d'être sûr.
- **Le grill ne rouvre pas le MVP.** Si une question mène à une fonctionnalité que
  `doc/13-tickets.md` a coupée, la réponse est « hors périmètre », et elle va dans
  les angles morts si elle mérite l'œil d'un humain.
- **Un ticket trivial mérite un grill court.** Si le premier tour ne produit que
  des questions dont `doc/` a la réponse noir sur blanc, réponds-y et passe à la
  suite : un seul tour est une fin légitime.

Ensuite, et seulement ensuite : `rediger-la-spec`.
