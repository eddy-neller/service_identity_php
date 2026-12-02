<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\UserManagement;

/**
 * Response of `POST /api/users/{id}/avatar` (admin): only the new avatar URL, the rest of the
 * account is unchanged and already available from `GET /api/users/{id}`.
 */
final class UserAvatarOutput
{
    public ?string $avatarUrl = null;
}
