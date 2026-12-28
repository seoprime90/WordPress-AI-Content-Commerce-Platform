<?php
/**
 * Unit tests for BudgetConfig parsing and fail-closed validation.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Gateway\Budget\BudgetConfig;
use PHPUnit\Framework\TestCase;

/**
 * BudgetConfig unit tests.
 */
final class BudgetConfigTest extends TestCase {

	/**
	 * Missing, empty, or invalid option values are always treated as not set.
	 *
	 * @dataProvider invalid_configs
	 * @param mixed $raw Raw stored option value.
	 */
	public function test_invalid_or_missing_values_never_mean_unlimited( mixed $raw ): void {
		$config = BudgetConfig::from_raw( $raw );

		$this->assertFalse( $config->has_site_budget() );
	}

	/**
	 * Invalid raw budget values.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function invalid_configs(): array {
		return array(
			'missing null'             => array( null ),
			'missing false'            => array( false ),
			'empty array'              => array( array() ),
			'string'                   => array( 'unlimited' ),
			'missing site key'         => array( array( 'user_daily_micros' => 1000 ) ),
			'empty site key'           => array( array( 'site_monthly_micros' => '' ) ),
			'null site key'            => array( array( 'site_monthly_micros' => null ) ),
			'negative site budget'     => array( array( 'site_monthly_micros' => -1 ) ),
			'float site budget'        => array( array( 'site_monthly_micros' => 10.5 ) ),
			'bool site budget'         => array( array( 'site_monthly_micros' => true ) ),
			'non-numeric string'       => array( array( 'site_monthly_micros' => '100usd' ) ),
			'leading-zero string'      => array( array( 'site_monthly_micros' => '0100' ) ),
			'overflow string'          => array( array( 'site_monthly_micros' => '99999999999999999999999999' ) ),
			'non-USD currency'         => array(
				array(
					'currency'            => 'EUR',
					'site_monthly_micros' => 1000000,
				),
			),
			'corrupt user daily limit' => array(
				array(
					'site_monthly_micros' => 1000000,
					'user_daily_micros'   => -5,
				),
			),
			'corrupt rate limit'       => array(
				array(
					'site_monthly_micros'      => 1000000,
					'user_requests_per_minute' => 'fast',
				),
			),
			'corrupt allow_unknown'    => array(
				array(
					'site_monthly_micros' => 1000000,
					'allow_unknown_price' => 'yes',
				),
			),
		);
	}

	/**
	 * A saved value of zero is a valid, set budget (that admits no priced request).
	 */
	public function test_zero_budget_is_valid_and_set(): void {
		$config = BudgetConfig::from_raw( array( 'site_monthly_micros' => 0 ) );

		$this->assertTrue( $config->has_site_budget() );
		$this->assertSame( 0, $config->site_monthly_micros );
		$this->assertNull( $config->user_daily_micros );
		$this->assertNull( $config->user_requests_per_minute );
		$this->assertFalse( $config->allow_unknown_price );
	}

	/**
	 * Valid complete configuration round-trips through to_storage() and from_raw().
	 */
	public function test_valid_config_round_trips(): void {
		$original = new BudgetConfig(
			50000000,
			5000000,
			20,
			true
		);

		$loaded = BudgetConfig::from_raw( $original->to_storage() );

		$this->assertTrue( $loaded->has_site_budget() );
		$this->assertSame( 50000000, $loaded->site_monthly_micros );
		$this->assertSame( 5000000, $loaded->user_daily_micros );
		$this->assertSame( 20, $loaded->user_requests_per_minute );
		$this->assertTrue( $loaded->allow_unknown_price );
		$this->assertSame( 'USD', $loaded->currency );
	}

	/**
	 * Integer strings (e.g. from JSON or form decoding) are accepted strictly when non-negative and in int range.
	 */
	public function test_strict_numeric_strings_are_parsed(): void {
		$config = BudgetConfig::from_raw(
			array(
				'site_monthly_micros'      => '10000000',
				'user_daily_micros'        => '0',
				'user_requests_per_minute' => '5',
			)
		);

		$this->assertTrue( $config->has_site_budget() );
		$this->assertSame( 10000000, $config->site_monthly_micros );
		$this->assertSame( 0, $config->user_daily_micros );
		$this->assertSame( 5, $config->user_requests_per_minute );
	}
}
