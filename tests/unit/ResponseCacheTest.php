<?php
declare(strict_types=1);
namespace Tests\unit;

use ParagonIE\Chronicle\ResponseCache;
use PHPUnit\Framework\TestCase;
use Slim\Http\Headers;
use Slim\Http\Response;

/**
 * Class ResponseCacheTest
 * @package Tests\unit
 */
class ResponseCacheTest extends TestCase
{
    public function testCache(): void
    {
        if (!ResponseCache::isAvailable()) {
            $this->markTestSkipped('Memcached is not installed');
        }
        $cache = new ResponseCache();
        $response = new Response(
            200,
            new Headers(['Content-Type' => 'text/plain; charset=UTF-8']),
            ResponseCache::fromString('test message')
        );
        $cache->saveResponse('/test-response', $response);
        $loaded = $cache->loadResponse('/test-response');
        $this->assertNotNull($loaded);
        $this->assertEquals(
            $loaded->getStatusCode(),
            $response->getStatusCode()
        );
        $this->assertEquals(
            $loaded->getHeaders(),
            $response->getHeaders()
        );
        $this->assertEquals(
            (string) $loaded->getBody(),
            (string) $response->getBody()
        );
    }

    public function testSerialize(): void
    {
        $response = new Response(
            200,
            new Headers(['Content-Type' => 'text/plain; charset=UTF-8']),
            ResponseCache::fromString('test message')
        );
        $serialized = ResponseCache::serializeResponse($response);
        $this->assertSame(
            '{"status":200,"headers":{"Content-Type":["text\/plain; charset=UTF-8"]},"body":"test message"}',
            $serialized
        );
        $deserialized = ResponseCache::deserializeResponse($serialized);
        $this->assertSame(200, $deserialized->getStatusCode());
        $this->assertSame(['text/plain; charset=UTF-8'], $deserialized->getHeader('Content-Type'));
        $this->assertSame('test message', $deserialized->getBody()->getContents());
    }

    public function testRejectsMalformedStatus(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        ResponseCache::deserializeResponse('{"status":[],"headers":{},"body":"test"}');
    }

    public function testSerializationReportsInvalidUtf8(): void
    {
        $response = new Response(200, new Headers(), ResponseCache::fromString("\xFF"));
        $this->expectException(\JsonException::class);
        ResponseCache::serializeResponse($response);
    }
}
