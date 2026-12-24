# `config/services/parameters.yaml`

> **En bref.** Les paramètres de l'application (durées de vie des tokens, bornes de l'avatar,
> réglages du bus, du stockage et du mailer). Un service qui en a besoin les reçoit **un par un,
> typés, dans son constructeur**, par `#[Autowire(param: '…')]` — jamais en lisant un
> `ParameterBagInterface` à l'exécution.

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

C'est la forme de tous les services d'identity qui lisent un paramètre (`NativeAvatarImageValidator`,
`LexikJwtAccessTokenProvider`, `Mailer`, `UserNotifier`…), et celle des adaptateurs d'image de
`service_shop` et `service_community`.

Seule exception voulue : `ParameterBagConfig`, l'adaptateur de `ConfigInterface`, dont le rôle est
précisément de lire une clé choisie par l'appelant.
