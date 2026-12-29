<?php
/**
 * Unit tests for integer micro-dollar cost estimation and settlement arithmetic.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Gateway\Budget\CostCalculator;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\TestCase;

/**
 * CostCalculator unit tests.
 */
final class BudgetCostCalculatorTest extends TestCase {

	/**
	 * Estimate counts one token per UTF-8 character across instructions and input, plus maxOutputTokens.
	 */
	public function test_estimate_counts_characters_for_english_and_persian(): void {
		$calc    = new CostCalculator();
		$price   = new Price( 2000000, 8000000, '2026-12-01' ); // $2 / 1M input, $8 / 1M output.
		$request = new AiRequest(
			'content.draft',
			1,
			'راهنما', // 6 Persian characters.
			'سلام دنیا', // 9 Persian characters.
			100
		);

		$this->assertSame( 15, $calc->estimate_input_tokens( $request ) );

		// Input: 15 * 2_000_000 / 1_000_000 = 30. Output: 100 * 8_000_000 / 1_000_000 = 800. Total = 830.
		$estimate = $calc->estimate( $request, $price );
		$this->assertSame( 830, $estimate->costMicros ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * JSON schema characters are included in worst-case input estimation.
	 */
	public function test_estimate_includes_json_schema_characters(): void {
		$calc    = new CostCalculator();
		$schema  = array( 'type' => 'object' );
		$request = new AiRequest(
			'content.json',
			1,
			'',
			'abc',
			10,
			OutputKind::Json,
			$schema
		);

		$expected_input = 3 + strlen( (string) json_encode( $schema ) );
		$this->assertSame( $expected_input, $calc->estimate_input_tokens( $request ) );
	}

	/**
	 * Fractional micro-dollars always round up (ceiling) so priced tokens never round down to zero.
	 */
	public function test_fractional_micro_dollars_round_up(): void {
		$calc  = new CostCalculator();
		$price = new Price( 500000, 500000, '2026-12-01' ); // $0.50 / 1M tokens.

		// 1 input token = 0.5 micro-dollars -> rounds up to 1.
		$this->assertSame( 1, $calc->calculate_micros( 1, 0, $price ) );
		// 1 input + 1 output = 0.5 + 0.5 = 1.0 micro-dollar exactly -> 1.
		$this->assertSame( 1, $calc->calculate_micros( 1, 1, $price ) );
		// 1 input + 2 output = 1.5 micro-dollars -> rounds up to 2.
		$this->assertSame( 2, $calc->calculate_micros( 1, 2, $price ) );
		// Zero tokens or zero price -> 0.
		$this->assertSame( 0, $calc->calculate_micros( 0, 0, $price ) );
		$this->assertSame( 0, $calc->calculate_micros( 1000, 1000, new Price( 0, 0, '2026-12-01' ) ) );
	}

	/**
	 * Unknown price yields a null estimate and Unknown cost source on settlement.
	 */
	public function test_unknown_price_returns_null_and_unknown_source(): void {
		$calc    = new CostCalculator();
		$request = new AiRequest( 'content.draft', 1, '', 'hello', 50 );

		$this->assertNull( $calc->estimate( $request, null )->costMicros );

		$settled = $calc->actual_cost( new TokenUsage( 10, 20 ), null, 0 );
		$this->assertNull( $settled->cost_micros );
		$this->assertSame( CostSource::Unknown, $settled->cost_source );
	}

	/**
	 * Unknown usage (null or all-zero) settles at the reserved amount with source estimated.
	 */
	public function test_unknown_usage_settles_at_reserved_amount_as_estimated(): void {
		$calc  = new CostCalculator();
		$price = new Price( 1000000, 2000000, '2026-12-01' );

		$null_usage = $calc->actual_cost( null, $price, 4321 );
		$this->assertSame( 4321, $null_usage->cost_micros );
		$this->assertSame( CostSource::Estimated, $null_usage->cost_source );

		$zero_usage = $calc->actual_cost( new TokenUsage( 0, 0, 0 ), $price, 4321 );
		$this->assertSame( 4321, $zero_usage->cost_micros );
		$this->assertSame( CostSource::Estimated, $zero_usage->cost_source );
	}

	/**
	 * A count missing on one side is never billed below the reservation, and never hides an overage.
	 */
	public function test_partial_usage_is_never_billed_below_the_reservation(): void {
		$calc  = new CostCalculator();
		$price = new Price( 1000000, 2000000, '2026-12-01' );

		$low = $calc->actual_cost( new TokenUsage( 100, 0, 0 ), $price, 4321 );
		$this->assertSame( 4321, $low->cost_micros );
		$this->assertSame( CostSource::Estimated, $low->cost_source );

		$over = $calc->actual_cost( new TokenUsage( 0, 3000, 0 ), $price, 4321 );
		$this->assertSame( 6000, $over->cost_micros );
		$this->assertSame( CostSource::Estimated, $over->cost_source );
	}

	/**
	 * Reported usage computes exact cost as Reported, and thoughtTokens are not double-counted.
	 */
	public function test_reported_usage_does_not_double_count_thought_tokens(): void {
		$calc  = new CostCalculator();
		$price = new Price( 1000000, 3000000, '2026-12-01' ); // $1 in, $3 out per 1M.
		$usage = new TokenUsage( 200, 500, 300 ); // 300 thought tokens are part of the 500 output tokens.

		$settled = $calc->actual_cost( $usage, $price, 1000 );

		// 200 * 1 + 500 * 3 = 1700 micro-dollars.
		$this->assertSame( 1700, $settled->cost_micros );
		$this->assertSame( CostSource::Reported, $settled->cost_source );
	}

	/**
	 * Large values that do not overflow final micro-dollars still compute without intermediate int64 overflow.
	 */
	public function test_large_token_and_price_values_avoid_intermediate_overflow(): void {
		$calc  = new CostCalculator();
		$price = new Price( 10000000000, 0, '2026-12-01' ); // $10,000 per 1M tokens.

		// 5_000_000_000 * 10_000_000_000 would overflow int64 directly, but / 1_000_000 = 50_000_000_000_000 fits easily.
		$this->assertSame( 50000000000000, $calc->calculate_micros( 5000000000, 0, $price ) );
	}

	/**
	 * Overflowing PHP_INT_MAX throws OverflowException instead of converting silently to float.
	 */
	public function test_overflow_throws_overflow_exception(): void {
		$calc  = new CostCalculator();
		$price = new Price( PHP_INT_MAX, PHP_INT_MAX, '2026-12-01' );

		$this->expectException( OverflowException::class );
		$calc->calculate_micros( 2000000, 0, $price );
	}

	/**
	 * Negative inputs are rejected.
	 */
	public function test_negative_inputs_are_rejected(): void {
		$calc  = new CostCalculator();
		$price = new Price( 1000000, 1000000, '2026-12-01' );

		$this->expectException( InvalidArgumentException::class );
		$calc->calculate_micros( -1, 0, $price );
	}
}
