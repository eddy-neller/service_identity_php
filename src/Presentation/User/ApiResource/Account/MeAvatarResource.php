<?php

declare(strict_types=1);

namespace App\Presentation\User\ApiResource\Account;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Presentation\User\Dto\Account\Me\UserMeAvatarInput;
use App\Presentation\User\State\Account\Me\UserMeAvatarProcessor;
use ArrayObject;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The avatar of the authenticated user. Apart from `MeResource` because its response is `avatarUrl`
 * alone: every operation of `Me` gets the `me:read` group, so the shape would otherwise depend on a
 * group named after the operation.
 */
#[ApiResource(
    shortName: 'MeAvatar',
    operations: [
        new Post(
            uriTemplate: '/me/avatar',
            inputFormats: ['multipart' => ['multipart/form-data']],
            // Remplace l'avatar, ne crée aucune ressource : 200, pas le 201 d'un POST par défaut.
            status: 200,
            openapi: new Model\Operation(
                tags: ['Me'],
                summary: 'Update my avatar image',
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
            input: UserMeAvatarInput::class,
            name: self::PREFIX_NAME . '-avatar',
            processor: UserMeAvatarProcessor::class,
        ),
    ],
    routePrefix: '/users',
    security: "is_granted('IS_AUTHENTICATED_FULLY')",
)]
final class MeAvatarResource
{
    private const string PREFIX_NAME = 'users-me';

    #[Groups(['me_avatar:read'])]
    public ?string $avatarUrl = null;
}
