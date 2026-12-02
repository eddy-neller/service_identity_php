# Presentation Layer – API / HTTP

> **But** : exposer l'API, valider, sécuriser et transformer les données.
> Couche `src/Presentation/`. Règles transverses : voir `AGENTS.md` racine.

---

## Rôle & dépendances

- Gère : ressources API Platform, DTOs d'entrée (Input), Processors / Providers, Presenters, validators, sécurité.
- Peut dépendre de :
  - `CommandBusInterface`, `QueryBusInterface`, DTOs Application (Commands/Queries/Outputs),
  - Domain uniquement pour les **constantes publiques** de Value Objects,
  - Symfony (validation, sécurité, sérialisation), API Platform.
- Ne doit **pas** dépendre de : repositories Doctrine, services `src/Infrastructure/*` (hashers, FS, …), implémentations concrètes des Ports.
  - **Exception** : `stateOptions: new Options(entityClass: ...)` dans `#[ApiResource]` peut référencer une entité Doctrine — couplage imposé par l'ORM bridge d'API Platform, acceptable **uniquement** pour ce paramètre `entityClass`.
- Vérifié par `DependencyRule` (`make stan`), trois règles :
  - `testPresentationTalksToApplicationThroughBuses` — d'Application, seuls `Shared\CQRS`, les Commands/Queries
    (pas leurs handlers), les read models, `Shared\Messenger\Message` et deux Ports : `FileInterface`,
    `AvatarUrlResolverInterface`. Une constante dont la Presentation a besoin vit sur la Query, pas sur un
    Port (`DisplayListUserQuery::SORT_FIELDS`).
  - `testPresentationIgnoresInfrastructure` — exclut les seuls dossiers `ApiResource/`, pour `entityClass`.
  - `testPresentationNeverBuildsDomainObjects` — du Domain, seuls les `ValueObject` sont visibles. PHPat ne
    distingue pas `RoleSet::ROLE_ADMIN` de `RoleSet::fromArray()` : l'appel de factory reste à chercher à la
    main (skill `regle-dependance`).

---

## Flux typique

**Écriture** (POST/PUT/PATCH/DELETE) :
```
HTTP Request → Input DTO (validation) → Processor → Command → CommandBus → Handler → Domain/Ports → Read model → Presenter → Output DTO
```

**Lecture** (GET/collection) :
```
HTTP Request → Provider → Query → QueryBus → Handler → Read model → Presenter → Output DTO
```

---

## Structure recommandée

```text
src/Presentation/
├── User/
│   ├── ApiResource/   # Endpoints API Platform (opérations seulement, aucune propriété exposée)
│   ├── Dto/           # Contrat HTTP par sous-domaine : *Input (+ validation) et *Output
│   ├── State/         # Processors / Providers (CQRS côté API)
│   ├── Presenter/     # Read model → Output DTO, un presenter par Output
│   ├── Security/      # Traits & helpers de sécurité
│   └── Validator/     # Validateurs personnalisés Symfony
└── Shared/
    ├── Adapter/       # SymfonyFileAdapter → FileInterface
    └── State/         # Providers/Processors génériques
```

---

## Providers / Processors (State)

- Valider le type de `$data` (ou la présence des `$uriVariables`) et lever `LogicException(PresentationErrorCode::INVALID_INPUT->value)` si incohérent.
- Construire un `...Command` / `...Query` et dispatcher via les Buses (`CommandBusInterface` / `QueryBusInterface`) — **jamais** d'appel direct à `handle()`.
- Convertir le read model renvoyé par le Bus en Output DTO via son Presenter (ex. `UserOutputPresenter::toOutput()`).
- Presentation ne crée ni n'injecte de Handlers.
- La logique de **rendu** (mapping/formatage) se fait ici (Presenter), **pas** dans un handler Application.

---

## Validation & Sécurité

