<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Unit\State\User\Auth;

use ApiPlatform\Metadata\Operation;
use App\Application\Shared\CQRS\Command\CommandBusInterface;
use App\Application\User\UseCase\Command\Auth\Logout\LogoutCommand;
use App\Infrastructure\Persistence\Doctrine\User\UserEntity as User;
use App\Presentation\Shared\State\PresentationErrorCode;
use App\Presentation\User\Dto\Auth\LogoutInput;
use App\Presentation\User\State\Auth\LogoutProcessor;
use LogicException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use stdClass;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

final class LogoutProcessorTest extends TestCase
{
    public function testProcessDispatchesLogoutForTheAuthenticatedUser(): void
    {
        $bus = $this->createMock(CommandBusInterface::class);
        $security = $this->createMock(Security::class);
        $operation = $this->createMock(Operation::class);
        $operation->expects($this->never())->method('getName');
        $user = $this->createMock(User::class);
        $user->expects($this->once())
            ->method('getId')
            ->willReturn(Uuid::fromString('550e8400-e29b-41d4-a716-446655440000'));
        $security->expects($this->once())->method('getUser')->willReturn($user);
        $bus->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(function (mixed $command): bool {
                $this->assertInstanceOf(LogoutCommand::class, $command);
                $this->assertSame('550e8400-e29b-41d4-a716-446655440000', $command->userId);

                return true;
            }));

        $input = new LogoutInput();
        $input->refreshToken = 'refresh';
        (new LogoutProcessor($bus, $security))->process($input, $operation);
    }

    /**
     * Le pare-feu JWT ne fournit que des utilisateurs à identifiant UUID. Un autre utilisateur
     * authentifié est refusé par l'exception du composant Security — jamais par une erreur PHP — et
     * rien n'est envoyé sur le bus.
     */
    public function testProcessRejectsAnAuthenticatedUserWithoutIdentifier(): void
    {
        $this->expectAccessDeniedFor($this->createStub(UserInterface::class), 'Utilisateur invalide.');
    }

    public function testProcessRejectsAnAuthenticatedUserWhoseIdentifierIsNotAUuid(): void
    {
        $user = new class implements UserInterface {
            public function getId(): object
            {
                return new stdClass();
            }

            public function getRoles(): array
            {
                return [];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'john@example.com';
            }
        };

        $this->expectAccessDeniedFor($user, 'Identifiant utilisateur invalide.');
    }

    /** Refusé avant même de lire l'utilisateur authentifié. */
    public function testProcessRejectsAnotherInputWithoutDispatching(): void
    {
        $bus = $this->createMock(CommandBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('getUser');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(PresentationErrorCode::INVALID_INPUT->value);

        (new LogoutProcessor($bus, $security))->process(new stdClass(), $this->createStub(Operation::class));
    }

    private function expectAccessDeniedFor(UserInterface $user, string $message): void
    {
        $bus = $this->createMock(CommandBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $input = new LogoutInput();
        $input->refreshToken = 'refresh';

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage($message);

        (new LogoutProcessor($bus, $security))->process($input, $this->createStub(Operation::class));
    }
}
