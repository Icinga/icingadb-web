<?php

// SPDX-FileCopyrightText: 2021 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Icingadb\Command\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Icinga\Application\Hook\AuditHook;
use Icinga\Application\Logger;
use Icinga\Exception\Json\JsonDecodeException;
use Icinga\Module\Icingadb\Command\IcingaApiCommand;
use Icinga\Module\Icingadb\Command\IcingaCommand;
use Icinga\Module\Icingadb\Command\Renderer\IcingaApiCommandRenderer;
use Icinga\Util\Json;

/**
 * Command transport over Icinga 2's REST API
 */
class ApiCommandTransport implements CommandTransportInterface
{
    /** @var int Default timeout in seconds when sending a command */
    protected const SEND_TIMEOUT = 15;

    /** @var float Seconds to wait between connection attempts while the API is unavailable */
    protected const RECONNECT_INTERVAL = 1.0;

    /** @var int[] cURL error codes which guarantee that no request has reached the API */
    protected const RECONNECTABLE_CURL_ERRORS = [
        7,  // CURLE_COULDNT_CONNECT (e.g. connection refused while Icinga 2 reloads)
        35  // CURLE_SSL_CONNECT_ERROR (e.g. TLS handshake aborted while Icinga 2 reloads)
    ];

    /**
     * Transport identifier
     */
    public const TRANSPORT = 'api';

    /**
     * API host
     *
     * @var string
     */
    protected $host;

    /**
     * API password
     *
     * @var string
     */
    protected $password;

    /**
     * API port
     *
     * @var int
     */
    protected $port = 5665;

    /**
     * Command renderer
     *
     * @var IcingaApiCommandRenderer
     */
    protected $renderer;

    /**
     * API username
     *
     * @var string
     */
    protected $username;

    /**
     * Timeout in seconds when sending a command
     *
     * @var int
     */
    protected $timeout = self::SEND_TIMEOUT;

    /**
     * Whether to reconnect while the API refuses connections (e.g. while Icinga 2 reloads)
     *
     * Reconnects are attempted until the timeout expires.
     *
     * @var bool
     */
    protected $reconnect = false;

    /**
     * Create a new API command transport
     */
    public function __construct()
    {
        $this->renderer = new IcingaApiCommandRenderer();
    }

    /**
     * Set the name of the Icinga application object
     *
     * @param   string  $app
     *
     * @return  $this
     */
    public function setApp(string $app): self
    {
        $this->renderer->setApp($app);

        return $this;
    }

    /**
     * Get the API host
     *
     * @return string
     */
    public function getHost(): string
    {
        if ($this->host === null) {
            throw new \LogicException(
                'You are accessing an unset property. Please make sure to set it beforehand.'
            );
        }

        return $this->host;
    }

    /**
     * Set the API host
     *
     * @param   string  $host
     *
     * @return  $this
     */
    public function setHost(string $host): self
    {
        $this->host = $host;

        return $this;
    }

    /**
     * Get the API password
     *
     * @return string
     */
    public function getPassword(): string
    {
        if ($this->password === null) {
            throw new \LogicException(
                'You are accessing an unset property. Please make sure to set it beforehand.'
            );
        }

        return $this->password;
    }

    /**
     * Set the API password
     *
     * @param   string  $password
     *
     * @return  $this
     */
    public function setPassword(string $password): self
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Get the API port
     *
     * @return int
     */
    public function getPort(): int
    {
        return $this->port;
    }

    /**
     * Set the API port
     *
     * @param   int $port
     *
     * @return  $this
     */
    public function setPort(int $port): self
    {
        $this->port = $port;

        return $this;
    }

    /**
     * Get the API username
     *
     * @return string
     */
    public function getUsername(): string
    {
        if ($this->username === null) {
            throw new \LogicException(
                'You are accessing an unset property. Please make sure to set it beforehand.'
            );
        }

        return $this->username;
    }

    /**
     * Set the API username
     *
     * @param   string  $username
     *
     * @return  $this
     */
    public function setUsername(string $username): self
    {
        $this->username = $username;

        return $this;
    }

