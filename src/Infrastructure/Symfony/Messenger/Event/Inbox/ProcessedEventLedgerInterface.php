<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Messenger\Event\Inbox;

/**
 * Inbox : mémorise les couples (événement, handler) déjà traités.
 *
 * ## L'idempotence en trois phrases
 *
 * > Mes messages arrivent au moins une fois, donc parfois en double. Une inbox écarte ceux déjà
 * > traités, grâce à l'identifiant de l'événement. Si un doublon passe quand même (panne avant le
 * > marquage, deux workers en parallèle), le cas d'usage idempotent et une contrainte d'unicité le
 * > rendent inoffensif.
 *
 * Un effet externe n'a ni l'un ni l'autre : un e-mail peut partir deux fois si le worker meurt entre
 * l'envoi et le marquage. Limite assumée, détaillée dans `docs/domain_events.md`, « Idempotence ».
 *
 * ## Quelle méthode appeler
 *
 * Une seule question : **le handler détient-il la transaction de son effet ?**
 * - **non** — effet externe (e-mail, Redis, appel réseau), ou commande dispatchée, qui valide sa
 *   propre transaction : `once()` ;
 * - **oui** : `hasProcessed()`, puis `markProcessed()` dans la même transaction que l'effet, ce qui
 *   donne un exactement-une-fois réel.
 */
interface ProcessedEventLedgerInterface
{
    /**
     * Exécute l'effet si ce handler n'a pas déjà traité l'événement, puis le marque comme traité.
     *
     * **Le marquage suit l'effet, jamais l'inverse.** Une panne entre les deux rejoue l'effet ;
     * l'ordre inverse le perdrait définitivement, sans la moindre erreur. La garantie est donc
     * l'au-moins-une-fois dédupliqué, pas l'exactement-une-fois.
     *
     * Si l'effet lève, rien n'est marqué et l'exception remonte telle quelle : Messenger rejoue. S'il
     * retourne sans rien avoir fait (no-op métier), l'événement est traité, donc marqué.
     *
     * @param callable(): mixed $effect sa valeur de retour est ignorée
     */
    public function once(string $eventId, string $handler, callable $effect): void;

    public function hasProcessed(string $eventId, string $handler): bool;

    public function markProcessed(string $eventId, string $handler): void;
}
