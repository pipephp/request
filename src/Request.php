<?php

declare(strict_types=1);

namespace Pipe;

use JsonException;

/**
 * Read-only view of one HTTP request.
 *
 * Build it from the PHP superglobals with Request::fromGlobals(), or from plain arrays
 * (tests, CLI, workers) with the constructor. It never reads superglobals after construction.
 */
class Request
{
    private static ?Request $instance = null;

    /** @var array<string, string>|null */
    private ?array $headers = null;

    private bool $jsonParsed = false;

    /** decoded JSON body, parsed lazily */
    private mixed $json = null;

    /** @var array<string, mixed>|null form fields of a non-POST body, parsed lazily */
    private ?array $form = null;

    /** @var array<string, UploadedFile|list<UploadedFile>>|null */
    private ?array $files = null;

    /** @var (callable(): string)|string|null */
    private $body;

    /**
     * @param array<string, mixed> $query  like $_GET
     * @param array<string, mixed> $post   like $_POST
     * @param array<string, mixed> $server like $_SERVER
     * @param array<string, mixed> $cookies like $_COOKIE
     * @param array<string, mixed> $files  like $_FILES
     * @param string|callable|null $body   raw body, or a callable returning it (read at most once)
     */
    public function __construct(
        private array $query = [],
        private array $post = [],
        private array $server = [],
        private array $cookies = [],
        private array $rawFiles = [],
        string|callable|null $body = null,
    ) {
        $this->body = $body;
    }

    /** Snapshot of the current PHP request. The body is read from php://input on first use. */
    public static function fromGlobals(): static
    {
        return new static(
            $_GET,
            $_POST,
            $_SERVER,
            $_COOKIE,
            $_FILES,
            static fn (): string => (string) file_get_contents('php://input'),
        );
    }

    /** Shared instance built from the superglobals the first time it is requested. */
    public static function getInstance(): static
    {
        return self::$instance ??= static::fromGlobals();
    }

    /** Upper-cased HTTP method; "GET" when unknown. */
    public function method(): string
    {
        return strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    /** Raw request target as sent by the client, including the query string. */
    public function uri(): string
    {
        return (string) ($this->server['REQUEST_URI'] ?? '/');
    }

    /** Path part of the request target: still percent-encoded, without query string or fragment. */
    public function path(): string
    {
        $uri = $this->uri();
        $path = substr($uri, 0, strcspn($uri, '?#'));

        return $path === '' ? '/' : $path;
    }

    /** Query string parameter, or every query parameter when called without a key. */
    public function get(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->query : ($this->query[$key] ?? $default);
    }

    /** Alias of get(). */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        return $this->get($key, $default);
    }

    /**
     * Form field from the request body ($_POST for POST; parsed from the body for
     * PUT/PATCH/DELETE with application/x-www-form-urlencoded), or every field without a key.
     */
    public function post(?string $key = null, mixed $default = null): mixed
    {
        $fields = $this->formFields();

        return $key === null ? $fields : ($fields[$key] ?? $default);
    }

    /**
     * Body field regardless of encoding: JSON when the Content-Type is JSON, form fields otherwise.
     *
     * @throws JsonException when a JSON body is malformed
     */
    public function input(?string $key = null, mixed $default = null): mixed
    {
        return $this->isJson() ? $this->json($key, $default) : $this->post($key, $default);
    }

    /**
     * Field of the JSON-decoded body, or the whole decoded body without a key.
     * An empty body decodes to []. A scalar JSON body is returned whole (and has no keys).
     *
     * @throws JsonException when the body is not valid JSON
     */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        if (!$this->jsonParsed) {
            $body = $this->body();
            $this->json = trim($body) === '' ? [] : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $this->jsonParsed = true;
        }

        if ($key === null) {
            return $this->json;
        }

        return is_array($this->json) ? ($this->json[$key] ?? $default) : $default;
    }

    /** True when the Content-Type is application/json or a +json type. */
    public function isJson(): bool
    {
        $type = strtolower(trim(explode(';', $this->header('Content-Type', ''))[0]));

        return $type === 'application/json' || str_ends_with($type, '+json');
    }

    /** Raw request body. */
    public function body(): string
    {
        if (is_callable($this->body)) {
            $this->body = ($this->body)();
        }

        return (string) $this->body;
    }

    /** All request headers, with canonical names ("Content-Type"). */
    public function headers(): array
    {
        if ($this->headers !== null) {
            return $this->headers;
        }

        $headers = [];
        foreach ($this->server as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = substr($key, 5);
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $name = $key;
            } else {
                continue;
            }
            $headers[ucwords(strtolower(str_replace('_', '-', $name)), '-')] = (string) $value;
        }

        return $this->headers = $headers;
    }

    /** Header value by case-insensitive name. */
    public function header(string $name, ?string $default = null): ?string
    {
        $wanted = strtolower($name);
        foreach ($this->headers() as $key => $value) {
            if (strtolower($key) === $wanted) {
                return $value;
            }
        }

        return $default;
    }

    /** Cookie value, or every cookie without a key. */
    public function cookie(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->cookies : ($this->cookies[$key] ?? $default);
    }

    /**
     * Uploaded file(s) for a field: an UploadedFile, a list of them for multi-file fields
     * (name="photos[]"), or null when the field is absent.
     *
     * @return UploadedFile|list<UploadedFile>|null
     */
    public function file(string $key): UploadedFile|array|null
    {
        return $this->files()[$key] ?? null;
    }

    /** @return array<string, UploadedFile|list<UploadedFile>> */
    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }

        $files = [];
        foreach ($this->rawFiles as $field => $spec) {
            if (!is_array($spec) || !isset($spec['error'])) {
                continue;
            }
            if (!is_array($spec['error'])) {
                $files[$field] = UploadedFile::fromSpec($spec);
                continue;
            }
            $list = [];
            foreach (array_keys($spec['error']) as $i) {
                if (is_array($spec['error'][$i])) {
                    continue; // deeper nesting (name="a[b][c]") is not supported
                }
                $list[] = UploadedFile::fromSpec([
                    'name' => $spec['name'][$i] ?? '',
                    'type' => $spec['type'][$i] ?? '',
                    'tmp_name' => $spec['tmp_name'][$i] ?? '',
                    'error' => $spec['error'][$i],
                    'size' => $spec['size'][$i] ?? 0,
                ]);
            }
            $files[$field] = $list;
        }

        return $this->files = $files;
    }

    /** True when the request arrived over HTTPS (proxy headers are not trusted). */
    public function secure(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));

        return ($https !== '' && $https !== 'off')
            || strtolower((string) ($this->server['REQUEST_SCHEME'] ?? '')) === 'https'
            || (string) ($this->server['SERVER_PORT'] ?? '') === '443';
    }

    /** Value from the server parameters ($_SERVER). */
    public function server(string $key, mixed $default = null): mixed
    {
        return $this->server[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    private function formFields(): array
    {
        if ($this->method() === 'POST' || $this->post !== []) {
            return $this->post;
        }

        if ($this->form === null) {
            $this->form = [];
            $type = strtolower($this->header('Content-Type', ''));
            if (str_starts_with($type, 'application/x-www-form-urlencoded')) {
                parse_str($this->body(), $this->form);
            }
        }

        return $this->form;
    }
}
