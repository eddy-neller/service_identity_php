<?php

declare(strict_types=1);

namespace App\Presentation\User\State\UserManagement;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Application\Shared\CQRS\Command\CommandBusInterface;
use App\Application\User\UseCase\Command\UserManagement\UpdateUserByAdmin\UpdateUserByAdminCommand;
use App\Presentation\Shared\State\PresentationErrorCode;
use App\Presentation\User\ApiResource\UserManagement\UserManagementResource;
use App\Presentation\User\Dto\UserManagement\UserPatchInput;
use App\Presentation\User\Presenter\UserManagement\UserManagementResourcePresenter;
use LogicException;

final readonly class UserPatchProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBusInterface $commandBus,
        private UserManagementResourcePresenter $presenter,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): UserManagementResource
    {
        if (!$data instanceof UserPatchInput) {
            throw new LogicException(PresentationErrorCode::INVALID_INPUT->value);
        }

        $userId = $uriVariables['id'] ?? null;

        if (!is_string($userId) || '' === $userId) {
            throw new LogicException(PresentationErrorCode::INVALID_INPUT->value);
        }

        $command = new UpdateUserByAdminCommand(
            userId: $userId,
            email: $data->email,
            username: $data->username,
            plainPassword: $data->password,
            roles: $data->roles,
            status: $data->status,
            firstname: $data->firstname,
            lastname: $data->lastname,
        );

        $output = $this->commandBus->dispatch($command);

        return $this->presenter->toResource($output);
    }
}
