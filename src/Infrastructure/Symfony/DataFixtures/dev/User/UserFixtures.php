<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\DataFixtures\dev\User;

use App\Domain\User\ValueObject\Access\RoleSet;
use App\Domain\User\ValueObject\Lifecycle\UserStatus;
use App\Infrastructure\Adapter\Storage\User\S3AvatarStorage;
use App\Infrastructure\Persistence\Doctrine\User\UserEntity as User;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;
use Faker\Factory;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Les comptes de démonstration ont des identifiants **fixes**, et non tirés au hasard :
 * service_community crée les mêmes membres dans ses fixtures (`MemberFixtures`), puisque des
 * fixtures n'écrivent rien dans l'outbox et que le bus ne les provisionnera donc jamais. Un
 * identifiant changé ici doit l'être là-bas aussi.
 *
 * Le schéma reste lisible dans un `sub` de JWT : `…-000000000001` à `…-000000000003` pour les
 * comptes nommés, `…-000000001001` à `…-000000001030` pour `user_1` à `user_30`.
 */
class UserFixtures extends Fixture implements FixtureGroupInterface
{
    public const int NB_USER = 30;

    private const string ID_PATTERN = '00000000-0000-4000-8000-%012d';

    private const int GENERATED_USER_ID_OFFSET = 1000;

    private const string SEED_AVATAR = 'mxqvlpbpkx5gn3hm9r4e6pyo740ik4jj.jpg';

    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly S3AvatarStorage $avatarStorage,
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $faker = Factory::create();

        $usersData = [
            [
                'id' => $this->fixtureId(1),
                'firstname' => 'Eddy',
                'lastname' => 'Neller',
                'username' => 'venom',
                'password' => 'userVenom1@',
                'email' => 'venom@en-develop.fr',
                'avatarName' => self::SEED_AVATAR,
                'roles' => ['ROLE_ADMIN'],
            ],
            [
                'id' => $this->fixtureId(2),
                'firstname' => 'Marine',
                'username' => 'marine',
                'password' => 'user_marine',
                'email' => 'marine@en-develop.fr',
                'roles' => ['ROLE_MODERATEUR'],
            ],
            [
                'id' => $this->fixtureId(3),
                'firstname' => 'Anna',
                'username' => 'anna',
                'password' => 'user_anna',
                'email' => 'anna@en-develop.fr',
            ],
        ];

        for ($i = 1; $i <= self::NB_USER; ++$i) {
            $usersData[] = [
                'id' => $this->fixtureId(self::GENERATED_USER_ID_OFFSET + $i),
                'username' => 'user_' . $i,
                'password' => 'user_' . $i,
            ];
        }

        foreach ($usersData as $userData) {
            $user = new User();
            $user->setId(Uuid::fromString($userData['id']));
            $user->firstname = $userData['firstname'] ?? $faker->firstName();
            $user->lastname = $userData['lastname'] ?? $faker->lastName();

            $username = $userData['username'];

            $user->setUsername($username);
            $hashedPassword = $this->passwordHasher->hashPassword($user, $userData['password']);
            $user->setPassword($hashedPassword);

            $user->setEmail($userData['email'] ?? $faker->unique()->safeEmail());

            $user->setAvatarName($userData['avatarName'] ?? null);

            $user->setRoles($userData['roles'] ?? [RoleSet::ROLE_USER]);
            $user->setStatus(UserStatus::ACTIVE);

            $timestamps = $this->generateTimestamps();
            $user->setCreatedAt($timestamps['createdAt']);
            $user->setUpdatedAt($timestamps['updatedAt']);

            $this->addReference($username, $user);

            $manager->persist($user);
        }

        $manager->flush();

        // Sans l'objet lui-meme, l'avatar du compte de demonstration repondrait 404. Le visuel vit
        // dans `assets/`, versionne, et part dans le bucket sous son nom stable : un rechargement
        // reecrit le meme objet au lieu d'en accumuler.
        $this->avatarStorage->upload(self::SEED_AVATAR, $this->projectDir . '/assets/images/user/avatar/' . self::SEED_AVATAR);
    }

    public static function getGroups(): array
    {
        return ['dev'];
    }

    private function fixtureId(int $number): string
    {
        return sprintf(self::ID_PATTERN, $number);
    }

    /**
     * @return array{createdAt: DateTimeImmutable, updatedAt: DateTimeImmutable}
     */
    private function generateTimestamps(): array
    {
        $faker = Factory::create();

        $createdAt = $faker->dateTimeBetween('-20 years', '-2 days');
        $updatedAt = $faker->dateTimeBetween($createdAt, '-1 days');

        return [
            'createdAt' => DateTimeImmutable::createFromMutable($createdAt),
            'updatedAt' => DateTimeImmutable::createFromMutable($updatedAt),
        ];
    }
}
