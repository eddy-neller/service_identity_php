<?php

declare(strict_types=1);

namespace App\Tests\Application\Unit\User\UseCase\Query\Account;

use App\Application\User\Port\TokenProviderInterface;
use App\Application\User\Port\UserRepositoryInterface;
use App\Application\User\UseCase\Query\Account\CheckPasswordResetToken\CheckPasswordResetTokenQuery;
use App\Application\User\UseCase\Query\Account\CheckPasswordResetToken\CheckPasswordResetTokenQueryHandler;
use App\Domain\User\Model\User;
use App\Domain\User\ValueObject\Identity\EmailAddress;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use App\Domain\User\ValueObject\Profile\Preferences;
use App\Domain\User\ValueObject\Security\HashedPassword;
use App\Domain\User\ValueObject\Security\ResetPassword;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class CheckPasswordResetTokenTest extends TestCase
{
    private UserRepositoryInterface&MockObject $repository;

    private TokenProviderInterface&MockObject $tokenProvider;

    private CheckPasswordResetTokenQueryHandler $handler;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(UserRepositoryInterface::class);
        $this->tokenProvider = $this->createMock(TokenProviderInterface::class);
        $this->handler = new CheckPasswordResetTokenQueryHandler(
            $this->repository,
            $this->tokenProvider,
        );
    }

    public function testHandleReturnsValidWhenTokenIsValid(): void
    {
        $token = 'encoded-token';
        $email = 'test@example.com';
        $rawToken = 'raw-token';
        $query = new CheckPasswordResetTokenQuery($token);
        $user = $this->createUserWithResetToken($email, $rawToken, time() + 3600);

        $this->tokenProvider->expects($this->once())
            ->method('split')
            ->with($token)
            ->willReturn(['email' => $email, 'token' => $rawToken]);

        $this->repository->expects($this->once())
            ->method('findByResetPasswordToken')
            ->with($rawToken)
            ->willReturn($user);

        $output = $this->handler->handle($query);

        $this->assertTrue($output);
    }

    /** Une requête de vérification ne lève rien : un jeton illisible est simplement invalide. */
    public function testHandleReturnsInvalidForAnUnreadableTokenWithoutLookup(): void
    {
        $this->tokenProvider->expects($this->once())->method('split')->with('not-a-token')->willReturn(null);
        $this->repository->expects($this->never())->method('findByResetPasswordToken');

        $this->assertFalse($this->handler->handle(new CheckPasswordResetTokenQuery('not-a-token')));
    }

    public function testHandleReturnsInvalidWhenTheTokenCarriesAMalformedEmail(): void
    {
        $this->tokenProvider->expects($this->once())
            ->method('split')
            ->willReturn(['email' => 'not-an-email', 'token' => 'raw-token']);
        $this->repository->expects($this->never())->method('findByResetPasswordToken');

        $this->assertFalse($this->handler->handle(new CheckPasswordResetTokenQuery('encoded-token')));
    }

    public function testHandleReturnsInvalidWhenUserNotFound(): void
    {
        $token = 'encoded-token';
        $email = 'test@example.com';
        $rawToken = 'raw-token';
        $query = new CheckPasswordResetTokenQuery($token);

        $this->tokenProvider->expects($this->once())
            ->method('split')
            ->with($token)
            ->willReturn(['email' => $email, 'token' => $rawToken]);

        $this->repository->expects($this->once())
            ->method('findByResetPasswordToken')
            ->with($rawToken)
            ->willReturn(null);

        $output = $this->handler->handle($query);

        $this->assertFalse($output);
    }

    public function testHandleReturnsInvalidWhenEmailMismatch(): void
    {
        $token = 'encoded-token';
        $email = 'test@example.com';
        $rawToken = 'raw-token';
        $query = new CheckPasswordResetTokenQuery($token);
        $user = $this->createUserWithResetToken('other@example.com', $rawToken, time() + 3600);

        $this->tokenProvider->expects($this->once())
            ->method('split')
            ->with($token)
            ->willReturn(['email' => $email, 'token' => $rawToken]);

        $this->repository->expects($this->once())
            ->method('findByResetPasswordToken')
            ->with($rawToken)
            ->willReturn($user);

        $output = $this->handler->handle($query);

        $this->assertFalse($output);
    }

    public function testHandleReturnsInvalidWhenTokenExpired(): void
    {
        $token = 'encoded-token';
        $email = 'test@example.com';
        $rawToken = 'raw-token';
        $query = new CheckPasswordResetTokenQuery($token);
        $user = $this->createUserWithResetToken($email, $rawToken, time() - 3600);

        $this->tokenProvider->expects($this->once())
            ->method('split')
            ->with($token)
            ->willReturn(['email' => $email, 'token' => $rawToken]);

        $this->repository->expects($this->once())
            ->method('findByResetPasswordToken')
            ->with($rawToken)
            ->willReturn($user);

        $output = $this->handler->handle($query);

        $this->assertFalse($output);
    }

    public function testHandleReturnsInvalidWhenTokenMismatch(): void
    {
        $token = 'encoded-token';
        $email = 'test@example.com';
        $rawToken = 'raw-token';
        $query = new CheckPasswordResetTokenQuery($token);
        $user = $this->createUserWithResetToken($email, 'different-token', time() + 3600);

        $this->tokenProvider->expects($this->once())
            ->method('split')
            ->with($token)
            ->willReturn(['email' => $email, 'token' => $rawToken]);

        $this->repository->expects($this->once())
            ->method('findByResetPasswordToken')
            ->with($rawToken)
            ->willReturn($user);

        $output = $this->handler->handle($query);

        $this->assertFalse($output);
    }

    private function createUserWithResetToken(string $email, string $token, int $ttl): User
    {
        $user = User::register(
            id: UserId::fromString('550e8400-e29b-41d4-a716-446655440000'),
            username: Username::fromString('testuser'),
            email: EmailAddress::fromString($email),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );

        $resetPassword = ResetPassword::create(
            token: $token,
            tokenTtl: $ttl,
        );

        $reflection = new ReflectionProperty(User::class, 'resetPassword');
        $reflection->setValue($user, $resetPassword);

        return $user;
    }
}
