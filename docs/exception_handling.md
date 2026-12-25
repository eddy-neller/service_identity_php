# Gestion des exceptions → statuts HTTP

> Référence technique. Les règles font foi dans les `AGENTS.md` (`src/Domain/AGENTS.md` § « Exceptions métier »).
> Ce document explique **le mécanisme** : où vit le mapping, comment API Platform résout le statut, et
> comment ajouter une exception sans alourdir la configuration.

---

## TL;DR

- Une exception du Domain qui remonte jusqu'à l'API est convertie en statut HTTP par
  **`config/packages/api_platform.yaml`** → clé `api_platform.exception_to_status`.
  ⚠️ **Pas** dans `config/routes/api_platform.yaml` (celui-ci ne fait que déclarer la route sous `/api`).
- Le mapping ne se fait **plus classe par classe**. Trois **interfaces marqueur** sémantiques portent les
  catégories courantes ; chaque exception `implements` la sienne et hérite du statut.
- Seuls les cas hors catégorie (401/403/423/429…) restent des lignes explicites.

---

## Où vit quoi

| Fichier | Rôle |
|---|---|
| `config/routes/api_platform.yaml` | Déclare la route API Platform (`prefix: /api`). **Rien à voir avec les exceptions.** |
| `config/packages/api_platform.yaml` → `exception_to_status` | Table exception/interface → code HTTP. |
| `src/Domain/SharedKernel/Exception/` | `DomainException` (base) + les 3 interfaces sémantiques. |
| `src/Infrastructure/ApiPlatform/State/TranslatedErrorProvider.php` | Traduit le `detail` d'une erreur métier dans la langue de la requête. |
| `src/Infrastructure/ApiPlatform/State/ConflictTypeErrorProvider.php` | Nomme un conflit d'email ou de pseudo dans le `type`. |
| `translations/exceptions.fr.yaml` | Traductions françaises des messages métier (clé : le message anglais). |
| `src/Domain/<Module>/**/Exception/` | Bases par module (`UserDomainException`, …) + feuilles ciblées. |

---

## Les deux axes

Une exception métier se classe selon **deux axes indépendants**, portés par deux mécanismes PHP différents :

```text
                      DomainException (SharedKernel)  ── fallback 400
                              ▲
                              │                             axe « module »
                      UserDomainException                    (héritage de classe)
                              ▲
   UserNotFoundException  ── implements EntityNotFoundInterface ──▶ 404   axe « sémantique »
                                                                         (interface marqueur)
```

