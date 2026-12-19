<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Adapter\Storage\User;

use App\Infrastructure\Adapter\Storage\User\AvatarUrlResolver;
use PHPUnit\Framework\TestCase;

final class AvatarUrlResolverTest extends TestCase
{
    public function testResolveReturnsNullWhenAvatarNameIsMissing(): void
    {
        $resolver = new AvatarUrlResolver('/uploads/images/user/avatar');

        $this->assertNull($resolver->resolve(null));
        $this->assertNull($resolver->resolve(''));
    }

    public function testResolveBuildsUrlFromConfiguredBaseUrl(): void
    {
        $resolver = new AvatarUrlResolver('/avatars/');

        $this->assertSame('/avatars/avatar.jpg', $resolver->resolve('/avatar.jpg'));
    }
}
