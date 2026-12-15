<?php

declare(strict_types=1);

namespace App\Tests\Application\Unit\Shared;

use App\Application\Shared\DateIntervalTrait;
use Closure;
use DateInterval;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Les durées (TTL des jetons) viennent de la configuration : une durée mal écrite doit être
 * signalée avec la valeur fautive, pas par l'exception muette de `DateInterval`.
 */
final class DateIntervalTraitTest extends TestCase
{
    public function testCreatesTheIntervalOfAValidSpec(): void
    {
        $interval = $this->createInterval()('P30D');

        $this->assertSame(30, $interval->d);
    }

    public function testNamesTheInvalidSpecAndKeepsTheCause(): void
    {
        try {
            $this->createInterval()('thirty days');
            $this->fail('An invalid interval spec must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Invalid interval spec "thirty days"', $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
        }
    }

    /**
     * @return Closure(string): DateInterval la méthode du trait, exposée par une classe qui l'utilise
     */
    private function createInterval(): Closure
    {
        $subject = new class {
            use DateIntervalTrait;

            public function interval(string $spec): DateInterval
            {
                return $this->createInterval($spec);
            }
        };

        return $subject->interval(...);
    }
}
