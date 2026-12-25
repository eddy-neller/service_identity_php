<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\EventSubscriber;

use App\Infrastructure\Symfony\EventSubscriber\JwtSubscriber;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTExpiredEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTInvalidEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTNotFoundEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class JwtSubscriberTest extends TestCase
{
    /**
     * L'événement passe par un vrai dispatcher, sous le nom que lui donne Lexik : un abonnement
     * perdu ferait échouer ce test, là où un appel direct de la méthode passerait encore.
     */
    #[DataProvider('failures')]
    public function testItAnswers401WithTheReasonOfTheFailure(string $eventName, AuthenticationFailureEvent $event, string $message): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new JwtSubscriber());

        $dispatcher->dispatch($event, $eventName);

        $response = $event->getResponse();
        self::assertInstanceOf(JWTAuthenticationFailureResponse::class, $response);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame($message, $response->getMessage());
    }

    /**
     * @return iterable<string, array{string, AuthenticationFailureEvent, string}>
     */
    public static function failures(): iterable
    {
        yield 'invalid' => [Events::JWT_INVALID, new JWTInvalidEvent(new AuthenticationException(), null), 'Invalid JWT Token'];
        yield 'missing' => [Events::JWT_NOT_FOUND, new JWTNotFoundEvent(new AuthenticationException()), 'JWT Token not found'];
        yield 'expired' => [Events::JWT_EXPIRED, new JWTExpiredEvent(new AuthenticationException(), null), 'JWT Token expired'];
    }
}
