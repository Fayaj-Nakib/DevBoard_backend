<?php

namespace Tests\Unit;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Records\Import\AmbiguousDateException;
use App\Records\Import\FileParser;
use App\Records\Import\ImportFileException;
use App\Records\Import\UnknownOptionException;
use App\Records\Import\ValueParser;
use App\Support\CsvGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** M6: file parsing (CSV dialects, JSON, limits) and cell parsing (dates, money, options). Synthetic data only. */
class ImportParsingTest extends TestCase
{
    private function cells(string $content, string $name = 'jobs.csv'): array
    {
        return array_map(fn ($r) => $r['cells'], FileParser::parse($content, $name)->rows);
    }

    /* ── files ─────────────────────────────────────────────────────────── */

    public static function dialects(): array
    {
        return [
            'comma' => ["Company,Role\nAcme,Analyst\n"],
            'semicolon' => ["Company;Role\nAcme;Analyst\n"],
            'tab' => ["Company\tRole\nAcme\tAnalyst\n"],
            'BOM and CRLF' => ["\xEF\xBB\xBFCompany,Role\r\nAcme,Analyst\r\n"],
            'sep= line' => ["sep=;\nCompany;Role\nAcme;Analyst\n"],
            'quoted header' => ["\"Company\",\"Role\"\n\"Acme\",\"Analyst\"\n"],
            'blank rows' => ["Company,Role\n\nAcme,Analyst\n,\n"],
        ];
    }

    #[DataProvider('dialects')]
    public function test_csv_dialects_give_the_same_rows(string $content): void
    {
        $file = FileParser::parse($content, 'jobs.csv');
        $this->assertSame('csv', $file->format);
        $this->assertSame(['Company', 'Role'], $file->columns);
        $this->assertSame([['Company' => 'Acme', 'Role' => 'Analyst']], array_map(fn ($r) => $r['cells'], $file->rows));
    }

    public function test_quotes_commas_and_newlines_inside_cells(): void
    {
        $rows = $this->cells("Company,Notes\n\"Acme, Inc.\",\"Line one\nLine \"\"two\"\"\"\nBeta,\"a;b\"\n");
        $this->assertSame('Acme, Inc.', $rows[0]['Company']);
        $this->assertSame("Line one\nLine \"two\"", $rows[0]['Notes']);
        $this->assertSame('a;b', $rows[1]['Notes']);
    }

    public function test_a_semicolon_file_with_commas_in_cells_is_still_semicolon(): void
    {
        $rows = $this->cells("Company;Salary\nAcme;52.000,50 €\nBeta;\"1,5\"\n");
        $this->assertSame('52.000,50 €', $rows[0]['Salary']);
    }

    public function test_row_numbers_follow_the_spreadsheet(): void
    {
        $file = FileParser::parse("Company\nA\n\nB\n", 'a.csv');
        $this->assertSame([2, 4], array_column($file->rows, 'row'));
        $file = FileParser::parse("sep=,\nCompany\nA\n", 'a.csv');
        $this->assertSame([3], array_column($file->rows, 'row'));
    }

    public function test_headers_are_made_unique_and_named(): void
    {
        $file = FileParser::parse("Company,,Company,\nA,B,C,\n", 'a.csv');
        $this->assertSame(['Company', 'Column 2', 'Company (2)'], $file->columns);
    }

    public function test_the_hash_is_of_the_uploaded_bytes(): void
    {
        $content = "Company\nAcme\n";
        $this->assertSame(hash('sha256', $content), FileParser::parse($content, 'a.csv')->hash);
    }

    public function test_json_arrays_and_devboard_exports(): void
    {
        $file = FileParser::parse('[{"Company":"Acme","Rounds":2},{"Company":"Beta","Remote":true}]', 'a.json');
        $this->assertSame(['Company', 'Rounds', 'Remote'], $file->columns);
        $this->assertSame(2, $file->rows[0]['cells']['Rounds']);
        $this->assertFalse($file->devboard);

        $file = FileParser::parse(json_encode(['format' => 'devboard-tracker', 'version' => 1, 'records' => [
            ['external_id' => 'x1', 'values' => ['company' => 'Acme', 'stage' => 'opt_saved']],
        ]]), 'export.json');
        $this->assertTrue($file->devboard);
        $this->assertSame(['company' => 'Acme', 'stage' => 'opt_saved', 'external_id' => 'x1'], $file->rows[0]['cells']);
    }

