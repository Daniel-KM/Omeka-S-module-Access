<?php declare(strict_types=1);

namespace Access\Stdlib;

/**
 * Read the embargo dates from a property value.
 *
 * An interval "start/end" (ISO 8601) gives both dates; an open side is empty or
 * "..". A single date is the end when the same property stores the start and
 * the end, else it is the date of its property.
 */
class EmbargoValue
{
    public static function start(string $value, bool $isSingleProperty): ?string
    {
        $pos = strpos($value, '/');
        if ($pos === false) {
            return $isSingleProperty ? null : static::clean($value);
        }
        return static::clean(substr($value, 0, $pos));
    }

    public static function end(string $value): ?string
    {
        $pos = strrpos($value, '/');
        return static::clean($pos === false ? $value : substr($value, $pos + 1));
    }

    /**
     * Build the sql expressions of the start and the end from a value column.
     *
     * @return array{0: string, 1: string}
     */
    public static function sql(string $column, bool $isSingleProperty): array
    {
        $hasSlash = "LOCATE('/', $column) > 0";
        $start = "IF($hasSlash, SUBSTRING_INDEX($column, '/', 1), "
            . ($isSingleProperty ? 'NULL' : $column) . ')';
        $end = "IF($hasSlash, SUBSTRING_INDEX($column, '/', -1), $column)";
        return [$start, $end];
    }

    protected static function clean(string $date): ?string
    {
        $date = trim($date);
        return $date === '' || $date === '..' ? null : $date;
    }
}
