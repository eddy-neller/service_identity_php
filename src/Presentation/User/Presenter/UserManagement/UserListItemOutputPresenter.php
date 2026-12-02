<?php

declare(strict_types=1);

namespace App\Presentation\User\Presenter\UserManagement;

use App\Application\User\Port\AvatarUrlResolverInterface;
use App\Application\User\ReadModel\UserItem;
use App\Presentation\User\Dto\UserManagement\UserListItemOutput;

final readonly class UserListItemOutputPresenter
{
    public function __construct(
        private AvatarUrlResolverInterface $avatarUrlResolver,
    ) {
    }

    public function toOutput(UserItem $userItem): UserListItemOutput
    {
        $output = new UserListItemOutput();

        $output->id = $userItem->id;
        $output->firstname = $userItem->firstname;
        $output->lastname = $userItem->lastname;
        $output->username = $userItem->username;
        $output->email = $userItem->email;
        $output->roles = $userItem->roles;
        $output->status = $userItem->status;
        $output->avatarUrl = $this->avatarUrlResolver->resolve($userItem->avatar);
        $output->lastVisit = $userItem->lastVisit;
        $output->createdAt = $userItem->createdAt;
        $output->updatedAt = $userItem->updatedAt;

        return $output;
    }
}
