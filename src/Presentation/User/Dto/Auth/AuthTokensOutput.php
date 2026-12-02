<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Auth;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response of `POST /api/auth/login` and `POST /api/auth/token/refresh`: the issued token pair.
 */
final class AuthTokensOutput
{
    #[Groups(['auth:read'])]
    public string $accessToken;

    #[Groups(['auth:read'])]
    public string $refreshToken;

    #[Groups(['auth:read'])]
    public string $tokenType;

    #[Groups(['auth:read'])]
    public int $expiresIn;
}
