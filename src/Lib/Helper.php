<?php

declare(strict_types=1);

namespace Enkap\OAuth\Lib;

use Composer\InstalledVersions;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\BadFormatException;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException;
use Defuse\Crypto\Key;
use Enkap\OAuth\Exception\EnkapException;
use JetBrains\PhpStorm\NoReturn;
use Throwable;

/**
 * Class Helper
 *
 * @author CamooSarl
 */
final class Helper
{
    private const ENKAP_CLIENT_VERSION = '1.0.6';

    private const PACKAGE_NAME = 'camoo/enkap-oauth';

    /** @var string[] */
    private const DEFAULT_ALLOWED_REDIRECT_HOSTS = [
        'enkap.cm',
        'enkap-staging.maviance.info',
    ];

    /**
     * @deprecated Use context-appropriate escaping (e.g. Helper::escapeHtml()) and strict allowlist validation instead.
     */
    public static function satanise(mixed $str, bool $keep_newlines = false): array|string
    {
        if (is_object($str) || is_array($str)) {
            return '';
        }
        $filtered = (string)$str;
        if (!mb_check_encoding($filtered, 'UTF-8')) {
            return '';
        }

        // Remove ASCII control characters (preserving \n and \r when $keep_newlines is true)
        $controlPattern = $keep_newlines ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        $filtered = (string)preg_replace($controlPattern, ' ', $filtered);

        if (!$keep_newlines) {
            $filtered = (string)preg_replace('/[\r\n\t ]+/', ' ', $filtered);
        }

        return self::escapeHtml(trim($filtered));
    }

    /** Context-safe HTML escaping for UTF-8 strings. */
    public static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @throws EnvironmentIsBrokenException
     * @throws BadFormatException
     */
    public static function encrypt(string $plaintext, bool $raw_binary = false): string
    {
        $key = self::loadCryptoKey();

        return Crypto::encrypt($plaintext, $key, $raw_binary);
    }

    /**
     * @throws EnvironmentIsBrokenException
     * @throws BadFormatException
     * @throws WrongKeyOrModifiedCiphertextException
     */
    public static function decrypt(string $ciphertext, bool $raw_binary = false): string
    {
        $key = self::loadCryptoKey();

        return Crypto::decrypt($ciphertext, $key, $raw_binary);
    }

