<?php

namespace Tests\Unit;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Records\Dedup;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Validation, normalisation, configuration and conversion of every field type. */
class FieldTypeTest extends TestCase
{
    private const STAGES = ['options' => [
        ['id' => 'opt_applied', 'label' => 'Applied'],
        ['id' => 'opt_offer', 'label' => 'Offer'],
        ['id' => 'opt_old', 'label' => 'Old', 'archived' => true],
    ]];

    /** @return array<string, array{FieldType, mixed, mixed, array}> */
    public static function validValues(): array
    {
        $s = self::STAGES;

        return [
            'text trimmed' => [FieldType::Text, '  Acme GmbH ', 'Acme GmbH', []],
            'text from number' => [FieldType::Text, 42, '42', []],
            'long text keeps lines' => [FieldType::LongText, "a\r\nb", "a\nb", []],
            'number int' => [FieldType::Number, 3, 3, []],
            'number string' => [FieldType::Number, '2.5', 2.5, []],
            'number negative' => [FieldType::Number, '-4', -4, []],
            'money plain' => [FieldType::Money, 1200, ['amount' => '1200.00', 'currency' => 'BDT'], []],
            'money object' => [FieldType::Money, ['amount' => '99.5', 'currency' => 'eur'], ['amount' => '99.50', 'currency' => 'EUR'], []],
            'money field currency' => [FieldType::Money, '0', ['amount' => '0.00', 'currency' => 'USD'], ['currency' => 'USD']],
            'money leading zeros' => [FieldType::Money, '007.1', ['amount' => '7.10', 'currency' => 'BDT'], []],
            'range both' => [FieldType::MoneyRange, ['min' => 60000, 'max' => '75000'], ['min' => '60000.00', 'max' => '75000.00', 'currency' => 'BDT', 'period' => 'year'], []],
            'range min only, monthly' => [FieldType::MoneyRange, ['min' => '500', 'period' => 'month', 'currency' => 'GBP'], ['min' => '500.00', 'currency' => 'GBP', 'period' => 'month'], []],
            'range empty is null' => [FieldType::MoneyRange, ['min' => '', 'max' => null], null, []],
            'date' => [FieldType::Date, '2027-03-31', '2027-03-31', []],
            'leap day' => [FieldType::Date, '2028-02-29', '2028-02-29', []],
            'select' => [FieldType::Select, 'opt_offer', 'opt_offer', $s],
            'select archived option stays valid' => [FieldType::Select, 'opt_old', 'opt_old', $s],
            'multi in option order, deduplicated' => [FieldType::MultiSelect, ['opt_offer', 'opt_applied', 'opt_offer'], ['opt_applied', 'opt_offer'], $s],
            'checkbox true' => [FieldType::Checkbox, true, true, []],
            'checkbox "0"' => [FieldType::Checkbox, '0', false, []],
            'url' => [FieldType::Url, ' https://jobs.example.com/a?id=1 ', 'https://jobs.example.com/a?id=1', []],
            'email lowercased' => [FieldType::Email, 'Jane.Doe@Example.COM', 'jane.doe@example.com', []],
            'empty string is null' => [FieldType::Text, '', null, []],
            'blank text is null' => [FieldType::Text, '   ', null, []],
            'empty list is null' => [FieldType::MultiSelect, [], null, $s],
        ];
    }

    #[DataProvider('validValues')]
    public function test_valid_values_are_normalised(FieldType $type, mixed $raw, mixed $expected, array $config): void
    {
        $this->assertSame($expected, $type->normalise($raw, $config));
    }

