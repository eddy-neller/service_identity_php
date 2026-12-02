<?php

declare(strict_types=1);

namespace App\Presentation\User\Presenter\UserManagement;

use App\Application\User\Port\AvatarUrlResolverInterface;
use App\Application\User\ReadModel\UserItem;
use App\Presentation\User\ApiResource\UserManagement\UserAvatarResource;

final readonly class UserAvatarResourcePresenter
{
    public function __construct(
        private AvatarUrlResolverInterface $avatarUrlResolver,
    ) {
    }

    public function toResource(UserItem $userItem): UserAvatarResource
    {
        $resource = new UserAvatarResource();
        $resource->avatarUrl = $this->avatarUrlResolver->resolve($userItem->avatar);

        return $resource;
    }
}
