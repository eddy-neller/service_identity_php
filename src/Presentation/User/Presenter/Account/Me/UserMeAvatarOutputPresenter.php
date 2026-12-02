<?php

declare(strict_types=1);

namespace App\Presentation\User\Presenter\Account\Me;

use App\Application\User\Port\AvatarUrlResolverInterface;
use App\Application\User\ReadModel\UserItem;
use App\Presentation\User\Dto\Account\Me\UserMeAvatarOutput;

final readonly class UserMeAvatarOutputPresenter
{
    public function __construct(
        private AvatarUrlResolverInterface $avatarUrlResolver,
    ) {
    }

    public function toOutput(UserItem $userItem): UserMeAvatarOutput
    {
        $output = new UserMeAvatarOutput();
        $output->avatarUrl = $this->avatarUrlResolver->resolve($userItem->avatar);

        return $output;
    }
}