    /** @return array<string, array{FieldType, mixed, array}> */
    public static function invalidValues(): array
    {
        $s = self::STAGES;

        return [
            'text too long' => [FieldType::Text, str_repeat('a', 501), []],
            'text array' => [FieldType::Text, ['a'], []],
            'number word' => [FieldType::Number, 'ten', []],
            'number bool' => [FieldType::Number, true, []],
            'number huge' => [FieldType::Number, 1e16, []],
            'money negative' => [FieldType::Money, '-1', []],
            'money 3 decimals' => [FieldType::Money, '1.005', []],
            'money bad currency' => [FieldType::Money, ['amount' => 1, 'currency' => 'EURO'], []],
            'money missing amount' => [FieldType::Money, ['currency' => 'EUR'], []],
            'range min above max' => [FieldType::MoneyRange, ['min' => '80000', 'max' => '70000'], []],
            'range bad period' => [FieldType::MoneyRange, ['min' => 1, 'period' => 'week'], []],
            'range not object' => [FieldType::MoneyRange, '60000', []],
            'date impossible' => [FieldType::Date, '2027-02-30', []],
            'date other format' => [FieldType::Date, '31/03/2027', []],
            'select unknown' => [FieldType::Select, 'opt_nope', $s],
            'select label instead of id' => [FieldType::Select, 'Applied', $s],
            'multi not list' => [FieldType::MultiSelect, ['a' => 'opt_offer'], $s],
            'checkbox word' => [FieldType::Checkbox, 'yes', []],
            'url javascript' => [FieldType::Url, 'javascript:alert(1)', []],
            'url data' => [FieldType::Url, 'data:text/html,hi', []],
            'url no scheme' => [FieldType::Url, 'example.com/jobs', []],
            'email invalid' => [FieldType::Email, 'jane@', []],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_values_are_rejected_with_a_message(FieldType $type, mixed $raw, array $config): void
    {
        try {
            $type->normalise($raw, $config);
            $this->fail('Expected the value to be rejected.');
        } catch (FieldValueException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function test_money_never_uses_floats_for_comparison(): void
    {
        $this->assertSame(1999999999999999, FieldType::cents('19999999999999.99'));
        $this->assertSame('0.10', FieldType::decimal(0.1));
        $this->assertSame('0.30', FieldType::decimal(0.1 + 0.2));
    }

    public function test_option_configuration_gets_stable_ids_and_rejects_duplicates(): void
    {
        $config = FieldType::Select->normaliseConfig(['options' => ['Applied', ['label' => 'Offer', 'group' => 'open', 'color' => 'green']]]);
        $this->assertCount(2, $config['options']);
        $this->assertMatchesRegularExpression('/^opt_[a-z0-9]{8}$/', $config['options'][0]['id']);
        $this->assertSame(['label' => 'Offer', 'color' => 'green', 'group' => 'open', 'archived' => false], array_diff_key($config['options'][1], ['id' => 1]));

        // Existing ids are kept, so a rename touches no record.
        $renamed = FieldType::Select->normaliseConfig(['options' => [['id' => 'opt_applied', 'label' => 'Applied ✓']]]);
        $this->assertSame('opt_applied', $renamed['options'][0]['id']);

        foreach ([
            ['options' => ['A', 'a']],
            ['options' => [['label' => 'A', 'color' => 'neon']]],
            ['options' => [['label' => 'A', 'group' => 'maybe']]],
            ['options' => [['label' => 'A', 'id' => 'bad id']]],
            ['options' => array_fill(0, 201, 'x')],
        ] as $bad) {
            try {
                FieldType::Select->normaliseConfig($bad);
                $this->fail('Expected the configuration to be rejected: '.json_encode($bad));
            } catch (FieldValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_money_configuration_defaults_to_bdt(): void
    {
        $this->assertSame(['currency' => 'BDT'], FieldType::Money->normaliseConfig([]));
        $this->assertSame(['currency' => 'EUR', 'period' => 'month'], FieldType::Money->normaliseConfig(['currency' => 'eur', 'period' => 'month']));
        $this->assertSame(['currency' => 'BDT', 'period' => 'year'], FieldType::MoneyRange->normaliseConfig(['junk' => 1]));
        $this->assertSame([], FieldType::Text->normaliseConfig(['anything' => 'dropped']));
    }

    public function test_conversions(): void
    {
        $to = ['options' => [['id' => 'opt_a', 'label' => 'Applied'], ['id' => 'opt_b', 'label' => 'Offer']]];

        $this->assertSame('opt_a', FieldType::Text->convertTo(FieldType::Select, 'applied', [], $to));
        $this->assertSame(['opt_a', 'opt_b'], FieldType::Text->convertTo(FieldType::MultiSelect, 'Applied; Offer', [], $to));
        $this->assertSame(['opt_a'], FieldType::Select->convertTo(FieldType::MultiSelect, 'opt_a', $to, $to));
        $this->assertSame('Applied, Offer', FieldType::MultiSelect->convertTo(FieldType::Text, ['opt_a', 'opt_b'], $to, []));
        $this->assertSame(['amount' => 5, 'currency' => 'EUR'], FieldType::Number->convertTo(FieldType::Money, 5, [], ['currency' => 'EUR']));
        $this->assertSame('60000.00–75000.00 BDT / year', FieldType::MoneyRange->display(['min' => '60000.00', 'max' => '75000.00', 'currency' => 'BDT', 'period' => 'year'], []));

        $this->assertTrue(FieldType::Text->canConvertTo(FieldType::Url));
        $this->assertFalse(FieldType::Date->canConvertTo(FieldType::Number));
        $this->assertFalse(FieldType::Money->canConvertTo(FieldType::Number));

        $this->expectException(FieldValueException::class);
        FieldType::Text->convertTo(FieldType::Select, 'Rejected', [], $to);
    }

    public function test_every_type_offers_operators_and_empty_checks(): void
    {
        foreach (FieldType::cases() as $type) {
            $this->assertNotEmpty($type->operators());
            if ($type !== FieldType::Checkbox) {
                $this->assertContains('is_empty', $type->operators(), $type->value);
            }
        }
        $this->assertSame(['text', 'number', 'date', 'select', 'url', 'checkbox'], FieldType::TASK_FIELD_TYPES);
    }

    public function test_dedup_normalisation_ignores_noise_but_not_meaning(): void
    {
        $this->assertSame(Dedup::text('Acme GmbH'), Dedup::text('  ACME   gmbh. '));
        $this->assertSame(Dedup::text('Société Générale'), Dedup::text('Societe Generale'));
        $this->assertNotSame(Dedup::text('Acme'), Dedup::text('Acme Labs'));

        $this->assertSame(
            Dedup::url('https://www.Jobs.example.com/view/42/?utm_source=x&gh_src=y&id=7#apply'),
            Dedup::url('http://jobs.example.com/view/42?id=7')
        );
        $this->assertNotSame(Dedup::url('https://jobs.example.com/view/42'), Dedup::url('https://jobs.example.com/view/43'));
    }
}
