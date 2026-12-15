<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Event\Domain\Handler\User;

use App\Domain\User\Event\Lifecycle\UserRegisteredEvent;
use App\Domain\User\Event\Management\UserCreatedByAdminEvent;
use App\Domain\User\Event\Management\UserDeletedByAdminEvent;
use App\Domain\User\Event\Profile\UserRenamedEvent;
use App\Domain\User\Event\UserDomainEventInterface;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use App\Infrastructure\Messaging\IntegrationBusUnavailableException;
use App\Infrastructure\Messaging\UserIntegrationEvent;
use App\Infrastructure\Messaging\UserIntegrationEventPublisherInterface;
use App\Infrastructure\Symfony\Messenger\Event\Domain\Handler\User\PublishUserIntegrationEventHandler;
use App\Infrastructure\Symfony\Messenger\Event\Inbox\ProcessedEventLedgerInterface;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

final class PublishUserIntegrationEventHandlerTest extends TestCase
{
    private const string USER_ID = '550e8400-e29b-41d4-a716-446655440000';

    private const string OCCURRED_ON = '2026-08-06 12:00:00';

    private UserIntegrationEventPublisherInterface&MockObject $publisher;

    private ProcessedEventLedgerInterface&MockObject $ledger;

    /** Vrai des que le fait est annonce : voir `testItMarksTheEventAfterPublishing`. */
    private bool $published = false;

    private PublishUserIntegrationEventHandler $handler;

    protected function setUp(): void
    {
        $this->publisher = $this->createMock(UserIntegrationEventPublisherInterface::class);
        $this->ledger = $this->createMock(ProcessedEventLedgerInterface::class);
        $this->published = false;

        $this->handler = new PublishUserIntegrationEventHandler($this->publisher, $this->ledger);
    }

    /**
     * Les quatre faits publics de ce service, et le type du contrat qui leur correspond. Le pseudo
     * accompagne les creations et le renommage, jamais la suppression : c'est la seule donnee de
     * profil du contrat, publique par nature.
     */
    #[DataProvider('publishedFacts')]
    public function testItAnnouncesTheFactWithItsContractType(
        string $method,
        UserDomainEventInterface $event,
        string $expectedType,
        ?string $expectedUsername,
    ): void {
        $this->ledger->method('hasProcessed')->willReturn(false);
        $this->ledger->expects($this->once())->method('markProcessed')
            ->with($event->eventId(), PublishUserIntegrationEventHandler::class);

        $announced = null;
        $this->publisher->expects($this->once())->method('publish')
            ->willReturnCallback(function (UserIntegrationEvent $given) use (&$announced): void {
                $announced = $given;
            });

        $this->handler->{$method}($event);

        self::assertInstanceOf(UserIntegrationEvent::class, $announced);
        self::assertSame($expectedType, $announced->type);
        self::assertSame($event->eventId(), $announced->eventId);
        self::assertSame(self::USER_ID, $announced->userAccountId);
        self::assertSame(self::OCCURRED_ON, $announced->occurredAt->format('Y-m-d H:i:s'));
        self::assertSame($expectedUsername, $announced->username);
    }

    /**
     * @return iterable<string, array{string, UserDomainEventInterface, string, ?string}>
     */
    public static function publishedFacts(): iterable
    {
        $userId = UserId::fromString(self::USER_ID);
        $occurredOn = new DateTimeImmutable(self::OCCURRED_ON);
        $username = Username::fromString('venom');

        yield 'inscription' => [
            'onUserRegistered',
            new UserRegisteredEvent($userId, $username, $occurredOn),
            'identity.user.registered',
            'venom',
        ];

        yield 'creation admin' => [
            'onUserCreatedByAdmin',
            new UserCreatedByAdminEvent($userId, $username, $occurredOn),
            'identity.user.created_by_admin',
            'venom',
        ];

        yield 'renommage' => [
            'onUserRenamed',
            new UserRenamedEvent($userId, Username::fromString('neller'), $occurredOn),
            'identity.user.renamed',
            'neller',
        ];

        yield 'suppression admin' => [
            'onUserDeletedByAdmin',
            new UserDeletedByAdminEvent($userId, $occurredOn),
            'identity.user.deleted',
            null,
        ];
    }

