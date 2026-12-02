<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Onboarding;

use DateTimeImmutable;

/**
 * Response of `POST /api/users/register`: the account that was just created.
 */
final class UserRegisterOutput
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
