<?php

declare(strict_types=1);

namespace Enkap\OAuth\Model;

use ArrayIterator;
use Countable;
use Enkap\OAuth\Exception\EnkapException;
use Enkap\OAuth\Exception\EnkapModelNotFoundException;
use Enkap\OAuth\Interfaces\ModelInterface;
use IteratorAggregate;

class ModelCollection implements IteratorAggregate, Countable
{
    /** @var ModelInterface[]|string[] $values */
    private array $values = [];

    private function __construct(array $items, ?string $returnType)
    {
        foreach ($items as $value) {
            $this->add($value, $returnType);
        }
    }

    public static function create(array $items, ?string $returnType): ModelCollection
    {
        return new self($items, $returnType);
    }

    public function add(array $item, ?string $returnType = null): void
    {
        if (empty($returnType)) {
            $this->values[] = $item;

            return;
        }

        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $returnType) !== 1) {
            throw new EnkapException(sprintf('Invalid model return type: %s', $returnType));
        }

        $class = __NAMESPACE__ . '\\' . $returnType;
        if (!class_exists($class) || !is_subclass_of($class, ModelInterface::class)) {
            throw new EnkapException(sprintf('Model class %s cannot be instantiated.', $class));
        }

        $model = new $class();
        $model->fromStringArray($item);
        $this->values[] = $model;
    }

    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->values);
    }

    public function first(): ?ModelInterface
    {
        if (empty($this->values)) {
            return null;
        }

        return $this->values[0];
    }

    public function get(int $position)
    {
        if (!array_key_exists($position, $this->values)) {
            return null;
        }

        return $this->values[$position];
    }

    public function firstOrFail(): ModelInterface
    {
        if (empty($this->values)) {
            throw new EnkapModelNotFoundException('Entity at position "0" Not found');
        }

        return $this->values[0];
    }

    public function getOrFail(int $position): ModelInterface
    {
        if (!array_key_exists($position, $this->values)) {
            throw new EnkapModelNotFoundException(sprintf('Entity at position "%d" Not found', $position));
        }

        return $this->values[$position];
    }

    public function isEmpty(): bool
    {
        return empty($this->values);
    }

    public function count(): int
    {
        return count($this->values);
    }

    public function toArray(): array
    {
        return $this->values;
    }
}
