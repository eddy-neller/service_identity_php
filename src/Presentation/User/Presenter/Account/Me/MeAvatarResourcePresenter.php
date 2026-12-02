<?php

declare(strict_types=1);

namespace App\Presentation\User\Presenter\Account\Me;

use App\Application\User\Port\AvatarUrlResolverInterface;
use App\Application\User\ReadModel\UserItem;
use App\Presentation\User\ApiResource\Account\MeAvatarResource;

final readonly class MeAvatarResourcePresenter
{
    public function __construct(
        private AvatarUrlResolverInterface $avatarUrlResolver,
    ) {
    }

    public function toResource(UserItem $userItem): MeAvatarResource
    {
        $resource = new MeAvatarResource();
        $resource->avatarUrl = $this->avatarUrlResolver->resolve($userItem->avatar);

        return $resource;
    }
}
