<?php

namespace Omeka\Api;

class Request
{
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const DELETE = 'delete';

    public function __construct(
        private string $operation,
        private string $resource,
        private array $content = [],
        private ?int $id = null
    ) {
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getResource(): string
    {
        return $this->resource;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getContent(): array
    {
        return $this->content;
    }

    public function getValue(string $key, $default = null)
    {
        return $this->content[$key] ?? $default;
    }
}
