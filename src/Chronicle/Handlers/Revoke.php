<?php
namespace ParagonIE\Chronicle\Handlers;

use GuzzleHttp\Exception\GuzzleException;
use ParagonIE\Chronicle\{
    Chronicle,
    Exception\AccessDenied,
    Exception\BaseException,
    Exception\FilesystemException,
    Exception\InvalidInstanceException,
    Exception\TargetNotFound,
    HandlerInterface,
    Scheduled
};
use ParagonIE\EasyDB\EasyDB;
use ParagonIE\Sapient\Exception\InvalidMessageException;
use Psr\Http\Message\{
    RequestInterface,
    ResponseInterface
};
use Slim\Http\Request;

/**
 * Class Revoke
 * @package ParagonIE\Chronicle\Handlers
 */
final class Revoke implements HandlerInterface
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
     * @throws AccessDenied
     * @throws BaseException
     * @throws FilesystemException
     * @throws GuzzleException
     * @throws InvalidInstanceException
     * @throws InvalidMessageException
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
                throw new AccessDenied('Unauthenticated request');
            }
            if (!$request->getAttribute('administrator')) {
                throw new AccessDenied('Unprivileged request');
            }
        } else {
            throw new \TypeError('Something unexpected happen when attempting to revoke.');
        }

        /* Revoking a public key cannot be replayed. */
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
        $post = $request->getParsedBody();
        if (!\is_array($post)) {
            return Chronicle::errorResponse($response, 'POST body empty or invalid', 406);
        }
        if (empty($post['clientid'])) {
            return Chronicle::errorResponse($response, 'Error: Client ID expected', 401);
        }
        if (empty($post['publickey'])) {
            return Chronicle::errorResponse($response, 'Error: Public key expected', 401);
        }

        $now = (new \DateTime())->format(\DateTime::ATOM);
        $result = Chronicle::getDatabase()->tryFlatTransaction(
            static function (EasyDB $db) use ($post, $response, $now): array|ResponseInterface {
                $client = (array) $db->row(
                    'SELECT ' . $db->escapeIdentifier('isAdmin') . ' FROM ' . Chronicle::getTableName('clients') .
                    ' WHERE publicid = ? AND publickey = ?',
                    $post['clientid'],
                    $post['publickey']
                );
                if ($client === []) {
                    return Chronicle::errorResponse(
                        $response,
                        'Error: Client not found. It may have already been deleted.',
                        404
                    );
                }
                if ($client['isAdmin']) {
                    return Chronicle::errorResponse(
                        $response,
                        'You cannot delete administrators from this API.',
                        403
                    );
                }

                $deleted = $db->delete(
                    Chronicle::getTableName('clients', true),
                    [
                        'publicid' => $post['clientid'],
                        'publickey' => $post['publickey'],
                        'isAdmin' => false
                    ]
                );
                if ($deleted === 0) {
                    return [
                        'deleted' => false,
                        'reason' => 'Delete operation was unsuccessful due to unknown reasons.'
                    ];
                }

                $result = ['deleted' => true];
                if (Chronicle::getSettings()['publish-revoked-clients'] ?? false) {
                    $result['revoke'] = Chronicle::publishClientEvent(
                        'Client Access Revocation',
                        $post['clientid'],
                        $post['publickey'],
                        $now
                    );
                }
                return $result;
            }
        );
        if ($result instanceof ResponseInterface) {
            return $result;
        }
        if (isset($result['revoke'])) {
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
}
