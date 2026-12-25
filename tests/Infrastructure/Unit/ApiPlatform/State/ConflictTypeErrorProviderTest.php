<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\ApiPlatform\State;

use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ApiResource\Error;
use ApiPlatform\State\ProviderInterface;
use App\Domain\SharedKernel\Exception\DomainException;
use App\Domain\User\Exception\Uniqueness\EmailAlreadyUsedException;
use App\Domain\User\Exception\Uniqueness\UsernameAlreadyUsedException;
use App\Infrastructure\ApiPlatform\State\ConflictTypeErrorProvider;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

final class ConflictTypeErrorProviderTest extends TestCase
{
    /**
     * @return Generator<string, array{Throwable, string}>
     */
    public static function provideTypes(): Generator
    {
        yield 'Email already used' => [new EmailAlreadyUsedException(), '/errors/email-already-used'];
        yield 'Username already used' => [new UsernameAlreadyUsedException(), '/errors/username-already-used'];
        yield 'Another error keeps its type' => [new DomainException('Something else.'), '/errors/409'];
    }

    #[DataProvider('provideTypes')]
    public function testNamesTheConflict(Throwable $exception, string $type): void
    {
        $error = $this->provide(Error::createFromException($exception, 409), $exception);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame($type, $error->getType());
    }

    public function testReturnsAnotherResultAsIs(): void
    {
        $result = new stdClass();

        self::assertSame($result, $this->provide($result, new EmailAlreadyUsedException()));
    }

    private function provide(object $result, Throwable $exception): object|array|null
    {
        $decorated = $this->createStub(ProviderInterface::class);
        $decorated->method('provide')->willReturn($result);

        $request = new Request();
        $request->attributes->set('exception', $exception);

        return new ConflictTypeErrorProvider($decorated)->provide(new Get(), [], ['request' => $request]);
    }
}
