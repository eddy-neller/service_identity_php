<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Adapter\Storage\User;

use App\Application\Shared\Port\FileInterface;
use App\Infrastructure\Adapter\Storage\User\S3AvatarStorage;
use AsyncAws\S3\S3Client;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Éprouvé sur le **vrai** `S3Client` : seul le transport HTTP est simulé, ce qui vérifie la
 * requête réellement émise (verbe, chemin, en-têtes, corps) et pas un appel de méthode.
 */
final class S3AvatarStorageTest extends TestCase
{
    private const string BUCKET = 'identity-avatars';

    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private array $requests = [];

    private string $source;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'avatar-source-');
        if (false === $path) {
            self::fail('Unable to create temporary avatar source.');
        }

        file_put_contents($path, 'avatar-content');
        $this->source = $path;
    }

    protected function tearDown(): void
    {
        if (is_file($this->source)) {
            unlink($this->source);
        }
    }

    public function testStorePutsTheFileUnderARandomNameWithItsContentTypeAndAnImmutableCache(): void
    {
        $fileName = $this->storage([new MockResponse('')])->store($this->file('image/webp'));

        self::assertMatchesRegularExpression('/^[a-z0-9]{32}\.webp$/', $fileName);
        self::assertCount(1, $this->requests);
        self::assertSame('PUT', $this->requests[0]['method']);
        self::assertSame('http://s3:9090/' . self::BUCKET . '/' . $fileName, $this->requests[0]['url']);
        self::assertSame('avatar-content', $this->requests[0]['body']);
        self::assertContains('content-type: image/webp', $this->requests[0]['headers']);
        self::assertContains('cache-control: public, max-age=31536000, immutable', $this->requests[0]['headers']);
    }

    public function testAProgressiveJpegIsStoredAsAPlainJpeg(): void
    {
        $fileName = $this->storage([new MockResponse('')])->store($this->file('image/pjpeg'));

        self::assertStringEndsWith('.jpg', $fileName);
        self::assertContains('content-type: image/jpeg', $this->requests[0]['headers']);
    }

    public function testStoreRejectsUnsupportedMimeTypeWithoutCallingS3(): void
    {
        try {
            $this->storage([])->store($this->file('image/gif'));
            self::fail('An unsupported MIME type must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('Unsupported avatar MIME type "image/gif".', $exception->getMessage());
        }

        self::assertSame([], $this->requests);
    }

    /**
     * Le handler garde l'avatar précédent : l'échec doit lever, pas passer pour un
     * dépôt réussi qui laisserait le compte pointer vers un objet inexistant.
     */
    public function testStoreFailsWhenS3RejectsTheObject(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to store avatar.');

        $this->storage([$this->error(403, 'AccessDenied')])->store($this->file('image/png'));
    }

    public function testStoreFailsWithoutCallingS3WhenTheFileIsGone(): void
    {
        unlink($this->source);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read avatar before storing it.');

        $this->storage([])->store($this->file('image/png'));
    }

    public function testUploadKeepsTheGivenName(): void
    {
        $fileName = str_repeat('a', 32) . '.jpg';

        $this->storage([new MockResponse('')])->upload($fileName, $this->source);

        self::assertSame('http://s3:9090/' . self::BUCKET . '/' . $fileName, $this->requests[0]['url']);
        self::assertContains('content-type: image/jpeg', $this->requests[0]['headers']);
    }

    public function testUploadRefusesANameItDidNotGenerate(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid avatar file name.');

        $this->storage([])->upload('../avatar.jpg', $this->source);
    }

    public function testDeleteDeletesTheObject(): void
    {
        $fileName = str_repeat('b', 32) . '.png';

        $this->storage([new MockResponse('', ['http_code' => 204])])->delete($fileName);

        self::assertSame('DELETE', $this->requests[0]['method']);
        self::assertSame('http://s3:9090/' . self::BUCKET . '/' . $fileName, $this->requests[0]['url']);
    }

    public function testDeleteIgnoresAnInvalidFileNameWithoutCallingS3(): void
    {
        $this->storage([])->delete('../avatar.jpg');

        self::assertSame([], $this->requests);
    }

    /**
     * Appelée après le commit : une panne de S3 laisse un objet orphelin, journalisé, mais ne doit
     * pas faire échouer une commande déjà validée.
     */
    public function testDeleteOnlyLogsWhenS3Fails(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        };

        $this->storage([$this->error(500, 'InternalError')], $logger)
            ->delete(str_repeat('c', 32) . '.jpg');

        self::assertSame(['Unable to delete avatar object.'], $logger->warnings);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function storage(array $responses, ?AbstractLogger $logger = null): S3AvatarStorage
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $body = $options['body'] ?? '';
            if (is_callable($body)) {
                $chunks = '';
                while ('' !== $chunk = $body(16384)) {
                    $chunks .= $chunk;
                }

                $body = $chunks;
            } elseif (is_resource($body)) {
                $body = (string) stream_get_contents($body);
            }

            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => array_map(strtolower(...), $options['headers'] ?? []),
                'body' => (string) $body,
            ];

            return array_shift($responses) ?? self::fail('Unexpected S3 request: ' . $method . ' ' . $url);
        });

        $s3 = new S3Client([
            'region' => 'eu-west-3',
            'endpoint' => 'http://s3:9090',
            'pathStyleEndpoint' => 'true',
            'accessKeyId' => 'k',
            'accessKeySecret' => 's',
        ], null, $client, new NullLogger());

        return new S3AvatarStorage($s3, self::BUCKET, $logger ?? new NullLogger());
    }

    private function file(string $mimeType): FileInterface
    {
        $file = $this->createStub(FileInterface::class);
        $file->method('getPathname')->willReturn($this->source);
        $file->method('getMimeType')->willReturn($mimeType);

        return $file;
    }

    private function error(int $status, string $code): MockResponse
    {
        return new MockResponse(
            sprintf('<?xml version="1.0" encoding="UTF-8"?><Error><Code>%s</Code><Message>%s</Message></Error>', $code, $code),
            ['http_code' => $status, 'response_headers' => ['content-type: application/xml']],
        );
    }
}
