<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\Me;

use DateTimeImmutable;

/**
 * Response of `GET /api/users/me`: the authenticated user.
 */
final class UserMeOutput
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

    public int $nbLogin = 0;

    public DateTimeImmutable $createdAt;

    public DateTimeImmutable $updatedAt;
}
