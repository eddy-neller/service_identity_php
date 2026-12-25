<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\EventSubscriber;

use App\Infrastructure\Adapter\Token\AuthVersionStoreInterface;
use App\Infrastructure\Symfony\EventSubscriber\JwtAuthVersionSubscriber;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class JwtAuthVersionSubscriberTest extends TestCase
{
    private AuthVersionStoreInterface&MockObject $authVersionStore;

    /** Un vrai dispatcher : un abonnement perdu laisserait passer les tokens révoqués. */
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->authVersionStore = $this->createMock(AuthVersionStoreInterface::class);
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber(new JwtAuthVersionSubscriber($this->authVersionStore));
    }

    public function testOnJWTDecodedKeepsAValidCurrentToken(): void
    {
        $event = new JWTDecodedEvent([
            'sub' => '550e8400-e29b-41d4-a716-446655440000',
            'auth_version' => 'current-version',
        ]);

        $this->authVersionStore->expects($this->once())
            ->method('matches')
            ->with('550e8400-e29b-41d4-a716-446655440000', 'current-version')
            ->willReturn(true);

        $this->dispatcher->dispatch($event, Events::JWT_DECODED);

        $this->assertTrue($event->isValid());
    }

    public function testOnJWTDecodedRejectsAnOutdatedToken(): void
    {
        $event = new JWTDecodedEvent([
            'sub' => '550e8400-e29b-41d4-a716-446655440000',
            'auth_version' => 'outdated-version',
        ]);

        $this->authVersionStore->expects($this->once())
            ->method('matches')
            ->willReturn(false);

        $this->dispatcher->dispatch($event, Events::JWT_DECODED);

        $this->assertFalse($event->isValid());
    }

    public function testOnJWTDecodedRejectsMissingAuthVersionWithoutLoadingTheStore(): void
    {
        $event = new JWTDecodedEvent(['sub' => '550e8400-e29b-41d4-a716-446655440000']);

        $this->authVersionStore->expects($this->never())
            ->method('matches');

        $this->dispatcher->dispatch($event, Events::JWT_DECODED);

        $this->assertFalse($event->isValid());
    }
}
