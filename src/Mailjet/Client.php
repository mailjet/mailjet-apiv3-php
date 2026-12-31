<?php

declare(strict_types=1);

/*
 * Copyright (C) 2013 Mailgun
 *
 * This software may be modified and distributed under the terms
 * of the MIT license. See the LICENSE file for details.
 */

namespace Mailjet;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Mailjet\Model\DtoInterface;
use Mailjet\Normalizer\NormalizerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

class Client
{
    public const WRAPPER_VERSION = Config::WRAPPER_VERSION;

    private string $apikey = '';
    private ?string $apisecret = null;
    private ?string $apitoken = null;
    private string $version = Config::MAIN_VERSION;
    private string $url = Config::MAIN_URL;
    private bool $secure = Config::SECURED;
    private bool $call = true;
    private array $settings = [];
    private bool $changed = false;
    private ClientInterface $httpClient;
    private RequestFactoryInterface $requestFactory;
    private StreamFactoryInterface $streamFactory;
    /**
     * @var string[]
     */
    private array $smsResources = [
        'send',
        'sms',
        'sms-send',
    ];
    /**
     * @var string[]
     */
    private array $dataAction = [
        'csverror/text:csv',
        'csvdata/text:plain',
        'JSONError/application:json/LAST',
    ];

    /**
     * Client constructor.
     *
     * @param string                       $key            Mailjet API Key
     * @param string|null                  $secret         Mailjet API Secret
     * @param bool                         $call           performs the call or not
     * @param array                        $settings
     * @param ClientInterface|null         $httpClient     PSR-18 HTTP client (auto-discovered if null)
     * @param RequestFactoryInterface|null $requestFactory PSR-17 request factory (auto-discovered if null)
     * @param StreamFactoryInterface|null  $streamFactory  PSR-17 stream factory (auto-discovered if null)
     */
    public function __construct(
        string $key,
        ?string $secret = null,
        bool $call = true,
        array $settings = [],
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null
    ) {
        $this->httpClient = $httpClient ?? Psr18ClientDiscovery::find();
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();

        $this->setAuthentication($key, $secret, $call, $settings);
    }

    /**
     * Trigger a POST request.
     *
     * @param array $resource Mailjet Resource/Action pair
     * @param array $args Request arguments
     * @param array $options
     * @param string $contentType
     * @return Response
     */
    public function post(array $resource, array $args = [], array $options = [], string $contentType = 'application/json'): Response
    {
        if (!empty($options)) {
            $this->setOptions($options, $resource);
        }

        $result = $this->_call('POST', $resource[0], $resource[1], $args, $contentType);

        if (!empty($this->changed)) {
            $this->setSettings();
        }

        return $result;
    }

    /**
     * Trigger a GET request.
     *
     * @param array $resource Mailjet Resource/Action pair
     * @param array $args Request arguments
     * @param array $options
     * @param string $contentType
     * @return Response
     */
    public function get(array $resource, array $args = [], array $options = [], string $contentType = 'application/json'): Response
    {
        if (!empty($options)) {
            $this->setOptions($options, $resource);
        }

        $result = $this->_call('GET', $resource[0], $resource[1], $args, $contentType);

        if (isset($resource['normalizer']) && class_exists($resource['normalizer'])) {
            /**
             * @var $normalizer NormalizerInterface
             */
            $normalizer = $resource['normalizer'];
            if ($normalizer::shouldBeNormalized($args)) {
                $result = $normalizer::normalizeResponse($result);
            }
        }

        if (!empty($this->changed)) {
            $this->setSettings();
        }

        if (isset($resource['model']) && class_exists($resource['model'])) {
            /**
             * @var $model DtoInterface
             */
            $model = $resource['model'];
            $data = array_map(function ($item) use ($model) {
                return $model::fromArray($item);
            }, $result->getData());
            $result->setData($data);
        }

        return $result;
    }

    /**
     * Trigger a PUT request.
     *
     * @param array $resource Mailjet Resource/Action pair
     * @param array $args Request arguments
     * @param array $options
     * @param string $contentType
     * @return Response
     */
    public function put(array $resource, array $args = [], array $options = [], string $contentType = 'application/json'): Response
    {
        if (!empty($options)) {
            $this->setOptions($options, $resource);
        }

        $result = $this->_call('PUT', $resource[0], $resource[1], $args, $contentType);

        if (!empty($this->changed)) {
            $this->setSettings();
        }

        return $result;
    }

