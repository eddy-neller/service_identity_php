<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\AccountRecovery;

use Symfony\Component\Validator\Constraints as Assert;

final class PasswordResetConfirmInput
{
    #[Assert\NotBlank]
    public string $token;

    #[Assert\NotBlank]
    #[Assert\Regex(
        pattern: '/^(?=.*[()!@#$%^&*_-])(?=.*\d)(?=.*[A-Z]).{8,30}$/',
        message: 'Invalid password.'
    )]
    public string $newPassword;
}
