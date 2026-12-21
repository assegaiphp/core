<?php

namespace Assegai\Core\Http\Requests;

//use Assegai\Lib\Authentication\JWT\JWTToken;
use Assegai\Core\App;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Config;
use Assegai\Core\Enumerations\Http\ContentType;
use Assegai\Core\Enumerations\Http\RequestMethod;
use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Exceptions\Http\NotImplementedException;
use Assegai\Core\Http\Requests\Interfaces\RequestInterface;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\AppInterface;
use Assegai\Core\Runtimes\RuntimeContext;
use Assegai\Forms\Enumerations\HttpMethod;
use Assegai\Forms\Exceptions\FormException;
use Assegai\Forms\Exceptions\InvalidFormException;
use Assegai\Forms\Form;
use JsonException;
use stdClass;

/**
 * The **Request** class represents the HTTP request and has properties for
 * the request query string, parameters, HTTP headers, and body
 */
#[Injectable]
class Request implements RequestInterface
{
    /**
     * @var null|Request The request instance.
     */
    protected static ?Request $instance = null;
    /**
     * @var null|stdClass
     */
    protected null|stdClass $body = null;
    /**
     * @var array
     */
    protected array $allHeaders = [];
    /**
     * @var array<string, mixed>
     */
    protected array $serverData = [];
    /**
     * @var array<string, mixed>
     */
    protected array $queryData = [];
    /**
     * @var array<string, mixed>
     */
    protected array $postData = [];
    /**
     * @var array<string, mixed>
     */
    protected array $cookieData = [];
    /**
     * @var array<string, mixed>
     */
    protected array $fileData = [];
    protected ?string $rawBody = null;
    private readonly string $remoteIpFallback;
    /**
     * @var null|AppInterface
     */
    protected ?AppInterface $app = null;
    /**
     * @var RequestMethod The request method.
     */
    protected RequestMethod $requestMethod;
    /**
     * @var null|string The request scheme.
     */
    protected ?string $scheme;
    /**
     * @var null|string The request host name.
     */
    protected ?string $host;
    /**
     * @var string The request path.
     */
    protected string $path;
    /**
     * @var null|RequestQuery
     */
    protected ?RequestQuery $query;
    /**
     * @var string The request URI.
     */
    protected string $uri;
    /**
     * @var array The request parameters.
     */
    protected array $params = [];
    /**
     * @var array The host parameters captured from host-aware routes.
     */
    protected array $hostParams = [];
    /**
     * @var null|object|array The request file.
     */
    protected array|object|null $file = null;
    /**
     * @var Form The request form.
     */
    protected Form $form;
    /**
     * @var ContentType The request content type.
     */
    protected ContentType $contentType;
    /**
     * @var string The request language.
     */
    protected string $lang = 'en';

