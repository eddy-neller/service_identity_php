<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\AccountRecovery;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class PasswordResetCheckInput
{
    #[Groups(['account_recovery:write'])]
    #[Assert\NotBlank]
    public string $token;
}
