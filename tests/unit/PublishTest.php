<?php
declare(strict_types=1);
namespace ParagonIE\Chronicle\UnitTests;

use Exception;
use ParagonIE\Chronicle\Chronicle;
use ParagonIE\Chronicle\Handlers\Publish;
use ParagonIE\Chronicle\Middleware\CheckClientSignature;
use ParagonIE\EasyDB\Factory;
use ParagonIE\Sapient\CryptographyKeys\SigningSecretKey;
use ParagonIE\Sapient\Sapient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Http\Response;

class PublishTest extends TestCase
{
    /** @var SigningSecretKey */
    private $client;

    protected function setUp(): void
    {
        parent::setUp();
        Chronicle::storeSettings(['request-timeout' => '10 minutes']);
        $db = Chronicle::setDatabase(Factory::create('sqlite::memory:'));
        foreach (['00-local', '01-remote'] as $schema) {
            $db->exec(file_get_contents(CHRONICLE_APP_ROOT . '/sql/sqlite/' . $schema . '.sql'));
        }
        $this->client = SigningSecretKey::generate();
        $db->insert('chronicle_clients', [
            'publicid' => 'test-client',
            'publickey' => $this->client->getPublicKey()->getString()
        ]);
    }

    public static function messages(): array
    {
        return [
            'plain text' => ['plain text'],
            'missing timestamp' => ['{"message":"hello"}'],
            'empty timestamp' => ['{"now":""}'],
            'fresh timestamp' => [json_encode(['now' => date(DATE_ATOM)])]
        ];
    }

    /**
     * @dataProvider messages
     * @throws Exception
     */
    #[DataProvider('messages')]
    public function testSignatureCanOnlyBePublishedOnce(string $body): void
    {
        $sapient = Chronicle::getSapient();
        $request = $sapient->createSignedRequest(
            'POST',
            '/chronicle/publish',
            $body,
            $this->client,
            [Chronicle::CLIENT_IDENTIFIER_HEADER => 'test-client']
        );
        $publish = new CheckClientSignature();
        $first = $publish($request, new Response(), new Publish());
        $this->assertSame(200, $first->getStatusCode());

        $header = Sapient::HEADER_SIGNATURE_NAME;
        $unpadded = rtrim($request->getHeaderLine($header), '=');
        foreach ([$request, $request->withHeader($header, $unpadded)] as $duplicate) {
            $response = $publish($duplicate, new Response(), new Publish());
            $this->assertSame(409, $response->getStatusCode());
            $error = $sapient->decodeSignedJsonResponse($response, Chronicle::getSigningKey()->getPublicKey());
            $this->assertSame('ERROR', $error['status']);
        }
        $this->assertSame(1,
            (int) Chronicle::getDatabase()->cell('SELECT COUNT(*) FROM chronicle_chain')
        );
    }
}
