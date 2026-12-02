<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\Me;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class UserMePasswordUpdateInput
{
    #[Groups(['me:write'])]
    #[Assert\NotBlank]
    public ?string $currentPassword = null;

    #[Groups(['me:write'])]
    #[Assert\NotBlank]
    #[Assert\Regex(
        pattern: '/^(?=.*[()!@#$%^&*_-])(?=.*\d)(?=.*[A-Z]).{8,30}$/',
        message: 'Invalid new password.'
    )]
    #[Assert\Expression(
        'this.newPassword != this.currentPassword',
        message: 'The new password must be different from the current password.'
    )]
    public ?string $newPassword = null;
}
