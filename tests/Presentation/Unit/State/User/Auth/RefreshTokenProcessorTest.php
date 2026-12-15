<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Unit\State\User\Auth;

use ApiPlatform\Metadata\Operation;
use App\Application\Shared\CQRS\Command\CommandBusInterface;
use App\Application\User\ReadModel\AuthTokens;
use App\Application\User\UseCase\Command\Auth\RefreshToken\RefreshTokenCommand;
use App\Presentation\Shared\State\PresentationErrorCode;
use App\Presentation\User\Dto\Auth\RefreshTokenInput;
use App\Presentation\User\Presenter\Auth\AuthResourcePresenter;
use App\Presentation\User\State\Auth\RefreshTokenProcessor;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class RefreshTokenProcessorTest extends TestCase
{
    public function testProcessDispatchesRefreshAndPresentsTokens(): void
    {
        $bus = $this->createMock(CommandBusInterface::class);
        $operation = $this->createMock(Operation::class);
        $operation->expects($this->never())->method('getName');
        $processor = new RefreshTokenProcessor($bus, new AuthResourcePresenter());
        $input = new RefreshTokenInput();
        $input->refreshToken = 'refresh';

        $bus->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(RefreshTokenCommand::class))
            ->willReturn(new AuthTokens('access', 'new-refresh', 'Bearer', 900));

        $result = $processor->process($input, $operation);

        $this->assertSame('new-refresh', $result->refreshToken);
    }

    public function testProcessRejectsAnotherInputWithoutDispatching(): void
    {
        $bus = $this->createMock(CommandBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(PresentationErrorCode::INVALID_INPUT->value);

        (new RefreshTokenProcessor($bus, new AuthResourcePresenter()))->process(new stdClass(), $this->createStub(Operation::class));
    }
}
