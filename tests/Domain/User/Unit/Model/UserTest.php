<?php

declare(strict_types=1);

namespace App\Tests\Domain\User\Unit\Model;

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
use App\Domain\User\Exception\RateLimit\ActivationLimitReachedException;
use App\Domain\User\Exception\RateLimit\ResetPasswordLimitReachedException;
use App\Domain\User\Exception\Security\UserLockedException;
use App\Domain\User\Exception\UserDomainException;
use App\Domain\User\Model\User;
use App\Domain\User\ValueObject\Access\RoleSet;
use App\Domain\User\ValueObject\Identity\ActiveEmail;
use App\Domain\User\ValueObject\Identity\EmailAddress;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use App\Domain\User\ValueObject\Lifecycle\UserStatus;
use App\Domain\User\ValueObject\Profile\Firstname;
use App\Domain\User\ValueObject\Profile\Lastname;
use App\Domain\User\ValueObject\Profile\Preferences;
use App\Domain\User\ValueObject\Security\HashedPassword;
use App\Domain\User\ValueObject\Security\ResetPassword;
use App\Domain\User\ValueObject\Security\Security;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class UserTest extends TestCase
{
    public function testRegisterCreatesInactiveUserWithDefaultRole(): void
    {
        $user = $this->createUser();

        $this->assertFalse($user->isActive());
        $this->assertSame(['ROLE_USER'], $user->getRoles()->all());
        $this->assertSame(UserStatus::INACTIVE, $user->getStatus()->toInt());
        $this->assertCount(1, $user->getDomainEvents());
    }

    public function testRegisterRecordsUserRegisteredEvent(): void
    {
        $userId = UserId::fromString('550e8400-e29b-41d4-a716-446655440000');
        $user = User::register(
            id: $userId,
            username: Username::fromString('john'),
            email: EmailAddress::fromString('john@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserRegisteredEvent::class, $events[0]);
        $this->assertSame('john', $events[0]->getUsername()->toString());
    }

    public function testReleaseEventsReturnsEventsInOrderAndClearsThem(): void
    {
        $now = new DateTimeImmutable('2025-01-01 10:00:00');
        $user = User::register(
            id: UserId::fromString('550e8400-e29b-41d4-a716-446655440000'),
            username: Username::fromString('john'),
            email: EmailAddress::fromString('john@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::create(),
            now: $now,
        );
        $user->requestActivation('activation-token', $now->modify('+1 day'), $now);

        $events = $user->releaseEvents();

        $this->assertCount(2, $events);
        $this->assertInstanceOf(UserRegisteredEvent::class, $events[0]);
        $this->assertInstanceOf(ActivationEmailRequestedEvent::class, $events[1]);
        $this->assertSame([], $user->getDomainEvents());
    }

    public function testCreateByAdminCreatesUserWithCustomRolesAndStatus(): void
    {
        $roles = ['ROLE_ADMIN', 'ROLE_USER'];
        $user = User::createByAdmin(
            id: UserId::fromString('550e8400-e29b-41d4-a716-446655440000'),
            username: Username::fromString('admin'),
            email: EmailAddress::fromString('admin@example.com'),
            password: HashedPassword::fromString('hash'),
            roles: RoleSet::fromArray($roles),
            status: UserStatus::fromInt(UserStatus::ACTIVE),
            now: new DateTimeImmutable(),
        );

        $this->assertSame($roles, $user->getRoles()->all());
        $this->assertTrue($user->isActive());
        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserCreatedByAdminEvent::class, $events[0]);
        $this->assertSame('admin', $events[0]->getUsername()->toString());
    }

    public function testRequestActivationIncrementsMailSentAndStoresToken(): void
    {
        $user = $this->createUser();
        $token = 'activation-token';
        $now = new DateTimeImmutable();
        $expiresAt = new DateTimeImmutable('+1 day');

        $user->clearDomainEvents();
        $user->requestActivation($token, $expiresAt, $now);

        $this->assertSame(1, $user->getActiveEmail()->getMailSent());
        $this->assertSame($token, $user->getActiveEmail()->getToken());
        $this->assertSame($expiresAt->getTimestamp(), $user->getActiveEmail()->getTokenTtl());

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(ActivationEmailRequestedEvent::class, $events[0]);

        $event = $events[0];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($user->getEmail(), $event->getEmail());
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.activation_email.requested', $event->eventName());
    }

    public function testRequestActivationThrowsWhenLimitReached(): void
    {
        $user = $this->createUser();
        $this->setActiveEmail($user, ActiveEmail::create(mailSent: 3));

        $this->expectException(ActivationLimitReachedException::class);

        $user->requestActivation('token', new DateTimeImmutable('+1 day'), new DateTimeImmutable());
    }

    public function testRequestActivationResetsCounterWhenPreviousTokenExpired(): void
    {
        $user = $this->createUser();
        $date = new DateTimeImmutable('-1 hour');

        $expiredTtl = $date->getTimestamp();
        $this->setActiveEmail($user, ActiveEmail::create(mailSent: 3, token: 'old', tokenTtl: $expiredTtl));

        $now = new DateTimeImmutable();
        $user->requestActivation('token', new DateTimeImmutable('+1 day'), $now);

        $this->assertSame(1, $user->getActiveEmail()->getMailSent());
        $this->assertSame('token', $user->getActiveEmail()->getToken());
    }

    public function testActivateSetsUserActiveAndClearsActivationToken(): void
    {
        $user = $this->createUser();
        $token = 'token';
        $user->requestActivation($token, new DateTimeImmutable('+1 day'), new DateTimeImmutable());
        $user->clearDomainEvents(); // Clear previous events

        $now = new DateTimeImmutable();
        $user->activate($token, $now);

        $this->assertTrue($user->isActive());
        $this->assertNull($user->getActiveEmail()->getToken());
        $this->assertSame(0, $user->getActiveEmail()->getMailSent());

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserActivatedEvent::class, $events[0]);
    }

    public function testRequestPasswordResetStoresTokenAndIncrementsMailSent(): void
    {
        $userId = UserId::fromString('550e8400-e29b-41d4-a716-446655440000');
        $email = EmailAddress::fromString('john@example.com');
        $user = User::register(
            id: $userId,
            username: Username::fromString('john'),
            email: $email,
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );
        $user->clearActivation(); // already inactive but clears TTL checks
        $user->clearDomainEvents();

        $token = 'reset-token';
        $now = new DateTimeImmutable();
        $expiresAt = new DateTimeImmutable('+15 minutes');

        $user->requestPasswordReset($token, $expiresAt, $now);

        $this->assertSame(1, $user->getResetPassword()->getMailSent());
        $this->assertSame($token, $user->getResetPassword()->getToken());
        $this->assertSame($expiresAt->getTimestamp(), $user->getResetPassword()->getTokenTtl());

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(PasswordResetRequestedEvent::class, $events[0]);

        $event = $events[0];
        $this->assertTrue($userId->equals($event->getUserId()));
        $this->assertSame($email, $event->getEmail());
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.password_reset.requested', $event->eventName());
    }

    public function testRequestPasswordResetThrowsWhenUserIsLocked(): void
    {
        $user = $this->createUser();
        $this->setUserStatus($user, UserStatus::fromInt(UserStatus::BLOCKED));

        $this->expectException(UserLockedException::class);

        $user->requestPasswordReset('token', new DateTimeImmutable('+15 minutes'), new DateTimeImmutable());
    }

    public function testRequestPasswordResetThrowsWhenLimitReached(): void
    {
        $user = $this->createActiveUser();
        $this->setResetPassword($user, ResetPassword::create(mailSent: 3));

        $this->expectException(ResetPasswordLimitReachedException::class);

        $user->requestPasswordReset('token', new DateTimeImmutable('+15 minutes'), new DateTimeImmutable());
    }

    public function testRequestPasswordResetResetsCounterWhenPreviousTokenExpired(): void
    {
        $user = $this->createActiveUser();
        $date = new DateTimeImmutable('-1 hour');

        $expiredTtl = $date->getTimestamp();
        $this->setResetPassword($user, ResetPassword::create(mailSent: 3, token: 'old', tokenTtl: $expiredTtl));

        $now = new DateTimeImmutable();
        $expiresAt = new DateTimeImmutable('+15 minutes');

        $user->requestPasswordReset('token', $expiresAt, $now);

        $this->assertSame(1, $user->getResetPassword()->getMailSent());
        $this->assertSame('token', $user->getResetPassword()->getToken());
        $this->assertSame($expiresAt->getTimestamp(), $user->getResetPassword()->getTokenTtl());
    }

    public function testCompletePasswordResetChangesPasswordAndClearsToken(): void
    {
        $user = $this->createActiveUser();
        $token = 'reset-token';
        $expiresAt = new DateTimeImmutable('+15 minutes');
        $user->requestPasswordReset($token, $expiresAt, new DateTimeImmutable());
        $user->clearDomainEvents();

        $newPassword = HashedPassword::fromString('new-hashed-password');
        $now = new DateTimeImmutable();

        $user->completePasswordReset($token, $newPassword, $now);

        $this->assertSame($newPassword, $user->getPassword());
        $this->assertNull($user->getResetPassword()->getToken());
        $this->assertSame(0, $user->getResetPassword()->getMailSent());

        $events = $user->getDomainEvents();
        $this->assertCount(2, $events);
        $this->assertInstanceOf(PasswordResetCompletedEvent::class, $events[0]);
        $this->assertInstanceOf(UserReauthenticationRequiredEvent::class, $events[1]);

        $event = $events[0];
        $reauthenticationEvent = $events[1];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.password_reset.completed', $event->eventName());
        $this->assertSame(ReauthenticationReason::PASSWORD_RESET, $reauthenticationEvent->getReason());
    }

    public function testChangePasswordUpdatesPasswordOnly(): void
    {
        $user = $this->createActiveUser();
        $oldPassword = $user->getPassword();
        $newPassword = HashedPassword::fromString('new-password');
        $now = new DateTimeImmutable();

        $user->changePassword($newPassword, $now);

        $this->assertSame($newPassword, $user->getPassword());
        $this->assertNotSame($oldPassword, $user->getPassword());

        $events = $user->getDomainEvents();
        $this->assertCount(2, $events);
        $this->assertInstanceOf(UserPasswordUpdatedEvent::class, $events[0]);
        $this->assertInstanceOf(UserReauthenticationRequiredEvent::class, $events[1]);

        $event = $events[0];
        $reauthenticationEvent = $events[1];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.password.updated', $event->eventName());
        $this->assertSame(ReauthenticationReason::PASSWORD_CHANGED, $reauthenticationEvent->getReason());
    }

    public function testUpdateAvatarRecordsEvent(): void
    {
        $user = $this->createActiveUser();
        $avatar = 'avatar.png';
        $now = new DateTimeImmutable();

        $user->updateAvatar($avatar, $now);

        $this->assertSame($avatar, $user->getAvatarName());

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserAvatarUpdatedEvent::class, $events[0]);

        $event = $events[0];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.avatar_updated', $event->eventName());
    }

    public function testDeleteRecordsEvent(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable();

        $user->deleteByAdmin($now);

        $events = $user->getDomainEvents();
        $this->assertCount(2, $events);
        $this->assertInstanceOf(UserDeletedByAdminEvent::class, $events[0]);
        $this->assertInstanceOf(UserReauthenticationRequiredEvent::class, $events[1]);

        $event = $events[0];
        $reauthenticationEvent = $events[1];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.deleted', $event->eventName());
        $this->assertSame(ReauthenticationReason::ACCOUNT_DELETED, $reauthenticationEvent->getReason());
    }

    public function testUpdateByAdminUpdatesOnlyProvidedFields(): void
    {
        $userId = UserId::fromString('550e8400-e29b-41d4-a716-446655440000');
        $user = User::register(
            id: $userId,
            username: Username::fromString('john'),
            email: EmailAddress::fromString('john@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );
        $user->clearActivation();
        $user->clearDomainEvents();

        $originalEmail = $user->getEmail();
        $newUsername = Username::fromString('updated-username');
        $now = new DateTimeImmutable();

        $user->updateByAdmin(
            now: $now,
            username: $newUsername,
        );

        $this->assertSame($newUsername, $user->getUsername());
        $this->assertSame($originalEmail, $user->getEmail());

        $events = $user->getDomainEvents();
        $this->assertCount(2, $events);
        $this->assertInstanceOf(UserUpdatedByAdminEvent::class, $events[0]);

        $event = $events[0];
        $this->assertTrue($userId->equals($event->getUserId()));
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.updated_by_admin', $event->eventName());
    }

    /**
     * Le pseudo change : en plus de la mise a jour, un `UserRenamedEvent` porte le nouveau pseudo
     * et l'instant du changement — c'est lui que le bus publie (`identity.user.renamed`).
     */
    public function testUpdateByAdminRecordsARenameWhenTheUsernameChanges(): void
    {
        $user = $this->createActiveUser();
        $user->clearDomainEvents();

        $now = new DateTimeImmutable('2026-12-15 10:00:00');

        $user->updateByAdmin(now: $now, username: Username::fromString('neller'));

        $renames = array_values(array_filter($user->getDomainEvents(), static fn (object $e): bool => $e instanceof UserRenamedEvent));
        $this->assertCount(1, $renames);
        $this->assertSame('neller', $renames[0]->getUsername()->toString());
        $this->assertTrue($user->getId()->equals($renames[0]->getUserId()));
        $this->assertSame($now, $renames[0]->occurredOn());
        $this->assertSame('user.renamed', $renames[0]->eventName());
    }

    /** Renvoyer le meme pseudo ne renomme personne : le bus n'a rien a annoncer. */
    public function testUpdateByAdminDoesNotRecordARenameForTheSameUsername(): void
    {
        $user = $this->createActiveUser();
        $user->clearDomainEvents();

        $user->updateByAdmin(now: new DateTimeImmutable(), username: $user->getUsername(), lastname: Lastname::fromString('Doe'));

        foreach ($user->getDomainEvents() as $event) {
            $this->assertNotInstanceOf(UserRenamedEvent::class, $event);
        }

        $this->assertNotEmpty($user->getDomainEvents());
    }

    public function testUpdateByAdminDoesNotRecordEventWhenNoChanges(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable();

        $user->updateByAdmin(now: $now);

        $events = $user->getDomainEvents();
        $this->assertCount(0, $events);
    }

    public function testUpdateByAdminRequiresReauthenticationWhenPasswordIsChanged(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable('2025-01-01 10:00:00');

        $user->updateByAdmin(now: $now, password: HashedPassword::fromString('new-hash'));

        $events = $user->getDomainEvents();
        $this->assertCount(2, $events);
        $event = $events[1];
        $this->assertInstanceOf(UserReauthenticationRequiredEvent::class, $event);
        $this->assertSame(ReauthenticationReason::PASSWORD_CHANGED, $event->getReason());
    }

    public function testUpdateByAdminRequiresReauthenticationWhenRolesAreChanged(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable('2025-01-01 10:00:00');

        $user->updateByAdmin(now: $now, roles: RoleSet::fromArray([RoleSet::ROLE_ADMIN]));

        $events = $user->getDomainEvents();
        $this->assertCount(2, $events);
        $event = $events[1];
        $this->assertInstanceOf(UserReauthenticationRequiredEvent::class, $event);
        $this->assertSame(ReauthenticationReason::ROLES_CHANGED, $event->getReason());
    }

    public function testUpdateByAdminRequiresReauthenticationWhenAccessIsDisabled(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable('2025-01-01 10:00:00');

        $user->updateByAdmin(now: $now, status: UserStatus::blocked());

        $events = $user->getDomainEvents();
        $this->assertCount(2, $events);
        $event = $events[1];
        $this->assertInstanceOf(UserReauthenticationRequiredEvent::class, $event);
        $this->assertSame(ReauthenticationReason::ACCESS_DISABLED, $event->getReason());
    }

    public function testIsLockedReturnsTrueWhenUserBlocked(): void
    {
        $user = $this->createUser();
        $this->setUserStatus($user, UserStatus::blocked());

        $this->assertTrue($user->isLocked());
    }

    public function testIsActiveReturnsFalseForInactiveUser(): void
    {
        $user = $this->createUser();

        $this->assertFalse($user->isActive());
    }

    public function testEqualsReturnsTrueForSameUser(): void
    {
        $userId = UserId::fromString('550e8400-e29b-41d4-a716-446655440000');
        $user1 = User::register(
            id: $userId,
            username: Username::fromString('john'),
            email: EmailAddress::fromString('john@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );
        $user2 = User::register(
            id: $userId,
            username: Username::fromString('jane'),
            email: EmailAddress::fromString('jane@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'en']),
            now: new DateTimeImmutable(),
        );

        $this->assertTrue($user1->equals($user2));
    }

    public function testEqualsReturnsFalseForDifferentUsers(): void
    {
        $user1 = User::register(
            id: UserId::fromString('550e8400-e29b-41d4-a716-446655440000'),
            username: Username::fromString('john'),
            email: EmailAddress::fromString('john@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );
        $user2 = User::register(
            id: UserId::fromString('550e8400-e29b-41d4-a716-446655440001'),
            username: Username::fromString('jane'),
            email: EmailAddress::fromString('jane@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'en']),
            now: new DateTimeImmutable(),
        );

        $this->assertFalse($user1->equals($user2));
    }

    private function createUser(): User
    {
        return User::register(
            id: UserId::fromString('550e8400-e29b-41d4-a716-446655440000'),
            username: Username::fromString('john'),
            email: EmailAddress::fromString('john@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );
    }

    private function createActiveUser(): User
    {
        $user = $this->createUser();
        $token = 'token';
        $user->requestActivation($token, new DateTimeImmutable('+1 day'), new DateTimeImmutable());
        $user->activate($token, new DateTimeImmutable());
        $user->clearDomainEvents(); // Clear events

        return $user;
    }

    public function testRegisterWrongPasswordAttemptBlocksUserAfterThreshold(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable();

        $user->registerWrongPasswordAttempt(2, $now);
        $this->assertFalse($user->isLocked());

        $user->registerWrongPasswordAttempt(2, $now);
        $this->assertTrue($user->isLocked());

        $events = $user->getDomainEvents();
        $this->assertCount(3, $events);
        $this->assertInstanceOf(UserWrongPasswordAttemptRegisteredEvent::class, $events[1]);
        $this->assertInstanceOf(UserReauthenticationRequiredEvent::class, $events[2]);

        $event = $events[1];
        $reauthenticationEvent = $events[2];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.wrong_password_attempt.registered', $event->eventName());
        $this->assertSame(ReauthenticationReason::ACCOUNT_LOCKED, $reauthenticationEvent->getReason());
    }

    public function testResetWrongPasswordAttemptsClearsCounter(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable();

        $user->registerWrongPasswordAttempt(5, $now);
        $this->assertSame(1, $user->getSecurity()->getTotalWrongPassword());
        $user->clearDomainEvents();

        $user->resetWrongPasswordAttempts($now);
        $this->assertSame(0, $user->getSecurity()->getTotalWrongPassword());

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserWrongPasswordAttemptsResetEvent::class, $events[0]);

        $event = $events[0];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($now, $event->occurredOn());
        $this->assertSame('user.wrong_password_attempts.reset', $event->eventName());
    }

    public function testResetWrongPasswordAttemptsUnblocksUser(): void
    {
        $user = $this->createActiveUser();
        $now = new DateTimeImmutable();

        $user->registerWrongPasswordAttempt(1, $now);
        $this->assertTrue($user->isLocked());
        $user->clearDomainEvents();

        $resetNow = new DateTimeImmutable('+1 minute');
        $user->resetWrongPasswordAttempts($resetNow);

        $this->assertFalse($user->isLocked());
        $this->assertTrue($user->isActive());
        $this->assertSame(0, $user->getSecurity()->getTotalWrongPassword());
        $this->assertSame($resetNow, $user->getUpdatedAt());

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserWrongPasswordAttemptsResetEvent::class, $events[0]);

        $event = $events[0];
        $this->assertTrue($user->getId()->equals($event->getUserId()));
        $this->assertSame($resetNow, $event->occurredOn());
        $this->assertSame('user.wrong_password_attempts.reset', $event->eventName());
    }

    public function testRecordSuccessfulLoginUpdatesVisitCountAndTimestamp(): void
    {
        $user = $this->createUser();
        $now = new DateTimeImmutable('2026-07-18 10:00:00');

        $user->recordSuccessfulLogin($now);

        $this->assertSame(1, $user->getLoginCount());
        $this->assertSame($now, $user->getLastVisit());
        $this->assertSame($now, $user->getUpdatedAt());
    }

    /**
     * Relire un compte depuis la base ne rejoue pas sa vie : l'état revient tel quel, sans aucun
     * événement, sinon chaque lecture republierait des faits déjà publiés.
     */
    public function testReconstituteRestoresStateWithoutRecordingEvents(): void
    {
        $id = UserId::fromString('550e8400-e29b-41d4-a716-446655440000');
        $username = Username::fromString('john');
        $email = EmailAddress::fromString('john@example.com');
        $password = HashedPassword::fromString('hash');
        $roles = RoleSet::fromArray([RoleSet::ROLE_ADMIN]);
        $status = UserStatus::active();
        $security = Security::create();
        $activeEmail = ActiveEmail::create();
        $resetPassword = ResetPassword::create();
        $preferences = Preferences::fromArray(['lang' => 'en']);
        $lastVisit = new DateTimeImmutable('2026-07-18 10:00:00');
        $createdAt = new DateTimeImmutable('2026-01-01 10:00:00');
        $updatedAt = new DateTimeImmutable('2026-07-18 10:00:00');
        $firstname = Firstname::fromString('John');
        $lastname = Lastname::fromString('Doe');

        $user = User::reconstitute(
            id: $id,
            username: $username,
            email: $email,
            password: $password,
            roles: $roles,
            status: $status,
            security: $security,
            activeEmail: $activeEmail,
            resetPassword: $resetPassword,
            preferences: $preferences,
            avatarName: 'avatar.png',
            lastVisit: $lastVisit,
            loginCount: 7,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            firstname: $firstname,
            lastname: $lastname,
        );

        $this->assertSame($id, $user->getId());
        $this->assertSame($username, $user->getUsername());
        $this->assertSame($email, $user->getEmail());
        $this->assertSame($password, $user->getPassword());
        $this->assertSame($roles, $user->getRoles());
        $this->assertSame($status, $user->getStatus());
        $this->assertSame($security, $user->getSecurity());
        $this->assertSame($activeEmail, $user->getActiveEmail());
        $this->assertSame($resetPassword, $user->getResetPassword());
        $this->assertSame($preferences, $user->getPreferences());
        $this->assertSame('avatar.png', $user->getAvatarName());
        $this->assertSame($lastVisit, $user->getLastVisit());
        $this->assertSame(7, $user->getLoginCount());
        $this->assertSame($createdAt, $user->getCreatedAt());
        $this->assertSame($updatedAt, $user->getUpdatedAt());
        $this->assertSame($firstname, $user->getFirstname());
        $this->assertSame($lastname, $user->getLastname());
        $this->assertSame([], $user->getDomainEvents());
    }

    public function testRequestActivationThrowsWhenUserIsLocked(): void
    {
        $user = $this->createUser();
        $this->setUserStatus($user, UserStatus::blocked());

        $this->expectException(UserLockedException::class);

        $user->requestActivation('token', new DateTimeImmutable('+1 day'), new DateTimeImmutable());
    }

    public function testActivateThrowsWhenUserIsLocked(): void
    {
        $user = $this->createUser();
        $user->requestActivation('token', new DateTimeImmutable('+1 day'), new DateTimeImmutable());
        $this->setUserStatus($user, UserStatus::blocked());

        $this->expectException(UserLockedException::class);

        $user->activate('token', new DateTimeImmutable());
    }

    public function testActivateThrowsWhenTokenExpired(): void
    {
        $now = new DateTimeImmutable('2026-07-18 10:00:00');
        $user = $this->createUser();
        $user->requestActivation('token', $now->modify('+1 day'), $now);

        $this->expectException(UserDomainException::class);
        $this->expectExceptionMessage('Activation token has expired.');

        $user->activate('token', $now->modify('+1 day'));
    }

    /** Sans demande d'activation, aucune échéance : le jeton est traité comme expiré. */
    public function testActivateThrowsWhenNoActivationWasRequested(): void
    {
        $user = $this->createUser();

        $this->expectException(UserDomainException::class);
        $this->expectExceptionMessage('Activation token has expired.');

        $user->activate('token', new DateTimeImmutable());
    }

    public function testActivateThrowsWhenTokenDoesNotMatch(): void
    {
        $user = $this->createUser();
        $user->requestActivation('token', new DateTimeImmutable('+1 day'), new DateTimeImmutable());
        $user->clearDomainEvents();

        try {
            $user->activate('other-token', new DateTimeImmutable());
            $this->fail('A mismatching activation token must be rejected.');
        } catch (UserDomainException $exception) {
            $this->assertSame('Activation token is invalid.', $exception->getMessage());
        }

        $this->assertFalse($user->isActive());
        $this->assertSame([], $user->getDomainEvents());
    }

    public function testCompletePasswordResetThrowsWhenTokenExpired(): void
    {
        $now = new DateTimeImmutable('2026-07-18 10:00:00');
        $user = $this->createActiveUser();
        $user->requestPasswordReset('reset-token', $now->modify('+15 minutes'), $now);

        $this->expectException(UserDomainException::class);
        $this->expectExceptionMessage('Password reset token has expired.');

        $user->completePasswordReset('reset-token', HashedPassword::fromString('new-hash'), $now->modify('+15 minutes'));
    }

    public function testCompletePasswordResetThrowsWhenTokenDoesNotMatch(): void
    {
        $user = $this->createActiveUser();
        $user->requestPasswordReset('reset-token', new DateTimeImmutable('+15 minutes'), new DateTimeImmutable());

        $previousPassword = $user->getPassword();
        $user->clearDomainEvents();

        try {
            $user->completePasswordReset('other-token', HashedPassword::fromString('new-hash'), new DateTimeImmutable());
            $this->fail('A mismatching reset token must be rejected.');
        } catch (UserDomainException $exception) {
            $this->assertSame('Password reset token is invalid.', $exception->getMessage());
        }

        $this->assertSame($previousPassword, $user->getPassword());
        $this->assertSame([], $user->getDomainEvents());
    }

    /** Aucun échec à effacer : ni changement d'état, ni fait publié. */
    public function testResetWrongPasswordAttemptsDoesNothingWhenThereIsNoAttempt(): void
    {
        $user = $this->createActiveUser();
        $updatedAt = $user->getUpdatedAt();

        $user->resetWrongPasswordAttempts(new DateTimeImmutable('+1 minute'));

        $this->assertSame($updatedAt, $user->getUpdatedAt());
        $this->assertSame([], $user->getDomainEvents());
    }

    public function testUpdateByAdminUpdatesEmailAndNames(): void
    {
        $user = $this->createActiveUser();
        $email = EmailAddress::fromString('jane@example.com');
        $firstname = Firstname::fromString('Jane');
        $lastname = Lastname::fromString('Doe');
        $now = new DateTimeImmutable('2026-07-18 10:00:00');

        $user->updateByAdmin(now: $now, email: $email, firstname: $firstname, lastname: $lastname);

        $this->assertSame($email, $user->getEmail());
        $this->assertSame($firstname, $user->getFirstname());
        $this->assertSame($lastname, $user->getLastname());
        $this->assertSame($now, $user->getUpdatedAt());

        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserUpdatedByAdminEvent::class, $events[0]);
    }

    /** Activer un compte n'a rien de sensible : aucune réauthentification exigée. */
    public function testUpdateByAdminDoesNotRequireReauthenticationWhenAccessIsGranted(): void
    {
        $user = $this->createUser();
        $user->clearDomainEvents();

        $user->updateByAdmin(now: new DateTimeImmutable(), status: UserStatus::active());

        $this->assertTrue($user->isActive());
        $events = $user->getDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(UserUpdatedByAdminEvent::class, $events[0]);
    }

    private function setActiveEmail(User $user, ActiveEmail $activeEmail): void
    {
        $this->setProperty($user, 'activeEmail', $activeEmail);
    }

    private function setUserStatus(User $user, UserStatus $status): void
    {
        $this->setProperty($user, 'status', $status);
    }

    private function setResetPassword(User $user, ResetPassword $resetPassword): void
    {
        $this->setProperty($user, 'resetPassword', $resetPassword);
    }

    private function setProperty(User $user, string $property, mixed $value): void
    {
        $reflection = new ReflectionProperty(User::class, $property);
        $reflection->setValue($user, $value);
    }
}
