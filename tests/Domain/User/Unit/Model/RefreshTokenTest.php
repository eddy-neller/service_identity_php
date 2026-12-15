<?php

declare(strict_types=1);

namespace App\Tests\Domain\User\Unit\Model;

use App\Domain\User\Exception\UserDomainException;
use App\Domain\User\Model\RefreshToken;
use App\Domain\User\ValueObject\Identity\UserId;
use App\Domain\User\ValueObject\Security\RefreshTokenHash;
use App\Domain\User\ValueObject\Security\RefreshTokenId;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class RefreshTokenTest extends TestCase
{
    public function testIssueCreatesAnUnexpiredTokenForItsUser(): void
    {
        $now = new DateTimeImmutable('2026-07-18 10:00:00');
        $userId = UserId::fromString('550e8400-e29b-41d4-a716-446655440000');
        $token = RefreshToken::issue(
            RefreshTokenId::fromString('550e8400-e29b-41d4-a716-446655440001'),
            $userId,
            RefreshTokenHash::fromString('hash'),
            new DateTimeImmutable('2026-07-19 10:00:00'),
            $now,
        );

        $this->assertTrue($token->belongsTo($userId));
        $this->assertFalse($token->isExpired($now));
        $this->assertSame($now, $token->getCreatedAt());
    }

    public function testIssueRejectsAnAlreadyExpiredToken(): void
    {
        $this->expectException(UserDomainException::class);
        $this->expectExceptionMessage('A refresh token must expire in the future.');

        RefreshToken::issue(
            RefreshTokenId::fromString('550e8400-e29b-41d4-a716-446655440001'),
            UserId::fromString('550e8400-e29b-41d4-a716-446655440000'),
            RefreshTokenHash::fromString('hash'),
            new DateTimeImmutable('2026-07-18 10:00:00'),
            new DateTimeImmutable('2026-07-18 10:00:00'),
        );
    }

    /**
     * La reconstitution ne revérifie pas l'expiration : un jeton relu de la base peut être expiré,
     * et c'est `isExpired()` qui le dira au cas d'usage.
     */
    public function testReconstituteRestoresAnAlreadyExpiredToken(): void
    {
        $id = RefreshTokenId::fromString('550e8400-e29b-41d4-a716-446655440001');
        $userId = UserId::fromString('550e8400-e29b-41d4-a716-446655440000');
        $hash = RefreshTokenHash::fromString('hash');
        $expiresAt = new DateTimeImmutable('2026-07-18 10:00:00');
        $createdAt = new DateTimeImmutable('2026-07-17 10:00:00');

        $token = RefreshToken::reconstitute($id, $userId, $hash, $expiresAt, $createdAt);

        $this->assertSame($id, $token->getId());
        $this->assertSame($userId, $token->getUserId());
        $this->assertSame($hash, $token->getHash());
        $this->assertSame($expiresAt, $token->getExpiresAt());
        $this->assertSame($createdAt, $token->getCreatedAt());
        $this->assertTrue($token->isExpired(new DateTimeImmutable('2026-07-18 10:00:00')));
    }
}
