<?php

declare(strict_types=1);

namespace Illuminate\Database\Query;

use ArrayObject;
use WHMCS\Database\Capsule;

/**
 * Stand-in for the query builder WHMCS ships: reads come from Capsule::$rows,
 * writes are only recorded in Capsule::$writes. Filters are ignored.
 */
class Builder
{
    private const WRITES = ['insertGetId', 'update', 'updateOrInsert', 'delete', 'truncate'];

    private string $table;

    public function __construct(string $table)
    {
        $this->table = $table;
    }

    /**
     * @param array<int,mixed> $arguments
     * @return mixed
     */
    public function __call(string $method, array $arguments)
    {
        if (in_array($method, self::WRITES, true)) {
            Capsule::$writes[] = $this->table . '.' . $method;

            return 1;
        }

        return $this;
    }

    public function first(): ?object
    {
        return Capsule::$rows[$this->table][0] ?? null;
    }

    /**
     * @return mixed
     */
    public function value(string $column)
    {
        return $this->first()->{$column} ?? null;
    }

    public function count(): int
    {
        return count(Capsule::$rows[$this->table] ?? []);
    }

    public function get(): ArrayObject
    {
        return new class (Capsule::$rows[$this->table] ?? []) extends ArrayObject {
            /**
             * @return array<int,object>
             */
            public function all(): array
            {
                return $this->getArrayCopy();
            }
        };
    }
}