    /**
     * Trigger a DELETE request.
     *
     * @param array $resource Mailjet Resource/Action pair
     * @param array $args Request arguments
     * @param array $options
     * @param string $contentType
     * @return Response
     */
    public function delete(array $resource, array $args = [], array $options = [], string $contentType = 'application/json'): Response
    {
        if (!empty($options)) {
            $this->setOptions($options, $resource);
        }

        $result = $this->_call('DELETE', $resource[0], $resource[1], $args, $contentType);

        if (!empty($this->changed)) {
            $this->setSettings();
        }

        return $result;
    }

    /**
     * Kept for backward compatibility only. The Mailjet API is HTTPS-only, so
     * every request is sent over HTTPS whatever is passed here.
     *
     * @deprecated since 2.1.0. Plain HTTP is no longer supported; passing false
     *             is ignored and triggers an E_USER_DEPRECATED notice.
     *
     * @param  bool|mixed $bIsSecured true to use HTTPS (the only supported value)
     * @return bool true when HTTPS is (still) in use, false otherwise
     */
    public function setSecureProtocol($bIsSecured = null): bool
    {
        if (true === $bIsSecured) {
            return true;
        }

        if (false === $bIsSecured) {
            self::warnInsecureIgnored('Client::setSecureProtocol(false)');
        }

        return false;
    }

    /**
     * Set auth.
     *
     * @param string      $key
     * @param string|null $secret
     * @param bool        $call
     * @param array       $settings
     */
    public function setAuthentication(string $key, ?string $secret, bool $call, array $settings = []): void
    {
        $isBasicAuth = $this->isBasicAuthentication($key, $secret);

        if ($isBasicAuth) {
            $this->apikey = $key;
            $this->apisecret = $secret;
        } else {
            $this->apitoken = $key;
            $this->version = Config::SMS_VERSION;
            $this->apikey = '';
            $this->apisecret = '';
        }

        $this->initSettings($call, $settings);
        $this->setSettings();
    }

    // phpcs:disable
    /**
     * Build and execute a mailjet API call.
     *
     * @param string $method Http method
     * @param string $resource mailjet resource
     * @param string $action mailjet resource action
     * @param array $args Request arguments
     * @param string $contentType Request Content-type
     * @return Response server response
     */
    private function _call(string $method, string $resource, string $action, array $args, string $contentType = 'application/json'): Response
    {
        $args = array_merge([
            'id' => '',
            'actionid' => '',
            'filters' => [],
            'body' => null,
            'json' => null,
        ], array_change_key_case($args));

        if ('GET' !== $method && null === $args['body'] && null === $args['json']) {
            $args['body'] = "{}";
        }

        $url = $this->buildURL($resource, $action, (string)$args['id'], (string)$args['actionid']);

        if ('csvdata/text:plain' === $action) {
            $contentType = 'text/plain';
        } elseif ('csverror/text:csv' === $action) {
            $contentType = 'text/csv';
        }

        $isBasicAuth = $this->isBasicAuthentication($this->apikey, $this->apisecret);
        $auth = $isBasicAuth ? [$this->apikey, $this->apisecret] : [$this->apitoken];

        $request = new Request(
            $auth,
            $method,
            $url,
            $args['filters'],
            $args['body'] ?? $args['json'],
            $contentType,
            $this->httpClient,
            $this->requestFactory,
            $this->streamFactory
        );

        return $request->call($this->call);
    }

    // phpcs:enable

    /**
     * Build the base API url depending on whether user needs a secure connection
     * or not.
     *
     * @return string the API url;
     */
    private function getApiUrl(): string
    {
        return sprintf('https://%s/%s/', self::normalizeHost($this->url), $this->version);
    }

    /**
     * Validate the configured API host and drop an explicit https:// prefix.
     * Any other scheme (http://, ftp://, ...) is rejected: the SDK only talks
     * to the Mailjet API over HTTPS.
     *
     * @param string $url host, optionally prefixed with https://
     *
     * @throws \InvalidArgumentException when the host carries a non-HTTPS scheme or is empty
     *
     * @return string host (and optional port/path) without scheme or trailing slash
     */
    private static function normalizeHost(string $url): string
    {
        $host = trim($url);

        if (1 === preg_match('#^([a-z][a-z0-9+.\-]*):(//)?#i', $host, $m)) {
            if ('https' !== strtolower($m[1]) || '' === ($m[2] ?? '')) {
                throw new \InvalidArgumentException(sprintf('Insecure or unsupported API URL scheme "%s": the Mailjet API only accepts HTTPS.', $m[1]));
            }

            $host = substr($host, \strlen($m[0]));
        }

        $host = rtrim($host, '/');

        if ('' === $host) {
            throw new \InvalidArgumentException('The Mailjet API URL must not be empty.');
        }

        return $host;
    }

