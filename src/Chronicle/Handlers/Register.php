<?php
namespace ParagonIE\Chronicle\Handlers;

use GuzzleHttp\Exception\GuzzleException;
use ParagonIE\Chronicle\{
    Chronicle,
    Exception\BaseException,
    Exception\FilesystemException,
    Exception\InvalidInstanceException,
    Exception\SecurityViolation,
    Exception\TargetNotFound,
    HandlerInterface,
    Scheduled
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\Sapient\CryptographyKeys\SigningPublicKey;
use ParagonIE\Sapient\Exception\InvalidMessageException;
use Psr\Http\Message\{
    RequestInterface,
    ResponseInterface
};
use Slim\Http\Request;

/**
 * Class Register
 * @package ParagonIE\Chronicle\Handlers
 */
final class Register implements HandlerInterface
{
    /**
     * The handler gets invoked by the router. This accepts a Request
     * and returns a Response.
     *
     * @param RequestInterface $request
     * @param ResponseInterface $response
     * @param array $args
     * @return ResponseInterface
     *
     * @throws \Exception
     * @throws BaseException
     * @throws FilesystemException
     * @throws GuzzleException
     * @throws InvalidMessageException
     * @throws SecurityViolation
     * @throws TargetNotFound
     * @throws \SodiumException
     */
    #[\Override]
    public function __invoke(
        RequestInterface $request,
        ResponseInterface $response,
        array $args = []
    ): ResponseInterface {
        // Sanity checks:
        if ($request instanceof Request) {
            if (!$request->getAttribute('authenticated')) {
                return Chronicle::errorResponse(
                    $response,
                    'Unauthenticated request',
                    401
                );
            }
            if (!$request->getAttribute('administrator')) {
                return Chronicle::errorResponse(
                    $response,
                    'Unprivileged request',
                   403
                );
            }
        } else {
            return Chronicle::errorResponse(
                $response,
                'Something unexpected happen when attempting to register.',
                500
            );
        }

        try {
            Chronicle::validateTimestamps($request);
        } catch (\Throwable $ex) {
            return Chronicle::errorResponse(
                $response,
                $ex->getMessage(),
                $ex->getCode()
            );
        }

        // Get the parsed POST body:
        /** @var array<string, string> $post */
        $post = $request->getParsedBody();
        if (!\is_array($post)) {
            return Chronicle::errorResponse($response, 'POST body empty or invalid', 406);
        }
        try {
            if (($post['publickey'] ?? '') === '') {
                throw new SecurityViolation('Error: Public key expected');
            }

            // If this is not a valid public key, let the exception be uncaught:
            new SigningPublicKey(Base64UrlSafe::decode($post['publickey']));
        } catch (\Throwable $ex) {
            return Chronicle::errorResponse(
                $response,
                $ex->getMessage(),
                500
            );
        }

        $now = (new \DateTime())->format(\DateTime::ATOM);
        $result = Chronicle::getDatabase()->tryFlatTransaction(function () use ($post, $now): array {
            $result = ['client-id' => $this->createClient($post)];
            if (Chronicle::getSettings()['publish-new-clients'] ?? false) {
                $result['publish'] = Chronicle::publishClientEvent(
                    'New Client Registration',
                    $result['client-id'],
                    $post['publickey'],
                    $now
                );
            }
            return $result;
        });

        if (isset($result['publish'])) {
            (new Scheduled())->doCrossSigns();
        }

        return Chronicle::getSapient()->createSignedJsonResponse(
            200,
            [
                'version' => Chronicle::VERSION,
                'datetime' => $now,
                'status' => 'OK',
                'results' => $result
            ],
            Chronicle::getSigningKey(),
            $response->getHeaders(),
            $response->getProtocolVersion()
        );
    }

    /**
     * Registers a new, non-administrator client that can commit messages.
     *
     * @param array $post
     * @return string
     *
     * @throws \Exception
     * @throws InvalidInstanceException
     * @throws SecurityViolation
     *
     * @psalm-suppress MixedTypeCoercion
     */
    protected function createClient(array $post): string
    {
        $db = Chronicle::getDatabase();
        $now = (new \DateTime())->format(\DateTime::ATOM);
        $queryString = 'SELECT count(id) FROM ' .
            Chronicle::getTableName('clients') .
            ' WHERE publicid = ?';

        do {
            try {
                $clientId = Base64UrlSafe::encode(\random_bytes(24));
            } catch (\Throwable $ex) {
                throw new SecurityViolation('CSPRNG is broken');
            }
        } while ($db->exists($queryString, $clientId));

        $inserted = $db->insert(
            Chronicle::getTableNameUnquoted('clients', true),
            [
                'publicid' => $clientId,
                'publickey' => $post['publickey'],
                'comment' => (string) ($post['comment'] ?? ''),
                'isAdmin' => false,
                'created' => $now,
                'modified' => $now
            ]
        );
        if ($inserted !== 1) {
            throw new \PDOException('Could not register client');
        }
        return $clientId;
    }
}
