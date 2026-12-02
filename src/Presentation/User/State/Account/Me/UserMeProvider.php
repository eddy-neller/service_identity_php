<?php

declare(strict_types=1);

namespace App\Presentation\User\State\Account\Me;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Application\Shared\CQRS\Query\QueryBusInterface;
use App\Application\User\UseCase\Query\Account\DisplayUser\DisplayUserQuery;
use App\Presentation\User\Dto\Account\Me\UserMeOutput;
use App\Presentation\User\Presenter\Account\Me\UserMeOutputPresenter;
use App\Presentation\User\Security\UserMeSecurityTrait;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class UserMeProvider implements ProviderInterface
{
    use UserMeSecurityTrait;

    public function __construct(
        private Security $security,
        private QueryBusInterface $queryBus,
        private UserMeOutputPresenter $presenter,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): UserMeOutput
    {
        $currentUser = $this->getCurrentUserOrThrow();
        $userId = $this->getUserIdFromAuthenticatedUser($currentUser);

        $query = new DisplayUserQuery($userId);

        $output = $this->queryBus->dispatch($query);

        return $this->presenter->toOutput($output);
    }

    protected function getSecurity(): Security
    {
        return $this->security;
    }
}
