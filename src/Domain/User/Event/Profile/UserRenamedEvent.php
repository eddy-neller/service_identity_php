<?php

declare(strict_types=1);

namespace App\Domain\User\Event\Profile;

use App\Domain\SharedKernel\Event\DomainEventIdentityTrait;
use App\Domain\User\Event\UserDomainEventInterface;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use DateTimeImmutable;

/**
 * Le pseudo d'un compte a change. Emis seulement quand il change **vraiment** : un `updateByAdmin()`
 * qui renvoie le meme pseudo ne renomme personne.
 *
 * Fait distinct de `UserUpdatedByAdminEvent`, qui ne dit pas ce qui a change : c'est lui qui est
 * publie sur le bus (`identity.user.renamed`), pour que les autres services mettent a jour l'auteur
 * qu'ils affichent.
 */
final readonly class UserRenamedEvent implements UserDomainEventInterface
{
    use DomainEventIdentityTrait;

    public function __construct(
        private UserId $userId,
        private Username $username,
        private DateTimeImmutable $occurredOn,
    ) {
        $this->eventId = self::generateEventId();
    }

    public function getUserId(): UserId
    {
        return $this->userId;
    }

    public function getUsername(): Username
    {
        return $this->username;
    }

    public function aggregateId(): string
    {
        return $this->userId->toString();
    }

    public function occurredOn(): DateTimeImmutable
    {
        return $this->occurredOn;
    }

    public function eventName(): string
    {
        return 'user.renamed';
    }
}
