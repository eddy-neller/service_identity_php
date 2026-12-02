<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\AccountRecovery;

use Symfony\Component\Validator\Constraints as Assert;

final class PasswordResetCheckInput
{
    #[Assert\NotBlank]
    public string $token;
}
