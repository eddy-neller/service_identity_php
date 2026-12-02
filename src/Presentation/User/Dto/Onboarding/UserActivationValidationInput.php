<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Onboarding;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class UserActivationValidationInput
{
    #[Groups(['onboarding:write'])]
    #[Assert\NotBlank]
    public string $token;
}
