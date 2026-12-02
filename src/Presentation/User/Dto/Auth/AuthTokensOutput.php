<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Auth;

/**
 * Response of `POST /api/auth/login` and `POST /api/auth/token/refresh`: the issued token pair.
 */
final class AuthTokensOutput
{
    public string $accessToken;

    public string $refreshToken;

    public string $tokenType;

    public int $expiresIn;
}