    /**
     * Safely redirect to a validated relative path or trusted HTTPS destination.
     *
     * @param string   $destination  URL or relative path to redirect to
     * @param bool     $permanent    Send 301 if true, 302 otherwise
     * @param string[] $allowedHosts Optional allowlist of trusted target hosts (defaults to E-nkap domains)
     * @param bool     $terminate    Terminate script execution immediately after sending headers
     */
    public static function redirect(
        string $destination,
        bool $permanent = false,
        array $allowedHosts = [],
        bool $terminate = false
    ): void {
        $validatedDestination = self::validateRedirectDestination($destination, $allowedHosts);

        if ($permanent) {
            $code = 301;
            $message = $code . ' Moved Permanently';
        } else {
            $code = 302;
            $message = $code . ' Found';
        }

        $serverProtocol = (string)($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1');
        if (preg_match('#^HTTP/\d\.\d$#', $serverProtocol) !== 1) {
            $serverProtocol = 'HTTP/1.1';
        }

        header($serverProtocol . ' ' . $message, true, $code);
        header('Status: ' . $message, true, $code);
        header('Location: ' . $validatedDestination);

        if ($terminate) {
            self::exitOrDie();
        }
    }

    /**
     * Validate a redirect destination to prevent open redirects, unsafe schemes, and header injection.
     *
     * @param string[] $allowedHosts
     */
    public static function validateRedirectDestination(string $destination, array $allowedHosts = []): string
    {
        $destination = trim($destination);
        if ($destination === '' || preg_match('/[\r\n\0]/', $destination) === 1) {
            throw new EnkapException('Invalid redirect destination.');
        }

        // Reject protocol-relative URLs (e.g., //evil.example)
        if (str_starts_with($destination, '//')) {
            throw new EnkapException('Protocol-relative redirect destinations are not allowed.');
        }

        // Allow safe root-relative paths without interpolating untrusted HTTP_HOST
        if (str_starts_with($destination, '/')) {
            return $destination;
        }

        $parsed = parse_url($destination);
        if ($parsed === false || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new EnkapException('Invalid redirect URL.');
        }

        if (strtolower($parsed['scheme']) !== 'https') {
            throw new EnkapException('Only HTTPS redirect destinations are allowed.');
        }

        $host = strtolower($parsed['host']);
        $trustedHosts = $allowedHosts !== [] ? $allowedHosts : self::DEFAULT_ALLOWED_REDIRECT_HOSTS;
        $isAllowed = false;
        foreach ($trustedHosts as $allowedHost) {
            $normalizedAllowed = ltrim(strtolower(trim($allowedHost)), '.');
            if ($normalizedAllowed === '') {
                continue;
            }
            if ($host === $normalizedAllowed || str_ends_with($host, '.' . $normalizedAllowed)) {
                $isAllowed = true;
                break;
            }
        }

        if (!$isAllowed) {
            throw new EnkapException(sprintf('Untrusted redirect host: %s', $host));
        }

        return $destination;
    }

    /** Generate a cryptographically secure UUIDv4 merchant reference ID. */
    public static function generateMerchantReference(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Exit function */
    #[NoReturn]
    public static function exitOrDie(): void
    {
        exit(0);
    }

    /** @throws EnvironmentIsBrokenException */
    public static function createEnvFile(?string $envFile = null, bool $overwrite = false): void
    {
        $targetFile = $envFile ?? (dirname(__DIR__, 2) . '/config/.env');

        if (!$overwrite && file_exists($targetFile)) {
            throw new EnkapException('.env file already exists; pass $overwrite = true to replace it.');
        }

        $key = Key::createNewRandomKey();
        $salt = $key->saveToAsciiSafeString();
        $content = sprintf('CRYPTO_SALT="%s"' . PHP_EOL, $salt);

        $previousUmask = umask(0077);
        try {
            $result = file_put_contents($targetFile, $content, LOCK_EX);
            if ($result === false) {
                throw new EnkapException('.env File could not be created');
            }
            @chmod($targetFile, 0600);
        } finally {
            umask($previousUmask);
        }
    }

    public static function getPhpVersion(): string
    {
        return 'PHP/' . PHP_VERSION;
    }

    public static function isAssoc(array $array): bool
    {
        return (bool)count(array_filter(array_keys($array), 'is_string'));
    }

    /**
     * Generic function to flatten an associative array into an arbitrarily
     * delimited string.
     *
     * @return array|string if no glue provided, it won't be imploded
     */
    public static function flattenAssocArray(
        array $array,
        string $format,
        ?string $glue = null,
        bool $escape = true
    ) {
        $pairs = [];
        foreach ($array as $key => $val) {
            if ($escape) {
                $key = self::escape($key);
                $val = self::escape($val);
            }
            $pairs[] = sprintf($format, $key, $val);
        }

        //Return an array if no glue provided
        if ($glue === null) {
            return $pairs;
        }

        return implode($glue, $pairs);
    }

    public static function escape(string $string): string
    {
        return rawurlencode($string);
    }

    public static function getPackageVersion(): string
    {
        if (!is_callable('\\Composer\\InstalledVersions::getPrettyVersion')) {
            return self::ENKAP_CLIENT_VERSION;
        }
        try {
            $version = InstalledVersions::getPrettyVersion(self::PACKAGE_NAME);
        } catch (Throwable) {
            $version = self::ENKAP_CLIENT_VERSION;
        }

        return $version;
    }

    public static function camelize(string $string, bool $capitalizeFirstCharacter = false): string
    {
        /** @var string $str */
        $str = str_replace('_', '', ucwords($string, '_'));

        if (!$capitalizeFirstCharacter) {
            $str = lcfirst($str);
        }

        return $str;
    }

    public static function getOderMerchantIdFromUrl(?string $requestUri = null): string
    {
        $uri = $requestUri ?? (string)($_SERVER['REQUEST_URI'] ?? '');
        if ($uri === '') {
            return '';
        }

        $parsedPath = parse_url($uri, PHP_URL_PATH);
        if (!is_string($parsedPath) || $parsedPath === '') {
            return '';
        }

        $urlPath = rtrim($parsedPath, '/');
        if ($urlPath === '') {
            return '';
        }

        $urlExploded = explode('/', $urlPath);
        $referenceId = rawurldecode((string)array_pop($urlExploded));

        if (preg_match('/^[A-Za-z0-9._-]{1,128}$/', $referenceId) !== 1) {
            return '';
        }

        return $referenceId;
    }

    /**
     * @throws EnvironmentIsBrokenException
     * @throws BadFormatException
     */
    private static function loadCryptoKey(): Key
    {
        $cryptoSalt = $_ENV['CRYPTO_SALT'] ?? null;
        if (!is_string($cryptoSalt) || $cryptoSalt === '') {
            throw new EnkapException('CRYPTO_SALT environment variable is not configured.');
        }

        return Key::loadFromAsciiSafeString($cryptoSalt);
    }
}
