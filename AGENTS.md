# AGENTS.md

> Guide pour humains **et** agents (Claude/Copilot/Cursor/LLM) : conventions transverses, architecture, workflow.
> Objectif : code **lisible**, **testable**, **orienté métier**, API **robuste**.
>
> **Ne consigner ici que des règles transverses et des résumés.** Toute règle spécifique à une couche doit être écrite — en détail — dans le `AGENTS.md` de cette couche, jamais dans ce fichier.
>
> **Règles spécifiques à une couche** → fichier `AGENTS.md` du dossier correspondant (chargé à la demande) :
> - [`src/Domain/AGENTS.md`](src/Domain/AGENTS.md) — DDD, agrégats, Value Objects, events, règles métier
> - [`src/Application/AGENTS.md`](src/Application/AGENTS.md) — use cases, CQRS, Ports, handlers
> - [`src/Infrastructure/AGENTS.md`](src/Infrastructure/AGENTS.md) — adapters, Doctrine, mappers, index
> - [`src/Presentation/AGENTS.md`](src/Presentation/AGENTS.md) — API Platform, DTOs, State, sécurité

---

## Périmètre : ce service ne fait plus que l'identité

Le bounded context `Shop` — `Catalog`, `Customer`, `Ordering` — a été retiré au jalon 3. Il vit
désormais dans [`../service_shop`](../service_shop), sur MongoDB. Ne pas le réintroduire ici, même
partiellement : c'est ce service qui émet les JWT, et l'autre qui les valide.

### Ce service annonce, il ne commande pas

Depuis que le module `Shop` est parti, ce service **n'ordonne plus rien à personne**. Il publie des
faits publics sur un topic SNS — « ce compte a été créé », « ce compte a été supprimé » — et ignore
qui les écoute. `service_shop` en provisionne ses clients ; ce dépôt ne le sait pas et n'a pas à le
savoir.

C'est un renversement par rapport au jalon 3, où `ProvisionCustomerHandler` appelait un port nommé
d'après l'effet attendu chez l'autre (`provisionCustomer()`). Un tel nom fait fuiter le besoin du
consommateur dans l'émetteur, et un second consommateur l'aurait rendu faux.

**Ne pas revenir à un appel direct.** Si une lecture synchrone paraît un jour nécessaire, c'est le
modèle qu'il faut rediscuter, pas contourner — voir [`docs/integration_events.md`](docs/integration_events.md)
et `back_php/ARCHITECTURE.md`.

---

## Stack & versions

- **PHP** 8.4 (`declare(strict_types=1);` obligatoire dans tout fichier PHP)
- **Symfony** 7.4 · **API Platform** 4.4 · **Doctrine ORM** 3 + Migrations
- **Tests** : PHPUnit + DAMA DoctrineTestBundle
- **Qualité** : PHPStan, PHP-CS-Fixer, Rector, PHPCS, PhpMD
- Ne pas introduire de dépendances imposant PHP < 8, Symfony < 7 ou API Platform < 4.
- Utiliser les attributs PHP natifs (Doctrine mapping, API Platform Metadata, listeners/decorators Symfony).

---

## Commandes principales

Utiliser **`make`** — **tout s'exécute dans le conteneur `app`** (`docker compose exec app`).
Ne jamais lancer `composer`, `bin/console` ou `vendor/bin/*` directement sur l'hôte.

