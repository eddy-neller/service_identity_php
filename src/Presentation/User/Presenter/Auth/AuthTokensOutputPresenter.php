<?php

declare(strict_types=1);

namespace App\Presentation\User\Presenter\Auth;

use App\Application\User\ReadModel\AuthTokens;
use App\Presentation\User\Dto\Auth\AuthTokensOutput;

final readonly class AuthTokensOutputPresenter
{
    public function toOutput(AuthTokens $tokens): AuthTokensOutput
    {
        $output = new AuthTokensOutput();
        $output->accessToken = $tokens->accessToken;
        $output->refreshToken = $tokens->refreshToken;
        $output->tokenType = $tokens->tokenType;
        $output->expiresIn = $tokens->expiresIn;

        return $output;
    }
}
