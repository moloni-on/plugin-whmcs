<?php

declare(strict_types=1);

namespace WHMCS\Database;

use Illuminate\Database\Query\Builder;

/**
 * Stand-in for the WHMCS database manager. See {@see Builder}.
 */
class Capsule
{
    /** @var array<string,array<int,object>> rows returned per table */
    public static array $rows = [];

    /** @var array<int,string> recorded writes, as "table.method" */
    public static array $writes = [];

    public static function table(string $table): Builder
    {
        return new Builder($table);
    }
}
