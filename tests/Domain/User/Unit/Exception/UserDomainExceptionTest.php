<?php

declare(strict_types=1);

namespace App\Tests\Domain\User\Unit\Exception;

use App\Domain\SharedKernel\Exception\ConflictInterface;
use App\Domain\SharedKernel\Exception\EntityNotFoundInterface;
use App\Domain\SharedKernel\Exception\InvalidArgumentInterface;
use App\Domain\User\Exception\Lifecycle\AccountNotActivatedException;
use App\Domain\User\Exception\Profile\InvalidAvatarException;
use App\Domain\User\Exception\Security\InvalidCredentialsException;
use App\Domain\User\Exception\Security\InvalidCurrentPasswordException;
use App\Domain\User\Exception\Security\InvalidRefreshTokenException;
use App\Domain\User\Exception\Security\InvalidTokenException;
use App\Domain\User\Exception\Security\SamePasswordException;
use App\Domain\User\Exception\Uniqueness\EmailAlreadyUsedException;
use App\Domain\User\Exception\Uniqueness\UsernameAlreadyUsedException;
use App\Domain\User\Exception\UserDomainException;
use App\Domain\User\Exception\UserNotFoundException;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Le message et la catégorie de chaque exception du compte. La catégorie est un contrat : c'est
 * l'interface marqueur que `api_platform.yaml` traduit en statut HTTP (422, 409, 404) — en retirer
 * une change la réponse de l'API sans qu'aucun test d'API ne le dise forcément.
 */
final class UserDomainExceptionTest extends TestCase
{
    /**
     * L'exception est construite dans le test, pas dans le fournisseur : PHPUnit ne mesure pas la
     * couverture pendant les fournisseurs de données, et le constructeur passerait pour non testé.
     *
     * @param Closure(): UserDomainException $factory
     * @param class-string|null              $category
     */
    #[DataProvider('exceptions')]
    public function testExceptionCarriesItsMessageAndCategory(Closure $factory, string $message, ?string $category): void
    {
        $exception = $factory();

        $this->assertSame($message, $exception->getMessage());

        foreach ([InvalidArgumentInterface::class, ConflictInterface::class, EntityNotFoundInterface::class] as $marker) {
            $this->assertSame($marker === $category, $exception instanceof $marker, $marker);
        }
    }

    /**
     * @return iterable<string, array{Closure(): UserDomainException, string, class-string|null}>
     */
    public static function exceptions(): iterable
    {
        yield 'account not activated' => [static fn (): UserDomainException => new AccountNotActivatedException(), 'The account is not activated.', null];
        yield 'invalid credentials' => [static fn (): UserDomainException => new InvalidCredentialsException(), 'Invalid credentials.', null];
        yield 'invalid refresh token' => [static fn (): UserDomainException => new InvalidRefreshTokenException(), 'Invalid refresh token.', null];
        yield 'invalid current password' => [static fn (): UserDomainException => new InvalidCurrentPasswordException(), 'The current password is invalid.', InvalidArgumentInterface::class];
        yield 'same password' => [static fn (): UserDomainException => new SamePasswordException(), 'The new password must be different from the current password.', InvalidArgumentInterface::class];
        yield 'invalid token' => [static fn (): UserDomainException => new InvalidTokenException(), 'Invalid token.', InvalidArgumentInterface::class];
        yield 'invalid token, precise message' => [static fn (): UserDomainException => new InvalidTokenException('Invalid activation token.'), 'Invalid activation token.', InvalidArgumentInterface::class];
        yield 'email already used' => [static fn (): UserDomainException => new EmailAlreadyUsedException(), 'Email address is already used.', ConflictInterface::class];
        yield 'username already used' => [static fn (): UserDomainException => new UsernameAlreadyUsedException(), 'Username is already used.', ConflictInterface::class];
        yield 'user not found' => [static fn (): UserDomainException => new UserNotFoundException(), 'User not found.', EntityNotFoundInterface::class];
        yield 'avatar missing' => [static fn (): UserDomainException => InvalidAvatarException::missing(), 'No avatar file provided.', InvalidArgumentInterface::class];
        yield 'avatar type' => [static fn (): UserDomainException => InvalidAvatarException::invalidMimeType('image/gif'), 'Invalid avatar file type: image/gif. Allowed types are JPEG, PNG and WebP.', InvalidArgumentInterface::class];
        yield 'avatar size' => [static fn (): UserDomainException => InvalidAvatarException::tooLarge(1024), 'Avatar file exceeds the maximum allowed size (1024 bytes).', InvalidArgumentInterface::class];
        yield 'avatar unreadable' => [static fn (): UserDomainException => InvalidAvatarException::unreadable(), 'Avatar file is not a readable image.', InvalidArgumentInterface::class];
        yield 'avatar dimensions' => [static fn (): UserDomainException => InvalidAvatarException::invalidDimensions(64, 2048), 'Avatar dimensions must be between 64 and 2048 pixels.', InvalidArgumentInterface::class];
    }

    public function testUserNotFoundKeepsItsCause(): void
    {
        $previous = new RuntimeException('cause');

        $exception = new UserNotFoundException('Missing.', 7, $previous);

        $this->assertSame(7, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
    }
}
