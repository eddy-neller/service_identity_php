# Couverture des tests : le garde-fou

> **En bref.** À chaque commit (GrumPHP) et dans la CI, toute la suite tourne avec couverture, puis
> `bin/coverage-check` exige que **chaque ligne exécutable de `src/` soit couverte**. Deux sortes
> d'exceptions seulement, toutes deux écrites dans le dépôt : les exceptions **définitives**
> (code qui n'est pas de la production, déclaré dans `phpunit.dist.xml` ou par
> `@codeCoverageIgnore`), et la **dette** (code de production pas encore testé, listée fichier par
> fichier dans `coverage-baseline.json`), qui ne peut que baisser.
>
> Sources : [`bin/coverage`](../bin/coverage), [`bin/coverage-check`](../bin/coverage-check),
> [`tests/Coverage/CoverageGate.php`](../tests/Coverage/CoverageGate.php),
> [`coverage-baseline.json`](../coverage-baseline.json).

## Ce que le garde-fou refuse

| Situation | Verdict |
|---|---|
| Un fichier absent de la baseline a une ligne non couverte | **refusé** — tout code nouveau est couvert à 100 % |
| Un fichier de la baseline a plus de lignes non couvertes que tolérées | **refusé** — la dette ne grossit pas |
| Un fichier de la baseline a **moins** de lignes non couvertes que tolérées | **refusé** — baisser l'entrée (`make coverage-baseline`) |
| Une entrée de la baseline désigne un fichier qui n'est plus mesuré | **refusé** — retirer l'entrée |
| Rapport absent ou vide (pas de pilote de couverture) | **refusé** — jamais lu comme « tout est couvert » |

La troisième ligne est voulue. Une baseline plus large que la réalité laisserait une marge : le
test ajouté aujourd'hui servirait à cacher la ligne non testée de demain, sans que rien ne le
signale.

## Où mettre une exception

1. **Un dossier entier qui n'est pas du code de production** → `<exclude>` du `<source>` de
   `phpunit.dist.xml`, avec un commentaire qui dit pourquoi. Aujourd'hui : les fixtures de dev,
   seulement.
2. **Une ligne ou une méthode intestable** → `@codeCoverageIgnore` (ou le couple
   `// @codeCoverageIgnoreStart` / `// @codeCoverageIgnoreEnd`), avec la raison sur la même ligne
   ou juste au-dessus. PHPUnit retire ces lignes du rapport.
3. **Du code de production pas encore testé** → c'est de la dette, pas une exception : il reste
   dans `coverage-baseline.json`, qui se régénère par `make coverage-baseline`. La relecture du diff
   de ce fichier est le contrôle : une entrée qui **monte** dans une MR doit se justifier.

## Commandes

```bash
make coverage-check      # toute la suite avec couverture, puis le garde-fou
make coverage-baseline   # idem, puis réécrit coverage-baseline.json d'après la mesure
make unit-coverage       # rapport HTML dans coverage/, pour trouver les lignes
```

`bin/coverage` est **le seul point d'entrée** : `make`, GrumPHP (tâche `phpunit_coverage`, qui
remplace la tâche `phpunit`) et le job `phpunit` de la CI l'appellent tous. Mesurer autrement à un
seul de ces endroits, c'est obtenir un autre chiffre, et une baseline juste en local refusée en CI.

## Pièges déjà payés

- **Le cache du conteneur doit être chaud avant la mesure.** `getSubscribedEvents()` ne tourne
  qu'à la compilation du conteneur : cache froid (la CI, toujours), ces lignes passent pour
  couvertes ; cache chaud (le poste de dev, presque toujours), non. Même révision, deux mesures.
  `bin/coverage` lance donc `cache:clear` d'abord, qui le reconstruit puis le réchauffe : le code
  qui ne tourne qu'à la compilation n'est jamais compté comme testé.
