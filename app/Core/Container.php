<?php

declare(strict_types=1);

namespace App\Core;

use ReflectionClass;
use ReflectionNamedType;

/**
 * Minimal dependency container with constructor autowiring.
 *
 * Every class is a shared instance (one per process/request). Classes whose constructor
 * needs scalars or interfaces must be registered explicitly with set() or instance().
 */
final class Container
{
    /** @var array<string, callable(Container): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, true> */
    private array $resolving = [];

    /**
     * Register a factory for an id (usually a class or interface name).
     *
     * @param callable(Container): object $factory
     */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    /**
     * Register an already-built instance.
     */
    public function instance(string $id, object $object): void
    {
        $this->instances[$id] = $object;
    }

    /**
     * Whether an id is registered or already resolved.
     */
    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->factories[$id]);
    }

    /**
     * Resolve an id to its shared instance, autowiring constructor dependencies by type.
     *
     * @template T of object
     * @param class-string<T>|string $id
     * @return T
     */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }
        if (isset($this->resolving[$id])) {
            throw new \LogicException("Circular dependency while resolving {$id}.");
        }

        $this->resolving[$id] = true;
        try {
            $object = isset($this->factories[$id]) ? ($this->factories[$id])($this) : $this->build($id);
        } finally {
            unset($this->resolving[$id]);
        }

        return $this->instances[$id] = $object;
    }

    /**
     * Instantiate a concrete class by resolving each typed constructor parameter from the container.
     */
    private function build(string $class): object
    {
        if (!class_exists($class)) {
            throw new \LogicException("Cannot resolve {$class}: class not found and no factory registered.");
        }
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new \LogicException("Cannot resolve {$class}: not instantiable; register a factory.");
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return new $class();
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $arguments[] = $this->get($type->getName());
                continue;
            }
            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
                continue;
            }
            throw new \LogicException(
                "Cannot autowire parameter \${$parameter->getName()} of {$class}; register a factory."
            );
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
