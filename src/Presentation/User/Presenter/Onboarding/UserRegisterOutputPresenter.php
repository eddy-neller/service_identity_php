<?php

declare(strict_types=1);

namespace App\Presentation\User\Presenter\Onboarding;

use App\Application\User\Port\AvatarUrlResolverInterface;
use App\Application\User\ReadModel\UserItem;
use App\Presentation\User\Dto\Onboarding\UserRegisterOutput;

final readonly class UserRegisterOutputPresenter
{
    public function __construct(
        private AvatarUrlResolverInterface $avatarUrlResolver,
    ) {
    }

    public function toOutput(UserItem $userItem): UserRegisterOutput
    {
        $output = new UserRegisterOutput();

        $output->id = $userItem->id;
        $output->firstname = $userItem->firstname;
        $output->lastname = $userItem->lastname;
        $output->username = $userItem->username;
        $output->email = $userItem->email;
        $output->roles = $userItem->roles;
        $output->status = $userItem->status;
        $output->avatarUrl = $this->avatarUrlResolver->resolve($userItem->avatar);
        $output->lastVisit = $userItem->lastVisit;
        $output->nbLogin = $userItem->loginCount;
        $output->createdAt = $userItem->createdAt;
        $output->updatedAt = $userItem->updatedAt;

        return $output;
    }
}
