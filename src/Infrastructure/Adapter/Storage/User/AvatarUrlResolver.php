<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter\Storage\User;

use App\Application\User\Port\AvatarUrlResolverInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AvatarUrlResolver implements AvatarUrlResolverInterface
{
    public function __construct(
        #[Autowire(param: 'app.avatar.public_url')]
        private string $publicUrl,
    ) {
    }

    public function resolve(?string $avatarName): ?string
    {
        if (null === $avatarName || '' === $avatarName) {
            return null;
        }

        return rtrim($this->publicUrl, '/') . '/' . ltrim($avatarName, '/');
    }
}
