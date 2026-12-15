<?php

declare(strict_types=1);

namespace App\Tests\Application\Unit\User\UseCase\Command\Auth;

use App\Application\Shared\Port\ClockInterface;
use App\Application\Shared\Port\ConfigInterface;
use App\Application\Shared\Port\TransactionalInterface;
use App\Application\User\Port\AccessTokenProviderInterface;
use App\Application\User\Port\RefreshTokenHasherInterface;
use App\Application\User\Port\RefreshTokenRepositoryInterface;
use App\Application\User\Port\TokenProviderInterface;
use App\Application\User\Port\UserRepositoryInterface;
use App\Application\User\Service\AuthTokenIssuer;
use App\Application\User\UseCase\Command\Auth\RefreshToken\RefreshTokenCommand;
use App\Application\User\UseCase\Command\Auth\RefreshToken\RefreshTokenCommandHandler;
use App\Domain\User\Exception\Security\InvalidRefreshTokenException;
use App\Domain\User\Model\RefreshToken;
use App\Domain\User\Model\User;
use App\Domain\User\ValueObject\Access\RoleSet;
use App\Domain\User\ValueObject\Identity\EmailAddress;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use App\Domain\User\ValueObject\Lifecycle\UserStatus;
use App\Domain\User\ValueObject\Security\HashedPassword;
use App\Domain\User\ValueObject\Security\RefreshTokenHash;
use App\Domain\User\ValueObject\Security\RefreshTokenId;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Le jeton de rafraîchissement est à usage unique : présenté, il est supprimé — qu'il serve à
 * émettre une nouvelle paire ou qu'il soit refusé parce que expiré ou que son compte ne peut plus
 * se connecter. Seul un jeton inconnu n'a rien à supprimer.
 */
final class RefreshTokenTest extends TestCase
{
    private const string USER_ID = '550e8400-e29b-41d4-a716-446655440000';

    private UserRepositoryInterface&MockObject $userRepository;

    private RefreshTokenRepositoryInterface&MockObject $refreshTokenRepository;

    private RefreshTokenHasherInterface&MockObject $refreshTokenHasher;

    private AccessTokenProviderInterface&MockObject $accessTokenProvider;

    private TokenProviderInterface&MockObject $tokenProvider;

    private ConfigInterface&MockObject $config;