```bash
make install              # Build images, containers, vendors, cles JWT, init DB dev+test
make reinstall            # Recrée les DB dev+test (migrations, fixtures dev) sans rebuild
make up / make down       # Docker up/down (down-hard pour prune images/volumes)
make network              # Crée `en_develop_v3_php_edge` si absent (idempotent, appelé par `up`)
make jwt-keys             # Génère config/jwt/{private,public}.pem s'ils manquent, en 644
make bash-app             # Shell dans le conteneur applicatif
make console c="…"        # bin/console dans le conteneur
make logs s=app           # Logs d'un service

# Qualité
make stan                 # PHPStan
make phpcsfixer_dry       # PHP-CS-Fixer dry-run
make phpcsfixer_fix       # PHP-CS-Fixer auto-fix
make phpcs                # PHPCS
make phpmd                # PhpMD
make rector-dry / rector  # Rector dry-run / auto-fix

# Tests
make unit                         # Suite complète
make unit-filter f=ClassNameTest  # Test ciblé
make unit-suite s=<suite>         # Suite ciblée (voir table)
make unit-coverage                # Coverage HTML dans coverage/
make coverage-check               # Suite + garde-fou de couverture (aussi lancé par GrumPHP et la CI)
make coverage-baseline            # Réécrit coverage-baseline.json (la dette ne peut que baisser)
```

**Toute ligne de `src/` est couverte**, sauf exception écrite : `<exclude>` de `phpunit.dist.xml`
ou `@codeCoverageIgnore` pour le définitif, `coverage-baseline.json` pour la dette. GrumPHP refuse
le commit sinon. Règles, commandes et pièges : [`docs/coverage.md`](docs/coverage.md).

**La paire JWT n'est pas versionnée, et il n'en existe qu'une** : les tests fonctionnels signent
leurs jetons avec `config/jwt/private.pem` via `BaseTest::getToken()`, comme le fait le runtime.
Sur un clone frais, `make install` la génère ; sinon `make jwt-keys` suffit, et il est idempotent.
Les deux fichiers doivent rester lisibles par `www-data` (644) — une clé en 600 ou 640 fait
répondre **500** à `POST /api/auth/login`, en accusant la configuration.

### Topologie Docker

```text
front ──> gateway Kong :20800 ──> nginx (alias `service-identity`) ──> app  (php-fpm:9000)
          (back_php/gateway)      │                                    worker (Messenger)
                                  │                                        │
                                  └── réseau `en_develop_v3_php_edge` ─────┘
                                                                       ├─ database (postgres)
                                                                       ├─ rabbitmq · redis
                                                                       └─ mailer (mailpit:20907)
```

Dans `.env`, les hôtes sont les **noms de services** (`database`, `rabbitmq`, `redis`, `mailer`)
avec leurs ports internes ; les variables `*_EXPOSED_PORT` ne servent qu'à publier les
ports sur la machine hôte (accès depuis un client SQL, Mailpit, etc.). Ces ports-là sont publiés sur
**`127.0.0.1`** seulement : sur toutes les interfaces, les conteneurs de `service_shop` les
joindraient par la passerelle du bridge Docker, et la règle 2 ne tiendrait plus que par convention.

#### Une seule image, deux rôles

`app` et `worker` sont **le même artefact**, distingué par la variable `SUPERVISOR_ROLE` que lit le
`[include]` de `supervisor.conf` : `web` ne lance que php-fpm, `worker` ne lance que les
consommateurs Messenger (`async`, `domain_events`). Pas de cron : répliqué, le worker exécuterait
chaque tâche une fois par instance — voir `docs/docker_compose_architecture.md`. L'ancre YAML `&app_image` du `docker-compose.yaml`
garantit qu'ils désignent bien la même image.

Construire deux images pour un même code les ferait dériver en silence : **un worker qui ne tourne pas
sur le binaire testé est une classe de panne entière.** Ne pas séparer les Dockerfile.

Conséquence pratique : les workers se mettent à l'échelle indépendamment du web, et redémarrer les
consommateurs ne coupe plus le trafic HTTP.

#### `docker-compose.yaml` décrit le workload, l'override décrit le poste de dev

Le fichier de base ne contient que ce qui doit tourner partout. Ports publiés, bind mount du code,
Mailpit et le rattachement au réseau de la passerelle vivent dans `docker-compose.override.yaml`,
que Compose charge automatiquement en local et qu'un déploiement ne prend pas.

C'est ce qui remplace les anciens commentaires « Commenter la ligne suivante en production » : une
consigne qu'il fallait penser à appliquer est devenue une propriété du fichier. **Ne pas remettre de
réglage de développement dans le fichier de base.**

