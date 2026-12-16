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
 *
 * L'état est statique : le client de test redémarre le noyau entre deux requêtes, donc une
 * nouvelle instance du double à chaque requête. `has()` laisse un test d'API vérifier qu'un
 * remplacement retire bien l'avatar précédent ; `reset()` le remet à zéro.
 */
final class InMemoryAvatarStorage implements AvatarStorageInterface
{
    /** @var array<string, true> */
    private static array $stored = [];

    public function store(FileInterface $file): string
    {
        $fileName = bin2hex(random_bytes(16)) . '.jpg';
        self::$stored[$fileName] = true;

        return $fileName;
    }

    public function delete(string $fileName): void
    {
        unset(self::$stored[$fileName]);
    }

    public static function reset(): void
    {
        self::$stored = [];
    }

    public static function has(string $fileName): bool
    {
        return isset(self::$stored[$fileName]);
    }
}
