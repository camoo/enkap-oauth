<?php

declare(strict_types=1);

namespace Enkap\OAuth\Services;

use Enkap\OAuth\Exception\EnkapException;
use Enkap\OAuth\Http\Client;
use Enkap\OAuth\Http\ClientFactory;
use Enkap\OAuth\Interfaces\ModelInterface;

abstract class BaseService
{
    protected Client $client;

    protected OAuthService $authService;

    public function __construct(
        string $consumerKey,
        string $consumerSecret,
        bool $sandbox = false,
        bool $clientDebug = false
    ) {
        $this->authService = new OAuthService($consumerKey, $consumerSecret, $sandbox, $clientDebug);
        $this->client = ClientFactory::create($this->authService);
        $this->client->setSandbox($sandbox);
        $this->client->setDebug($clientDebug);
    }

    public function loadModel(string $modelName): ModelInterface
    {
        if (!class_exists($modelName) || !is_subclass_of($modelName, ModelInterface::class)) {
            throw new EnkapException(sprintf('Model %s cannot be loaded', $modelName));
        }

        return new $modelName($this->client);
    }
}
