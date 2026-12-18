<?php
declare(strict_types=1);

use ParagonIE\Chronicle\Chronicle;
use ParagonIE\EasyDB\Factory;
use ParagonIE\Sapient\CryptographyKeys\SigningPublicKey;
use ParagonIE\ConstantTime\Base64UrlSafe;

$root = \dirname(__DIR__);
/** @psalm-suppress UnresolvableInclude */
require_once $root . '/cli-autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if ($argc < 2) {
    echo 'Usage: ', PHP_EOL , "\t",
    'php write_file.php /path/to/input_file [/path/to/keyfile]', PHP_EOL;
    exit(1);
}

function readLocalFile(string $path): string
{
    if ($path === '' || !stream_is_local($path) || str_starts_with($path, '\\\\') || str_starts_with($path, '//')) {
        throw new InvalidArgumentException('Expected a local file path.');
    }
    $file = new SplFileInfo($path);
    $resolved = $file->getRealPath();
    if ($resolved === false || !$file->isFile() || !$file->isReadable()) {
        throw new InvalidArgumentException('Expected a readable regular file.');
    }
    $contents = file_get_contents($resolved);
    if ($contents === false) {
        throw new RuntimeException('Could not read the file.');
    }
    return $contents;
}

if (!\is_readable($root . '/local/settings.json')) {
    echo 'Settings are not loaded.', PHP_EOL;
    exit(1);
}

/** @var array<string, string> $settings */
$settings = \json_decode(
    (string) \file_get_contents($root . '/local/settings.json'),
    true
);

$db = Factory::create(
    $settings['database']['dsn'],
    $settings['database']['username'] ?? '',
    $settings['database']['password'] ?? '',
    $settings['database']['options'] ?? []
);
Chronicle::setDatabase($db);

try {
    $fileContents = readLocalFile($argv[1]);
    $keyFile = json_decode(readLocalFile($argv[2] ?? $root . '/local/client.key'), true, 512, JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException | RuntimeException | JsonException $ex) {
    fwrite(STDERR, $ex->getMessage() . PHP_EOL);
    exit(1);
}

$signature = \sodium_crypto_sign_detached(
    $fileContents,
    Base64UrlSafe::decode($keyFile['secret-key'])
);

Chronicle::extendBlakechain(
    $fileContents,
    Base64UrlSafe::encode($signature),
    new SigningPublicKey(Base64UrlSafe::decode($keyFile['public-key']))
);
