<?php

declare(strict_types=1);

namespace App\Infrastructure\ApiPlatform\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ApiResource\Error;
use ApiPlatform\State\ProviderInterface;
use App\Domain\User\Exception\Uniqueness\EmailAlreadyUsedException;
use App\Domain\User\Exception\Uniqueness\UsernameAlreadyUsedException;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Request;

/**
 * Nomme le conflit dans le `type` de l'erreur (RFC 7807). API Platform y met `/errors/409` pour un
 * email comme pour un pseudo déjà pris : le client devait lire le `detail`, traduit et susceptible
 * de changer, pour savoir sous quel champ l'afficher. Ces valeurs sont un contrat, pas un libellé.
 *
 * @implements ProviderInterface<object>
 */
#[AsDecorator(decorates: 'api_platform.state.error_provider')]
final readonly class ConflictTypeErrorProvider implements ProviderInterface
{
    public const string EMAIL_ALREADY_USED = '/errors/email-already-used';

    public const string USERNAME_ALREADY_USED = '/errors/username-already-used';

    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(
        #[AutowireDecorated]
        private ProviderInterface $decorated,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $error = $this->decorated->provide($operation, $uriVariables, $context);
        $request = $context['request'] ?? null;
        $exception = $request instanceof Request ? $request->attributes->get('exception') : null;

        $type = match (true) {
            $exception instanceof EmailAlreadyUsedException => self::EMAIL_ALREADY_USED,
            $exception instanceof UsernameAlreadyUsedException => self::USERNAME_ALREADY_USED,
            default => null,
        };

        if ($error instanceof Error && null !== $type) {
            $error->setType($type);
        }

        return $error;
    }
}
