<?php

namespace Tests\Unit;

use App\Services\Payroll\Sheet\PayrollCollectionChoice;
use App\Services\Payroll\Sheet\PayrollCollectionChoiceType;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PayrollCollectionChoiceTest extends TestCase
{
    public function test_parse_amount_to_halalas_handles_exact_decimal_strings_without_float_drift(): void
    {
        $this->assertSame(1, PayrollCollectionChoice::parseAmountToHalalas('0.01'));
        $this->assertSame(50, PayrollCollectionChoice::parseAmountToHalalas('0.5'));
        $this->assertSame(50000, PayrollCollectionChoice::parseAmountToHalalas('500'));
        $this->assertSame(50000, PayrollCollectionChoice::parseAmountToHalalas('500.00'));
        $this->assertSame(12345, PayrollCollectionChoice::parseAmountToHalalas(' 123.45 '));
        $this->assertSame(30, PayrollCollectionChoice::parseAmountToHalalas('0.30'));
        $this->assertSame(10000, PayrollCollectionChoice::parseAmountToHalalas(100));
    }

    #[DataProvider('invalidAmountProvider')]
    public function test_parse_amount_to_halalas_rejects_invalid_and_over_precision_inputs(mixed $input): void
    {
        $this->expectException(ValidationException::class);

        PayrollCollectionChoice::parseAmountToHalalas($input);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidAmountProvider(): array
    {
        return [
            'zero' => ['0'],
            'zero decimals' => ['0.00'],
            'negative' => ['-10'],
            'negative decimal' => ['-0.01'],
            'three decimals' => ['100.001'],
            'three decimals silent round attempt' => ['100.004'],
            'empty string' => [''],
            'spaces' => ['   '],
            'non numeric' => ['abc'],
            'comma separator' => ['100,50'],
            'scientific notation' => ['1e2'],
            'overflow huge integer' => ['999999999999999999999999999999.00'],
            'overflow near max int' => ['92233720368547758.08'],
            'null' => [null],
            'bool' => [true],
            'array' => [['100']],
        ];
    }

    public function test_max_deduction_and_post_reservation_preview_calculations(): void
    {
        $this->assertSame(50000, PayrollCollectionChoice::maxDeductionHalalas(80000, 50000));
        $this->assertSame(30000, PayrollCollectionChoice::maxDeductionHalalas(30000, 90000));
        $this->assertSame(0, PayrollCollectionChoice::maxDeductionHalalas(0, 50000));

        $partial = PayrollCollectionChoice::previewAfterReservation(80000, 50000, 30000);
        $this->assertSame([
            'collection_after_halalas' => 50000,
            'payroll_after_halalas' => 20000,
            'triggers_zero_cash_settlement' => false,
        ], $partial);

        $zeroCash = PayrollCollectionChoice::previewAfterReservation(80000, 50000, 50000);
        $this->assertSame([
            'collection_after_halalas' => 30000,
            'payroll_after_halalas' => 0,
            'triggers_zero_cash_settlement' => true,
        ], $zeroCash);
    }

    public function test_choice_dto_round_trip_and_rejects_conflicting_fields(): void
    {
        $context = [
            'company' => 1,
            'month' => '2026-12-01',
            'record' => 10,
            'cents' => 80000,
            'note' => null,
        ];

        $deduction = PayrollCollectionChoice::fromArray([
            'kind' => 'salary_deduction',
            'key' => 'sheet:test:deduction:5',
            'context' => $context,
            'payroll_record_id' => 99,
            'amount_halalas' => 50000,
            'payroll_available_halalas' => 50000,
        ]);

        $this->assertSame(PayrollCollectionChoiceType::SALARY_DEDUCTION, $deduction->type);
        $this->assertNull($deduction->paymentMethod);
        $this->assertSame(99, $deduction->payrollRecordId);
        $this->assertSame(50000, $deduction->amountHalalas);
        $this->assertSame(500.0, $deduction->amountDecimal());

        $cash = PayrollCollectionChoice::fromArray([
            'kind' => 'cash',
            'method' => 'cash',
            'key' => 'sheet:test:collection:5',
            'context' => $context,
        ]);
        $this->assertSame(PayrollCollectionChoiceType::CASH, $cash->type);
        $this->assertSame('cash', $cash->paymentMethod);

        $this->expectException(ValidationException::class);
        PayrollCollectionChoice::fromArray([
            'kind' => 'cash',
            'method' => 'cash',
            'key' => 'sheet:test:collection:5',
            'context' => $context,
            'payroll_record_id' => 99,
        ]);
    }
}
