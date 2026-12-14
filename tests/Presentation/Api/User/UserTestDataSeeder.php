<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Api\User;

use App\Application\Shared\Port\TransactionalInterface;
use App\Application\User\Port\PasswordHasherInterface;
use App\Application\User\Port\UserRepositoryInterface;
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
use Ramsey\Uuid\Uuid;

/**
 * Six comptes, dont le mot de passe est le nom d'utilisateur et l'e-mail `<nom>@en-develop.fr` :
 * `BaseTest::login()` s'appuie sur cette convention. Les identifiants sont des UUID v5 du nom,
 * pour que `BaseTest::getToken()` signe un `sub` qui existe sans lire la base.
 *
 * Le nombre est contraint par la pagination testée (`page=3`, deux par page) ; `user_member_9` sert
 * au verrouillage après trop d'échecs, `user_activation` aux parcours d'activation et de
 * réinitialisation, avec un jeton connu. Chaque compte porte un avatar : sans lui, `avatarUrl` est
 * nul, donc absent du JSON.
 */
final readonly class UserTestDataSeeder
{
    public const string ACTIVATION_USERNAME = 'user_activation';

    public const string ACTIVATION_EMAIL = 'user_activation@en-develop.fr';

    public const string ACTIVATION_RAW_TOKEN = 'valid-activation-token-123';

    private const string USER_ID_NAMESPACE = 'd2766be4-a9d4-5a98-a2bb-705ef940e535';

    private const string AVATAR_NAME = 'avatar.png';

    /** @var array<string, list<string>> nom d'utilisateur => rôles, pour les comptes actifs */
    private const array ACTIVE_USERS = [
        'user_admin' => ['ROLE_ADMIN'],
        'user_moder' => ['ROLE_MODERATEUR'],
        'user_member' => ['ROLE_USER'],
        'user_member_1' => ['ROLE_USER'],
        'user_member_9' => ['ROLE_USER'],
    ];

    public function __construct(
        private UserRepositoryInterface $users,
        private PasswordHasherInterface $passwordHasher,
        private TransactionalInterface $transactional,
    ) {
    }

    public static function userIdOf(string $username): string
    {
        return Uuid::uuid5(self::USER_ID_NAMESPACE, $username)->toString();
    }

    public function seed(): void
    {
        $now = new DateTimeImmutable('2025-01-01 10:00:00');
        $tokenTtl = new DateTimeImmutable('+10 years')->getTimestamp();

        $this->transactional->transactional(function () use ($now, $tokenTtl): void {
            foreach (self::ACTIVE_USERS as $username => $roles) {
                $this->users->save($this->user(
                    username: $username,
                    roles: $roles,
                    status: UserStatus::active(),
                    activeEmail: ActiveEmail::create(),
                    resetPassword: ResetPassword::create(),
                    now: $now,
                ));
            }

            $this->users->save($this->user(
                username: self::ACTIVATION_USERNAME,
                roles: ['ROLE_USER'],
                status: UserStatus::inactive(),
                activeEmail: ActiveEmail::create(token: self::ACTIVATION_RAW_TOKEN, tokenTtl: $tokenTtl),
                resetPassword: ResetPassword::create(token: self::ACTIVATION_RAW_TOKEN, tokenTtl: $tokenTtl),
                now: $now,
            ));
        });
    }

    /** @param list<string> $roles */
    private function user(
        string $username,
        array $roles,
        UserStatus $status,
        ActiveEmail $activeEmail,
        ResetPassword $resetPassword,
        DateTimeImmutable $now,
    ): User {
        return User::reconstitute(
            id: UserId::fromString(self::userIdOf($username)),
            username: Username::fromString($username),
            email: EmailAddress::fromString($username . '@en-develop.fr'),
            password: HashedPassword::fromString($this->passwordHasher->hash($username)),
            roles: RoleSet::fromArray($roles),
            status: $status,
            security: Security::create(),
            activeEmail: $activeEmail,
            resetPassword: $resetPassword,
            preferences: Preferences::create(),
            avatarName: self::AVATAR_NAME,
            lastVisit: $now,
            loginCount: 0,
            createdAt: $now,
            updatedAt: $now,
            firstname: Firstname::fromString('Test'),
            lastname: Lastname::fromString(ucfirst($username)),
        );
    }
}
