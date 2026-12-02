<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Onboarding;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class UserActivationRequestInput
{
    #[Groups(['onboarding:write'])]
    #[Assert\NotBlank]
    #[Assert\Email]
    public string $email;
}
