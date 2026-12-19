<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter\Storage\User;

use App\Application\Shared\Port\FileInterface;
use App\Application\User\Port\AvatarImageValidatorInterface;
use App\Domain\User\Exception\Profile\InvalidAvatarException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class NativeAvatarImageValidator implements AvatarImageValidatorInterface
{
    private const array MIME_TYPE_ALIASES = [
        'image/jpeg' => 'image/jpeg',
        'image/pjpeg' => 'image/jpeg',
        'image/png' => 'image/png',
        'image/webp' => 'image/webp',
    ];

    public function __construct(
        #[Autowire(param: 'app.avatar.max_size')]
        private int $maxSize,
        #[Autowire(param: 'app.avatar.min_dimension')]
        private int $minDimension,
        #[Autowire(param: 'app.avatar.max_dimension')]
        private int $maxDimension,
    ) {
    }

    public function validate(FileInterface $file): void
    {
        if (!$file->isValid() || $file->getSize() <= 0) {
            throw InvalidAvatarException::missing();
        }

        $declaredMimeType = $file->getMimeType();
        $declaredMimeAlias = self::MIME_TYPE_ALIASES[$declaredMimeType] ?? null;
        if (null === $declaredMimeAlias) {
            throw InvalidAvatarException::invalidMimeType($declaredMimeType);
        }

        if ($file->getSize() > $this->maxSize) {
            throw InvalidAvatarException::tooLarge($this->maxSize);
        }

        $dimensions = getimagesize($file->getPathname());
        if (false === $dimensions) {
            throw InvalidAvatarException::unreadable();
        }

        $contentMimeType = $dimensions['mime'];
        $contentMimeAlias = self::MIME_TYPE_ALIASES[$contentMimeType] ?? null;
        if (null === $contentMimeAlias || $contentMimeAlias !== $declaredMimeAlias) {
            throw InvalidAvatarException::invalidMimeType($declaredMimeType);
        }

        [$width, $height] = $dimensions;
        if (
            $width < $this->minDimension
            || $height < $this->minDimension
            || $width > $this->maxDimension
            || $height > $this->maxDimension
        ) {
            throw InvalidAvatarException::invalidDimensions($this->minDimension, $this->maxDimension);
        }
    }
}
