<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\Me;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response of `POST /api/users/me/avatar`: only the new avatar URL, the rest of the account is
 * unchanged and already available from `GET /api/users/me`.
 */
final class UserMeAvatarOutput
{
    #[Groups(['me:read'])]
    public ?string $avatarUrl = null;
}
