<?php

namespace Laminas\View\Renderer;

class PhpRenderer
{
    public array $plugins = [];
    /** View variables, read as properties like the real renderer does. */
    public array $vars = [];
    public function __get($name)
    {
        return $this->vars[$name] ?? null;
    }
    public function plugin($name)
    {
        return $this->plugins[$name] ?? fn ($value) => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
    public function escapeHtml($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
    public function translate($value)
    {
        return $value;
    }
    public array $stylesheets = [];
    public array $partials = [];
    public function partial($name, $args = [])
    {
        $this->partials[] = [$name, $args];
        return $name . (isset($args['badge']) ? '[' . $args['badge'] . ']' : '');
    }
    public function headLink()
    {
        $view = $this;
        return new class ($view) {
            public function __construct(private $view)
            {
            }
            public function appendStylesheet($href)
            {
                $this->view->stylesheets[] = $href;
                return $this;
            }
        };
    }
    public array $scripts = [];
    public array $scriptTypes = [];
    public function headScript()
    {
        $view = $this;
        return new class ($view) {
            public function __construct(private $view)
            {
            }
            public function appendFile($src, $type = 'text/javascript')
            {
                $this->view->scripts[] = $src;
                $this->view->scriptTypes[] = $type;
                return $this;
            }
        };
    }
    public function assetUrl($file, $module = null)
    {
        return $module . '/' . $file;
    }
    public function url($route, $params = [])
    {
        return $route . '/' . ($params['action'] ?? '');
    }
}
