<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Unit\State\User\Account\Me;

use ApiPlatform\Metadata\Operation;
use App\Application\Shared\CQRS\Query\QueryBusInterface;
use App\Application\User\Port\AvatarUrlResolverInterface;
use App\Application\User\ReadModel\UserItem;
use App\Application\User\UseCase\Query\Account\DisplayUser\DisplayUserQuery;
use App\Domain\User\Model\User as DomainUser;
use App\Domain\User\ValueObject\Identity\EmailAddress;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use App\Domain\User\ValueObject\Profile\Preferences;
use App\Domain\User\ValueObject\Security\HashedPassword;
use App\Infrastructure\Symfony\Security\JwtAuthenticatedUser;
use App\Presentation\User\ApiResource\Account\MeResource;
use App\Presentation\User\Presenter\Account\Me\MeResourcePresenter;
use App\Presentation\User\State\Account\Me\UserMeProvider;
use DateTimeImmutable;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class UserMeProviderTest extends TestCase
{
    private const string USER_ID = '550e8400-e29b-41d4-a716-446655440000';

    private Security&MockObject $security;

    private QueryBusInterface&MockObject $queryBus;

    private AvatarUrlResolverInterface&MockObject $avatarUrlResolver;

    private JWTUserInterface $user;

    private Operation&MockObject $operation;

    private UserMeProvider $provider;

    protected function setUp(): void
    {
        $this->security = $this->createMock(Security::class);
        $this->queryBus = $this->createMock(QueryBusInterface::class);
        $this->avatarUrlResolver = $this->createMock(AvatarUrlResolverInterface::class);
        $presenter = new MeResourcePresenter($this->avatarUrlResolver);
        $this->user = JwtAuthenticatedUser::createFromPayload(self::USER_ID, ['roles' => ['ROLE_USER']]);
        $this->operation = $this->createMock(Operation::class);
        $this->operation->expects($this->never())
            ->method('getName');

        $this->provider = new UserMeProvider(
            $this->security,
            $this->queryBus,
            $presenter,
        );
    }

    public function testProvide(): void
    {
        $user = $this->user;
        $domainUser = $this->createDomainUser();
        $output = UserItem::fromUser($domainUser);

        $this->security->expects($this->once())
            ->method('getUser')
            ->willReturn($user);

        $this->queryBus->expects($this->once())
            ->method('dispatch')
            ->with(new DisplayUserQuery(self::USER_ID))
            ->willReturn($output);

        $this->avatarUrlResolver->expects($this->once())
            ->method('resolve')
            ->willReturn('/uploads/avatar.jpg');

        $operation = $this->operation;
        $result = $this->provider->provide($operation);

        $this->assertInstanceOf(MeResource::class, $result);
    }

    public function testProvideThrowsAccessDeniedExceptionForUnauthenticatedUser(): void
    {
        $this->queryBus->expects($this->never())
            ->method('dispatch');
        $this->avatarUrlResolver->expects($this->never())
            ->method('resolve');

        $this->security->expects($this->once())
            ->method('getUser')
            ->willReturn(null);

        $this->expectException(AccessDeniedException::class);

        $operation = $this->operation;
        $this->provider->provide($operation);
    }

    private function createDomainUser(): DomainUser
    {
        return DomainUser::register(
            id: UserId::fromString(Uuid::uuid4()->toString()),
            username: Username::fromString('testuser'),
            email: EmailAddress::fromString('test@example.com'),
            password: HashedPassword::fromString('hash'),
            preferences: Preferences::fromArray(['lang' => 'fr']),
            now: new DateTimeImmutable(),
        );
    }
}