    /**
     * Constructs a Request object.
     *
     * @throws FormException
     * @throws HttpException
     * @throws InvalidFormException
     */
    private final function __construct(?RuntimeRequestContext $context = null)
    {
        $context ??= RuntimeRequestContext::createFromGlobals();
        $this->serverData = $context->server;
        $this->queryData = $context->query;
        $this->postData = $context->post;
        $this->cookieData = $context->cookies;
        $this->fileData = $context->files;
        $this->rawBody = $context->rawBody;
        $this->remoteIpFallback = $context->remoteIpFallback;

        $hasRequestUri = array_key_exists('REQUEST_URI', $this->serverData)
            && is_scalar($this->serverData['REQUEST_URI']);
        $requestUri = $hasRequestUri
            ? (string)$this->serverData['REQUEST_URI']
            : (string)($this->queryData['path'] ?? '/');
        $this->uri = $requestUri !== '' ? $requestUri : '/';
        $parsedUrl = parse_url($this->uri);

        $scheme = is_array($parsedUrl) && is_string($parsedUrl['scheme'] ?? null)
            ? $parsedUrl['scheme']
            : null;
        $host = is_array($parsedUrl) && is_string($parsedUrl['host'] ?? null)
            ? $parsedUrl['host']
            : null;
        $path = is_array($parsedUrl) && is_string($parsedUrl['path'] ?? null)
            ? $parsedUrl['path']
            : null;

        $this->scheme = $this->resolveScheme($scheme);
        $this->host = $this->resolveHostName($host);
        // REQUEST_URI is encoded; the legacy query fallback was already decoded by PHP.
        $this->path = $hasRequestUri ? self::decodePathFromUri($this->uri) : ($path ?: '/');
        $queryData = $this->queryData;
        unset($queryData['path']);
        $this->query = new RequestQuery((string)($this->serverData['QUERY_STRING'] ?? ''), $queryData);
        $contentType = (string)($this->serverData['CONTENT_TYPE'] ?? '');
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        $this->contentType = ContentType::tryFrom($contentType) ?? match (true) {
            $mediaType === ContentType::JSON->value => ContentType::JSON,
            ContentType::isURLEncodedForm() => ContentType::FORM_URL_ENCODED,
            ContentType::isMultipartForm() => ContentType::FORM_DATA,
            default => ContentType::HTML
        };

        $this->requestMethod = match ((string)($this->serverData['REQUEST_METHOD'] ?? '')) {
            'POST' => RequestMethod::POST,
            'PUT' => RequestMethod::PUT,
            'PATCH' => RequestMethod::PATCH,
            'DELETE' => RequestMethod::DELETE,
            'HEAD' => RequestMethod::HEAD,
            'OPTIONS' => RequestMethod::OPTIONS,
            default => RequestMethod::GET
        };
        $this->path = str_replace('/^\//', '', $this->path);

        // JSON is parsed after the application binds the request's response emitter.
        if ($this->contentType !== ContentType::JSON) {
            $this->body = $this->extractRequestBody();
        }

        foreach ($this->serverData as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $this->allHeaders[$key] = $value;
            }
        }
    }

    /**
     * Resolves the current request host from URL and proxy/server metadata.
     *
     * @param string|null $host
     * @return string
     */
    private function resolveHostName(?string $host = null): string
    {
        $candidates = [
            $this->shouldTrustForwardedHeaders()
                ? ($this->serverData['HTTP_X_FORWARDED_HOST'] ?? null)
                : null,
            $this->serverData['HTTP_HOST'] ?? null,
            $this->serverData['SERVER_NAME'] ?? null,
            $host,
            $this->serverData['REMOTE_HOST'] ?? null,
            'localhost',
        ];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            return $this->normalizeHostName($candidate);
        }

        return 'localhost';
    }

    private function resolveScheme(?string $parsedScheme = null): string
    {
        if ($this->shouldTrustForwardedHeaders()) {
            $forwardedScheme = $this->serverData['HTTP_X_FORWARDED_PROTO'] ?? null;

            if (is_string($forwardedScheme) && trim($forwardedScheme) !== '') {
                $candidate = strtolower(trim(explode(',', $forwardedScheme)[0]));

                if (in_array($candidate, ['http', 'https'], true)) {
                    return $candidate;
                }
            }
        }

        $https = $this->serverData['HTTPS'] ?? null;

        if ($https === true || $https === 1 || (is_string($https) && !in_array(strtolower($https), ['', 'off', '0'], true))) {
            return 'https';
        }

        $requestScheme = strtolower((string)($this->serverData['REQUEST_SCHEME'] ?? ''));

        if (in_array($requestScheme, ['http', 'https'], true)) {
            return $requestScheme;
        }

        return in_array(strtolower((string)$parsedScheme), ['http', 'https'], true)
            ? strtolower((string)$parsedScheme)
            : 'http';
    }

    private function shouldTrustForwardedHeaders(): bool
    {
        $remoteAddress = $this->getConnectionAddress();

        if ($remoteAddress === null) {
            return false;
        }

        $configuredProxies = Config::get('trustedProxies') ?? Config::getEnvironmentValue('TRUSTED_PROXIES');

        if (is_string($configuredProxies)) {
            $configuredProxies = array_map('trim', explode(',', $configuredProxies));
        }

        if (!is_array($configuredProxies)) {
            return false;
        }

        foreach ($configuredProxies as $configuredProxy) {
            if (is_string($configuredProxy) && $this->ipMatchesRange($remoteAddress, trim($configuredProxy))) {
                return true;
            }
        }

        return false;
    }

    private function ipMatchesRange(string $address, string $range): bool
    {
        if ($range === '') {
            return false;
        }

        if (!str_contains($range, '/')) {
            return hash_equals(strtolower($range), strtolower($address));
        }

        [$network, $prefix] = array_pad(explode('/', $range, 2), 2, null);
        $addressBytes = inet_pton($address);
        $networkBytes = is_string($network) ? inet_pton($network) : false;

        if ($addressBytes === false || $networkBytes === false || strlen($addressBytes) !== strlen($networkBytes)) {
            return false;
        }

        if (!is_string($prefix) || filter_var($prefix, FILTER_VALIDATE_INT) === false) {
            return false;
        }

        $prefixLength = (int)$prefix;
        $maximumPrefix = strlen($addressBytes) * 8;

        if ($prefixLength < 0 || $prefixLength > $maximumPrefix) {
            return false;
        }

        $wholeBytes = intdiv($prefixLength, 8);
        $remainingBits = $prefixLength % 8;

        if ($wholeBytes > 0 && substr($addressBytes, 0, $wholeBytes) !== substr($networkBytes, 0, $wholeBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;

        return (ord($addressBytes[$wholeBytes]) & $mask) === (ord($networkBytes[$wholeBytes]) & $mask);
    }

    /**
     * Normalizes host header values into a lowercase hostname without ports.
     *
     * @param string $host
     * @return string
     */
    private function normalizeHostName(string $host): string
    {
        $host = trim(explode(',', $host)[0] ?? '');

        if ($host === '') {
            return 'localhost';
        }

        $parsedHost = parse_url(str_contains($host, '://') ? $host : 'http://' . $host, PHP_URL_HOST);

        if (!is_string($parsedHost) || trim($parsedHost) === '') {
            return 'localhost';
        }

        return strtolower(rtrim($parsedHost, '.'));
    }

    /**
     * Extracts the request body.
     *
     * @return stdClass
     * @throws HttpException
     * @throws InvalidFormException
     * @throws FormException
     */
    private function extractRequestBody(): stdClass
    {
        # Check if content type is form
        if ($this->contentType === ContentType::FORM_DATA || $this->contentType === ContentType::FORM_URL_ENCODED) {
            $this->form = new Form(method: HttpMethod::tryFrom($this->getMethod()->value));
            $hasFile = !empty($this->fileData);

            if ($hasFile) {
                $this->setFile((object)$this->fileData);
            }

            $hasFormSubmission = $this->form->isSubmitted() || $hasFile;

            $body = match (true) {
                $hasFormSubmission => $this->form->getData(),
                default => $this->filterFormData($this->readRawBody()),
            };
        } else {
            $isJson = $this->contentType === ContentType::JSON;
            $body = match ($this->getMethod()) {
                RequestMethod::GET => $this->queryData,
                RequestMethod::POST => !$isJson && $this->postData !== [] ? $this->postData : $this->readRawBody(),
                RequestMethod::PUT,
                RequestMethod::PATCH => $this->readRawBody(),
                RequestMethod::DELETE => !$isJson && $this->queryData !== [] ? $this->queryData : $this->readRawBody(),
                RequestMethod::HEAD,
                RequestMethod::OPTIONS => null,
            };

            if ($isJson && is_string($body)) {
                try {
                    $body = json_decode($body, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new BadRequestException('Invalid JSON request body.');
                }
            }
        }

        $body = (object)$body;
        if (isset($body->path)) {
            unset($body->path);
        }
        return $body;
    }

    /**
     * @return RequestMethod
     */
    public function getMethod(): RequestMethod
    {
        return $this->requestMethod;
    }

    /**
     * Filter form data.
     *
     * @param false|string $data The data to filter.
     * @return array The filtered data.
     * @throws HttpException
     */
    private function filterFormData(false|string $data): array
    {
        if ($data === false) {
            throw new HttpException('Invalid request body.');
        }

        if ($data === '') {
            return [];
        }

        return match ($this->contentType) {
            ContentType::FORM_URL_ENCODED => (function () use ($data) {
                parse_str($data, $formData);
                return is_array($formData) ? $formData : [];
            })(),
            default => [],
        };
    }

    /**
     * Returns the request body payload captured by the active runtime.
     *
     * @return string|false
     */
    private function readRawBody(): string|false
    {
        if (null !== $this->rawBody) {
            return $this->rawBody;
        }

        return file_get_contents('php://input');
    }

    /**
     * Returns the request bound to the active request scope when available.
     *
     * @return Request
     */
    public static function resolveCurrent(): Request
    {
        $request = RuntimeContext::get(self::class);

        if ($request instanceof self) {
            return $request;
        }

        $request = RuntimeContext::get(RequestInterface::class);

        if ($request instanceof self) {
            return $request;
        }

        $injector = Injector::getInstance();
        $request = $injector->get(self::class);

        if ($request instanceof self) {
            return $request;
        }

        $request = $injector->get(RequestInterface::class);

        if ($request instanceof self) {
            return $request;
        }

        return self::getInstance();
    }

    /**
     * @deprecated Use Request::resolveCurrent() instead. Scheduled for removal in Assegai Core 0.13.0.
     */
    public static function current(): Request
    {
        return self::resolveCurrent();
    }

    /**
     * @return Request
     */
    public static function getInstance(): Request
    {
        if (!Request::$instance) {
            Request::$instance = self::createFromGlobals();
        }

        return Request::$instance;
    }

    /**
     * Replaces the current in-flight request instance.
     *
     * @param Request|null $instance
     * @return void
     */
    public static function setInstance(?Request $instance): void
    {
        self::$instance = $instance;
    }

    /**
     * Creates a fresh request object from the current PHP superglobals.
     *
     * @return Request
     */
    public static function createFromGlobals(): Request
    {
        return new Request(RuntimeRequestContext::createFromGlobals());
    }

    /**
     * Creates a fresh request object from a runtime-provided request snapshot.
     *
     * @param RuntimeRequestContext $context
     * @return Request
     */
    public static function createFromRuntimeContext(RuntimeRequestContext $context): Request
    {
        return new Request($context);
    }

    /**
     * @return AppInterface|null The application instance.
     */
    public function getApp(): ?AppInterface
    {
        return $this->app;
    }

    /**
     * @param AppInterface|null $app
     * @return void
     */
    public function setApp(?AppInterface $app): void
    {
        $this->app = $app;
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->toJSON();
    }

    /**
     * @return string
     */
    public function toJSON(): string
    {
        return json_encode($this->toArray());
    }

    /**
     * Returns an array representation of the request.
     *
     * @return array{app: App, body: mixed, cookies: string, fresh: bool, headers: array, host_name: string, method: string, remote_ip: string, path: string, protocol: string, file: object|array}
     */
    public function toArray(): array
    {
        return [
            'app' => $this->app,
            'body' => $this->getBody(),
            'cookies' => $this->getCookies(),
            'fresh' => $this->isFresh(),
            'headers' => $this->getHeaders(),
            'host_name' => $this->getHostName(),
            'method' => $this->getMethod(),
            'remote_ip' => $this->getRemoteIp(),
            'path' => $this->getPath(),
            'protocol' => $this->getProtocol(),
            'file' => $this->getFile()
        ];
    }

    /** Validates a JSON body before routing, including routes that ignore it. */
    public function validateBody(): void
    {
        if ($this->contentType === ContentType::JSON) {
            $this->body ??= $this->extractRequestBody();
        }
    }

    /**
     * Returns the request body.
     *
     * @return stdClass|null The request body.
     */
    public function getBody(): ?stdClass
    {
        $this->validateBody();

        if ($this->contentType !== ContentType::JSON && isset($this->body->scalar) && json_is_valid($this->body->scalar)) {
            $this->body = json_decode($this->body->scalar);
        }
        return $this->body;
    }

    /**
     * Sets the request body.
     *
     * @param stdClass|null $body The request body.
     * @return void
     */
    public function setBody(?stdClass $body): void
    {
        if (!is_null($body)) {
            $this->body = $body;
        }
    }

    /**
     * @param string|null $name
     * @return array|string
     */
    public function getCookies(?string $name = null): array|string
    {
        return $name ? ($this->cookieData[$name] ?? '') : $this->cookieData;
    }

    /**
     * @return bool
     */
    public function isFresh(): bool
    {
        return false;
    }

    /** @deprecated Use isFresh() instead. Scheduled for removal in Assegai Core 0.13.0. */
    public function fresh(): bool
    {
        return $this->isFresh();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getHeaders(): array
    {
        return $this->allHeaders;
    }

    /**
     * @deprecated Use getHeaders() instead. Scheduled for removal in Assegai Core 0.13.0.
     * @return array<array-key, mixed>
     */
    public function allHeaders(): array
    {
        return $this->getHeaders();
    }

    /**
     * @return string
     */
    public function getHostName(): string
    {
        return $this->host ?? $this->resolveHostName();
    }

    /**
     * @return string
     */
    public function getRemoteIp(): string
    {
        return (string)($this->serverData['REMOTE_ADDR'] ?? $this->remoteIpFallback);
    }

    /** Returns the validated transport peer address, or null if the runtime has no valid address. */
    public function getConnectionAddress(): ?string
    {
        $address = $this->serverData['REMOTE_ADDR'] ?? null;

        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null;
    }

    /**
     * @return string
     */
    public function getPath(): string
    {
        return $this->path ?? ($this->serverData['PATH_INFO'] ?? '/');
    }

    /** Decode the URI path exactly once, preserving literal plus signs and the original URI. */
    public static function decodePathFromUri(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if ($path === false || preg_match('/[\x00-\x1f\x7f]/', $uri)) {
            throw new BadRequestException('Invalid request URI.');
        }
        $decoded = rawurldecode(is_string($path) && $path !== '' ? $path : '/');
        if (preg_match('/[\x00-\x1f\x7f]/', $decoded)) {
            throw new BadRequestException('Invalid request path.');
        }
        return $decoded;
    }

    /** @deprecated Use decodePathFromUri() instead. Scheduled for removal in Assegai Core 0.13.0. */
    public static function pathFromUri(string $uri): string
    {
        return self::decodePathFromUri($uri);
    }

    /**
     * @return string
     */
    public function getProtocol(): string
    {
        return $this->scheme ?? ((string)($this->serverData['REQUEST_SCHEME'] ?? 'http'));
    }

    /**
     * @return object|array
     */
    public function getFile(): object|array
    {
        return $this->file ?? [];
    }

    /**
     * @param mixed|null $file
     */
    public function setFile(array|object $file): void
    {
        $this->file = $file;
    }

    /**
     * @return array
     */
    public function __serialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return string
     */
    public function getUri(): string
    {
        return $this->uri;
    }

    /**
     * @return string
     * @deprecated Use getUri() for the original request URI or getPath() for the decoded path. Scheduled for removal in Assegai Core 0.13.0.
     */
    public function path(): string
    {
        return $this->uri !== '' ? $this->uri : '/';
    }

    /**
     * @return int
     */
    public function getLimit(): int
    {
        $limit = $this->query?->get('limit', Config::get('request')['DEFAULT_LIMIT'] ?? 10);

        return match (true) {
            is_int($limit) => $limit,
            is_numeric($limit) => intval($limit),
            default => 100
        };
    }

    /**
     * @return int
     */
    public function getSkip(): int
    {
        $skip = $this->query?->get('skip', Config::get('request')['DEFAULT_SKIP'] ?? 0);

        return match (true) {
            is_int($skip) => $skip,
            is_numeric($skip) => intval($skip),
            default => 0
        };
    }

    public function getLang(): string
    {
        return $this->query?->get('lang', $_SESSION[App::LOCALE_ENV_KEY] ?? env(App::LOCALE_ENV_KEY) ?? App::getLocale());
    }

    /**
     * @return array
     */
    public function getParams(): array
    {
        return $this->params ?? [];
    }

    /**
     * Replaces the current route parameters.
     *
     * @param array $params
     * @return void
     */
    public function setParams(array $params): void
    {
        $this->params = $params;
    }

    /**
     * @return array
     */
    public function getHostParams(): array
    {
        return $this->hostParams ?? [];
    }

    /**
     * Replaces the current host parameters.
     *
     * @param array $params
     * @return void
     */
    public function setHostParams(array $params): void
    {
        $this->hostParams = $params;
    }

    /**
     * Clears the current route parameters.
     *
     * @return void
     */
    public function clearParams(): void
    {
        $this->params = [];
    }

    /**
     * Clears the current host parameters.
     *
     * @return void
     */
    public function clearHostParams(): void
    {
        $this->hostParams = [];
    }

    /**
     * @return RequestQuery
     */
    public function getQuery(): RequestQuery
    {
        if (!$this->query) {
            $this->query = new RequestQuery();
        }

        return $this->query;
    }

    /**
     * Returns the access token provided with the request.
     *
     * @param bool $deconstruct If set to TRUE, then an object will be return on success.
     *
     * @return null|string|stdClass|false Returns the access token provided with the
     * request, null if non was set and false if the supplied token is invalid.
     * @throws NotImplementedException
     */
    public function getAccessToken(bool $deconstruct = false): null|string|stdClass|false
    {
        $accessToken = $this->getHeader('Authorization');

        if (empty($accessToken)) {
            return NULL;
        }

        if (!str_contains($accessToken, 'BEARER')) {
            return NULL;
        }

        $matches = [];
        if (!preg_match('/Bearer (.*)/', $accessToken, $matches)) {
            return false;
        }

        if (count($matches) < 2) {
            return false;
        }

        $tokenString = $matches[1];

        if ($deconstruct) {
            $this->deconstructToken($tokenString);
        }

        return $tokenString;
    }

    /** @deprecated Use getAccessToken() instead. Scheduled for removal in Assegai Core 0.13.0. */
    public function accessToken(bool $deconstruct = false): null|string|stdClass|false
    {
        return $this->getAccessToken($deconstruct);
    }

    /**
     * @param string $name
     * @return string
     */
    public function getHeader(string $name): string
    {
        $normalizedName = strtoupper(str_replace('-', '_', $name));

        if (isset($this->allHeaders["HTTP_$normalizedName"])) {
            return (string)$this->allHeaders["HTTP_$normalizedName"];
        }

        if (isset($this->serverData["HTTP_$normalizedName"])) {
            return (string)$this->serverData["HTTP_$normalizedName"];
        }

        if (isset($this->serverData[$normalizedName])) {
            return (string)$this->serverData[$normalizedName];
        }

        if (function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (isset($headers[$name])) {
                return $headers[$name];
            }
        }

        $key = strtoupper($name);

        if (isset($_SERVER["HTTP_$key"])) {
            return $_SERVER["HTTP_$key"];
        }

        if (isset($_SERVER[$key])) {
            return $_SERVER[$key];
        }

        return '';
    }

    /**
     * Reads a header from a framework request or an implementation of the 0.11 request interface.
     *
     * @internal
     */
    public static function readHeaderFrom(RequestInterface $request, string $name): string
    {
        return $request instanceof self ? $request->getHeader($name) : $request->header($name);
    }

    /** @deprecated Use getHeader() instead. Scheduled for removal in Assegai Core 0.13.0. */
    public function header(string $name): string
    {
        return $this->getHeader($name);
    }

    /**
     * Deconstructs the access token.
     *
     * @param mixed $tokenString The access token to deconstruct.
     * @throws NotImplementedException
     */
    private function deconstructToken(mixed $tokenString): never
    {
        // TODO: Implement deconstructToken() method.
        throw new NotImplementedException('Method not implemented.');
    }

    /**
     * @param string $path
     * @param string $pattern
     * @return void
     */
    public function extractParams(string $path, string $pattern): void
    {
        if (str_starts_with($path, '/')) {
            $path = substr($path, 1);
        }

        $this->params = [];
        $pattern = str_replace('/', '\/', $pattern);
        $params = [];
        if (preg_match("/$pattern/", $path, $matches)) {
            if (count($matches) > 1) {
                $totalMatches = count($matches);
                for ($x = 1; $x < $totalMatches; ++$x) {
                    $params[] = $matches[$x];
                }
            }
        }

        foreach ($params as $key => $param) {
            $this->params[$key] = $param;
        }
    }
}
