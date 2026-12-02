<?php

declare(strict_types=1);

namespace App\Presentation\User\ApiResource\Account;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Presentation\User\Dto\Account\Me\UserMePasswordUpdateInput;
use App\Presentation\User\State\Account\Me\UserMePasswordUpdateProcessor;
use App\Presentation\User\State\Account\Me\UserMeProvider;
use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'Me',
    operations: [
        new Get(
            uriTemplate: '/me',
            openapi: new Model\Operation(
                security: [['JWT' => []]]
            ),
            name: self::PREFIX_NAME,
            provider: UserMeProvider::class,
        ),
        new Patch(
            uriTemplate: '/me/update-password',
            status: 204,
            openapi: new Model\Operation(
                summary: 'Update my password.',
                description: 'Update my password.',
                requestBody: new RequestBody(
                    description: 'Update my password request body',
                    required: true
                ),
                security: [['JWT' => []]],
            ),
            input: UserMePasswordUpdateInput::class,
            output: false,
            name: self::PREFIX_NAME . '-update-password',
            processor: UserMePasswordUpdateProcessor::class,
        ),
    ],
    routePrefix: '/users',
    security: "is_granted('IS_AUTHENTICATED_FULLY')",
)]
final class MeResource
{
    private const string PREFIX_NAME = 'users-me';

    #[Groups(['me:read'])]
    public string $id;

    #[Groups(['me:read'])]
    public ?string $firstname = null;

    #[Groups(['me:read'])]
    public ?string $lastname = null;

    #[Groups(['me:read'])]
    public string $username;

    #[Groups(['me:read'])]
    public string $email;

    /** @var list<string> */
    #[Groups(['me:read'])]
    public array $roles = [];

    #[Groups(['me:read'])]
    public int $status;

    #[Groups(['me:read'])]
    public ?string $avatarUrl = null;

    #[Groups(['me:read'])]
    public DateTimeImmutable $lastVisit;

    #[Groups(['me:read'])]
    public int $nbLogin = 0;

    #[Groups(['me:read'])]
    public DateTimeImmutable $createdAt;

    #[Groups(['me:read'])]
    public DateTimeImmutable $updatedAt;
}
