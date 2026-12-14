<?php declare(strict_types=1);

namespace Access\Stdlib;

/**
 * Read the embargo dates from a property value.
 *
 * An interval "start/end" (ISO 8601) gives both dates; an open side is empty or
 * "..". A single date is the end when the same property stores the start and
 * the end, else it is the date of its property. A partial date is the first
 * instant of its period for the start and the last one for the end.
 */
class EmbargoValue
{
    /**
     * Get the start or the end of the embargo as "Y-m-d H:i:s".
     *
     * @param object|null $edtf The data type "edtf" of module DataTypeEdtf, to
     *   read the edtf values (uncertain, unspecified, seasons, sets…).
     */
    public static function date(string $value, bool $isEnd, bool $isSingleProperty, ?object $edtf = null): ?string
    {
        if (!$isEnd && $isSingleProperty && strpos($value, '/') === false) {
            return null;
        }
        if ($edtf && method_exists($edtf, 'getValueBounds')) {
            $bounds = $edtf->getValueBounds($value);
            return $isEnd
                ? static::fromEdtfBounds($bounds[2], $bounds[3])
                : static::fromEdtfBounds($bounds[0], $bounds[1]);
        }
        $date = $isEnd ? static::end($value) : static::start($value, $isSingleProperty);
        return $date === null ? null : static::normalize($date, $isEnd);
    }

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
     * Convert an iso date, possibly partial, into "Y-m-d H:i:s".
     */
    public static function normalize(string $date, bool $isEnd): ?string
    {
        if (preg_match('~^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(:\d{2})?~', $date, $matches)) {
            return $matches[1] . ' ' . $matches[2] . ($matches[3] ?? ':00');
        }
        $time = $isEnd ? ' 23:59:59' : ' 00:00:00';
        if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $date)) {
            return $date . $time;
        }
        if (preg_match('~^\d{4}-\d{2}$~', $date)) {
            return ($isEnd ? date('Y-m-t', strtotime($date . '-01')) : $date . '-01') . $time;
        }
        if (preg_match('~^\d{4}$~', $date)) {
            return $date . ($isEnd ? '-12-31' : '-01-01') . $time;
        }
        return null;
    }

    /**
     * Convert a packed date and time of module DataTypeEdtf into "Y-m-d H:i:s".
     *
     * Open bounds and years out of a datetime column are skipped.
     */
    public static function fromEdtfBounds(int $date, int $time): ?string
    {
        $year = intdiv($date, 10000) - \DataTypeEdtf\DataType\Edtf::YEAR_OFFSET;
        if ($year < 1 || $year > 9999) {
            return null;
        }
        return sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d',
            $year, intdiv($date, 100) % 100, $date % 100,
            intdiv($time, 10000), intdiv($time, 100) % 100, $time % 100
        );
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

    /**
     * Build the sql expression of a packed date and time of DataTypeEdtf.
     */
    public static function sqlFromEdtf(string $date, string $time): string
    {
        $year = "($date DIV 10000 - " . \DataTypeEdtf\DataType\Edtf::YEAR_OFFSET . ')';
        return "CASE WHEN $year BETWEEN 1 AND 9999 THEN CAST(CONCAT("
            . "LPAD($year, 4, '0'), '-', LPAD($date DIV 100 % 100, 2, '0'), '-', LPAD($date % 100, 2, '0'), ' ', "
            . "LPAD($time DIV 10000, 2, '0'), ':', LPAD($time DIV 100 % 100, 2, '0'), ':', LPAD($time % 100, 2, '0')"
            . ') AS DATETIME) ELSE NULL END';
    }

    protected static function clean(string $date): ?string
    {
        $date = trim($date);
        return $date === '' || $date === '..' ? null : $date;
    }
}
