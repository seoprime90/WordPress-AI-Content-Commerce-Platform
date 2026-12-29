<?php
/**
 * Configurable retention periods for milestone tables (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Core\Privacy;

use Aiw\Contracts\Settings\Schema;
use Aiw\Contracts\Settings\SettingField;
use Aiw\Contracts\Settings\Settings;
use Aiw\Contracts\Settings\SettingType;

defined( 'ABSPATH' ) || exit;

/**
 * Declares and reads retention settings.
 *
 * ADR-021 retention periods are Proposed, not approved defaults, so every setting defaults to 0
 * (unset). An unset retention period purges nothing.
 */
final class RetentionSettings {

	public const MODULE = 'privacy';

	public const JOBS_DAYS           = 'jobs_retention_days';
	public const AUDIT_LOG_DAYS      = 'audit_log_retention_days';
	public const DIAGNOSTIC_LOG_DAYS = 'diagnostic_log_retention_days';
	public const AI_REQUESTS_DAYS    = 'ai_requests_retention_days';
	public const AI_COUNTERS_DAYS    = 'ai_counters_retention_days';

	/**
	 * Upper bound on retention days (100 years). 0 disables purging for that table.
	 */
	public const MAX_DAYS = 36500;

	/**
	 * Creates the retention settings reader.
	 *
	 * @param Settings $settings Settings service.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * Settings schema for the privacy module.
	 *
	 * @return Schema
	 */
	public static function schema(): Schema {
		return new Schema(
			array(
				new SettingField( self::JOBS_DAYS, SettingType::Integer, 0, min: 0, max: self::MAX_DAYS ),
				new SettingField( self::AUDIT_LOG_DAYS, SettingType::Integer, 0, min: 0, max: self::MAX_DAYS ),
				new SettingField( self::DIAGNOSTIC_LOG_DAYS, SettingType::Integer, 0, min: 0, max: self::MAX_DAYS ),
				new SettingField( self::AI_REQUESTS_DAYS, SettingType::Integer, 0, min: 0, max: self::MAX_DAYS ),
				new SettingField( self::AI_COUNTERS_DAYS, SettingType::Integer, 0, min: 0, max: self::MAX_DAYS ),
			),
			'aiw_manage',
			false
		);
	}

	/**
	 * Configured retention period in whole days, or 0 when unset/disabled.
	 *
	 * @param string $setting_key Retention setting key.
	 * @return int
	 */
	public function days_for( string $setting_key ): int {
		$value = $this->settings->get( self::MODULE, $setting_key );

		return is_int( $value ) && $value > 0 ? $value : 0;
	}
}
