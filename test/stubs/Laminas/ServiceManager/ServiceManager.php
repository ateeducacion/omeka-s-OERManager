<?php

namespace Laminas\ServiceManager;

class ServiceManager implements ServiceLocatorInterface
{
    private array $services;

    public function __construct(array $config = [])
    {
        $this->services = $config['services'] ?? [];
    }
    public function get($name)
    {
        if (!array_key_exists($name, $this->services)) {
            throw new \RuntimeException("Unknown service '{$name}'.");
        }
        return $this->services[$name];
    }
    public function has($name)
    {
        return array_key_exists($name, $this->services);
    }
}
