<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Onboarding;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class UserRegisterInput
{
    #[Groups(['onboarding:write'])]
    #[Assert\Sequentially([
        new Assert\NotBlank(),
        new Assert\Email(),
    ])]
    public string $email;

    #[Groups(['onboarding:write'])]
    #[Assert\Sequentially([
        new Assert\NotBlank(),
        new Assert\Length(
            min: 2,
            max: 20,
            minMessage: 'The username must be at least {{ limit }} characters long.',
            maxMessage: 'The username must be at most {{ limit }} characters long.'
        ),
    ])]
    public string $username;

    #[Groups(['onboarding:write'])]
    #[Assert\NotBlank]
    #[Assert\Regex(
        pattern: '/^(?=.*[()!@#$%^&*_-])(?=.*\d)(?=.*[A-Z]).{8,30}$/',
        message: 'Invalid password.'
    )]
    public string $password;

    #[Groups(['onboarding:write'])]
    #[Assert\Valid]
    #[Assert\NotBlank]
    public UserPreferences $preferences;

    /* The following attributes exist only for a validation purpose. They will not be serialized. */
}
