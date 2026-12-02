<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\UserManagement;

use DateTimeImmutable;

/**
 * One entry of `GET /api/users` (admin). Unlike `UserOutput`, it omits `nbLogin`.
 */
final class UserListItemOutput
{
    public string $id;

    public ?string $firstname = null;

    public ?string $lastname = null;

    public string $username;

    public string $email;

    /** @var list<string> */
    public array $roles = [];

    public int $status;

    public ?string $avatarUrl = null;

    public DateTimeImmutable $lastVisit;

    public DateTimeImmutable $createdAt;

    public DateTimeImmutable $updatedAt;
}
