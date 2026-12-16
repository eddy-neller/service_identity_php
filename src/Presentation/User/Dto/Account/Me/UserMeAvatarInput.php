<?php

declare(strict_types=1);

namespace App\Presentation\User\Dto\Account\Me;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Seule la présence du fichier est vérifiée ici. Format, poids et dimensions le sont par
 * `AvatarImageValidatorInterface`, dans le cas d'usage : une seule source pour ces règles, et le
 * même message quel que soit le chemin d'entrée.
 */
final class UserMeAvatarInput
{
    #[Groups(['me_avatar:write'])]
    #[Assert\NotNull(message: 'Please upload an avatar.')]
    public ?UploadedFile $avatarFile = null;
}