    private RefreshTokenCommandHandler $handler;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-07-18 10:00:00');
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $this->refreshTokenRepository = $this->createMock(RefreshTokenRepositoryInterface::class);
        $this->refreshTokenHasher = $this->createMock(RefreshTokenHasherInterface::class);
        $this->accessTokenProvider = $this->createMock(AccessTokenProviderInterface::class);
        $this->tokenProvider = $this->createMock(TokenProviderInterface::class);
        $this->config = $this->createMock(ConfigInterface::class);

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn($this->now);
        $transactional = $this->createStub(TransactionalInterface::class);
        $transactional->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback());

        $this->handler = new RefreshTokenCommandHandler(
            $this->userRepository,
            $this->refreshTokenRepository,
            $this->refreshTokenHasher,
            new AuthTokenIssuer(
                $this->accessTokenProvider,
                $this->tokenProvider,
                $this->refreshTokenHasher,
                $this->refreshTokenRepository,
                $this->config,
            ),
            $clock,
            $transactional,
        );
    }

    public function testHandleRotatesAValidTokenIntoANewPair(): void
    {
        $user = $this->user(UserStatus::active());
        $stored = $this->storedToken(expiresAt: $this->now->modify('+1 day'));

        $this->refreshTokenHasher->expects($this->exactly(2))
            ->method('hash')
            ->willReturnMap([['raw-refresh', 'stored-hash'], ['new-raw-refresh', 'new-hash']]);
        $this->refreshTokenRepository->expects($this->once())->method('findByHash')->willReturn($stored);
        $this->userRepository->expects($this->once())->method('findById')->with($user->getId())->willReturn($user);
        $this->refreshTokenRepository->expects($this->once())->method('delete')->with($stored);
        $this->refreshTokenRepository->expects($this->once())->method('nextIdentity')->willReturn(RefreshTokenId::fromString('550e8400-e29b-41d4-a716-446655440002'));
        $this->refreshTokenRepository->expects($this->once())
            ->method('save')
            ->with($this->callback(fn (RefreshToken $token): bool => $token->belongsTo($user->getId())
                && $token->getHash()->equals(RefreshTokenHash::fromString('new-hash'))
                && $token->getExpiresAt() == $this->now->modify('+30 days')));
        $this->config->expects($this->once())->method('getString')->with('jwt_refresh_ttl', 'P30D')->willReturn('P30D');
        $this->accessTokenProvider->expects($this->once())->method('issue')->with($user)->willReturn(['token' => 'access', 'expiresIn' => 900]);
        $this->tokenProvider->expects($this->once())->method('generateRandomToken')->willReturn('new-raw-refresh');

        $tokens = $this->handler->handle(new RefreshTokenCommand('raw-refresh'));

        $this->assertSame('access', $tokens->accessToken);
        $this->assertSame('new-raw-refresh', $tokens->refreshToken);
        $this->assertSame(900, $tokens->expiresIn);
    }

    public function testHandleRejectsAnUnknownTokenWithoutDeletingAnything(): void
    {
        $this->refreshTokenHasher->expects($this->once())->method('hash')->with('raw-refresh')->willReturn('unknown-hash');
        $this->refreshTokenRepository->expects($this->once())->method('findByHash')->willReturn(null);
        $this->refreshTokenRepository->expects($this->never())->method('delete');
        $this->userRepository->expects($this->never())->method('findById');
        $this->expectNoNewPair();

        $this->expectException(InvalidRefreshTokenException::class);

        $this->handler->handle(new RefreshTokenCommand('raw-refresh'));
    }

    /** Expiré à l'instant même : le jeton est supprimé, sans même relire le compte. */
    public function testHandleDeletesAndRejectsAnExpiredToken(): void
    {
        $stored = $this->storedToken(expiresAt: $this->now);

        $this->refreshTokenHasher->expects($this->once())->method('hash')->willReturn('stored-hash');
        $this->refreshTokenRepository->expects($this->once())->method('findByHash')->willReturn($stored);
        $this->refreshTokenRepository->expects($this->once())->method('delete')->with($stored);
        $this->userRepository->expects($this->never())->method('findById');
        $this->expectNoNewPair();

        $this->expectException(InvalidRefreshTokenException::class);

        $this->handler->handle(new RefreshTokenCommand('raw-refresh'));
    }

    /**
     * @param Closure(self): ?User $user
     */
    #[DataProvider('accountsThatCannotLogIn')]
    public function testHandleDeletesAndRejectsATokenWhoseAccountCannotLogIn(Closure $user): void
    {
        $stored = $this->storedToken(expiresAt: $this->now->modify('+1 day'));

        $this->refreshTokenHasher->expects($this->once())->method('hash')->willReturn('stored-hash');
        $this->refreshTokenRepository->expects($this->once())->method('findByHash')->willReturn($stored);
        $this->userRepository->expects($this->once())->method('findById')->willReturn($user($this));
        $this->refreshTokenRepository->expects($this->once())->method('delete')->with($stored);
        $this->expectNoNewPair();

        $this->expectException(InvalidRefreshTokenException::class);

        $this->handler->handle(new RefreshTokenCommand('raw-refresh'));
    }

    /**
     * @return iterable<string, array{Closure(self): ?User}>
     */
    public static function accountsThatCannotLogIn(): iterable
    {
        yield 'deleted' => [static fn (self $test): ?User => null];
        yield 'locked' => [static fn (self $test): User => $test->user(UserStatus::blocked())];
        yield 'not activated' => [static fn (self $test): User => $test->user(UserStatus::inactive())];
    }

    public function user(UserStatus $status): User
    {
        $user = User::createByAdmin(
            id: UserId::fromString(self::USER_ID),
            username: Username::fromString('john'),
            email: EmailAddress::fromString('john@example.com'),
            password: HashedPassword::fromString('hash'),
            roles: RoleSet::fromArray([RoleSet::ROLE_USER]),
            status: $status,
            now: new DateTimeImmutable('2026-07-01 10:00:00'),
        );
        $user->clearDomainEvents();

        return $user;
    }

    private function storedToken(DateTimeImmutable $expiresAt): RefreshToken
    {
        return RefreshToken::reconstitute(
            RefreshTokenId::fromString('550e8400-e29b-41d4-a716-446655440001'),
            UserId::fromString(self::USER_ID),
            RefreshTokenHash::fromString('stored-hash'),
            $expiresAt,
            new DateTimeImmutable('2026-07-01 10:00:00'),
        );
    }

    private function expectNoNewPair(): void
    {
        $this->accessTokenProvider->expects($this->never())->method('issue');
        $this->tokenProvider->expects($this->never())->method('generateRandomToken');
        $this->refreshTokenRepository->expects($this->never())->method('save');
        $this->config->expects($this->never())->method('getString');
    }
}
