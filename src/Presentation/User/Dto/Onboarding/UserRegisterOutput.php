<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Onboarding;

use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response of `POST /api/users/register`: the account that was just created.
 */
final class UserRegisterOutput
{
    #[Groups(['onboarding:read'])]
    public string $id;

    #[Groups(['onboarding:read'])]
    public ?string $firstname = null;

    #[Groups(['onboarding:read'])]
    public ?string $lastname = null;

    #[Groups(['onboarding:read'])]
    public string $username;

    #[Groups(['onboarding:read'])]
    public string $email;

    /** @var list<string> */
    #[Groups(['onboarding:read'])]
    public array $roles = [];

    #[Groups(['onboarding:read'])]
    public int $status;

    #[Groups(['onboarding:read'])]
    public ?string $avatarUrl = null;

    #[Groups(['onboarding:read'])]
    public DateTimeImmutable $lastVisit;

    #[Groups(['onboarding:read'])]
    public int $nbLogin = 0;

    #[Groups(['onboarding:read'])]
    public DateTimeImmutable $createdAt;

    #[Groups(['onboarding:read'])]
    public DateTimeImmutable $updatedAt;
}
