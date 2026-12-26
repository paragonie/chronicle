<?php
declare(strict_types=1);
namespace ParagonIE\Chronicle\UnitTests;

use Exception;
use ParagonIE\Chronicle\Chronicle;
use ParagonIE\Chronicle\Handlers\Register;
use ParagonIE\Chronicle\Handlers\Revoke;
use ParagonIE\Chronicle\Middleware\CheckAdminSignature;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\EasyDB\Factory;
use ParagonIE\Sapient\CryptographyKeys\SigningSecretKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Http\Response;

class ClientPublicationTest extends TestCase
{
    private SigningSecretKey $admin;
    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        $db = Chronicle::setDatabase(Factory::create('sqlite::memory:'));
        foreach (['00-local', '01-remote'] as $schema) {
            $db->exec(file_get_contents(CHRONICLE_APP_ROOT . '/sql/sqlite/' . $schema . '.sql'));
        }
        $this->admin = SigningSecretKey::generate();
        $db->insert('chronicle_clients', [
            'publicid' => 'admin',
            'publickey' => $this->admin->getPublicKey()->getString(),
            'isAdmin' => true
        ]);
        $this->publicKey = SigningSecretKey::generate()->getPublicKey()->getString();
    }

    /**
     * @throws Exception
     */
    private function request(Register|Revoke $handler, ?string $clientId = null): array
    {
        $sapient = Chronicle::getSapient();
        $post = ['publickey' => $this->publicKey, 'request-time' => date(DATE_ATOM)];
        if ($clientId !== null) {
            $post['clientid'] = $clientId;
        }
        $request = $sapient->createSignedJsonRequest(
            'POST',
            $handler instanceof Register ? '/chronicle/register' : '/chronicle/revoke',
            $post,
            $this->admin,
            [Chronicle::CLIENT_IDENTIFIER_HEADER => 'admin']
        );
        $response = (new CheckAdminSignature())($request, new Response(), $handler);
        $this->assertSame(200, $response->getStatusCode());
        return $sapient->decodeSignedJsonResponse($response, Chronicle::getSigningKey()->getPublicKey())['results'];
    }

    public static function settings(): array
    {
        return [
            'both enabled' => [true, true],
            'register only' => [true, false],
            'revoke only' => [false, true],
            'both disabled' => [false, false]
        ];
    }

    /**
     * @throws Exception
     */
    #[DataProvider('settings')]
    public function testClientPublication(bool $register, bool $revoke): void
    {
        Chronicle::storeSettings([
            'request-timeout' => '10 minutes',
            'publish-new-clients' => $register,
            'publish-revoked-clients' => $revoke
        ]);
        $db = Chronicle::getDatabase();
        $created = $this->request(new Register());
        $this->assertFalse($db->inTransaction());
        $clientId = $created['client-id'];
        $this->assertSame($this->publicKey, Chronicle::getClientsPublicKey($clientId)->getString());
        $this->assertSame($register, isset($created['publish']));
        $this->assertSame((int) $register, (int) $db->cell('SELECT COUNT(*) FROM chronicle_chain'));

        if ($register) {
            $this->assertEvent($created['publish'], 'New Client Registration', $clientId);
        }

        $removed = $this->request(new Revoke(), $clientId);
        $this->assertFalse($db->inTransaction());
        $this->assertTrue($removed['deleted']);
        $this->assertFalse(
            $db->exists(
                'SELECT COUNT(*) FROM chronicle_clients WHERE publicid = ?',
                $clientId
            )
        );
        $this->assertSame($revoke, isset($removed['revoke']));

        $this->assertSame(
            (int) $register + (int) $revoke,
            (int) $db->cell('SELECT COUNT(*) FROM chronicle_chain')
        );
        if ($revoke) {
            $this->assertEvent($removed['revoke'], 'Client Access Revocation', $clientId);
        }
    }

    public static function actions(): array
    {
        return ['registration' => [false], 'revocation' => [true]];
    }

    /**
     * @throws Exception
     */
    #[DataProvider('actions')]
    public function testClientPublicationFailureRollsBack(bool $revoke): void
    {
        $db = Chronicle::getDatabase();
        Chronicle::storeSettings([]);
        $clientId = $revoke ? $this->request(new Register())['client-id'] : null;
        Chronicle::storeSettings(['publish-new-clients' => true, 'publish-revoked-clients' => true]);
        $db->exec("CREATE TRIGGER reject_entry BEFORE INSERT ON chronicle_chain
                   BEGIN SELECT RAISE(ABORT, 'Ledger write failed'); END");

        try {
            $this->request($revoke ? new Revoke() : new Register(), $clientId);
            $this->fail('Expected the ledger write to fail');
        } catch (\PDOException $ex) {
            $this->assertStringContainsString('Ledger write failed', $ex->getMessage());
        }

        $this->assertFalse($db->inTransaction());
        $this->assertSame($revoke, $db->exists(
            'SELECT COUNT(*) FROM chronicle_clients WHERE publickey = ?',
            $this->publicKey
        ));
        $this->assertSame(0, (int) $db->cell('SELECT COUNT(*) FROM chronicle_chain'));
    }

    /**
     * @throws Exception
     */
    private function assertEvent(array $receipt, string $action, string $clientId): void
    {
        $entry = Chronicle::getDatabase()->row(
            'SELECT data, publickey, signature FROM chronicle_chain WHERE currhash = ?',
            $receipt['currhash']
        );
        $this->assertNotEmpty($entry);
        $serverKey = Chronicle::getSigningKey()->getPublicKey();
        $this->assertSame($serverKey->getString(), $entry['publickey']);
        $this->assertTrue(\ParagonIE_Sodium_Compat::crypto_sign_verify_detached(
            Base64UrlSafe::decode($entry['signature']),
            $entry['data'],
            $serverKey->getString(true)
        ));
        $event = json_decode($entry['data'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($action, $event['server-action']);
        $this->assertSame($clientId, $event['clientid']);
        $this->assertSame($this->publicKey, $event['publickey']);
    }
}
