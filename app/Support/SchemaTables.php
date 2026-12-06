<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class SchemaTables
{
    public static function has(string $table): bool
    {
        return (bool) Cache::remember(
            self::cacheKey($table),
            now()->addHour(),
            fn () => Schema::hasTable($table)
        );
    }

    public static function forget(string $table): void
    {
        Cache::forget(self::cacheKey($table));
    }

    /**
     * @param  list<string>  $tables
     */
    public static function forgetMany(array $tables): void
    {
        foreach ($tables as $table) {
            self::forget($table);
        }
    }

    private static function cacheKey(string $table): string
    {
        return 'schema-has-table:'.$table;
    }
}
