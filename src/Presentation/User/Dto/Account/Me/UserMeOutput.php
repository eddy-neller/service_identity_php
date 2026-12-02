<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\Me;

use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response of `GET /api/users/me`: the authenticated user.
 */
final class UserMeOutput
{
    #[Groups(['me:read'])]
    public string $id;

    #[Groups(['me:read'])]
    public ?string $firstname = null;

    #[Groups(['me:read'])]
    public ?string $lastname = null;

    #[Groups(['me:read'])]
    public string $username;

    #[Groups(['me:read'])]
    public string $email;

    /** @var list<string> */
    #[Groups(['me:read'])]
    public array $roles = [];

    #[Groups(['me:read'])]
    public int $status;

    #[Groups(['me:read'])]
    public ?string $avatarUrl = null;

    #[Groups(['me:read'])]
    public DateTimeImmutable $lastVisit;

    #[Groups(['me:read'])]
    public int $nbLogin = 0;

    #[Groups(['me:read'])]
    public DateTimeImmutable $createdAt;

    #[Groups(['me:read'])]
    public DateTimeImmutable $updatedAt;
}