#### Le Dockerfile est multi-étages, et l'étape `prod` doit le rester

`base` → `vendor` → `prod` / `dev` / `ci`. L'étape `prod` est la cible par défaut ; `dev` n'est
sélectionnée que par l'override, `ci` que par `make ci-image` (image des jobs de `.gitlab-ci.yml`).

- **`nano`, `telnet`, `ping` ne sont que dans `dev` ; PCOV et Composer, dans `dev` et `ci`.**
  PCOV ne sert qu'à mesurer la couverture : il est éteint par défaut, et `bin/coverage` l'allume.
  **Le même pilote** en `dev` et en `ci`, jamais un autre : la baseline en dépend
  ([`docs/coverage.md`](docs/coverage.md)).
- **L'image de CI part de `base`, jamais d'un Dockerfile à part** : les tests tournent sur les
  extensions PHP de l'image déployée. L'ancien `docker/ci/` en avait dérivé en silence (cron lancé à
  chaque job, Xdebug actif, `php.ini` propre). Après toute modification de `base` : `make ci-image-push`.
- **L'image `:ci` du registre vieillit seule, et c'est `composer install` qui le dit.** `base` part du
  tag flottant `php:8.4-fpm`, mais l'image du registre n'est reconstruite qu'à la main. Or
  `roave/security-advisories` est verrouillé en `dev-latest` : dès qu'une version de PHP sort pour une
  faille, le job échoue sur « roave/security-advisories dev-latest conflicts with php … <8.4.27 »,
  alors que tout passe en local, où la base a été retirée entre-temps. **Le lock n'y est pour rien,
  ne pas y toucher** : `make ci-image` (qui tire la base avec `--pull`), vérifier la version de PHP
  dans l'image, puis `make ci-image-push`. Vécu le 22/10/2026 : image en 8.4.25, 8.4.27 exigée.
  L'image `prod` est dans le même cas : la reconstruire avec `--pull`.
- L'étape `vendor` lance `composer install --no-dev` **dans l'image**. Avant, `vendor/` étant exclu
  par `.dockerignore` et jamais installé, l'image ne contenait **aucune dépendance** : elle ne
  pouvait démarrer que grâce au bind mount de développement. Le symptôme était nul en local et total
  ailleurs.
- `assets:install` y est lancé avec **`APP_ENV=prod`**, et ce n'est pas décoratif : `.env` est exclu
  du contexte, donc sans lui le noyau démarre en `dev` et charge MakerBundle, que `--no-dev` vient de
  ne pas installer. Le build échoue alors sur un « class not found » sans rapport apparent.

#### Ni `container_name`, ni `fastcgi_pass` en dur sur `app` et `nginx`

Docker refuse de répliquer un service portant un `container_name`. Il n'en reste que sur les
singletons (`database`, `rabbitmq`, `redis`).

Le `fastcgi_pass` de nginx passe par une variable et le résolveur `127.0.0.11`. **Écrit en dur, le nom
est résolu une seule fois au démarrage** : toutes les répliques sauf une restent à zéro requête, sans
la moindre erreur. Mesuré : `151627 / 0 / 0` octets de logs avant correction, une répartition réelle
après. Vérification :

```bash
docker compose up -d --scale app=3
for c in $(docker compose ps -q app); do
  printf "%-40s %s
" "$(docker inspect --format '{{.Name}}' $c)" \
    "$(docker logs $c 2>&1 | grep -c 'GET /index.php')"
done
```

Compter des **lignes** d'access log, pas des octets : le volume dépend de l'état des caches, le nombre
de requêtes non.

#### Le réseau `en_develop_v3_php_edge`

Seul `nginx` le rejoint, sous l'**alias `service-identity`** — que la passerelle vise. Un alias
explicite est obligatoire : Compose déclare déjà `nginx` comme alias sur chaque réseau, or les deux
stacks ont un service nommé `nginx`, donc `nginx` y est ambigu.

