# Architecture Docker Compose

`docker-compose.yaml` décrit le workload portable de `service_identity`. Il ne contient que les
processus et données nécessaires au service ; le poste de développement est décrit séparément dans
`docker-compose.override.yaml`, chargé automatiquement par Docker Compose en local.

## Topologie

```text
gateway Kong
    |
service-identity (edge)
    |
nginx ──> app (PHP-FPM)
            |
            +── database (PostgreSQL)
            +── rabbitmq
            +── redis
            +── s3 (émulateur, dev seulement)

worker ─────┘
```

`nginx` est le seul service rejoint au réseau externe `en_develop_v3_php_edge`, dans l'override local. Il
porte l'alias `service-identity`, consommé par Kong. Les services de données restent sur le réseau
Compose `default` : ni la passerelle ni les autres bounded contexts ne peuvent les joindre.

`identity-nginx` est un alias privé sur `default`, réservé à un éventuel proxy interne. Il ne doit
pas être confondu avec l'alias public `service-identity` du réseau `edge`.

## Services

| Service | Rôle | Démarrage |
|---|---|---|
| `database` | PostgreSQL du bounded context Identity | singleton avec volume `database_data` |
| `rabbitmq` | transports Messenger | singleton avec volume `rabbitmq_data` |
| `redis` | cache et données Redis dédiées | singleton avec volume `redis_data` |
| `app` | PHP-FPM, trafic HTTP | attend les trois dépendances saines |
| `worker` | consommateurs Messenger | même image que `app`, attend les mêmes dépendances |
| `nginx` | proxy FastCGI vers les replicas `app` | attend `app` |
| `s3` | **override seulement** : émulateur S3 (Adobe S3Mock) du bucket des avatars | singleton, volume `s3_data` ; en production, un bucket S3 |

Les healthchecks de PostgreSQL, RabbitMQ et Redis forment une vraie barrière pour `app` et `worker`.
Leur démarrage ne dépend donc pas d'une disponibilité présumée des infrastructures.

## Une image, deux rôles

`app` et `worker` réemploient la même ancre de build et la même image
`en_develop_v3_php_service_identity_app:latest`. La variable `SUPERVISOR_ROLE` sélectionne les processus :

- `web` démarre PHP-FPM ;
- `worker` démarre les consommateurs `async` et `domain_events`.

### Pas de cron dans le worker

Le worker est **répliqué** : une tâche planifiée qui y vivrait s'exécuterait une fois par réplique.
cron en a été retiré le 2026-09-14 — sa crontab ne contenait aucune tâche. Une tâche récurrente, le
jour où il y en aura une, tourne **en une seule instance** : un CronJob Kubernetes, ou à défaut un
conteneur dédié non répliqué. Jamais dans `worker`.

### Arrêter le worker sans couper un message

Trois réglages se tiennent, et un seul qui manque suffit à tuer le worker en plein message :

- **`pcntl`** dans l'image : sans lui, `messenger:consume` ne voit pas SIGTERM et PHP meurt dès le
  signal. Avec lui, la commande finit le message en cours, puis sort ;
- **`stopwaitsecs=50`** côté Supervisor, qui transmet SIGTERM et attend ;
- **`stop_grace_period: 60s`** sur `worker`, dans `docker-compose.yaml` : Docker tue à 10 s par
  défaut, quoi que promette Supervisor. 60 s couvrent la plus longue borne d'appel au bus (30 s par
  réception, 10 s par publication).

Un arrêt brutal reste possible (`docker kill`, mémoire épuisée, machine perdue). Le message réservé
revient alors au bout du `redeliver_timeout` de l'outbox, ramené à **300 s** : 3600 s retardaient
d'une heure chaque fait laissé en route.

Cette séparation permet de mettre le web et les consommateurs à l’échelle indépendamment, tout en
garantissant qu’ils exécutent le même artefact.

## Base et override

Le fichier de base ne publie aucun port, ne monte pas le code de l'hôte et utilise la cible Docker
`prod`. L'override local ajoute les ports publiés, les bind mounts, la cible `dev`, Mailpit et le
réseau `edge`. Seul nginx est publié sur toutes les interfaces ; Postgres, RabbitMQ, Redis et Mailpit
ne le sont que sur `127.0.0.1`, sans quoi les conteneurs de `service_shop` les joindraient par la
passerelle du bridge Docker. L'override ajoute aussi l'émulateur S3 `s3` (port `127.0.0.1:20904`)
et monte `docker/nginx/dev.d/`, qui relaie `/uploads/images/user/avatar/` vers lui : en production,
les avatars passent par un CDN devant le bucket ([`avatar_storage.md`](avatar_storage.md)). Une image de production peut donc être déployée avec le seul fichier de base, sans
emporter PCOV ou une dépendance au système de fichiers du développeur.

Varnish n'appartient plus à cette stack : le cache HTTP du catalogue est porté par `service_shop`.
