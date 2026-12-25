<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Integration\Persistence\User;

use App\Domain\User\Model\User;
use App\Domain\User\ValueObject\Access\RoleSet;
use App\Domain\User\ValueObject\Identity\EmailAddress;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use App\Domain\User\ValueObject\Lifecycle\UserStatus;
use App\Domain\User\ValueObject\Profile\Firstname;
use App\Domain\User\ValueObject\Profile\Lastname;
use App\Domain\User\ValueObject\Profile\Preferences;
use App\Domain\User\ValueObject\Security\HashedPassword;
use App\Infrastructure\Adapter\Uuid\UuidGeneratorInterface;
use App\Infrastructure\Persistence\Doctrine\User\DoctrineUserRepository;
use App\Infrastructure\Persistence\Doctrine\User\UserEntity;
use App\Infrastructure\Persistence\Doctrine\User\UserMapper;
use App\Infrastructure\Persistence\Doctrine\User\UserRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineUserRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private DoctrineUserRepository $repository;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->entityManager = $kernel->getContainer()
            ->get('doctrine')
            ->getManager();

        /** @var UserRepository $entities */
        $entities = $this->entityManager->getRepository(UserEntity::class);
        $this->repository = new DoctrineUserRepository(
            $this->entityManager,
            $entities,
            new UserMapper(),
            $this->createStub(UuidGeneratorInterface::class),
        );
    }

    public function testFindByIdForUpdateRereadsARowTheEntityManagerAlreadyHolds(): void
    {
        $user = $this->createUser();
        $this->repository->add($user);
        $this->repository->findById($user->getId());

        // Une écriture concurrente, simulée hors de l'identity map.
        $this->entityManager->createQuery('UPDATE ' . UserEntity::class . ' u SET u.nbLogin = 7 WHERE u.id = :id')
            ->setParameter('id', $user->getId()->toString())
            ->execute();

        $this->assertSame(0, $this->repository->findById($user->getId())?->getLoginCount(), 'findById() rend l\'état périmé de l\'identity map : c\'est ce que findByIdForUpdate() corrige.');

        $reread = $this->entityManager->wrapInTransaction(fn (): ?User => $this->repository->findByIdForUpdate($user->getId()));

        $this->assertSame(7, $reread?->getLoginCount());
    }

    public function testFindByIdForUpdateReturnsNullForAnUnknownUser(): void
    {
        $reread = $this->entityManager->wrapInTransaction(
            fn (): ?User => $this->repository->findByIdForUpdate(UserId::fromString('550e8400-e29b-41d4-a716-4466554400ff')),
        );

        $this->assertNull($reread);
    }

    public function testListSearchesTheUsernameOrTheEmailWithoutCase(): void
    {
        $this->addSearchableUsers();

        $this->assertSame(['okapi', 'zebraFinder'], $this->listedUsernames(['q' => 'ZEBRA']));
    }

    /**
     * @param list<string> $usernames
     */
    #[DataProvider('provideNameSearches')]
    public function testListSearchesTheFullNameWithOrWithoutAccents(string $search, array $usernames): void
    {
        $this->addSearchableUsers();
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440087', 'gnu', 'gnu@example.com', firstname: 'Zélie', lastname: 'Dœvré'));
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440088', 'yak', 'yak@example.com', lastname: 'Zelander'));

        $this->assertSame($usernames, $this->listedUsernames(['q' => $search]));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideNameSearches(): iterable
    {
        yield 'either name, without the accents' => ['ZEL', ['gnu', 'yak']];
        yield 'both names' => ['zelie dœvre', ['gnu']];
        yield 'an accent the last name lacks' => ['zélander', ['yak']];
        yield 'nobody' => ['zelie zelander', []];
    }

    public function testListFiltersTheUsernameAndTheEmailWithoutCase(): void
    {
        $this->addSearchableUsers();

        $this->assertSame(['zebraFinder'], $this->listedUsernames(['username' => 'ZEBRAF']));
        $this->assertSame(['okapi'], $this->listedUsernames(['email' => 'Stripes']));
    }

    public function testListSearchesWildcardsLiterallyAndIgnoresBlankFilters(): void
    {
        $this->addSearchableUsers();

        $this->assertSame(['lion_king'], $this->listedUsernames(['q' => '  ', 'username' => 'lion_']));
    }

    public function testListFiltersTheRoleAsStored(): void
    {
        $this->addSearchableUsers();
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440085', 'gnu', 'gnu@example.com', ['ROLE_MODERATEUR']));
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440086', 'yak', 'yak@example.com', ['ROLE_ADMIN']));

        $this->assertSame(['gnu'], $this->listedUsernames(['roles' => 'ROLE_MODERATEUR']));
        $this->assertSame(['yak'], $this->listedUsernames(['roles' => 'ROLE_ADMIN', 'q' => 'y']));
        $this->assertSame([], $this->listedUsernames(['roles' => 'ROLE_SUPER_ADMIN']));
        $this->assertCount(6, $this->listedUsernames(['roles' => ' ']));
    }

    /**
     * Le tri vient de l'URL : un champ inconnu est ignoré, et une direction inconnue vaut `ASC`. Ni
     * l'un ni l'autre n'atteint la requête DQL, où il lèverait une erreur.
     */
    public function testListIgnoresAnUnknownSortFieldAndReadsAnUnknownDirectionAsAscending(): void
    {
        $this->addSearchableUsers();

        $this->assertSame(
            ['lionXking', 'lion_king', 'okapi', 'zebraFinder'],
            $this->listedUsernames([], ['password' => 'DESC', 'username' => 'sideways']),
        );
    }

    private function addSearchableUsers(): void
    {
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440081', 'zebraFinder', 'finder@example.com'));
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440082', 'okapi', 'stripes.zebra@example.com'));
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440083', 'lion_king', 'lion@example.com'));
        $this->repository->add($this->createUser('550e8400-e29b-41d4-a716-446655440084', 'lionXking', 'lionx@example.com'));
    }

    /**
     * @param array<string, string> $filters
     * @param array<string, string> $orderBy
     *
     * @return list<string>
     */
    private function listedUsernames(array $filters, array $orderBy = ['username' => 'ASC']): array
    {
        $result = $this->repository->list($filters, $orderBy, 1, 100);

        return array_map(static fn (User $user): string => $user->getUsername()->toString(), $result['items']);
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(
        string $id = '550e8400-e29b-41d4-a716-446655440077',
        string $username = 'lockedreread',
        string $email = 'lockedreread@example.com',
        array $roles = ['ROLE_USER'],
        ?string $firstname = null,
        ?string $lastname = null,
    ): User {
        return User::createByAdmin(
            id: UserId::fromString($id),
            username: Username::fromString($username),
            email: EmailAddress::fromString($email),
            password: HashedPassword::fromString('hash'),
            roles: RoleSet::fromArray($roles),
            status: UserStatus::active(),
            now: new DateTimeImmutable('2026-07-18 10:00:00'),
            firstname: null === $firstname ? null : Firstname::fromString($firstname),
            lastname: null === $lastname ? null : Lastname::fromString($lastname),
            preferences: Preferences::create(),
        );
    }
}