Postgres, RabbitMQ et Redis restent sur le réseau par défaut : c'est ce qui garantit **par la
topologie**, et non par discipline, qu'aucun autre service ne joint cette base.

Le réseau est `external` : absent, `docker compose up` échoue. C'est `make network` (idempotent,
appelée par `make up`) qui le crée, pour que le service continue de **démarrer seul** sans dépendre de
la passerelle. Ne pas déplacer cette création dans le dépôt de la passerelle.

> Routage, cloisonnement et règles de la passerelle : `back_php/gateway/AGENTS.md`.
> Vue d'ensemble de la pile PHP : `back_php/ARCHITECTURE.md`.
> Détail du workload Compose : [`docs/docker_compose_architecture.md`](docs/docker_compose_architecture.md).

---

## Architecture (Clean Architecture + DDD)

```text
Presentation  →  Application  →  Domain
                     ↓
                  Ports (interfaces)
                     ↑
              Infrastructure (adapters)
```

### Règles d'or (dépendances)

- **Domain** : PHP pur uniquement. Aucune dépendance vers Application/Infrastructure/Presentation ni framework (Symfony, Doctrine, API Platform, Ramsey).
- **Application** : dépend de Domain + Ports. Jamais de Presentation/Infrastructure ni framework. **Orchestration uniquement, pas de logique métier.**
- **Infrastructure** : implémente les Ports. Dépend de Domain + frameworks. Jamais de Presentation.
- **Presentation** : expose l'API, parle à Application **uniquement via les Buses CQRS** + DTOs. Jamais d'accès direct aux repos/services Infrastructure ni aux implémentations concrètes des Ports.

**Ces règles sont vérifiées, pas seulement écrites** : `tests/Architecture/DependencyRule.php`
(PHPat, extension de PHPStan) les traduit en règles que `make stan` applique — donc GrumPHP à chaque
commit et la CI. Une violation sort comme une erreur PHPStan `phpat.<règle>`. Changer une règle de
dépendance, c'est changer **les deux** : le `AGENTS.md` de la couche et la méthode correspondante.
Ne jamais faire taire une violation par un `ignoreErrors` sans l'écrire comme écart connu dans le
`AGENTS.md` de la couche. Diagnostic et remèdes : skill `regle-dependance` (`back_php/.claude/skills/`).

### CQRS — mantra transverse

- Tout cas d'usage passe par `CommandBusInterface` (écritures) / `QueryBusInterface` (lectures).
- **« Toujours via le Bus, jamais via le Handler »** : aucun code hors Application n'appelle `handle()`.
- Découverte automatique par Messenger, avec convention obligatoire : `FooCommand` → `FooCommandHandler`, `BarQuery` → `BarQueryHandler`. Détails : [`src/Application/AGENTS.md`](src/Application/AGENTS.md).

### Structure des dossiers

```text
src/Domain/         Cœur métier pur, par module (Model/, ValueObject/, Event/, Exception/)
src/Application/    Cas d'usage & orchestration (UseCase/Command|Query, Port/, Shared/CQRS)
src/Infrastructure/ Adapters & implémentations (Persistence/, Service/, Notification/, Command/)
src/Presentation/   Interface HTTP/API (ApiResource/, Dto/, State/, Presenter/, Security/, Validator/)
tests/              Tests des couches, organisés de la même façon que le code source
```

---

## Conventions de code

- PSR-12 + conventions Symfony : indentation 4 espaces, 1 classe/fichier, types de retour explicites.
- Nommage : Classes/interfaces `PascalCase` · Méthodes/propriétés/paramètres `camelCase` · Constantes `UPPER_SNAKE_CASE` · Clés d'env/config `SNAKE_CASE`.
- Services `final` et `readonly` (handlers, providers, processors, adapters).
- `mixed` uniquement aux frontières (`ProcessorInterface`, `ProviderInterface`).
- Imports `use` explicites (pas de FQCN inline). Après un move/rename, vérifier et ajuster les `use` en haut de fichier.

