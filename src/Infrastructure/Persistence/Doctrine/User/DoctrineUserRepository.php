<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\User;

use App\Application\User\Port\UserRepositoryInterface;
use App\Domain\User\Exception\Uniqueness\EmailAlreadyUsedException;
use App\Domain\User\Exception\Uniqueness\UsernameAlreadyUsedException;
use App\Domain\User\Model\User as DomainUser;
use App\Domain\User\ValueObject\Identity\EmailAddress;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Identity\Username;
use App\Infrastructure\Adapter\Uuid\UuidGeneratorInterface;
use App\Infrastructure\Persistence\Doctrine\User\UserEntity as DoctrineUser;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Throwable;

final readonly class DoctrineUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $repository,
        private UserMapper $mapper,
        private UuidGeneratorInterface $uuidGenerator,
    ) {
    }

    public function nextIdentity(): UserId
    {
        return UserId::fromString($this->uuidGenerator->generate());
    }

    public function list(array $filters, array $orderBy, int $page, int $itemsPerPage): array
    {
        $qb = $this->repository->createQueryBuilder('u');

        $this->applyFilters($qb, $filters);
        $this->applyOrdering($qb, $orderBy);

        $offset = max(0, ($page - 1) * $itemsPerPage);
        $qb->setFirstResult($offset)->setMaxResults($itemsPerPage);

        $paginator = new Paginator($qb, false);
        $paginator->setUseOutputWalkers(false);

        $totalItems = count($paginator);
        $totalPages = $itemsPerPage > 0 ? (int) ceil($totalItems / $itemsPerPage) : 1;

        $users = [];
        foreach ($paginator as $entity) {
            if ($entity instanceof DoctrineUser) {
                $users[] = $this->mapper->toDomain($entity);
            }
        }

        return [
            'items' => $users,
            'totalItems' => $totalItems,
            'totalPages' => $totalPages,
        ];
    }

    public function add(DomainUser $user): void
    {
        $this->em->persist($this->mapper->toDoctrine($user));

        $this->flushTranslatingUniqueViolations();
    }

    public function save(DomainUser $user): void
    {
        $entity = $this->findEntity($user->getId());
        $entity = $this->mapper->toDoctrine($user, $entity);

        $this->em->persist($entity);

        $this->flushTranslatingUniqueViolations();
    }

    public function delete(DomainUser $user): void
    {
        $id = $user->getId()->toString();
        $entity = $this->repository->find($id);

        if (null !== $entity) {
            $this->em->remove($entity);
            $this->em->flush();
        }
    }

    public function findById(UserId $id): ?DomainUser
    {
        $entity = $this->repository->find($id->toString());

        return $entity ? $this->mapper->toDomain($entity) : null;
    }

    public function findByIdForUpdate(UserId $id): ?DomainUser
    {
        // `HINT_REFRESH` : une entité déjà chargée par l'EntityManager serait rendue telle quelle par
        // l'identity map, verrou posé mais état périmé.
        $entity = $this->em->createQueryBuilder()
            ->select('u')
            ->from(DoctrineUser::class, 'u')
            ->where('u.id = :id')
            ->setParameter('id', $id->toString())
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity instanceof DoctrineUser ? $this->mapper->toDomain($entity) : null;
    }

    public function findByUsername(Username $username): ?DomainUser
    {
        $entity = $this->repository->findOneBy(['username' => $username->toString()]);

        return $entity ? $this->mapper->toDomain($entity) : null;
    }

    public function findByEmail(EmailAddress $email): ?DomainUser
    {
        $entity = $this->repository->findOneBy(['email' => $email->toString()]);

        return $entity ? $this->mapper->toDomain($entity) : null;
    }

    public function findByActivationToken(string $token): ?DomainUser
    {
        $entity = $this->repository->findInJsonField('activeEmail', 'token', $token);

        return $entity ? $this->mapper->toDomain($entity) : null;
    }

    public function findByResetPasswordToken(string $token): ?DomainUser
    {
        $entity = $this->repository->findInJsonField('resetPassword', 'token', $token);

        return $entity ? $this->mapper->toDomain($entity) : null;
    }

    private function flushTranslatingUniqueViolations(): void
    {
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueViolation($exception);
        }
    }

    private function translateUniqueViolation(UniqueConstraintViolationException $exception): Throwable
    {
        $message = strtolower($exception->getMessage());

        return match (true) {
            str_contains($message, 'useremailuniq') => new EmailAlreadyUsedException(),
            str_contains($message, 'userusernameuniq') => new UsernameAlreadyUsedException(),
            default => $exception,
        };
    }

    private function findEntity(?UserId $id): ?DoctrineUser
    {
        if (null === $id) {
            return null;
        }

        return $this->repository->find($id->toString());
    }

    /**
     * `q`, la recherche de l'admin, cherche dans le pseudo, l'e-mail et le nom complet (prénom puis
     * nom), sans accents obligatoires ; `username` et `email`, chacun dans le sien. Tous sans casse,
     * et sur une partie de la valeur. `roles` garde les comptes qui portent ce rôle, tel qu'il est enregistré (sans la hiérarchie de `security.yaml`).
     */
    private function applyFilters(QueryBuilder $qb, array $filters): void
    {
        $search = $this->containsPattern($filters['q'] ?? null);
        if (null !== $search) {
            $qb->andWhere($qb->expr()->orX(
                'SEARCHABLE(u.username) LIKE SEARCHABLE(:q)',
                'SEARCHABLE(u.email) LIKE SEARCHABLE(:q)',
                "SEARCHABLE(CONCAT(COALESCE(u.firstname, ''), ' ', COALESCE(u.lastname, ''))) LIKE SEARCHABLE(:q)",
            ))
                ->setParameter('q', $search);
        }

        $username = $this->containsPattern($filters['username'] ?? null);
        if (null !== $username) {
            $qb->andWhere('LOWER(u.username) LIKE :username')
                ->setParameter('username', $username);
        }

        $email = $this->containsPattern($filters['email'] ?? null);
        if (null !== $email) {
            $qb->andWhere('LOWER(u.email) LIKE :email')
                ->setParameter('email', $email);
        }

        $role = $filters['roles'] ?? null;
        if (is_string($role) && '' !== trim($role)) {
            $qb->andWhere('JSONB_CONTAINS(u.roles, :role) = true')
                ->setParameter('role', json_encode([trim($role)], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Motif `LIKE` d'une valeur cherchée telle quelle : `%` et `_` sont échappés, PostgreSQL
     * échappant par l'antislash. `null` pour un filtre absent ou vide.
     */
    private function containsPattern(mixed $value): ?string
    {
        if (!is_string($value) || '' === trim($value)) {
            return null;
        }

        return '%' . addcslashes(mb_strtolower(trim($value)), '%_\\') . '%';
    }

    private function applyOrdering(QueryBuilder $qb, array $orderBy): void
    {
        $allowedFields = [
            'username' => 'u.username',
            'email' => 'u.email',
            'createdAt' => 'u.createdAt',
        ];

        foreach ($orderBy as $field => $direction) {
            if (!isset($allowedFields[$field])) {
                continue;
            }

            $normalizedDirection = strtoupper((string) $direction);
            if (!in_array($normalizedDirection, ['ASC', 'DESC'], true)) {
                $normalizedDirection = 'ASC';
            }

            $qb->addOrderBy($allowedFields[$field], $normalizedDirection);
        }

        $qb->addOrderBy('u.id', 'ASC');
    }
}