- **Le cache de `test` ne se met jamais à jour seul.** L'environnement tourne en `debug=false` :
  Symfony n'y surveille aucun fichier. Après un changement de branche, l'ancien conteneur décrit
  encore l'autre — vécu le 2026-12-15 dans community, deux erreurs `Class "…MemberResource" does
  not exist` sur une branche qui n'avait jamais eu cette classe. `cache:warmup` complète un cache
  périmé sans le jeter ; c'est pourquoi `bin/coverage` lance `cache:clear`. Pour un `make unit`
  après un `git switch` : `make console c="cache:clear --env=test"`.
- **Le même pilote partout : PCOV.** Il a remplacé Xdebug le 2026-12-17 : plus rapide (mesuré dans
  identity, la suite passe de 9,2 s à 6,0 s, contre 5,1 s sans couverture), et le débogueur ne
  servait plus. Les images `dev` et `ci` embarquent PCOV, éteint, et `bin/coverage` l'allume par
  `pcov.enabled=1`. Après une montée de version de PCOV dans `dev`, reconstruire l'image `ci`
  (`make ci-image-push`).
- **OPcache est coupé pendant la mesure** (`opcache.enable_cli=0`). Son optimiseur remplace des
  `continue;` par des sauts directs, que PCOV ne voit plus : une branche jamais testée échappait au
  garde-fou. Et il ignore les fichiers écrits depuis moins de deux secondes : une même révision
  pouvait donner deux mesures. OPcache coupé, PCOV compte exactement les mêmes lignes que Xdebug
  (vérifié le 2026-12-17 sur identity, shop et community), sans être plus lent.
- **Un fournisseur de données n'est pas mesuré.** PHPUnit ne collecte pas la couverture pendant un
  `#[DataProvider]` : un objet construit là semble jamais construit. Le construire dans le test
  (le fournisseur rend une closure) — voir `tests/Domain/User/Unit/Exception/UserDomainExceptionTest.php`.
- **Une exclusion périmée masque plus qu'elle ne le dit.** L'ancien `<exclude>` listait des
  dossiers déplacés depuis (`src/Infrastructure/EventListener`…) et d'autres bien testés. Il
  cachait aussi leurs **dépréciations** : avec `ignoreIndirectDeprecations`, PHPUnit ne signale
  que celles qu'appelle du code du `<source>`. En le retirant, celle d'`AccessDeniedException`
  dans `UserMeSecurityTrait` est apparue.

## Où en est la dette

`coverage-baseline.json` en est la seule mesure à jour : ce document n'en recopie pas les
chiffres, qui vieilliraient au premier test ajouté. Au départ (2026-12-15), `src/Domain` et
`src/Application` sont à 100 % ; la dette est en `Infrastructure` (adaptateurs Doctrine,
*listeners* Symfony, transports Messenger) et, pour quelques lignes, en `Presentation`.

### À traiter plus tard : couvrir l'Infrastructure

**Décidé le 2026-12-15, pas encore fait.** `src/Infrastructure` est à 94,2 % : c'est toute la
dette restante (14 fichiers, 53 lignes). Le garde-fou l'empêche de grossir, mais d'ici là, ces
lignes peuvent casser sans qu'un test le dise. Par exemple, si `SendEmailMessageHandler`
n'envoyait plus rien, aucun test ne passerait au rouge : aucun ne l'exécute.

La cible : `src/Infrastructure` à 100 %, la baseline vide. Une ligne qu'on ne peut vraiment pas
tester devient une exception définitive (`@codeCoverageIgnore` et sa raison), jamais une entrée
qu'on garde dans la baseline.

| Groupe | Lignes | Piste |
|---|---|---|
| `UserEntity` | 11 | **Chercher le code mort d'abord.** `getFullname`, `setFirstname`, `setLastname` et `getPreferredLang` n'ont aucun appelant dans `src/`, `config/` ni `templates/` (vérifié le 2026-12-15). Doctrine hydrate par réflexion, sans passer par les setters. |
| `DoctrineUserRepository` | 7 | Filtres et tri de liste : champ hors liste blanche, direction invalide (`infra.persist`, base). |
| `LastModifiedListener` | 9 | Collection vide, élément sans date, objet sans `getUpdatedAt()` : un test unitaire. |
| `SendEmailMessageHandler` | 7 | Handler jamais exécuté : un test unitaire avec un mailer simulé. |
| `JwtSubscriber`, `JwtAuthVersionSubscriber` | 8 | Seulement `getSubscribedEvents()` : un test qui en vérifie le contenu. |
| Transports Messenger tolérants | 5 | `getMessageCount()` et le retour de la base ou du broker. |
| `eraseCredentials()` ×2, et 4 lignes isolées | 6 | `eraseCredentials()` est imposée par l'interface et vide : candidate à `@codeCoverageIgnore`. Les autres se couvrent une à une. |

**Par où commencer :** le détail ligne à ligne vient de `make unit-coverage` (rapport HTML). Traiter
le code mort de `UserEntity` en premier, puis les tests unitaires sans base. Lancer
`make coverage-baseline` à chaque groupe couvert : l'entrée correspondante doit disparaître de la
baseline, sans qu'aucune autre ne monte.

**Pièges déjà payés :**
- ne pas compter sur un cache froid pour couvrir `getSubscribedEvents()` : `bin/coverage`
  préchauffe le cache précisément pour qu'il ne compte pas ;
- construire les objets dans le test, pas dans le `#[DataProvider]`, qui n'est pas mesuré ;
- avant de tester une méthode, vérifier qu'elle sert : `FileInterface` portait deux méthodes mortes
  (commit `844c8d4`).