- Validation dans les DTOs Presentation (`Assert\*`, validators custom) — côté HTTP uniquement, **pas de logique métier**.
- Les Value Objects Domain ne sont autorisés dans Presentation **que pour leurs constantes publiques** : rôles dans les expressions de sécurité, choix Symfony (`Assert\Choice`) ou valeurs par défaut API. Presentation ne construit, ne type ni ne transporte jamais une instance de VO Domain (`new`, `from*()`, propriété/paramètre/retour typé VO).
- Les Inputs et les `Command`/`Query` restent scalaires (sauf exceptions transverses explicitement admises, comme `Pagination` et `FileInterface`) ; la conversion scalaire → VO et la validation des invariants métier se font dans le handler Application.
- Sécurité : `security` / `security_post_denormalize` sur les opérations API Platform ; `Security` Symfony dans les Processors/Providers si besoin.
- Endpoints `/me` : utiliser `UserMeSecurityTrait` (garantit 401/403 correct, entry point JWT) — ne pas lever d'exception HTTP directe.
- Rôles centralisés via `RoleSet` (ex. `RoleSet::ROLE_ADMIN`) dans les expressions `security`.

---

## API Platform

- `shortName` sur `#[ApiResource]`, `name` stable sur chaque `Operation`.
- UUID : `App\Presentation\RouteRequirements::UUID` pour les paramètres `{id}`.
- **Variable d'URI ≠ identifiant de la ressource** : si l'`uriTemplate` a une variable qui ne correspond pas à l'identifiant (ex. `/cart/items/{productId}` sur `ShopCart` identifié par `id`), API Platform génère par défaut une `uriVariable` nommée `id` → `InvalidIdentifierException` → **404 « Invalid uri variables »**. Déclarer alors explicitement : `uriVariables: ['productId' => new Link(fromClass: SelfResource::class, identifiers: ['productId'])]`. La propriété (`productId`) n'existant pas sur la ressource, aucune transformation n'est tentée et la valeur brute (string) arrive dans le Processor/Provider. Ajouter aussi `read: false` quand l'opération n'a ni `provider` ni `stateOptions` (cible résolue par le Processor, ex. via le client courant).
- Endpoints sécurisés : `security` + OpenAPI `security: [['ApiKeyAuth' => []]]`.
- Pagination : `PaginatedCollectionProvider` → attributs Request `_total_items` / `_total_pages` → `PaginationHeaderListener` produit `X-Total-Count` / `X-Total-Pages`. **Ne pas recalculer/poser manuellement** ces headers.
- Pas d'endpoints hors API Platform si `ApiResource` + `Provider/Processor` suffit.
  - **Seule exception : `GET /health`** (`Shared/Controller/HealthController`), contrôleur Symfony.
    Une sonde doit dépendre du moins de choses possible : hors préfixe `/api`, hors OpenAPI, sans
    sérialiseur ni provider, sans aucune dépendance d'infrastructure. Même contrat dans `service_shop`.
    Test : suite `api.health`, qui n'hérite pas de `BaseTest`.

---

## Contrat HTTP : Inputs et Outputs

Le contrat d'un sous-domaine (`Auth`, `Onboarding`, `Account/Me`, `UserManagement`…) vit dans
`Dto/<sous-domaine>/`, entrées **et** sorties : `*Input` pour ce que le client envoie, `*Output` pour
ce qu'il reçoit. La classe `#[ApiResource]` ne porte que ses opérations, jamais de propriété exposée.

- **Un Output par forme distincte, pas un par opération.** Deux opérations d'un même sous-domaine
  qui renvoient la même forme partagent leur Output (`UserOutput` pour get, post et patch de
  `UserManagement`). Dès qu'une forme diffère, elle a sa classe : `UserListItemOutput`
  (collection, sans `nbLogin`) et `UserAvatarOutput` (`avatarUrl` seul) à côté de `UserOutput` ;
  `UserMeAvatarOutput` à côté de `UserMeOutput`. On ne fait pas varier un Output par des groupes.
- **Jamais d'Output partagé entre sous-domaines**, même à l'identique : c'est ce qui permet de faire
  évoluer la réponse admin sans vérifier qu'elle ne fuit pas dans `/me` ou dans l'inscription
  publique. Ne pas factoriser les propriétés communes dans un trait ou une classe parente, cela
  recréerait ce couplage.
