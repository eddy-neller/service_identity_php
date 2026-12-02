<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\UserManagement;

use App\Domain\User\ValueObject\Access\RoleSet;
use App\Domain\User\ValueObject\Lifecycle\UserStatus;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class UserPostInput
{
    #[Groups(['user_management:write'])]
    #[Assert\Sequentially([
        new Assert\NotBlank(),
        new Assert\Email(),
    ])]
    public string $email;

    #[Groups(['user_management:write'])]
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

    #[Groups(['user_management:write'])]
    #[Assert\NotBlank]
    #[Assert\Regex(
        pattern: '/^(?=.*[()!@#$%^&*_-])(?=.*\d)(?=.*[A-Z]).{8,30}$/',
        message: 'Invalid password.'
    )]
    public string $password;

    #[Groups(['user_management:write'])]
    #[Assert\Length(
        min: 2,
        max: 50,
        minMessage: 'The firstname must be at least {{ limit }} characters long.',
        maxMessage: 'The firstname must be at most {{ limit }} characters long.'
    )]
    public ?string $firstname = null;

    #[Groups(['user_management:write'])]
    #[Assert\Length(
        min: 2,
        max: 50,
        minMessage: 'The lastname must be at least {{ limit }} characters long.',
        maxMessage: 'The lastname must be at most {{ limit }} characters long.'
    )]
    public ?string $lastname = null;

    #[Groups(['user_management:write'])]
    #[Assert\NotBlank]
    #[Assert\Choice(
        choices: [
            RoleSet::ROLE_USER,
            RoleSet::ROLE_MODERATEUR,
            RoleSet::ROLE_ADMIN,
        ],
        multiple: true,
    )]
    public array $roles;

    #[Groups(['user_management:write'])]
    #[Assert\NotBlank]
    #[Assert\Choice(
        choices: [
            UserStatus::INACTIVE,
            UserStatus::ACTIVE,
            UserStatus::BLOCKED,
        ],
        message: 'Invalid status.'
    )]
    public int $status;
}
