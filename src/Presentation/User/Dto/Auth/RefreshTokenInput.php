<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Auth;

use Symfony\Component\Validator\Constraints as Assert;

final class RefreshTokenInput
{
    #[Assert\NotBlank]
    public string $refreshToken;
}
