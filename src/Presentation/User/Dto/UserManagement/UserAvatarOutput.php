<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\UserManagement;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response of `POST /api/users/{id}/avatar` (admin): only the new avatar URL, the rest of the
 * account is unchanged and already available from `GET /api/users/{id}`.
 */
final class UserAvatarOutput
{
    #[Groups(['user_management:read'])]
    public ?string $avatarUrl = null;
}
