# `config/services/parameters.yaml`

> **En bref.** Les paramètres de l'application (durées de vie des tokens, bornes de l'avatar,
> réglages du bus, du stockage et du mailer). Un service qui en a besoin les reçoit **un par un,
> typés, dans son constructeur**, par `#[Autowire(param: '…')]` — jamais en lisant un
> `ParameterBagInterface` à l'exécution. Quatre classes font encore exception, en attendant leur
> tour (voir plus bas).

## Ce qui va ici, et ce qui va dans `.env`

| Où | Quoi | Exemples |
|---|---|---|
| `.env` (modèle : `.env.dist`) | ce qui change d'un déploiement à l'autre | hôtes, ports, DSN, URL publiques, identifiants, secrets |
| `parameters.yaml`, valeur fixe | les règles du produit, identiques partout | bornes de l'avatar, durées de vie des tokens, nombre d'essais de connexion |

Une règle lue dans l'environnement peut valoir autre chose en production, en CI et sur un poste,
sans qu'aucun test ne le voie. La suite `tooling.env` (`tests/Environment/EnvironmentVariablesTest.php`)
le vérifie à chaque commit : toute variable lue est déclarée dans `.env.dist`, toute variable
déclarée est lue, aucun nom de règle (`MAX`, `MIN`, `TTL`, `SIZE`, `ATTEMPTS`…) n'est dans
l'environnement, et le `.env` local a exactement les clés de `.env.dist`.

## Comment un service reçoit un paramètre

```php
public function __construct(
    #[Autowire(param: 'app.avatar.max_size')]
    private int $maxSize,
) {
}
```

- **La dépendance se voit** dans la signature, et non dans le corps d'une méthode.
- **Elle est vérifiée à la compilation du conteneur** : un paramètre absent ou du mauvais type fait
  échouer `bin/console lint:container`, et non la première requête qui passe par là.
- **Le test passe une valeur**, sans construire de `ParameterBag`.

C'est la forme de `NativeAvatarImageValidator` et `AvatarUrlResolver`, et celle des adaptateurs
d'image de `service_shop` et `service_community`.

Seule exception voulue : `ParameterBagConfig`, l'adaptateur de `ConfigInterface`, dont le rôle est
précisément de lire une clé choisie par l'appelant.

### À traiter plus tard : les quatre derniers lecteurs du `ParameterBag`

**Décidé le 2026-12-16, pas encore fait.** Quatre classes lisent encore leurs paramètres dans un
`ParameterBagInterface` à chaque appel :

| Classe | Paramètres lus |
|---|---|
| `Presentation/SendMail/State/SendMailProcessor` | `app.enabled_locales`, `mailer_to` |
| `Infrastructure/Symfony/Service/Notification/User/UserNotifier` | `app.enabled_locales`, `app.default_locale`, et la base du lien du front (clé variable, voir plus bas) |
| `Infrastructure/Symfony/Service/Notification/Mailer/Mailer` | `mailer_reply`, `app_title` |
| `Infrastructure/Adapter/Token/LexikJwtAccessTokenProvider` | `jwt_ttl`, converti par `(int)` |

Ce qui casse aujourd'hui sans prévenir : un paramètre renommé dans `parameters.yaml` laisse le
conteneur compiler et `lint:container` vert. L'erreur n'apparaît qu'à l'envoi du premier e-mail,
ou à la première connexion pour `jwt_ttl`.

**La cible** : la forme ci-dessus, classe par classe, avec ses tests construits sur des valeurs.

**Par où commencer** : `LexikJwtAccessTokenProvider` et `Mailer`, qui lisent des clés fixes ;
c'est mécanique. Puis `SendMailProcessor`.

**Le piège : `UserNotifier`.** Il reçoit le **nom** du paramètre du lien
(`mailerFrontLinkRegisterValidation` ou `mailerFrontLinkResetPassword`) et le lit au dernier moment.
Le remède n'est pas d'injecter le `ParameterBag` autrement, mais d'injecter les deux URL et de
choisir la bonne selon le type de notification. Son comportement est décrit dans
`docs/src/Infrastructure/Symfony/Service/Notification/User/UserNotifier.md`, à mettre à jour avec
lui.

**Quand ça devient nécessaire** : dès qu'on touche à l'une de ces classes, ou à leurs paramètres.