- **Un Presenter par Output**, dans `Presenter/<sous-domaine>/`, méthode `toOutput()`.
- **Pas de groupes de sérialisation.** Aucun `#[Groups]`, aucun `normalizationContext` /
  `denormalizationContext` à groupes : le contexte n'en porte pas, donc le sérialiseur
  (dé)sérialise **toutes les propriétés publiques** du DTO. La classe *est* le contrat.
  - Corollaire : une propriété publique ajoutée à un Input devient écrivable par le client, ajoutée
    à un Output, elle part dans la réponse. Un DTO ne porte jamais d'état interne.
  - Faire varier la forme selon le contexte (opération, rôle, item / collection) = **une autre
    classe**, jamais un groupe. Une ressource réservée aux admins se protège par `security` sur
    l'`#[ApiResource]`.
  - Pourquoi : jusqu'au 2026-12-02, un décorateur `AutoGroup` posait des groupes dérivés du
    `shortName` et du nom d'opération. Une fois chaque DTO réduit à un seul usage, il ne filtrait
    plus rien et n'apportait que deux pannes silencieuses : une propriété sans groupe disparaissait
    de la requête ou de la réponse, et renommer une opération vidait un Input dont le groupe
    contenait son nom (vécu : `users-register-*` → `users-onboarding-*`, 422 « should not be blank »,
    vu par la seule suite `api.user`). Ne pas le réintroduire.

---

## Uploads & fichiers (multipart)

- Déclarer `inputFormats: ['multipart' => ['multipart/form-data']]` et documenter le `RequestBody` OpenAPI (`format: binary`).
- Désérialisation via `MultipartDecoder` + `UploadedFileDenormalizer`.
- URLs fichiers : passer par `AvatarUrlResolverInterface`, sans calcul d'URL à la main dans les ressources.
- Adapter `File|UploadedFile` → `FileInterface` via `SymfonyFileAdapter` **avant** d'appeler Application — ne jamais faire transiter `UploadedFile` dans Application/Domain.

---

## Tests Presentation

Suites : `pres.state.sendmail`, `pres.state.shared`, `pres.state.user` ; API (exécutables si la stack Docker tourne, cf. `AGENTS.md` racine) : `api.user`, `api.health`.

- Ne jamais modifier `tests/Presentation/Api/BaseTest.php` pour faire passer un test API spécifique. Ce helper est transverse. Le faire si demande explicite de refactor global de `BaseTest`.
- Tests API : ne pas utiliser `ApiTestCase::findIriBy()` pour résoudre l'IRI d'une fixture quand les `ApiResource` Presentation sont séparées des entités Doctrine (`stateOptions: entityClass`). API Platform reçoit alors l'entité Doctrine, qui n'est pas une ressource exposée, et peut générer une IRI Skolem (`/.well-known/genid/...`). Résoudre l'entité avec `getInstance(...)`, asserter son type, puis construire l'IRI attendue depuis la route API réelle (`self::URL_API_OPE . '/' . $entity->getId()->toString()`). `findIriByHttp()` reste réservé aux cas où la valeur recherchée dépend réellement du rendu HTTP, notamment les champs traduits.

### Conventions de test (à suivre pour tout nouveau test)

Tout nouveau test de State **doit** reproduire les conventions des tests existants (`State/User`, `State/SendMail`). Ne pas réinventer un autre style.

