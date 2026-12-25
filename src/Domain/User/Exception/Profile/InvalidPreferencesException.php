<?php

declare(strict_types=1);

namespace App\Domain\User\Exception\Profile;

use App\Domain\SharedKernel\Exception\InvalidArgumentInterface;

final class InvalidPreferencesException extends ProfileDomainException implements InvalidArgumentInterface
{
    public static function unsupportedLang(string $lang): self
    {
        return new self('Unsupported language: %lang%.', parameters: ['%lang%' => $lang]);
    }
}
