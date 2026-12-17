<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Integration\Persistence;

use App\Application\Shared\Port\ClockInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineTransactional;
use App\Infrastructure\Persistence\Doctrine\Inbox\DoctrineProcessedEventLedger;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineProcessedEventLedgerTest extends KernelTestCase
{
    private const string HANDLER = 'App\Tests\Infrastructure\Integration\Symfony\Messenger\Event\FakeHandler';

    private EntityManagerInterface $em;

    private DoctrineProcessedEventLedger $ledger;

    private DoctrineTransactional $transactional;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->em = $kernel->getContainer()->get('doctrine')->getManager();

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-08-06 12:00:00'));

        $this->ledger = new DoctrineProcessedEventLedger($this->em, $clock);
        $this->transactional = new DoctrineTransactional($this->em);
    }

    public function testAnUnknownEventIsNotConsideredProcessed(): void
    {
        $this->assertFalse($this->ledger->hasProcessed($this->eventId(), self::HANDLER));
    }

    public function testMarkingMakesTheEventProcessedForThatHandlerOnly(): void
    {
        $eventId = $this->eventId();

        $this->ledger->markProcessed($eventId, self::HANDLER);

        $this->assertTrue($this->ledger->hasProcessed($eventId, self::HANDLER));
        $this->assertFalse($this->ledger->hasProcessed($eventId, 'AnotherHandler'));
        $this->assertFalse($this->ledger->hasProcessed($this->eventId(), self::HANDLER));
    }

    /**
     * Deux workers peuvent marquer la même redélivrance : le second passage ne doit pas
     * remonter de violation de contrainte.
     */
    public function testMarkingTwiceIsHarmless(): void
    {
        $eventId = $this->eventId();

        $this->ledger->markProcessed($eventId, self::HANDLER);
        $this->ledger->markProcessed($eventId, self::HANDLER);

        $this->assertSame(1, $this->countEntries($eventId));
    }

    /**
     * C'est ce qui donne l'exactement-une-fois aux handlers à effet base : si l'effet est
     * annulé, la trace de traitement l'est aussi.
     */
    public function testMarkingIsRolledBackWithTheTransaction(): void
    {
        $eventId = $this->eventId();

        try {
            $this->transactional->transactional(function () use ($eventId): void {
                $this->ledger->markProcessed($eventId, self::HANDLER);

                throw new RuntimeException('Effet métier en échec.');
            });
        } catch (RuntimeException) {
            // L'échec est propagé par `transactional()` après rollback : c'est le scénario testé.
        }

        $this->assertFalse($this->ledger->hasProcessed($eventId, self::HANDLER));
    }

    /**
     * **L'ordre porte la garantie.** Marquer avant l'effet echangerait un doublon au rejeu contre
     * une perte definitive : pendant l'effet, l'evenement ne doit donc pas encore etre marque.
     */
    public function testOnceMarksTheEventAfterTheEffect(): void
    {
        $eventId = $this->eventId();
        $markedDuringTheEffect = null;

        $this->ledger->once($eventId, self::HANDLER, function () use ($eventId, &$markedDuringTheEffect): void {
            $markedDuringTheEffect = $this->ledger->hasProcessed($eventId, self::HANDLER);
        });

        $this->assertFalse($markedDuringTheEffect);
        $this->assertTrue($this->ledger->hasProcessed($eventId, self::HANDLER));
    }

    /** Une redelivrance n'execute pas l'effet une seconde fois, mais un autre handler a le sien. */
    public function testOnceRunsTheEffectOncePerHandler(): void
    {
        $eventId = $this->eventId();
        $runs = [];

        foreach ([self::HANDLER, self::HANDLER, 'AnotherHandler'] as $handler) {
            $this->ledger->once($eventId, $handler, static function () use ($handler, &$runs): void {
                $runs[] = $handler;
            });
        }

        $this->assertSame([self::HANDLER, 'AnotherHandler'], $runs);
        $this->assertSame(2, $this->countEntries($eventId));
    }

    /** Un effet en echec doit etre rejoue : rien n'est marque, et l'exception remonte telle quelle. */
    public function testOnceMarksNothingWhenTheEffectFails(): void
    {
        $eventId = $this->eventId();
        $failure = new RuntimeException('Effet en échec.');
        $caught = null;

        try {
            $this->ledger->once($eventId, self::HANDLER, static function () use ($failure): void {
                throw $failure;
            });
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertFalse($this->ledger->hasProcessed($eventId, self::HANDLER));
    }

    private function countEntries(string $eventId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM processed_event WHERE event_id = :eventId',
            ['eventId' => $eventId],
        );
    }

    private function eventId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
