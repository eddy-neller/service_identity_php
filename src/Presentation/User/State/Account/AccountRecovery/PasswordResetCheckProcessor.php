<?php

declare(strict_types=1);

namespace App\Presentation\User\State\Account\AccountRecovery;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Application\Shared\CQRS\Query\QueryBusInterface;
use App\Application\User\UseCase\Query\Account\CheckPasswordResetToken\CheckPasswordResetTokenQuery;
use App\Presentation\Shared\State\PresentationErrorCode;
use App\Presentation\User\Dto\Account\AccountRecovery\PasswordResetCheckInput;
use LogicException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class PasswordResetCheckProcessor implements ProcessorInterface
{
    public function __construct(
        private QueryBusInterface $queryBus,
        private TranslatorInterface $translator,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        if (!$data instanceof PasswordResetCheckInput) {
            throw new LogicException(PresentationErrorCode::INVALID_INPUT->value);
        }

        $output = $this->queryBus->dispatch(new CheckPasswordResetTokenQuery($data->token));

        if (!$output) {
            // Pas une exception métier, que TranslatedErrorProvider traduirait : la vérification
            // répond oui ou non, et la Presentation ne lève rien du Domain.
            throw new BadRequestHttpException($this->translator->trans('user.reset.password.invalid_token'));
        }
    }
}
