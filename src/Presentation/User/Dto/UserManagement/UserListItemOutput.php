<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\UserManagement;

use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * One entry of `GET /api/users` (admin). Unlike `UserOutput`, it omits `nbLogin`.
 */
final class UserListItemOutput
{
    #[Groups(['user_management:read'])]
    public string $id;

    #[Groups(['user_management:read'])]
    public ?string $firstname = null;

    #[Groups(['user_management:read'])]
    public ?string $lastname = null;

    #[Groups(['user_management:read'])]
    public string $username;

    #[Groups(['user_management:read'])]
    public string $email;

    /** @var list<string> */
    #[Groups(['user_management:read'])]
    public array $roles = [];

    #[Groups(['user_management:read'])]
    public int $status;

    #[Groups(['user_management:read'])]
    public ?string $avatarUrl = null;

    #[Groups(['user_management:read'])]
    public DateTimeImmutable $lastVisit;

    #[Groups(['user_management:read'])]
    public DateTimeImmutable $createdAt;

    #[Groups(['user_management:read'])]
    public DateTimeImmutable $updatedAt;
}