- **Axe module** = *chaîne d'héritage*. `UserNotFoundException extends UserDomainException extends
  DomainException`. Il sert au regroupement par module : les `throw new UserDomainException(...)` directs
  (tokens, invariants divers) et les `expectException(UserDomainException::class)` des tests en dépendent.
  C'est aussi lui qui fournit le **fallback 400**.
- **Axe sémantique** = *interface marqueur*. La feuille `implements` la catégorie décrivant **ce qui s'est
  passé**, quel que soit le module. C'est cet axe qui pilote le statut 4xx.

Pourquoi deux mécanismes ? L'héritage simple de PHP ne permet qu'**un** parent : il est déjà pris par le module.
Les catégories transverses (« introuvable », « conflit », « argument invalide ») traversent tous les modules → elles
sont donc modélisées en **interfaces**, qu'une classe peut cumuler avec son héritage. API Platform matche les
deux via `is_a()` (voir plus bas), donc une interface dans `exception_to_status` fonctionne exactement comme une
classe.

### Les 3 catégories sémantiques

| Interface (`SharedKernel\Exception\…`) | Statut | Sens métier |
|---|---|---|
| `InvalidArgumentInterface` | **422** | Invariant violé, valeur refusée par un VO/agrégat |
| `EntityNotFoundInterface` | **404** | Agrégat/entité recherché introuvable |
| `ConflictInterface` | **409** | Unicité violée, limite atteinte, ressource déjà existante |

Les interfaces ne mentionnent **aucun** code HTTP : le Domain ignore HTTP, la correspondance code↔catégorie
n'existe que dans le yaml.

---

## Comment API Platform résout le statut

`ApiPlatform\Symfony\EventListener\ErrorListener::getStatusCode()` (≈ ligne 167) itère la table dans
**l'ordre déclaré** et renvoie le statut du **premier** `is_a()` vrai :

```php
foreach ($exceptionToStatus as $class => $status) {
    if (is_a($exception::class, $class, true)) {   // matche classes ET interfaces, parents inclus
        return $status;                            // 1er match gagne → l'ordre est significatif
    }
}
```

Deux conséquences :

1. **`is_a(..., allow_string: true)` matche l'héritage ET les interfaces.** On peut donc mapper une interface
   (`InvalidArgumentInterface`) et toutes ses implémentations héritent du statut, sans être listées.
2. **Le premier match gagne** → il faut classer **du plus spécifique au plus générique** :
   cas particuliers d'abord, catégories ensuite, `DomainException: 400` **en dernier**.

Si aucune ligne ne matche, API Platform retombe sur son comportement par défaut (500 pour une exception non
mappée) — c'est voulu pour les erreurs techniques (voir `src/Domain/AGENTS.md` § « Exception vs Error »).

---

## Ordre du fichier (invariant à préserver)

```yaml
# config/packages/api_platform.yaml
exception_to_status:
    # 1. Cas spécifiques : sémantique propre (sécurité / rate-limit), pas une simple catégorie
    App\Domain\User\Exception\Security\InvalidCredentialsException: 401
    App\Domain\User\Exception\Security\InvalidRefreshTokenException: 401
    App\Domain\User\Exception\Security\AccountNotActivatedException: 403
    App\Domain\User\Exception\Security\UserLockedException: 423
    App\Domain\User\Exception\RateLimit\ActivationLimitReachedException: 429
    App\Domain\User\Exception\RateLimit\ResetPasswordLimitReachedException: 429
    # 2. Catégories sémantiques (interfaces, match par is_a)
    App\Domain\SharedKernel\Exception\InvalidArgumentInterface: 422
    App\Domain\SharedKernel\Exception\ConflictInterface: 409
    App\Domain\SharedKernel\Exception\EntityNotFoundInterface: 404
    # 3. Fallback : toute DomainException non catégorisée (inclut les bases par module)
    App\Domain\SharedKernel\Exception\DomainException: 400
    # 4. Erreurs de forme du corps, levées par le sérialiseur (copie des défauts d'API Platform)
    Symfony\Component\Serializer\Exception\ExceptionInterface: 400
    ApiPlatform\Metadata\Exception\InvalidArgumentException: 400
```

> Les cas spécifiques doivent rester **avant** le fallback. Entre eux et les interfaces, l'ordre n'a pas
> d'importance (ces exceptions n'implémentent aucune interface de catégorie), mais on les garde en tête par
> lisibilité.

### Cette liste remplace celle d'API Platform

`exception_to_status` n'est **pas fusionné** avec les valeurs par défaut d'API Platform : le déclarer
les efface. Le groupe 4 en est la copie. Sans lui, tout corps mal formé répondait **500** — JSON
invalide, objet ou nombre à la place d'une chaîne — y compris sur `POST /api/auth/login`, public
(corrigé le 2026-12-11 ; même trou, même correctif dans `service_shop`).

- **400, pas 422** : ce sont des erreurs de forme, levées avant tout cas d'usage ; aucune règle
  métier n'a été évaluée. Messages génériques : « The input data is misformatted. », « Syntax error ».
- **La règle « Exception vs Error » tient** : une exception SPL brute (`\UnexpectedValueException`,
  `\InvalidArgumentException`) reste en 500 ; seules les classes qui implémentent l'interface du
  sérialiseur, ou la sous-classe d'API Platform, sont visées.
- **Le prix** : l'interface couvre aussi les échecs de *normalisation* ; un bug qui empêcherait de
  sérialiser une réponse répondrait 400 au lieu de 500. C'est le défaut d'API Platform, accepté.
- La 3ᵉ valeur par défaut, `Doctrine\ORM\OptimisticLockException: 409`, est omise : aucune entité ne
  porte `#[ORM\Version]`. **À rajouter le jour où une entité en porte une.**

Vérification : `make unit-suite s=api.user`, cas `Email as an object` et `Body not JSON` de
`testLoginException`.

---

## Ajouter une exception : arbre de décision

