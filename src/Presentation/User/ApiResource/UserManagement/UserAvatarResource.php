<?php

declare(strict_types=1);

namespace App\Presentation\User\ApiResource\UserManagement;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Domain\User\ValueObject\Access\RoleSet;
use App\Presentation\RouteRequirements;
use App\Presentation\User\Dto\UserManagement\UserAvatarInput;
use App\Presentation\User\State\UserManagement\UserAvatarProcessor;
use ArrayObject;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The avatar of any user, for administrators. Apart from `UserManagementResource` because its
 * response is `avatarUrl` alone: every operation of `UserManagement` gets the `user_management:read`
 * group, so the shape would otherwise depend on a group named after the operation.
 */
#[ApiResource(
    shortName: 'UserAvatar',
    operations: [
        new Post(
            uriTemplate: '/users/{id}/avatar',
            inputFormats: ['multipart' => ['multipart/form-data']],
            requirements: ['id' => RouteRequirements::UUID],
            // Remplace l'avatar, ne crée aucune ressource : 200, pas le 201 d'un POST par défaut.
            status: 200,
            openapi: new Model\Operation(
                tags: ['UserManagement'],
                summary: 'Upload avatar for a user (admin only)',
                requestBody: new RequestBody(
                    content: new ArrayObject([
                        'multipart/form-data' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'avatarFile' => [
                                        'type' => 'string',
                                        'format' => 'binary',
                                        'description' => 'Avatar image (JPEG, PNG or WebP; max 2 MiB; each side between 96 and 512 px)',
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
                security: [['JWT' => []]]
            ),
            input: UserAvatarInput::class,
            name: self::PREFIX_NAME . '-avatar',
            processor: UserAvatarProcessor::class,
        ),
    ],
    security: "is_granted('" . RoleSet::ROLE_ADMIN . "')",
)]
final class UserAvatarResource
{
    private const string PREFIX_NAME = 'users-admin';

    #[Groups(['user_avatar:read'])]
    public ?string $avatarUrl = null;
}