    /**
     * **L'ordre porte la garantie.** Marquer avant de publier echangerait un doublon au rejeu —
     * que le consommateur deduplique — contre une perte definitive que personne ne rattrape.
     */
    public function testItMarksTheEventAfterPublishing(): void
    {
        $event = $this->registeredEvent();
        $this->ledger->method('hasProcessed')->willReturn(false);

        $this->publisher->expects($this->once())->method('publish')
            ->willReturnCallback(function (): void {
                $this->published = true;
            });

        $this->ledger->expects($this->once())->method('markProcessed')
            ->with($event->eventId(), PublishUserIntegrationEventHandler::class)
            ->willReturnCallback(function (): void {
                self::assertTrue($this->published, 'Le marquage doit suivre la publication.');
            });

        $this->handler->onUserRegistered($event);
    }

    /** Redelivrance depuis l'outbox : un fait deja annonce ne doit pas l'etre deux fois. */
    public function testItSkipsAnEventItHasAlreadyPublished(): void
    {
        $event = $this->registeredEvent();

        $this->ledger->expects($this->once())->method('hasProcessed')
            ->with($event->eventId(), PublishUserIntegrationEventHandler::class)
            ->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->ledger->expects($this->never())->method('markProcessed');

        $this->handler->onUserRegistered($event);
    }

    /**
     * Si la publication echoue, rien n'est marque : Messenger rejoue le message depuis l'outbox,
     * puis l'envoie en file d'echec au bout de six essais. Un fait annonce a tort serait, lui,
     * definitivement perdu.
     */
    /**
     * Un echec qui n'est pas une indisponibilite remonte **tel quel** : six essais, puis la file
     * d'echec, ou il sera vu. `RecoverableMessageHandlingException` heritant elle aussi de
     * `RuntimeException`, attendre ce type ne suffit pas : il faut verifier qu'il n'est pas
     * devenu recuperable, sans quoi un defaut serait rejoue sans fin, en silence.
     */
    public function testItMarksNothingWhenThePublicationFails(): void
    {
        $failure = new RuntimeException('requete refusee');

        $this->ledger->method('hasProcessed')->willReturn(false);
        $this->publisher->expects($this->once())->method('publish')->willThrowException($failure);
        $this->ledger->expects($this->never())->method('markProcessed');

        try {
            $this->handler->onUserRegistered($this->registeredEvent());
            self::fail('Un echec de publication doit remonter.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
            self::assertNotInstanceOf(RecoverableExceptionInterface::class, $e);
        }
    }

    /**
     * Le bus injoignable devient un echec **recuperable** : Messenger le rejoue sans limite de
     * nombre, au lieu de l'envoyer dans la file d'echec au bout de dix minutes. Rien n'est marque,
     * donc le fait partira au retour du bus.
     */
    public function testItKeepsRetryingWhileTheBusIsUnavailable(): void
    {
        $unavailable = IntegrationBusUnavailableException::because(new RuntimeException('Could not contact remote server.'));

        $this->ledger->method('hasProcessed')->willReturn(false);
        $this->publisher->expects($this->once())->method('publish')->willThrowException($unavailable);
        $this->ledger->expects($this->never())->method('markProcessed');

        try {
            $this->handler->onUserRegistered($this->registeredEvent());
            self::fail('Un bus injoignable doit faire echouer la publication.');
        } catch (RecoverableMessageHandlingException $e) {
            self::assertSame($unavailable, $e->getPrevious());
        }
    }

    private function registeredEvent(): UserRegisteredEvent
    {
        return new UserRegisteredEvent(
            UserId::fromString(self::USER_ID),
            Username::fromString('venom'),
            new DateTimeImmutable(self::OCCURRED_ON),
        );
    }
}