```mermaid
flowchart TD
    A[Nouvelle exception métier] --> B{Peut-elle remonter à l'API ?}
    B -- Non, erreur technique interne --> Z[Exception SPL brute non mappée → 500 + log critical]
    B -- Oui --> C{Entre-t-elle dans une catégorie ?}
    C -- "Valeur/invariant refusé (422)" --> D[implements InvalidArgumentInterface]
    C -- "Introuvable (404)" --> E[implements EntityNotFoundInterface]
    C -- "Conflit / unicité / limite (409)" --> F[implements ConflictInterface]
    C -- "Aucune (401/403/423/429…)" --> G[Ligne explicite dans exception_to_status, avant le fallback 400]
    D --> H[Rien à changer dans le yaml]
    E --> H
    F --> H
```

En pratique, pour une exception qui entre dans une catégorie :

```php
final class EmailAlreadyUsedException extends UserDomainException implements ConflictInterface
{
    public function __construct()
    {
        parent::__construct('Email is already used.');   // message métier, jamais de code HTTP
    }
}
```

→ 409 automatiquement, aucune modification de configuration.

---

## Table de référence (état courant)

**422 — `InvalidArgumentInterface`**
`InvalidUuidException` (SharedKernel) · `InvalidEmailAddressException` · `InvalidFirstnameException` ·
`InvalidLastnameException` · `InvalidRoleException` · `InvalidUsernameException` ·
`Security\InvalidCurrentPasswordException` · `Security\SamePasswordException` · `Profile\InvalidAvatarException`
(User)

**404 — `EntityNotFoundInterface`**
`UserNotFoundException` (User)

**409 — `ConflictInterface`**
`Uniqueness\EmailAlreadyUsedException` · `Uniqueness\UsernameAlreadyUsedException` (User)

**Cas spécifiques (lignes explicites)**
401 `InvalidCredentialsException`, `InvalidRefreshTokenException` · 403 `AccountNotActivatedException` ·
423 `UserLockedException` · 429 `ActivationLimitReachedException`, `ResetPasswordLimitReachedException`

**400 — erreurs de forme (sérialiseur, API Platform)**
`Symfony\Component\Serializer\Exception\ExceptionInterface` · `ApiPlatform\Metadata\Exception\InvalidArgumentException`

**400 — fallback `DomainException`**
Toute exception Domain non catégorisée, y compris la base de module (`UserDomainException`,
seule de ce service depuis le jalon 3) et les `throw new <Module>DomainException(...)` directs.

---

## Langue du détail

API Platform recopie le message de l'exception dans le `detail` de la réponse. Le message reste en
anglais dans le code ; `TranslatedErrorProvider` (décorateur de `api_platform.state.error_provider`)
le traduit dans la langue de la requête (`Accept-Language`, anglais par défaut) :

- la **clé** est le gabarit du message (`DomainException::getMessageTemplate()`), dans le domaine
  `exceptions` ;
- ses **valeurs** viennent de `getMessageParameters()` : un message qui en porte les nomme
  (`%min%`) et les passe à part, `new self('… %min% …', parameters: ['%min%' => $min])`. Avec un
  `sprintf`, la clé changerait à chaque valeur et ne serait jamais trouvée ;
- sans traduction, le message anglais reste.

`ExceptionTranslationsTest` relève les messages des sources et casse quand l'un manque dans
`translations/exceptions.fr.yaml`, quand une traduction ne sert plus, quand elle perd une valeur, ou
quand un message est composé (`sprintf`, concaténation). Une erreur technique (500) n'est pas une
`DomainException` : son détail n'est pas traduit.

Un client affiche le `detail`, il ne le compare pas : ce texte change avec la langue et les
corrections. Pour distinguer deux conflits, il lit le `type` (RFC 7807), posé par
`ConflictTypeErrorProvider` :

| Erreur | `type` |
|---|---|
| Email déjà utilisé | `/errors/email-already-used` |
| Nom d'utilisateur déjà pris | `/errors/username-already-used` |
| Toute autre erreur | `/errors/<statut>`, valeur d'API Platform |

Un fichier de traduction ajouté n'est vu qu'à la compilation du conteneur : après en avoir créé un,
vider le cache (`bin/console cache:clear`, avec `--env=test` pour les tests).

---

## Voir aussi

- `src/Domain/AGENTS.md` § « Exceptions métier » et § « `Exception` métier vs `Error` technique ».
- `ApiPlatform\Symfony\EventListener\ErrorListener` (vendor) pour la résolution effective du statut.
