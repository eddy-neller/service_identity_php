<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Transport;

use App\Infrastructure\Symfony\Messenger\Transport\DatabaseOutageTolerantTransport;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;

final class DatabaseOutageTolerantTransportTest extends TestCase
{
    private const string START = '2026-12-11 00:00:00';

    /** Le transport reellement decore en production : il porte les capacites a conserver. */
    private DoctrineTransport&Stub $inner;

    private MockClock $clock;

    private TestHandler $logs;

    private Logger $logger;

    private DatabaseOutageTolerantTransport $transport;

    protected function setUp(): void
    {
        $this->inner = $this->createStub(DoctrineTransport::class);
        $this->clock = new MockClock(self::START);
        $this->logs = new TestHandler();
        $this->logger = new Logger('test', [$this->logs]);

        $this->transport = new DatabaseOutageTolerantTransport($this->inner, $this->clock, $this->logger);
    }

    /**
     * La base injoignable, sous les formes relevees en arretant PostgreSQL : le consommateur attend
     * au lieu de mourir. C'est ce qui l'empeche de finir `FATAL` sous Supervisor apres quatre
     * minutes de panne, l'outbox ne publiant alors plus rien jusqu'a une relance a la main.
     */
    #[DataProvider('unreachableDatabase')]
    public function testItWaitsInsteadOfDyingWhenTheDatabaseIsUnreachable(Throwable $cause): void
    {
        $this->inner->method('get')->willThrowException($this->asReceiverFailure($cause));

        self::assertSame([], $this->transport->get());
        self::assertSame(1, $this->secondsWaited());
        self::assertTrue($this->logs->hasWarningThatContains('Outbox database unreachable'));
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function unreachableDatabase(): iterable
    {
        yield 'conteneur arrete : hote introuvable (08006)' => [new ConnectionException(self::driverFailure('could not translate host name "database" to address', '08006'), null)];
        yield 'connexion coupee par l arret du serveur' => [new ConnectionLost(self::driverFailure('FATAL:  terminating connection due to administrator command', 'HY000'), null)];
        yield 'serveur en cours d arret ou de demarrage (57P03)' => [new DriverException(self::driverFailure('the database system is starting up', '57P03'), null)];
    }

    /**
     * Le cas ordinaire : base joignable, les messages passent, sans attente ni journal. Un « de
     * nouveau joignable » sans panne avant lui ferait chercher un incident qui n'a pas eu lieu.
     */
    public function testItStaysSilentWhileTheDatabaseAnswers(): void
    {
        $envelope = new Envelope(new stdClass());
        $this->inner->method('get')->willReturn([$envelope]);

        self::assertSame([$envelope], $this->transport->get());
        self::assertSame(0, $this->secondsWaited());
        self::assertSame([], $this->logs->getRecords());
    }

    /**
     * L'attente double a chaque echec, et plafonne a 30 s : le retour de la base est vu en 30 s au
     * plus, sans la marteler pendant une longue panne.
     */
    public function testItWaitsLongerAtEachFailureUpToThirtySeconds(): void
    {
        $this->inner->method('get')->willThrowException($this->asReceiverFailure($this->connectionRefused()));

        $waits = [];
        for ($attempt = 0; $attempt < 7; ++$attempt) {
            $before = $this->secondsWaited();
            $this->transport->get();
            $waits[] = $this->secondsWaited() - $before;
        }

        self::assertSame([1, 2, 4, 8, 16, 30, 30], $waits);
    }

    /**
     * Au retour de la base, les messages sont rendus, le retour est journalise, et l'attente repart
     * de 1 s : une panne suivante ne commence pas au plafond. Un `get()` qui rend la main suffit
     * comme preuve : la reception Doctrine est synchrone.
     */
    public function testItResumesAndStartsOverOnceTheDatabaseIsBack(): void
    {
        $down = $this->asReceiverFailure($this->connectionRefused());
        $envelope = new Envelope(new stdClass());
        $this->inner->method('get')->willReturnCallback(static function () use ($down, $envelope): array {
            static $calls = 0;

            return match ($calls++) {
                0, 1, 3 => throw $down,
                default => [$envelope],
            };
        });

        $this->transport->get();
        $this->transport->get();
        self::assertSame([$envelope], $this->transport->get());
        self::assertTrue($this->logs->hasRecordThatPasses(
            static fn (LogRecord $record): bool => str_contains($record->message, 'Outbox database reachable again') && 2 === $record->context['attempts'],
            Level::Info,
        ));

        $before = $this->secondsWaited();
        $this->transport->get();
        self::assertSame(1, $this->secondsWaited() - $before);
    }

    /**
     * Le temoin des precedents : une erreur qui n'est **pas** une indisponibilite remonte, sans
     * attendre. Une table absente ne reviendra pas en attendant : le processus doit mourir
     * bruyamment, pas attendre en silence.
     */
    public function testItLetsAnyOtherDatabaseFailureThrough(): void
    {
        $failure = $this->asReceiverFailure(new TableNotFoundException(self::driverFailure('relation "messenger_messages" does not exist', '42P01'), null));
        $this->inner->method('get')->willThrowException($failure);

        try {
            $this->transport->get();
            self::fail('Une erreur qui n est pas une indisponibilite doit remonter.');
        } catch (TransportException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(0, $this->secondsWaited());
    }

    /**
     * Messenger active chaque capacite par `instanceof` sur le transport : en oublier une la ferait
     * disparaitre sans erreur (`messenger:stats` cesserait de lister la file). `send()` est le chemin
     * nominal de l'outbox : l'INSERT dans la transaction de l'agregat.
     */
    public function testItKeepsEveryCapabilityOfTheDecoratedTransport(): void
    {
        $envelope = new Envelope(new stdClass());
        $inner = $this->createMock(DoctrineTransport::class);
        $transport = new DatabaseOutageTolerantTransport($inner, $this->clock, $this->logger);

        $inner->expects($this->once())->method('ack')->with($envelope);
        $inner->expects($this->once())->method('reject')->with($envelope);
        $inner->expects($this->once())->method('send')->with($envelope)->willReturn($envelope);
        $inner->expects($this->once())->method('setup');
        $inner->expects($this->once())->method('getMessageCount')->willReturn(3);
        $inner->expects($this->once())->method('all')->with(10)->willReturn([$envelope]);
        $inner->expects($this->once())->method('find')->with('42')->willReturn($envelope);
        $inner->expects($this->once())->method('keepalive')->with($envelope, 30);

        $transport->ack($envelope);
        $transport->reject($envelope);
        self::assertSame($envelope, $transport->send($envelope));
        $transport->setup();
        self::assertSame(3, $transport->getMessageCount());
        self::assertSame([$envelope], $transport->all(10));
        self::assertSame($envelope, $transport->find('42'));
        $transport->keepalive($envelope, 30);
    }

    /**
     * Un transport decore qui ne sait ni compter ses messages ni les lister : le
     * decorateur le dit au lieu de rendre un faux zero ou une liste vide, qui feraient croire a une
     * file vide. La commande echoue alors avec le nom du transport en cause.
     */
    public function testItRefusesACapabilityTheDecoratedTransportLacks(): void
    {
        $transport = new DatabaseOutageTolerantTransport($this->createStub(TransportInterface::class), $this->clock, $this->logger);

        try {
            $transport->getMessageCount();
            self::fail('getMessageCount() should refuse a transport that cannot count.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('cannot count its messages', $exception->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot list its messages');

        $transport->find('42');
    }

    private function secondsWaited(): int
    {
        return $this->clock->now()->getTimestamp() - (new MockClock(self::START))->now()->getTimestamp();
    }

    /** Ce que `DoctrineReceiver::get()` leve pour toute erreur DBAL. */
    private function asReceiverFailure(Throwable $cause): TransportException
    {
        return new TransportException($cause->getMessage(), 0, $cause);
    }

    private function connectionRefused(): ConnectionException
    {
        return new ConnectionException(self::driverFailure('connection refused', '08006'), null);
    }

    /** L'erreur du pilote, avec son SQLSTATE, que DBAL convertit selon ce code. */
    private static function driverFailure(string $message, string $sqlState): AbstractException
    {
        return new class($message, $sqlState) extends AbstractException {
        };
    }
}
