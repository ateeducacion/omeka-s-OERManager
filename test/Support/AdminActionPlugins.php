<?php

declare(strict_types=1);

namespace OERManager\Test\Support;

use Laminas\Http\Response;

/** The controller plugins of a plain admin page: a form that posts, a message and a redirect. */
trait AdminActionPlugins
{
    /** @var array<string,mixed> */
    private array $post = [];
    /** @var array<string,mixed> */
    private array $query = [];
    /** @var array<string,mixed> */
    private array $files = [];
    private bool $isPost = true;
    /** @var list<string> */
    private array $errors = [];
    /** @var array<mixed>|null what redirect()->toRoute() received */
    private ?array $redirected = null;
    private Response $response;

    private function setUpPlugins(object $controller): void
    {
        $this->response = new Response();
        $read = fn (string $from, $key, $default): mixed => $this->{$from}[$key] ?? $default;
        $controller->plugins = [
            'response' => $this->response,
            'request' => new class (fn (): bool => $this->isPost) {
                public function __construct(private \Closure $isPost)
                {
                }
                public function isPost(): bool
                {
                    return ($this->isPost)();
                }
            },
            'params' => new class ($read) {
                public function __construct(private \Closure $read)
                {
                }
                public function fromPost($key, $default = null): mixed
                {
                    return ($this->read)('post', $key, $default);
                }
                public function fromQuery($key, $default = null): mixed
                {
                    return ($this->read)('query', $key, $default);
                }
                public function fromFiles($key, $default = null): mixed
                {
                    return ($this->read)('files', $key, $default);
                }
            },
            'messenger' => new class (function (string $message): void {
                $this->errors[] = $message;
            }) {
                public function __construct(private \Closure $error)
                {
                }
                public function addError($message): void
                {
                    ($this->error)((string) $message);
                }
            },
            'redirect' => new class (function (array $to): string {
                $this->redirected = $to;
                return 'redirected';
            }) {
                public function __construct(private \Closure $go)
                {
                }
                public function toRoute(...$to): string
                {
                    return ($this->go)($to);
                }
            },
        ];
    }
}