    public static function badFiles(): array
    {
        return [
            'empty' => ['', 'a.csv', 'empty'],
            'header only' => ["Company,Role\n", 'a.csv', 'no rows'],
            'not UTF-8' => ["Company\nCaf\xE9\n", 'a.csv', 'UTF-8'],
            'invalid JSON' => ['[{"a":', 'a.json', 'not valid JSON'],
            'JSON scalar list' => ['[1,2]', 'a.json', 'not an object'],
            'too many columns' => [implode(',', array_map(fn ($i) => "C{$i}", range(1, 81)))."\n".str_repeat('x,', 80)."x\n", 'a.csv', 'columns'],
            'too many rows' => ["Company\n".str_repeat("x\n", 5001), 'a.csv', '5000'],
            'too large' => ["Company\n".str_repeat('x', 2 * 1024 * 1024)."\n", 'a.csv', 'MB'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_bad_files_are_refused_with_a_message(string $content, string $name, string $fragment): void
    {
        try {
            FileParser::parse($content, $name);
            $this->fail('No exception');
        } catch (ImportFileException $e) {
            $this->assertStringContainsStringIgnoringCase($fragment, $e->getMessage());
        }
    }

    /* ── cells ─────────────────────────────────────────────────────────── */

    private function value(FieldType $type, mixed $raw, array $config = [], ?string $order = null): mixed
    {
        $parsed = (new ValueParser($order))->parse($type, $raw, $config);

        return $parsed === null ? null : $type->normalise($parsed, $config);
    }

    public static function dates(): array
    {
        return [
            'ISO' => ['2027-03-31', '2027-03-31'],
            'ISO with time' => ['2027-03-31T10:00:00Z', '2027-03-31'],
            'Y/m/d' => ['2027/3/31', '2027-03-31'],
            'd/m/Y unambiguous' => ['31/03/2027', '2027-03-31'],
            'm/d/Y unambiguous' => ['03/31/2027', '2027-03-31'],
            'd.m.Y' => ['05.03.2027', '2027-03-05'],
            'two-digit year' => ['31/03/27', '2027-03-31'],
            'same day and month' => ['03/03/2027', '2027-03-03'],
            'day month name' => ['31 Mar 2027', '2027-03-31'],
            'month name first' => ['March 31, 2027', '2027-03-31'],
            'dash month name' => ['31-Mar-27', '2027-03-31'],
            'Excel serial number' => [46477, '2027-03-31'],
            'Excel serial string' => ['46477', '2027-03-31'],
            'Excel serial with time' => ['46477.5', '2027-03-31'],
        ];
    }

    #[DataProvider('dates')]
    public function test_dates(mixed $raw, string $expected): void
    {
        $this->assertSame($expected, $this->value(FieldType::Date, $raw));
    }

    public function test_ambiguous_dates_need_a_date_order(): void
    {
        $this->assertTrue(ValueParser::isAmbiguousDate('04/05/2027'));
        $this->assertFalse(ValueParser::isAmbiguousDate('31/05/2027'));
        try {
            $this->value(FieldType::Date, '04/05/2027');
            $this->fail('No exception');
        } catch (AmbiguousDateException) {
        }
        $this->assertSame('2027-05-04', $this->value(FieldType::Date, '04/05/2027', [], ValueParser::DMY));
        $this->assertSame('2027-04-05', $this->value(FieldType::Date, '04/05/2027', [], ValueParser::MDY));
    }

    public function test_impossible_dates_are_errors(): void
    {
        foreach (['31/02/2027', '2027-13-01', 'soon', '123'] as $raw) {
            try {
                $this->value(FieldType::Date, $raw, [], ValueParser::DMY);
                $this->fail("{$raw} was accepted");
            } catch (FieldValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public static function money(): array
    {
        return [
            'plain' => ['52000', ['amount' => '52000.00', 'currency' => 'BDT']],
            'thousands comma' => ['52,000', ['amount' => '52000.00', 'currency' => 'BDT']],
            'decimal comma' => ['52.000,50', ['amount' => '52000.50', 'currency' => 'BDT']],
            'space thousands' => ['52 000', ['amount' => '52000.00', 'currency' => 'BDT']],
            'non-breaking space' => ["52\u{00A0}000,5", ['amount' => '52000.50', 'currency' => 'BDT']],
            'euro suffix' => ['52.000 €', ['amount' => '52000.00', 'currency' => 'EUR']],
            'euro prefix' => ['€52,000.25', ['amount' => '52000.25', 'currency' => 'EUR']],
            'dollar' => ['$1,200', ['amount' => '1200.00', 'currency' => 'USD']],
            'pound' => ['£950.5', ['amount' => '950.50', 'currency' => 'GBP']],
            'taka sign' => ['৳75,000', ['amount' => '75000.00', 'currency' => 'BDT']],
            'Tk' => ['Tk 75000', ['amount' => '75000.00', 'currency' => 'BDT']],
            'ISO code first' => ['EUR 1,200.50', ['amount' => '1200.50', 'currency' => 'EUR']],
            'ISO code last lower' => ['1200 chf', ['amount' => '1200.00', 'currency' => 'CHF']],
            'k suffix' => ['52k', ['amount' => '52000.00', 'currency' => 'BDT']],
            'm suffix' => ['1.2m BDT', ['amount' => '1200000.00', 'currency' => 'BDT']],
            'number' => [1200.5, ['amount' => '1200.50', 'currency' => 'BDT']],
            'swiss apostrophe' => ["52'000 CHF", ['amount' => '52000.00', 'currency' => 'CHF']],
        ];
    }

    #[DataProvider('money')]
    public function test_money(mixed $raw, array $expected): void
    {
        $this->assertSame($expected, $this->value(FieldType::Money, $raw, ['currency' => 'BDT']));
    }

    public static function ranges(): array
    {
        return [
            'en dash with k' => ['60–75k EUR', ['min' => '60000.00', 'max' => '75000.00', 'currency' => 'EUR', 'period' => 'year']],
            'hyphen' => ['60000-75000', ['min' => '60000.00', 'max' => '75000.00', 'currency' => 'BDT', 'period' => 'year']],
            'to' => ['€60k to €75k', ['min' => '60000.00', 'max' => '75000.00', 'currency' => 'EUR', 'period' => 'year']],
            'per month' => ['50,000 - 70,000 BDT per month', ['min' => '50000.00', 'max' => '70000.00', 'currency' => 'BDT', 'period' => 'month']],
            'per hour' => ['$40-$55/hr', ['min' => '40.00', 'max' => '55.00', 'currency' => 'USD', 'period' => 'hour']],
            'up to' => ['up to 80k EUR', ['max' => '80000.00', 'currency' => 'EUR', 'period' => 'year']],
            'plus' => ['70k+', ['min' => '70000.00', 'currency' => 'BDT', 'period' => 'year']],
            'from' => ['from 65,000 EUR / year', ['min' => '65000.00', 'currency' => 'EUR', 'period' => 'year']],
            'single' => ['55000', ['min' => '55000.00', 'currency' => 'BDT', 'period' => 'year']],
            'decimal comma ends' => ['52.000,00 – 60.000,00 €', ['min' => '52000.00', 'max' => '60000.00', 'currency' => 'EUR', 'period' => 'year']],
        ];
    }

    #[DataProvider('ranges')]
    public function test_salary_ranges(string $raw, array $expected): void
    {
        $this->assertSame($expected, $this->value(FieldType::MoneyRange, $raw, ['currency' => 'BDT', 'period' => 'year']));
    }

    public function test_reversed_and_unreadable_ranges_are_errors(): void
    {
        foreach (['75k-60k', 'competitive', 'DOE'] as $raw) {
            try {
                $this->value(FieldType::MoneyRange, $raw, ['currency' => 'BDT', 'period' => 'year']);
                $this->fail("{$raw} was accepted");
            } catch (FieldValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_numbers_checkboxes_links_and_emails(): void
    {
        $this->assertSame(1200, $this->value(FieldType::Number, '1,200'));
        $this->assertSame(-3.5, $this->value(FieldType::Number, '-3,5'));
        $this->assertSame(2, $this->value(FieldType::Number, 2));
        foreach (['Yes', 'y', 'TRUE', '1', 'x', '✓', 'checked'] as $raw) {
            $this->assertTrue($this->value(FieldType::Checkbox, $raw), $raw);
        }
        foreach (['No', 'n', 'false', '0', 'unchecked', '☐'] as $raw) {
            $this->assertFalse($this->value(FieldType::Checkbox, $raw), $raw);
        }
        $this->assertTrue($this->value(FieldType::Checkbox, true));
        $this->assertSame('https://example.com/jobs/1', $this->value(FieldType::Url, 'example.com/jobs/1'));
        $this->assertSame('http://example.com', $this->value(FieldType::Url, 'http://example.com'));
        $this->assertSame('hr@example.com', $this->value(FieldType::Email, 'mailto:HR@example.com'));
        $this->assertNull($this->value(FieldType::Text, '   '));
    }

    public function test_options_match_by_label_or_id_and_unknown_labels_are_collected(): void
    {
        $config = ['options' => [
            ['id' => 'opt_applied', 'label' => 'Applied'], ['id' => 'opt_remote', 'label' => 'Remote'],
            ['id' => 'opt_visa', 'label' => 'Visa sponsorship'], ['id' => 'opt_ab', 'label' => 'A, B'],
        ]];
        $this->assertSame('opt_applied', $this->value(FieldType::Select, ' applied ', $config));
        $this->assertSame('opt_applied', $this->value(FieldType::Select, 'opt_applied', $config));
        $this->assertSame(['opt_remote', 'opt_visa'], $this->value(FieldType::MultiSelect, 'Visa Sponsorship; remote', $config));
        $this->assertSame(['opt_remote', 'opt_visa'], $this->value(FieldType::MultiSelect, 'remote, visa sponsorship', $config));
        $this->assertSame(['opt_ab'], $this->value(FieldType::MultiSelect, 'A, B', $config));
        $this->assertSame(['opt_remote'], $this->value(FieldType::MultiSelect, ['opt_remote'], $config));

        try {
            $this->value(FieldType::Select, 'Ghosted', $config);
            $this->fail('No exception');
        } catch (UnknownOptionException $e) {
            $this->assertSame(['Ghosted'], $e->labels);
        }
        try {
            $this->value(FieldType::MultiSelect, 'Remote | Hybrid | Relocation', $config);
            $this->fail('No exception');
        } catch (UnknownOptionException $e) {
            $this->assertSame(['Hybrid', 'Relocation'], $e->labels);
        }
    }

    /* ── formula guard ─────────────────────────────────────────────────── */

    public static function formulas(): array
    {
        return [
            'equals' => ['=HYPERLINK("http://evil.test","x")', '\'=HYPERLINK("http://evil.test","x")'],
            'plus' => ['+cmd|\' /C calc\'!A0', '\'+cmd|\' /C calc\'!A0'],
            'minus' => ['-2+3+cmd|\'/C calc\'!A0', '\'-2+3+cmd|\'/C calc\'!A0'],
            'at' => ['@SUM(1+1)*cmd|\'/C calc\'!A0', '\'@SUM(1+1)*cmd|\'/C calc\'!A0'],
            'tab' => ["\t=1+1", "'\t=1+1"],
            'carriage return' => ["\r=1+1", "'\r=1+1"],
            'already apostrophe' => ["'=1+1", "''=1+1"],
            'negative number' => ['-12.5', '-12.5'],
            'positive number' => ['+3', '+3'],
            'plain text' => ['Acme = good', 'Acme = good'],
            'email' => ['hr@example.com', 'hr@example.com'],
            'int' => [-4, '-4'],
        ];
    }

    #[DataProvider('formulas')]
    public function test_formula_guard_and_its_inverse(mixed $raw, string $guarded): void
    {
        $this->assertSame($guarded, CsvGuard::cell($raw));
        $this->assertSame((string) $raw, ValueParser::unguard($guarded));
    }
}
