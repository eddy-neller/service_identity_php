<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\Me;

use Symfony\Component\Validator\Constraints as Assert;

final class UserMePasswordUpdateInput
{
    #[Assert\NotBlank]
    public ?string $currentPassword = null;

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
