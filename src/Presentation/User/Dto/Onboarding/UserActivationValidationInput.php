<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Onboarding;

use Symfony\Component\Validator\Constraints as Assert;

final class UserActivationValidationInput
{
    #[Assert\NotBlank]
    public string $token;
}
