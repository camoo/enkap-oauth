<?php

declare(strict_types=1);

namespace Enkap\OAuth\Model;

use Enkap\OAuth\Enum\HttpRequestType;
use Enkap\OAuth\Exception\EnkapException;

/**
 * @property string $notification_url
 * @property string $return_url
 */
class CallbackUrl extends BaseModel
{
    private const MODEL_NAME = 'CallbackUrl';

    public function getModelName(): string
    {
        return self::MODEL_NAME;
    }

    /** Get the supported methods. */
    public static function getSupportedMethods(): array
    {
        return [HttpRequestType::PUT_REQUEST->value];
    }

    /**
     * Get the properties of the object.  Indexed by constants
     *  [0] - Mandatory
     *  [1] - Type
     *  [2] - PHP type
     *  [3] - Is an Array
     *  [4] - Save directly.
     */
    public static function getProperties(): array
    {
        return [
            'notificationUrl' => [true, self::PROPERTY_TYPE_STRING, null, false, false],
            'returnUrl' => [true, self::PROPERTY_TYPE_STRING, null, false, false],
        ];
    }

    public function getNotificationUrl(): string
    {
        return $this->modelData['notificationUrl'];
    }

    public function setNotificationUrl(string $value): self
    {
        $this->propertyUpdated('notificationUrl', $value);
        $this->modelData['notificationUrl'] = $value;

        return $this;
    }

    public function getReturnUrl(): string
    {
        return $this->modelData['returnUrl'];
    }

    public function setReturnUrl(string $value): self
    {
        $this->propertyUpdated('returnUrl', $value);
        $this->modelData['returnUrl'] = $value;

        return $this;
    }

    public function getResourceURI(): string
    {
        return '/api/order/setup';
    }

    public function validate(bool $check_children = true): bool
    {
        parent::validate($check_children);

        $isSandbox = $this->client?->getSandbox() === true;
        $this->assertValidCallbackUrl('notificationUrl', (string)$this->modelData['notificationUrl'], $isSandbox);
        $this->assertValidCallbackUrl('returnUrl', (string)$this->modelData['returnUrl'], $isSandbox);

        return true;
    }

    private function assertValidCallbackUrl(string $field, string $url, bool $allowLocalHttp): void
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new EnkapException(sprintf('CallbackUrl::$%s must be a valid URL.', $field));
        }

        $parsed = parse_url($url);
        $scheme = strtolower((string)($parsed['scheme'] ?? ''));
        $host = strtolower((string)($parsed['host'] ?? ''));

        if ($scheme === 'https') {
            return;
        }

        if ($allowLocalHttp && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)) {
            return;
        }

        throw new EnkapException(sprintf('CallbackUrl::$%s must use HTTPS.', $field));
    }
}