    /**
     * Get the timeout in seconds
     *
     * @return int
     */
    public function getTimeout(): int
    {
        return $this->timeout;
    }

    /**
     * Set the timeout in seconds
     *
     * @param int|string|null $timeout Null or an empty string resets the timeout to the default
     *
     * @return $this
     */
    public function setTimeout(int|string|null $timeout): self
    {
        if ($timeout === null || $timeout === '') {
            $this->timeout = static::SEND_TIMEOUT;

            return $this;
        }

        if (! is_int($timeout) && ! ctype_digit(trim($timeout))) {
            throw new \InvalidArgumentException(sprintf('Invalid timeout "%s", expected an integer', $timeout));
        }

        $timeout = (int) $timeout;
        if ($timeout < 1) {
            throw new \InvalidArgumentException(sprintf('Invalid timeout "%d", expected at least 1', $timeout));
        }

        $this->timeout = $timeout;

        return $this;
    }

    /**
     * Get whether to reconnect while the API refuses connections
     *
     * @return bool
     */
    public function getReconnect(): bool
    {
        return $this->reconnect;
    }

    /**
     * Set whether to reconnect while the API refuses connections (e.g. while Icinga 2 reloads)
     *
     * Reconnects are attempted until the timeout expires.
     *
     * @param bool|int|string|null $reconnect Accepts boolean-like ini values, e.g. 1, 0, "y", "n", "true", "false"
     *
     * @return $this
     */
    public function setReconnect(bool|int|string|null $reconnect): self
    {
        if (is_string($reconnect)) {
            $value = strtolower(trim($reconnect));
            $reconnect = $value === 'y' || filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        $this->reconnect = (bool) $reconnect;

        return $this;
    }

    /**
     * Get whether the given exception guarantees that no request has reached the API
     *
     * @param GuzzleException $e
     *
     * @return bool
     */
    protected function isReconnectable(GuzzleException $e): bool
    {
        if (! $e instanceof ConnectException) {
            return false;
        }

        $errno = $e->getHandlerContext()['errno'] ?? null;
        if ($errno === null && preg_match('/^cURL error (\d+):/', ltrim($e->getMessage()), $matches)) {
            $errno = (int) $matches[1];
        }

        return in_array($errno, static::RECONNECTABLE_CURL_ERRORS, true);
    }

    /**
     * Perform a POST request against the API
     *
     * If reconnects are enabled, connection attempts are repeated until the API is available,
     * for at most the timeout in total.
     *
     * @param string $uri
     * @param array $options
     *
     * @return ResponseInterface
     *
     * @throws GuzzleException
     */
    protected function post(string $uri, array $options): ResponseInterface
    {
        $timeout = $this->getTimeout();
        if (! $this->getReconnect()) {
            return (new Client(['timeout' => $timeout]))->post($uri, $options);
        }

        $deadline = microtime(true) + $timeout;
        $attempt = 0;
        while (true) {
            $remaining = $deadline - microtime(true);
            $attempt++;

            try {
                return (new Client(['timeout' => max($remaining, 0.001)]))->post($uri, $options);
            } catch (GuzzleException $e) {
                $remaining = $deadline - microtime(true);
                if (! $this->isReconnectable($e) || $remaining <= static::RECONNECT_INTERVAL) {
                    throw $e;
                }

                Logger::debug(
                    'Icinga 2 API "%s:%u" is unavailable (attempt %d), retrying in %.1f seconds: %s',
                    $this->getHost(),
                    $this->getPort(),
                    $attempt,
                    static::RECONNECT_INTERVAL,
                    $e->getMessage()
                );

                usleep((int) (static::RECONNECT_INTERVAL * 1000000));
            }
        }
    }

    /**
     * Get URI for endpoint
     *
     * @param   string  $endpoint
     *
     * @return  string
     */
    protected function getUriFor(string $endpoint): string
    {
        return sprintf('https://%s:%u/v1/%s', $this->getHost(), $this->getPort(), $endpoint);
    }

    /**
     * Send the given command to the icinga2's REST API
     *
     * @param IcingaApiCommand $command
     *
     * @return mixed
     */
    protected function sendCommand(IcingaApiCommand $command)
    {
        Logger::debug(
            'Sending Icinga command "%s" to the API "%s:%u"',
            $command->getEndpoint(),
            $this->getHost(),
            $this->getPort()
        );

        $data = $command->getData();
        $payload = Json::encode($data);
        AuditHook::logActivity(
            'monitoring/command',
            "Issued command {$command->getEndpoint()} with the following payload: $payload",
            $data
        );

        $headers = ['Accept' => 'application/json'];
        if ($command->getMethod() !== 'POST') {
            $headers['X-HTTP-Method-Override'] = $command->getMethod();
        }

        try {
            $response = $this->post($this->getUriFor($command->getEndpoint()), [
                'auth'          => [$this->getUsername(), $this->getPassword()],
                'headers'       => $headers,
                'json'          => $command->getData(),
                'http_errors'   => false,
                'verify'        => false
            ]);
        } catch (GuzzleException $e) {
            if (str_starts_with(ltrim($e->getMessage()), 'cURL error 28:')) {
                throw new ApiCommandException(t(
                    'No response from the Icinga 2 API received after %d seconds.'
                    . ' Please make sure the action has not been performed, before retrying'
                ), $this->getTimeout(), $e);
            }

            throw (new CommandTransportException(
                'Can\'t connect to the Icinga 2 API: %u %s',
                $e->getCode(),
                $e->getMessage()
            ))->setCommand($command);
        }

        try {
            $responseData = Json::decode((string) $response->getBody(), true);
        } catch (JsonDecodeException $e) {
            throw new CommandTransportException(
                'Got invalid JSON response from the Icinga 2 API: %s',
                $e->getMessage()
            );
        }

        if (! isset($responseData['results']) || empty($responseData['results'])) {
            if (isset($responseData['error'])) {
                throw new ApiCommandException(
                    'Can\'t send external Icinga command: %u %s',
                    $responseData['error'],
                    $responseData['status']
                );
            }

            return;
        }

        $errorResult = $responseData['results'][0];
        if (isset($errorResult['code']) && ($errorResult['code'] < 200 || $errorResult['code'] >= 300)) {
            throw new ApiCommandException(
                'Can\'t send external Icinga command: %u %s',
                $errorResult['code'],
                $errorResult['status']
            );
        }

        return $responseData['results'];
    }

    /**
     * Send the Icinga command over the Icinga 2 API
     *
     * @param IcingaCommand|IcingaApiCommand $command
     * @param ?int $now
     *
     * @throws CommandTransportException
     *
     * @return mixed
     */
    public function send(IcingaCommand|IcingaApiCommand $command, ?int $now = null)
    {
        if ($command instanceof IcingaCommand) {
            $command = $this->renderer->render($command);
        }

        return $this->sendCommand($command);
    }

    /**
     * Try to connect to the API
     *
     * @return void
     *
     * @throws  CommandTransportException In case the connection was not successful
     */
    public function probe()
    {
        try {
            $response = (new Client(['timeout' => $this->getTimeout()]))
                ->get($this->getUriFor(''), [
                    'auth'          => [$this->getUsername(), $this->getPassword()],
                    'headers'       => ['Accept' => 'application/json'],
                    'http_errors'   => false,
                    'verify'        => false
                ]);
        } catch (GuzzleException $e) {
            throw new CommandTransportException(
                'Can\'t connect to the Icinga 2 API: %u %s',
                $e->getCode(),
                $e->getMessage()
            );
        }

        try {
            $responseData = Json::decode((string) $response->getBody(), true);
        } catch (JsonDecodeException $e) {
            throw new CommandTransportException(
                'Got invalid JSON response from the Icinga 2 API: %s',
                $e->getMessage()
            );
        }

        if (! isset($responseData['results']) || empty($responseData['results'])) {
            throw new CommandTransportException(
                'Got invalid response from the Icinga 2 API: %s',
                JSON::encode($responseData)
            );
        }

        $result = array_pop($responseData['results']);
        if (! isset($result['user']) || $result['user'] !== $this->getUsername()) {
            throw new CommandTransportException(
                'Got invalid response from the Icinga 2 API: %s',
                JSON::encode($responseData)
            );
        }
    }
}
