<?php
/**
 * Reads and persists the aiw_ai_budgets option.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Loads budget limits from WordPress options without ever writing a default.
 */
final class BudgetConfigStore {

	/**
	 * Option name (not autoloaded).
	 */
	public const OPTION = 'aiw_ai_budgets';

	/**
	 * Reads the current budget configuration.
	 *
	 * Missing, empty or invalid values return a config where has_site_budget() is false.
	 *
	 * @return BudgetConfig
	 */
	public function read(): BudgetConfig {
		$raw = get_option( self::OPTION, null );

		return BudgetConfig::from_raw( $raw );
	}

	/**
	 * Persists an explicitly configured budget without autoloading it.
	 *
	 * @param BudgetConfig $config Valid configuration with a saved monthly site budget.
	 * @return bool Whether the option value changed or already matched.
	 * @throws InvalidArgumentException When the configuration is invalid or missing a site budget.
	 */
	public function save( BudgetConfig $config ): bool {
		if ( ! $config->has_site_budget() ) {
			throw new InvalidArgumentException( 'A valid USD monthly site budget is required.' );
		}

		if ( null !== $config->user_daily_micros && $config->user_daily_micros < 0 ) {
			throw new InvalidArgumentException( 'The daily user budget cannot be negative.' );
		}

		if ( null !== $config->user_requests_per_minute && $config->user_requests_per_minute < 0 ) {
			throw new InvalidArgumentException( 'The per-user rate limit cannot be negative.' );
		}

		$payload = $config->to_storage();

		if ( false === get_option( self::OPTION, false ) ) {
			return add_option( self::OPTION, $payload, '', false );
		}

		return update_option( self::OPTION, $payload, false );
	}
}
