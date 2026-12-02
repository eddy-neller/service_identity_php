<?php

declare(strict_types=1);

namespace App\Presentation\User\Presenter\UserManagement;

use App\Application\User\Port\AvatarUrlResolverInterface;
use App\Application\User\ReadModel\UserItem;
use App\Presentation\User\Dto\UserManagement\UserAvatarOutput;

final readonly class UserAvatarOutputPresenter
{
    public function __construct(
        private AvatarUrlResolverInterface $avatarUrlResolver,
    ) {
    }

    public function toOutput(UserItem $userItem): UserAvatarOutput
    {
        $output = new UserAvatarOutput();
        $output->avatarUrl = $this->avatarUrlResolver->resolve($userItem->avatar);

        return $output;
    }
}
