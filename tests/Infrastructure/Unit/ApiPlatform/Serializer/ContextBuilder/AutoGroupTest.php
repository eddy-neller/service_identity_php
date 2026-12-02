<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\ApiPlatform\Serializer\ContextBuilder;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Infrastructure\ApiPlatform\Serializer\ContextBuilder\AutoGroup;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class AutoGroupTest extends TestCase
{
    private SerializerContextBuilderInterface&Stub $decorated;

    private AutoGroup $autoGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->decorated = $this->createStub(SerializerContextBuilderInterface::class);
        $this->autoGroup = new AutoGroup($this->decorated);
    }

    public function testDoesNotCreateGroupsForOperationWithoutShortName(): void
    {
        $operation = new Get();
        $this->decorated->method('createFromRequest')->willReturn(['operation' => $operation]);

        $context = $this->autoGroup->createFromRequest(new Request(), true);

        self::assertSame(['operation' => $operation, 'groups' => []], $context);
    }

    public function testDerivesGroupsFromShortNameAndOperation(): void
    {
        $operation = new GetCollection(shortName: 'UserManagement', name: 'users-admin-col');
        $this->decorated->method('createFromRequest')->willReturn(['operation' => $operation, 'groups' => ['custom']]);

        $context = $this->autoGroup->createFromRequest(new Request(), true);

        self::assertSame([
            'custom',
            'read',
            'user_management',
            'user_management:read',
            'user_management:col:read',
            'user_management:col:users-admin-col',
            'user_management:col:users-admin-col:read',
        ], array_values($context['groups']));
    }

    public function testUsesWriteGroupsForAnItemDenormalization(): void
    {
        $operation = new Post(shortName: 'MeAvatar', name: 'users-me-avatar');
        $this->decorated->method('createFromRequest')->willReturn(['operation' => $operation]);

        $context = $this->autoGroup->createFromRequest(new Request(), false);

        self::assertContains('me_avatar:write', $context['groups']);
        self::assertContains('me_avatar:item:write', $context['groups']);
        self::assertNotContains('me_avatar:read', $context['groups']);
    }
}
