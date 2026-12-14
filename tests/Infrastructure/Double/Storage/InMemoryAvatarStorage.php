<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Double\Storage;

use App\Application\Shared\Port\FileInterface;
use App\Application\User\Port\AvatarStorageInterface;

/**
 * Dépôt d'avatars en mémoire pour l'environnement de test.
 *
 * Les suites d'API ne doivent dépendre d'aucun S3 : la CI n'en a pas. Le nom rendu suit la forme
 * de celui de l'adaptateur S3, pour que les URL d'avatar restent réalistes.
 */
final class InMemoryAvatarStorage implements AvatarStorageInterface
{
    /** @var array<string, true> */
    private array $stored = [];

    public function store(FileInterface $file): string
    {
        $fileName = bin2hex(random_bytes(16)) . '.jpg';
        $this->stored[$fileName] = true;

        return $fileName;
    }

    public function delete(string $fileName): void
    {
        unset($this->stored[$fileName]);
    }
}
