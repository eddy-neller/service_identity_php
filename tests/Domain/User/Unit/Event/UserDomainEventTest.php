<?php

declare(strict_types=1);

namespace App\Tests\Domain\User\Unit\Event;

use App\Domain\User\Event\Lifecycle\ActivationEmailRequestedEvent;
use App\Domain\User\Event\Lifecycle\UserActivatedEvent;
use App\Domain\User\Event\Lifecycle\UserRegisteredEvent;
use App\Domain\User\Event\Management\UserCreatedByAdminEvent;
use App\Domain\User\Event\Management\UserDeletedByAdminEvent;
use App\Domain\User\Event\Management\UserUpdatedByAdminEvent;
use App\Domain\User\Event\Profile\UserAvatarUpdatedEvent;
use App\Domain\User\Event\Profile\UserRenamedEvent;
use App\Domain\User\Event\Security\PasswordResetCompletedEvent;
use App\Domain\User\Event\Security\PasswordResetRequestedEvent;
use App\Domain\User\Event\Security\ReauthenticationReason;
use App\Domain\User\Event\Security\UserPasswordUpdatedEvent;
use App\Domain\User\Event\Security\UserReauthenticationRequiredEvent;
use App\Domain\User\Event\Security\UserWrongPasswordAttemptRegisteredEvent;
use App\Domain\User\Event\Security\UserWrongPasswordAttemptsResetEvent;
use App\Domain\User\Event\UserDomainEventInterface;
use App\Domain\User\ValueObject\Identity\EmailAddress;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le contrat commun des événements du compte : chacun désigne l'agrégat qui l'a émis par son
 * identifiant, porte l'instant du fait, et garde son nom — l'outbox et la déduplication de
 * l'inbox s'appuient sur ces trois propriétés.
 */
final class UserDomainEventTest extends TestCase
{
    private const string USER_ID = '550e8400-e29b-41d4-a716-446655440000';

    /**
     * @param Closure(UserId, DateTimeImmutable): UserDomainEventInterface $factory
     */
    #[DataProvider('events')]
    public function testEventDescribesTheFactOfItsAggregate(Closure $factory, string $expectedName): void
    {
        $userId = UserId::fromString(self::USER_ID);
        $occurredOn = new DateTimeImmutable('2026-07-18 10:00:00');

        $event = $factory($userId, $occurredOn);

        $this->assertSame($userId, $event->getUserId());
        $this->assertSame(self::USER_ID, $event->aggregateId());
        $this->assertSame($occurredOn, $event->occurredOn());
        $this->assertSame($expectedName, $event->eventName());
        $this->assertNotSame('', $event->eventId());
    }

    /**
     * @return iterable<string, array{Closure(UserId, DateTimeImmutable): UserDomainEventInterface, string}>
     */
    public static function events(): iterable
    {
        $email = EmailAddress::fromString('john@example.com');
        $username = Username::fromString('john');

        yield 'activation email requested' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new ActivationEmailRequestedEvent($id, $email, $at), 'user.activation_email.requested'];
        yield 'activated' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserActivatedEvent($id, $at), 'user.activated'];
        yield 'registered' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserRegisteredEvent($id, $username, $at), 'user.registered'];
        yield 'created by admin' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserCreatedByAdminEvent($id, $username, $at), 'user.created_by_admin'];
        yield 'deleted by admin' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserDeletedByAdminEvent($id, $at), 'user.deleted'];
        yield 'updated by admin' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserUpdatedByAdminEvent($id, $at), 'user.updated_by_admin'];
        yield 'avatar updated' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserAvatarUpdatedEvent($id, $at), 'user.avatar_updated'];
        yield 'renamed' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserRenamedEvent($id, $username, $at), 'user.renamed'];
        yield 'password reset completed' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new PasswordResetCompletedEvent($id, $at), 'user.password_reset.completed'];
        yield 'password reset requested' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new PasswordResetRequestedEvent($id, $email, $at), 'user.password_reset.requested'];
        yield 'password updated' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserPasswordUpdatedEvent($id, $at), 'user.password.updated'];
        yield 'reauthentication required' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserReauthenticationRequiredEvent($id, ReauthenticationReason::PASSWORD_CHANGED, $at), 'user.reauthentication.required'];
        yield 'wrong password attempt registered' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserWrongPasswordAttemptRegisteredEvent($id, $at), 'user.wrong_password_attempt.registered'];
        yield 'wrong password attempts reset' => [static fn (UserId $id, DateTimeImmutable $at): UserDomainEventInterface => new UserWrongPasswordAttemptsResetEvent($id, $at), 'user.wrong_password_attempts.reset'];
    }

    public function testEventsCarryTheirPayload(): void
    {
        $userId = UserId::fromString(self::USER_ID);
        $occurredOn = new DateTimeImmutable('2026-07-18 10:00:00');
        $email = EmailAddress::fromString('john@example.com');
        $username = Username::fromString('john');

        $this->assertSame($email, (new ActivationEmailRequestedEvent($userId, $email, $occurredOn))->getEmail());
        $this->assertSame($email, (new PasswordResetRequestedEvent($userId, $email, $occurredOn))->getEmail());
        $this->assertSame($username, (new UserRegisteredEvent($userId, $username, $occurredOn))->getUsername());
        $this->assertSame($username, (new UserCreatedByAdminEvent($userId, $username, $occurredOn))->getUsername());
        $this->assertSame($username, (new UserRenamedEvent($userId, $username, $occurredOn))->getUsername());
        $this->assertSame(
            ReauthenticationReason::ROLES_CHANGED,
            (new UserReauthenticationRequiredEvent($userId, ReauthenticationReason::ROLES_CHANGED, $occurredOn))->getReason(),
        );
    }
}
