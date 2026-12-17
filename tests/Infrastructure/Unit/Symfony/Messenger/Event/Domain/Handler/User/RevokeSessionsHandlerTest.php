<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Event\Domain\Handler\User;

use App\Application\User\Port\RefreshTokenRepositoryInterface;
use App\Domain\User\Event\Security\ReauthenticationReason;
use App\Domain\User\Event\Security\UserReauthenticationRequiredEvent;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Infrastructure\Adapter\Token\AuthVersionStoreInterface;
use App\Infrastructure\Symfony\Messenger\Event\Domain\Handler\User\RevokeSessionsHandler;
use App\Infrastructure\Symfony\Messenger\Event\Inbox\ProcessedEventLedgerInterface;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RevokeSessionsHandlerTest extends TestCase
{
    private const string USER_ID = '550e8400-e29b-41d4-a716-446655440000';

    private RefreshTokenRepositoryInterface&MockObject $refreshTokenRepository;

    private AuthVersionStoreInterface&MockObject $authVersionStore;

    private ProcessedEventLedgerInterface&MockObject $ledger;

    private RevokeSessionsHandler $handler;

    protected function setUp(): void
    {
        $this->refreshTokenRepository = $this->createMock(RefreshTokenRepositoryInterface::class);
        $this->authVersionStore = $this->createMock(AuthVersionStoreInterface::class);
        $this->ledger = $this->createMock(ProcessedEventLedgerInterface::class);

        $this->handler = new RevokeSessionsHandler(
            $this->refreshTokenRepository,
            $this->authVersionStore,
            $this->ledger,
        );
    }

    public function testItRevokesRefreshTokensAndRotatesAuthVersion(): void
    {
        $event = $this->event(ReauthenticationReason::PASSWORD_CHANGED);

        $this->theLedgerRunsTheEffect($event->eventId());
        $this->refreshTokenRepository->expects($this->once())
            ->method('deleteAllForUser')
            ->with($this->callback(static fn (UserId $id): bool => self::USER_ID === $id->toString()));
        $this->authVersionStore->expects($this->once())->method('rotate')->with(self::USER_ID);

        ($this->handler)($event);
    }

    /**
     * Un changement de rôles n'invalide pas les sessions : le prochain jeton portera
     * les nouveaux rôles.
     */
    public function testItLeavesSessionsIntactWhenOnlyRolesChanged(): void
    {
        $this->ledger->expects($this->never())->method('once');
        $this->refreshTokenRepository->expects($this->never())->method('deleteAllForUser');
        $this->authVersionStore->expects($this->never())->method('rotate');

        ($this->handler)($this->event(ReauthenticationReason::ROLES_CHANGED));
    }

    public function testItSkipsAnAlreadyProcessedEvent(): void
    {
        // `once()` n'execute pas l'effet : c'est ce que fait l'inbox sur un evenement deja traite.
        $this->ledger->expects($this->once())->method('once');
        $this->refreshTokenRepository->expects($this->never())->method('deleteAllForUser');
        $this->authVersionStore->expects($this->never())->method('rotate');

        ($this->handler)($this->event(ReauthenticationReason::PASSWORD_CHANGED));
    }

    /** L'inbox laisse passer l'evenement : elle execute l'effet qu'on lui confie. */
    private function theLedgerRunsTheEffect(string $eventId): void
    {
        $this->ledger->expects($this->once())->method('once')
            ->with($eventId, RevokeSessionsHandler::class)
            ->willReturnCallback(static function (string $eventId, string $handler, callable $effect): void {
                $effect();
            });
    }

    private function event(ReauthenticationReason $reason): UserReauthenticationRequiredEvent
    {
        return new UserReauthenticationRequiredEvent(
            UserId::fromString(self::USER_ID),
            $reason,
            new DateTimeImmutable('2026-08-06 12:00:00'),
        );
    }
}