    /**
     * Notify callers that a request for plain HTTP was ignored.
     *
     * @param string $source what asked for HTTP
     */
    private static function warnInsecureIgnored(string $source): void
    {
        @trigger_error(
            sprintf('%s is deprecated and ignored since mailjet-apiv3-php 2.1.0: the Mailjet API is HTTPS-only.', $source),
            \E_USER_DEPRECATED
        );
    }

    /**
     * Checks that both parameters are strings, which means
     * that basic authentication will be required.
     *
     * @param string|null $key
     * @param string|null $secret
     * @return bool flag
     */
    private function isBasicAuthentication(?string $key, ?string $secret): bool
    {
        return !empty($key) && !empty($secret);
    }

    /**
     * Build the final call url without query strings.
     *
     * @param  string $resource Mailjet resource
     * @param  string $action   Mailjet resource action
     * @param  string $id       mailjet resource id
     * @param  string $actionid mailjet resource actionid
     * @return string final call url
     */
    private function buildURL(string $resource, string $action, string $id, string $actionid): string
    {
        $path = 'REST';

        if (\in_array($resource, $this->smsResources, true)) {
            $path = '';
        } elseif (\in_array($action, $this->dataAction, true)) {
            $path = 'DATA';
        } elseif ('v4' === $this->version) {
            $path = '';
        }

        $arrayFilter = [
            $path,
            $resource,
            $this->encodePathSegment($id),
            $action,
            $this->encodePathSegment($actionid),
        ];

        return $this->getApiUrl() . implode('/', array_filter($arrayFilter));
    }

    /**
     * Percent-encode a user-supplied value so it stays a single URL path segment.
     * Prevents path traversal ("../"), extra segments ("/"), and query/fragment
     * injection ("?", "#"). "@" and ":" are valid in a path segment (RFC 3986)
     * and are kept as-is so ids like contact emails stay readable.
     *
     * @param string $segment raw id / actionid value
     *
     * @return string encoded path segment
     */
    private function encodePathSegment(string $segment): string
    {
        if ('' === $segment) {
            return '';
        }

        if ('.' === $segment || '..' === $segment) {
            return str_replace('.', '%2E', $segment);
        }

        return strtr(rawurlencode($segment), ['%40' => '@', '%3A' => ':']);
    }

    /**
     * Temporary set the variables generating the url.
     *
     * @param array $options  contain temporary modifications for the client
     * @param array $resource may contain the version linked to the resource
     */
    private function setOptions(array $options, array $resource): void
    {
        if (isset($options['version'])) {
            $this->version = $options['version'];
        } elseif (isset($resource[2])) {
            $this->version = $resource[2];
        }

        $this->url = (string)($options['url'] ?? Config::MAIN_URL);
        if (false === ($options['secured'] ?? null)) {
            self::warnInsecureIgnored('The "secured" => false option');
        }
        $this->secure = true;
        $this->call = $options['call'] ?? true;
        $this->changed = true;
    }

    /**
     * set back the variables generating the url.
     */
    private function setSettings(): void
    {
        if (!empty($this->settings['url']) && \is_string($this->settings['url'])) {
            $this->url = $this->settings['url'];
        }

        if (!empty($this->settings['version']) && \is_string($this->settings['version'])) {
            $this->version = $this->settings['version'];
        }

        if (isset($this->settings['call']) && \is_bool($this->settings['call'])) {
            $this->call = $this->settings['call'];
        }

        $this->secure = true;

        $this->changed = false;
    }

    /**
     * Set a backup if the variables generating the url are changed during a call.
     *
     * @param bool  $call
     * @param array $settings
     */
    private function initSettings(bool $call, array $settings = []): void
    {
        $this->settings['url'] = $settings['url'] ?? $this->url;
        $this->settings['version'] = $settings['version'] ?? $this->version;
        $this->settings['call'] = $call;
        if (false === ($settings['secured'] ?? null)) {
            self::warnInsecureIgnored('The "secured" => false setting');
        }
        $this->settings['secured'] = true;

        $this->changed = false;
    }
}