---

## Tests — suites par périmètre

**`phpunit.dist.xml` est la référence et doit décrire l'intégralité de `tests/`.** Un `phpunit.xml`
local est gitignoré et peut le surcharger, mais une suite qui n'existerait que là-bas ne serait
jouée nulle part en CI — et l'oubli passerait pour un run vert.

Lancer la suite correspondante **avant chaque livraison** si le périmètre est touché
(`make unit-suite s=...`). L'arborescence de `tests/` reflète celle de `src/` ; seules les
correspondances suivantes ne s'en déduisent pas :

- `security.password_hashers` → `infra.adapter.hasher` ;
- `src/Presentation/Shared/Controller` (`GET /health`) → `api.health` ;
- schéma de la base (entités Doctrine, migrations) → `infra.persist`, qui couvre les repositories
  **et** l'inbox `processed_event`, **et** `infra.symfony.messenger.event`, qui écrit dans
  l'outbox.

Règles :

- **Un test hors de toute suite n'est jamais joué**, même par `make unit` : PHPUnit ne découvre que
  les répertoires et fichiers déclarés dans `<testsuites>`. Aucune erreur, aucun avertissement.
- **Toute nouvelle suite est déclarée dans `phpunit.dist.xml` et dans ce tableau, dans le même
  commit.** Même ordre dans les deux, pour qu'un écart saute aux yeux.
- **Un renommage de suite se reporte partout où elle est citée** : ce tableau, les `AGENTS.md` de
  couche, les commandes `make unit-suite s=…` documentées. Un nom obsolète fait échouer la commande
  sans rien dire du test qu'elle était censée lancer.
- **« Touche Postgres » = oui** : la suite écrit dans la base de test `shop_test` — nom historique,
  `POSTGRES_DB` suivi du suffixe `_test` de `doctrine.yaml` — et exige `make up` + `make install`.
  Une suite à « non » ne doit jamais en dépendre ; `api.health`, qui boote le noyau sans hériter de
  `BaseTest`, en est l'exemple.
- **Un fichier `*Test.php` abstrait** (`BaseTest`) n'appartient à aucune suite, et c'est normal.

| Suite | Répertoire | Touche Postgres |
|---|---|---|
| `appli.user` | `tests/Application/Unit/User/UseCase`, `tests/Application/Unit/User/Service` | non |
| `appli.shared` | `tests/Application/Unit/Shared` | non |
| `domain.shared` | `tests/Domain/SharedKernel/Unit` | non |
| `domain.user` | `tests/Domain/User/Unit` | non |
| `infra.api_platform` | `tests/Infrastructure/Unit/ApiPlatform`, `tests/Infrastructure/Integration/ApiPlatform` | non |
| `infra.adapter.hasher` | `tests/Infrastructure/Integration/Adapter/Hasher` | non |
| `infra.adapter.storage` | `tests/Infrastructure/Unit/Adapter/Storage`, `tests/Infrastructure/Integration/Adapter/Storage` | non |
| `infra.adapter.token` | `tests/Infrastructure/Unit/Adapter/Token` | non |
| `infra.messaging` | `tests/Infrastructure/Unit/Messaging`, `tests/Infrastructure/Integration/Messaging` | non |
| `infra.persist` | `tests/Infrastructure/Integration/Persistence` | **oui** |
| `infra.symfony.event_listener` | `tests/Infrastructure/Unit/Symfony/EventListener` | non |
| `infra.symfony.event_subscriber` | `tests/Infrastructure/Unit/Symfony/EventSubscriber` | non |
| `infra.symfony.messenger.cqrs` | `tests/Infrastructure/Unit/Symfony/Messenger/CQRS`, `tests/Infrastructure/Integration/Symfony/Messenger/CQRS` | non |
| `infra.symfony.messenger.event` | `tests/Infrastructure/Unit/Symfony/Messenger/Event`, `tests/Infrastructure/Integration/Symfony/Messenger/Event` | **oui** |
| `infra.symfony.messenger.failure` | `tests/Infrastructure/Unit/Symfony/Messenger/Failure` | non |
| `infra.symfony.messenger.transport` | `tests/Infrastructure/Unit/Symfony/Messenger/Transport`, `tests/Infrastructure/Integration/Symfony/Messenger/Transport` | non |
| `infra.symfony.security` | `tests/Infrastructure/Unit/Symfony/Security` | non |
| `infra.symfony.service.notification` | `tests/Infrastructure/Unit/Symfony/Service/Notification` | non |
| `pres.state.shared` | `tests/Presentation/Unit/State/Shared` | non |
| `pres.state.user` | `tests/Presentation/Unit/State/User` | non |
| `pres.translation` | `tests/Presentation/Unit/Translation` | non |
| `api.user` | `tests/Presentation/Api/User` | **oui** |
| `api.health` | `tests/Presentation/Api/Shared/HealthTest.php` | non |
| `api.jwt` | `tests/Presentation/Api/Shared/JwtAuthenticationTest.php` | non |
| `tooling.coverage` | `tests/Coverage` | non |
| `tooling.env` | `tests/Environment` | non |

