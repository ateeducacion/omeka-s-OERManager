<?php

declare(strict_types=1);

namespace OERManager\Test\Support;

/** Renders a module template on the host, with the few view helpers the statistics use. */
final class TemplateRenderer
{
    /** @param array<string,mixed> $vars */
    public function render(string $template, array $vars): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            include __DIR__ . '/../../view/' . $template . '.phtml';
        } finally {
            $html = ob_get_clean();
        }
        return (string) $html;
    }

    public function partial(string $template, array $vars = []): string
    {
        return (new self())->render($template, $vars);
    }

    public function plugin(string $name): callable
    {
        return [$this, $name];
    }

    public function translate(string $text): string
    {
        return $text;
    }

    public function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }

    public function escapeHtmlAttr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }

    public function pageTitle(string $title): string
    {
        return "<h1>$title</h1>";
    }

    public function assetUrl(string $path, string $module): string
    {
        return "/$module/$path";
    }

    public function url(string $route, array $params = [], array $options = []): string
    {
        $query = http_build_query($options['query'] ?? []);
        return '/' . $route . '/' . implode('/', $params) . ('' === $query ? '' : '?' . $query);
    }

    public function i18n(): object
    {
        return new class {
            public function dateFormat(\DateTimeInterface $date): string
            {
                return $date->format('Y-m-d H:i');
            }
        };
    }

    /** htmlElement(), headLink() and headScript(): their calls leave nothing in the template. */
    public function __call(string $name, array $arguments): self
    {
        return $this;
    }
}
