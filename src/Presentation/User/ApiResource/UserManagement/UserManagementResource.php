<?php

declare(strict_types=1);

namespace App\Presentation\User\ApiResource\UserManagement;

use ApiPlatform\Doctrine\Orm\State\Options;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Domain\User\ValueObject\Access\RoleSet;
use App\Infrastructure\Persistence\Doctrine\User\UserEntity as User;
use App\Presentation\RouteRequirements;
use App\Presentation\User\Dto\UserManagement\UserPatchInput;
use App\Presentation\User\Dto\UserManagement\UserPostInput;
use App\Presentation\User\State\UserManagement\UserAdminCollectionProvider;
use App\Presentation\User\State\UserManagement\UserDeleteProcessor;
use App\Presentation\User\State\UserManagement\UserGetProvider;
use App\Presentation\User\State\UserManagement\UserPatchProcessor;
use App\Presentation\User\State\UserManagement\UserPostProcessor;
use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'UserManagement',
    operations: [
        new Get(
            uriTemplate: '/users/{id}',
            requirements: ['id' => RouteRequirements::UUID],
            openapi: new Model\Operation(
                summary: 'Display a user (Admin only).',
                description: 'Display a user. This endpoint is accessible only by administrators.',
                security: [['JWT' => []]]
            ),
            name: self::PREFIX_NAME . '-get',
            provider: UserGetProvider::class,
        ),
        new Patch(
            uriTemplate: '/users/{id}',
            requirements: ['id' => RouteRequirements::UUID],
            openapi: new Model\Operation(
                summary: 'Update a user (Admin only).',
                description: 'Update a user. All fields are optional. This endpoint is accessible only by administrators.',
                security: [['JWT' => []]]
            ),
            input: UserPatchInput::class,
            name: self::PREFIX_NAME . '-patch',
            processor: UserPatchProcessor::class,
        ),
        new Delete(
            uriTemplate: '/users/{id}',
            requirements: ['id' => RouteRequirements::UUID],
            status: 204,
            openapi: new Model\Operation(
                summary: 'Delete a user (Admin only).',
                description: 'Delete a user. This endpoint is accessible only by administrators.',
                security: [['JWT' => []]]
            ),
            name: self::PREFIX_NAME . '-delete',
            processor: UserDeleteProcessor::class,
        ),
        new GetCollection(
            uriTemplate: '/users',
            openapi: new Model\Operation(
                summary: 'Get all users (Admin only).',
                description: 'Get all users. This endpoint is accessible only by administrators. Text filters match a part of the value, case insensitive; `%` and `_` are searched as such.',
                parameters: [
                    new Model\Parameter(
                        name: 'q',
                        in: 'query',
                        description: 'Searches the username, the email and the full name, with or without accents.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                    new Model\Parameter(
                        name: 'username',
                        in: 'query',
                        description: 'Filters on the username.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                    new Model\Parameter(
                        name: 'email',
                        in: 'query',
                        description: 'Filters on the email.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                    new Model\Parameter(
                        name: 'roles',
                        in: 'query',
                        description: 'Keeps the users who have this role, e.g. `ROLE_ADMIN`.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                    new Model\Parameter(
                        name: 'order',
                        in: 'query',
                        required: false,
                        schema: [
                            'type' => 'object',
                            'properties' => [
                                'username' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                                'email' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                                'createdAt' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                            ],
                        ],
                        style: 'deepObject',
                        explode: true,
                    ),
                ],
                security: [['JWT' => []]],
            ),
            paginationClientItemsPerPage: true,
            name: self::PREFIX_NAME . '-col',
            provider: UserAdminCollectionProvider::class,
        ),
        new Post(
            uriTemplate: '/users',
            openapi: new Model\Operation(
                summary: 'Create a new user (Admin only).',
                description: 'Create a new user. This endpoint is accessible only by administrators.',
                requestBody: new RequestBody(
                    description: 'User creation request body',
                    required: true
                ),
                security: [['JWT' => []]]
            ),
            input: UserPostInput::class,
            name: self::PREFIX_NAME . '-create',
            processor: UserPostProcessor::class,
        ),
    ],
    order: ['createdAt' => 'DESC'],
    security: "is_granted('" . RoleSet::ROLE_ADMIN . "')",
    stateOptions: new Options(entityClass: User::class),
)]
final class UserManagementResource
{
    private const string PREFIX_NAME = 'users-admin';

    #[Groups(['user_management:read'])]
    public string $id;

    #[Groups(['user_management:read'])]
    public ?string $firstname = null;

    #[Groups(['user_management:read'])]
    public ?string $lastname = null;

    #[Groups(['user_management:read'])]
    public string $username;

    #[Groups(['user_management:read'])]
    public string $email;

    /** @var list<string> */
    #[Groups(['user_management:read'])]
    public array $roles = [];

    #[Groups(['user_management:read'])]
    public int $status;

    #[Groups(['user_management:read'])]
    public ?string $avatarUrl = null;

    #[Groups(['user_management:read'])]
    public DateTimeImmutable $lastVisit;

    #[Groups(['user_management:item:read'])]
    public int $nbLogin = 0;

    #[Groups(['user_management:read'])]
    public DateTimeImmutable $createdAt;

    #[Groups(['user_management:read'])]
    public DateTimeImmutable $updatedAt;
}