C'est l'usage réel qui classe une suite, pas les imports :
`infra.adapter.hasher`, `infra.symfony.messenger.cqrs` et `api.health` bootent le noyau sans toucher
la base.

Vérification — aucun fichier de test hors suite, stack démarrée :

```bash
docker compose exec -T app vendor/bin/phpunit --list-test-files \
  | grep -oE 'tests/.*Test\.php' | sort -u > /tmp/phpunit_listed.txt
find tests -name '*Test.php' | sort | comm -13 /tmp/phpunit_listed.txt -
# seul tests/Presentation/Api/BaseTest.php (abstraite) doit sortir
```

- Les suites API (`api.*`) sont exécutables dès que la stack Docker tourne et que la DB de test
  est initialisée (`make up` + `make install`) : elles émettent de vraies requêtes HTTP in-process
  contre `shop_test`. Sans conteneurs ni DB de test, elles échouent en bloc — vérifier
  `docker compose ps` avant d'en conclure quoi que ce soit.
- **`Unit/` vs `Integration/`, sous la couche** : l'arborescence de `tests/` reproduit celle de `src/`,
  et c'est **à l'intérieur** de chaque couche que la distinction se fait — `tests/Application/Unit/`,
  `tests/Infrastructure/Unit/`, `tests/Infrastructure/Integration/`. Il n'existe pas de `tests/Unit/`
  ni de `tests/Integration/` à la racine. Un test qui boote le kernel Symfony, touche la DB ou lit le
  conteneur DI est un test d'**intégration** ; `Unit/` n'accueille que des
  `PHPUnit\Framework\TestCase` sans kernel (doubles pour toutes les dépendances). Seule
  `Infrastructure` a aujourd'hui un dossier `Integration/`.
- Ne pas ajouter de tests dans les dossiers exclus de `phpunit.dist.xml` (`<exclude>`) ; placer un
  nouveau test dans une suite existante, ou déclarer une nouvelle suite selon les règles ci-dessus.
- DB de test dédiée, initialisée par `make install` — ne **jamais** réutiliser la DB de dev pour les tests.

---

## Git & PR workflow

- Branches : `main` (stable), `feat/*`, `fix/*`, `chore/*`.
- La branche `main` est protégée : avant tout commit local, créer et utiliser une branche
  dédiée (`feat/*`, `fix/*` ou `chore/*`) adaptée au périmètre.
