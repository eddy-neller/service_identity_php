# Stockage des avatars

> **En bref.** Un avatar téléversé part dans un **bucket S3 propre à ce service**, jamais sur le
> disque d'un conteneur. L'API rend une URL publique construite à partir d'une base configurable :
> en développement, un chemin que nginx relaie vers un émulateur S3 ; en production, un CDN placé
> devant le bucket. Même mécanisme que les images de produit de `service_shop`, sans code partagé.

## Pourquoi pas le disque

`app` et `nginx` sont deux images, donc deux systèmes de fichiers. Hors du bind mount de dev, `app`
écrivait l'avatar dans **sa** copie de `public/uploads/`, et `nginx` répondait 404 en le cherchant
dans la sienne, dès une seule instance (`back_php/ARCHITECTURE.md`, blocage n°1).

## Le parcours

```text
POST /api/users/me/avatar          (ou /api/users/{id}/avatar pour un administrateur)
  └─ UpdateAvatarCommandHandler
       ├─ AvatarStorageInterface::store()   → PutObject  (avant la transaction)
       ├─ transaction : changement d'avatar sur l'agrégat
       │    └─ échec → delete() du nouvel objet, le compte garde l'ancien
       └─ après le commit : delete() de l'ancien avatar → DeleteObject
```

La suppression d'un compte (`DeleteUserByAdminCommandHandler`) supprime son avatar après le commit.

- **Nom** : 32 caractères aléatoires et une extension dérivée du MIME vérifié.
- **Un objet n'est jamais réécrit** : `Cache-Control: public, max-age=31536000, immutable`.
- **Suppression après le commit** : un échec laisse un objet orphelin, journalisé
  (`Unable to delete avatar object.`), sans faire échouer la commande.
- **S3 injoignable** : le dépôt échoue (500, `Unable to store avatar.`) au bout de 30 s au plus,
  tentatives comprises (`BoundedS3ClientFactory`).

## Taille d'un envoi

Trois barrières, et leur ordre décide de ce que lit le client :

| Barrière | Limite | Au-delà |
|---|---|---|
| Kong | aucune | — |
| nginx, `client_max_body_size` (`docker/nginx/nginx.conf`) | 4M | 413 en `application/problem+json` : « The request body exceeds 4 MiB. » ; rien n'atteint PHP |
| PHP, `post_max_size` et `upload_max_filesize` (`docker/app/php-fpm/php.ini`) | 4M, comme nginx | — |
| validateur (`app.avatar.max_size`, 2 Mio) | la borne métier | 422, avec la borne exacte |

nginx porte la seule limite de transport, réglée sur la plus grosse borne métier plus une marge pour
l'enveloppe multipart : un fichier juste au-dessus de la borne reçoit le message du validateur, pas
un 413. PHP vaut autant que nginx : plus bas, il viderait une requête que nginx a laissé passer, et
le client lirait « fichier absent » au lieu d'une erreur de taille.

Les tests d'API passent par le noyau, sans nginx ni php-fpm : c'est `UploadLimitsTest`
(`tooling.env`) qui vérifie cet ordre, la marge, l'absence de limite démesurée et le message du 413.
Changer une borne métier peut donc imposer de changer les deux fichiers.

## Développement

| Pièce | Rôle |
|---|---|
| service `s3` de l'override | Adobe S3Mock, bucket `identity-avatars` créé au démarrage, volume `s3_data` |
| `docker/nginx/dev.d/avatars.conf` | relaie les **GET** de `/uploads/images/user/avatar/` vers le bucket |
| `.env` | `S3_ENDPOINT=http://s3:9090`, `S3_PATH_STYLE_ENDPOINT=true` ; les clés factices du bus signent aussi ces requêtes |
| fixtures `dev` | déposent l'avatar de démonstration de `assets/` sous son nom stable |

L'émulateur vit sur le réseau **par défaut** de la stack : aucun autre service ne peut joindre le
bucket, et `app` l'atteint **sans** rejoindre le réseau du bus. S3Mock ne vérifie aucune signature :
son port n'est publié que sur `127.0.0.1`, et nginx refuse tout autre verbe que GET (403).

Le style de chemin est obligatoire avec l'émulateur : en style d'hôte virtuel, AsyncAws viserait
`identity-avatars.s3`, qu'aucun DNS Docker ne résout. `S3ClientWiringTest` le vérifie.

Inspecter le bucket depuis l'hôte : `curl localhost:20904/identity-avatars`.

## Production

| Local | Production |
|---|---|
| S3Mock dans l'override | bucket S3 créé par l'IaC, propre à ce service |
| clés `test`/`test` dans `.env` | aucune clé : EKS Pod Identity, rôle IAM limité à `s3:PutObject` et `s3:DeleteObject` sur ce bucket |
| `S3_ENDPOINT=http://s3:9090`, style de chemin | `https://s3.${AWS_REGION}.amazonaws.com`, `S3_PATH_STYLE_ENDPOINT=false` |
| `AVATAR_PUBLIC_URL=/uploads/images/user/avatar`, relayé par nginx | URL du CDN (CloudFront avec accès d'origine restreint) ; le bucket reste privé |

## Tests

Aucune suite ne dépend d'un S3 : en test, le Port est servi par `InMemoryAvatarStorage`.
`infra.adapter.storage` éprouve l'adaptateur et la fabrique sur le vrai `S3Client` contre un client
HTTP simulé, et le câblage du conteneur (`S3ClientWiringTest`).
