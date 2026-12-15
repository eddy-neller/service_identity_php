<?php

declare(strict_types=1);

namespace App\Domain\User\Event\Management;

use App\Domain\SharedKernel\Event\DomainEventIdentityTrait;
use App\Domain\User\Event\UserDomainEventInterface;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use DateTimeImmutable;

final readonly class UserCreatedByAdminEvent implements UserDomainEventInterface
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

    /**
     * Le pseudo a la naissance du compte : publie sur le bus, c'est par lui que les autres services
     * affichent un auteur (`docs/integration_events.md`).
     */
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
        return 'user.created_by_admin';
    }
}
