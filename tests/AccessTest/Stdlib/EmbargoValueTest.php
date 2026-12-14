<?php declare(strict_types=1);

namespace AccessTest\Stdlib;

use Access\Stdlib\EmbargoValue;
use AccessTest\AccessTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Embargo dates read from a single property (interval) or from two properties.
 *
 * @group embargo
 */
class EmbargoValueTest extends AbstractHttpControllerTestCase
{
    use AccessTestTrait;

    public function valueProvider(): array
    {
        return [
            'interval' => ['2026-01-01/2027-06', true, '2026-01-01', '2027-06'],
            'open end' => ['2026-01-01/..', true, '2026-01-01', null],
            'empty end' => ['2026-01-01/', true, '2026-01-01', null],
            'open start' => ['../2027', true, null, '2027'],
            'single date is the end' => ['2027-12-31', true, null, '2027-12-31'],
            'datetime' => ['2027-12-31T12:00:00', true, null, '2027-12-31T12:00:00'],
            'two properties' => ['2026-01-01', false, '2026-01-01', '2026-01-01'],
        ];
    }

    /**
     * @dataProvider valueProvider
     */
    public function testPhp(string $value, bool $isSingle, ?string $start, ?string $end): void
    {
        $this->assertSame($start, EmbargoValue::start($value, $isSingle));
        $this->assertSame($end, EmbargoValue::end($value));
    }

    /**
     * The sql expressions return the same dates, except the open sides, that
     * are rejected later as invalid dates.
     *
     * @dataProvider valueProvider
     */
    public function testSql(string $value, bool $isSingle, ?string $start, ?string $end): void
    {
        [$startSql, $endSql] = EmbargoValue::sql(':v', $isSingle);
        $row = $this->getConnection()
            ->executeQuery("SELECT $startSql AS s, $endSql AS e", ['v' => $value])
            ->fetchAssociative();
        $clean = fn ($date) => $date === null || $date === '' || $date === '..' ? null : $date;
        $this->assertSame($start, $clean($row['s']));
        $this->assertSame($end, $clean($row['e']));
    }

    public function dateProvider(): array
    {
        return [
            'year' => ['2027', true, true, '2027-12-31 23:59:59'],
            'year start' => ['2027', false, false, '2027-01-01 00:00:00'],
            'month' => ['2027-02', true, true, '2027-02-28 23:59:59'],
            'day' => ['2027-06-30', true, true, '2027-06-30 23:59:59'],
            'day start' => ['2027-06-30', false, false, '2027-06-30 00:00:00'],
            'datetime' => ['2027-06-30T12:34', true, true, '2027-06-30 12:34:00'],
            'interval start' => ['2026/2027-06', false, true, '2026-01-01 00:00:00'],
            'interval end' => ['2026/2027-06', true, true, '2027-06-30 23:59:59'],
            'single date has no start' => ['2027', false, true, null],
            'invalid' => ['2027?', true, true, null],
        ];
    }

    /**
     * @dataProvider dateProvider
     */
    public function testDate(string $value, bool $isEnd, bool $isSingle, ?string $expected): void
    {
        $this->assertSame($expected, EmbargoValue::date($value, $isEnd, $isSingle));
    }

    public function edtfProvider(): array
    {
        return [
            'uncertain year' => ['2027?', true, '2027-12-31 23:59:59'],
            'unspecified month' => ['2027-XX', true, '2027-12-31 23:59:59'],
            'season' => ['2027-21', true, '2027-05-31 23:59:59'],
            'interval start' => ['2026-03/2027~', false, '2026-03-01 00:00:00'],
            'interval end' => ['2026-03/2027~', true, '2027-12-31 23:59:59'],
            'open end' => ['2026/..', true, null],
            'single date has no start' => ['2027?', false, null],
        ];
    }

    /**
     * The edtf values are read via the module DataTypeEdtf, in php and in sql.
     *
     * @dataProvider edtfProvider
     */
    public function testEdtf(string $value, bool $isEnd, ?string $expected): void
    {
        $edtf = $this->edtfDataType();
        $this->assertSame($expected, EmbargoValue::date($value, $isEnd, true, $edtf));
        if ($expected === null) {
            return;
        }
        $bounds = $edtf->getValueBounds($value);
        [$date, $time] = $isEnd ? [$bounds[2], $bounds[3]] : [$bounds[0], $bounds[1]];
        $sql = EmbargoValue::sqlFromEdtf(':d', ':t');
        $this->assertSame($expected, $this->getConnection()
            ->executeQuery("SELECT $sql", ['d' => $date, 't' => $time], ['d' => \PDO::PARAM_INT, 't' => \PDO::PARAM_INT])
            ->fetchOne());
    }

    protected function edtfDataType(): object
    {
        $dir = dirname(__DIR__, 4) . '/DataTypeEdtf';
        if (!class_exists(\DataTypeEdtf\DataType\Edtf::class) && is_file($dir . '/vendor/autoload.php')) {
            require_once $dir . '/vendor/autoload.php';
            $loader = new \Composer\Autoload\ClassLoader();
            $loader->addPsr4('DataTypeEdtf\\', $dir . '/src');
            $loader->register();
        }
        if (!class_exists(\DataTypeEdtf\DataType\Edtf::class)) {
            $this->markTestSkipped('Requires module DataTypeEdtf.');
        }
        return new \DataTypeEdtf\DataType\Edtf();
    }
}
