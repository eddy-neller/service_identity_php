<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter\Token;

use Deprecated;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class JwtAccessTokenUser implements UserInterface
{
    /**
     * @param string[] $roles
     */
    public function __construct(
        private string $userId,
        private array $roles,
    ) {
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    /**
     * Imposée par `UserInterface`, vide, et jamais appelée : `#[Deprecated]` dit à Symfony de s'en passer.
     *
     * @codeCoverageIgnore
     */
    #[Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return $this->userId;
    }
}