- Commits : sujet impératif ≤ 70 chars (« Add … », « Fix … », « Refactor … »). Body pour contexte, breaking changes, décisions d'architecture.
- Ne jamais committer de secrets (`.env`, `makefile.conf`, secrets CI). `.env.test` = valeurs par défaut test uniquement.
- `.env` est l’unique configuration locale, ignorée par Git ; `.env.dist` est son modèle complet et versionné.
- **Ce qui va dans `.env`, et ce qui n'y va pas** : l'environnement porte ce qui change d'un
  déploiement à l'autre (hôtes, ports, DSN, URL, identifiants, secrets) ; une règle du produit
  (borne, durée de vie, nombre d'essais) a une valeur fixe dans `config/services/parameters.yaml`.
  `.env.dist` déclare toutes les variables lues, et rien d'autre ; le `.env` local en a exactement
  les clés. Vérifié par la suite `tooling.env` (`tests/Environment/EnvironmentVariablesTest.php`),
  donc à chaque commit.
- Si les ports/services Docker changent : mettre à jour **à la fois** `.env`, `.env.dist` ET `docker-compose*.yml`.

---

## Performance & observabilité

- Collections toujours paginées.
- Éviter N+1 (joins, fetch modes, DTO read model).
- Cache Symfony si pertinent.
- Logs structurés et corrélables (request ID si possible).

---

## Documentation

- `README.md` : quickstart, env, commandes, architecture courte.
- `docs/` : références techniques (`CQRS_messenger.md`, `domain_events.md`) et **audits** d'architecture datés, `docs/audits/AAAA-MM-JJ-architecture.md` (instantanés **non normatifs**, jamais réécrits — les règles font foi dans les `AGENTS.md` ; produits par le skill `audit-archi`, qui compare chaque audit au précédent).
- `docs/config/` et `docs/src/` **reflètent l'arborescence du code** : la doc d'un fichier vit au
  même chemin, avec l'extension `.md` — par exemple
  [`docs/config/packages/messenger.md`](docs/config/packages/messenger.md), qui explique chaque
  option de `config/packages/messenger.yaml` et pourquoi elle a cette valeur.

---

## Git et hygiene

- Convention Git locale : pour committer, utiliser `git cm "<message>"`; pour pousser, utiliser `git ps && git f`.
- GitLab est le seul dépôt distant. GitHub est alimenté par le miroir GitLab : ne jamais y pousser directement.

---

## Checklist architecture (transverse)

- [ ] `make stan` vert : il porte la règle de dépendance (`tests/Architecture/DependencyRule.php`) —
      Domain pur, Application sans framework, Infrastructure sans use case ni Presentation,
      Presentation par les Buses seulement.
- [ ] Chaque Port Application a son implémentation dans Infrastructure avec binding dans `config/services.yaml`.
- [ ] `declare(strict_types=1);` dans tout nouveau fichier PHP.
- [ ] `make stan` et `make phpcsfixer_dry` passent ; suite(s) de tests concernée(s) vertes.
- [ ] `make coverage-check` vert : aucune ligne nouvelle sans test, et `coverage-baseline.json`
      n'a pas monté sans raison écrite dans la MR.
- [ ] Aucun réglage de développement (port publié, bind mount) dans `docker-compose.yaml` —
      il décrit le workload ; l'override décrit le poste.
- [ ] Ni PCOV ni Composer dans l'étape `prod` du Dockerfile.
- [ ] Aucun `container_name` sur `app`, `worker` ou `nginx` — ils doivent rester réplicables.
- [ ] `app` et `worker` partagent la même image (ancre `&app_image`), jamais deux Dockerfile.
- [ ] `nginx` joint `en_develop_v3_php_edge` sous l'alias `service-identity`, et **lui seul** y est rattaché.
- [ ] `make up` fonctionne sans que la passerelle ait jamais tourné (le service démarre seul).
- [ ] Les avatars vont dans le bucket S3, jamais sur le disque ; en dev, l'émulateur `s3` reste sur
      le réseau par défaut de la stack, et nginx n'en relaie que les GET. Aucune suite ne dépend
      d'un S3 (`InMemoryAvatarStorage` en test).
- [ ] `session: false` dans `framework.yaml`, **y compris en test** : le service est sans état (JWT),
      une session écrirait sur le disque local d'une seule réplique.

> Checklists détaillées par couche : voir le `AGENTS.md` de chaque dossier.