- **Test unitaire pur** : `final class …Test extends PHPUnit\Framework\TestCase` (pas de `KernelTestCase`/conteneur). Namespace = miroir de `src/` (cf. règle d'arborescence ci-dessous).
- **Doubles** :
  - **Mocker** les Buses (`CommandBusInterface`, `QueryBusInterface`) et l'`Operation`.
  - **Instancier les vrais collaborateurs** `CurrentCustomerResolver` et les `Presenter` (ne **pas** les mocker) : ils font partie du comportement à vérifier.
  - `Security` mocké/stub ; utiliser `CustomerUserTrait::createUser($uuid)` pour les endpoints `/me`.
  - `createMock(...)` quand on pose des attentes ; `createStub(...)` sur les chemins négatifs où le collaborateur ne doit pas être sollicité.
  - Verrou systématique dans `setUp()` : `$this->operation->expects($this->never())->method('getName');`.
- **Assertions sur le dispatch** : via `willReturnCallback`, vérifier dans la closure (1) `assertInstanceOf(…Command|…Query::class, $arg)`, (2) l'égalité des Value Objects avec `->equals(…)` (jamais `assertSame` sur deux VOs), (3) `assertSame` sur les scalaires. Quand un même Bus reçoit plusieurs messages (ex. résolution du client + requête métier), brancher sur `instanceof` et `exactly(N)`.
- **Cas couverts par State** : au minimum le **chemin nominal** (résultat = bonne `Resource` + champs clés mappés) **et** chaque **chemin d'erreur** levant `LogicException(PresentationErrorCode::INVALID_INPUT->value)` (`expectException` + `expectExceptionMessage`). Sur les chemins d'erreur, asserter que les Buses **ne sont pas** appelés (`expects($this->never())->method('dispatch')`).
- **Garde d'`uriVariable` identifiante** : valider l'identifiant brut avec `!is_string($raw) || '' === $raw` (rejette à la fois le non-string **et** la chaîne vide), puis le réutiliser pour construire le VO. Tester les **deux** rejets : variable absente (`[]` → `null`) et chaîne vide (`['productId' => '']`). Ne pas se contenter d'un seul `!is_string(...)`, qui laisse passer `''`.
- **Données de test** : UUID littéraux fixes et lisibles ; construire les modèles Domain via `reconstitute(...)` (arguments nommés) et les read models via leur constructeur (arguments nommés). Factoriser la création d'un agrégat dans une méthode privée `create…()` du test (cf. `createAddress`, `createCart`).
- **Retour `void`** (Delete/Clear) : appeler `process(...)` sans capturer le retour ni `assertNull` (PHPStan rejette `assertNull` sur `void`) ; la couverture vient des attentes sur les mocks (`expects(...)`) et des assertions dans les callbacks. Pour un Processor retournant `?object`, en revanche, `assertNull($result)` reste valide.

### Couverture garantie (garde-fou)

La présence d'un test par **State** (Provider/Processor API Platform) est **vérifiée automatiquement** :
`StateTestCoverageTest` (suite `pres.state.shared`) scanne `src/Presentation/**/State` et casse le build
dès qu'un Provider/Processor est livré sans test.

- Tout nouveau Provider/Processor doit donc être accompagné de son test, sinon `pres.state.shared` échoue.
- Les **Presenters ne sont pas garde-fous** : ils sont exercés indirectement par les tests des States qui les consomment.
- L'arborescence des tests **reflète `src/`**, en remontant le segment `State` :
  `src/<Context>/State/<rest>/<Name>.php` → `tests/Unit/State/<Context>/<rest>/<Name>Test.php`
  (ex. `User/State/Auth/RefreshTokenProcessor` → `State/User/Auth/RefreshTokenProcessorTest`).
- Le code pas encore branché peut être listé dans `StateTestCoverageTest::EXCLUDED` (FQCN + commentaire) ;
  **retirer l'entrée dès qu'il est implémenté**.

---

## Checklist Presentation

- [ ] Aucune dépendance vers les repos / services de `src/Infrastructure/`.
- [ ] Communication avec Application **uniquement** via `CommandBusInterface` / `QueryBusInterface`.
- [ ] Input HTTP → Input DTO → Command/Query — pas de Domain direct dans les endpoints.
- [ ] Output Application/Domain → Presenter → Resource API.
- [ ] Chaque State (Provider/Processor) a son test (garde-fou `StateTestCoverageTest`, suite `pres.state.shared`), conforme aux **conventions de test** (Buses mockés, Resolver/Presenter réels, chemins nominal + erreur).
- [ ] Validation & sécurité gérées ici, pas dans Application/Infra.
