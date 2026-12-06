<?php

namespace App\Support;

/**
 * Text search that behaves the same on SQLite, MySQL and PostgreSQL:
 * case-insensitive (LIKE is case-sensitive on PostgreSQL), and the user's
 * % and _ are matched literally. "!" is the escape character because a
 * backslash is written differently in each database's string literals.
 */
final class Search
{
    /** Adds a grouped (col1 LIKE term OR col2 LIKE term ...) condition. */
    public static function apply(mixed $query, array $columns, string $term): mixed
    {
        $term = trim($term);
        if ($term === '') {
            return $query;
        }

        $pattern = self::pattern($term);

        return $query->where(function ($q) use ($columns, $pattern) {
            foreach ($columns as $column) {
                $q->orWhereRaw('LOWER('.$q->getGrammar()->wrap($column).") LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }

    /** "%term%" lower-cased, with LIKE wildcards escaped by "!". */
    public static function pattern(string $term, bool $prefixOnly = false): string
    {
        $escaped = strtr(mb_strtolower(trim($term)), ['!' => '!!', '%' => '!%', '_' => '!_']);

        return ($prefixOnly ? '' : '%').$escaped.'%';
    }
}
