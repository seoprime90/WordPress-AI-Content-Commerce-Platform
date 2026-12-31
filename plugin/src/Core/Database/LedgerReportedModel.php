<?php
/**
 * Gateway schema version 2: the model a provider says it used (FU-2).
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Adds ai_requests.reported_model. It is set only when the provider names another model than the one
 * requested; "model" stays the requested one, which policy, price and budget use.
 */
final class LedgerReportedModel extends TableMigration {

	/**
	 * Component.
	 *
	 * @return string
	 */
	public function component(): string {
		return 'gateway';
	}

	/**
	 * Version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 2;
	}

	/**
	 * The version 1 table with the new column last.
	 *
	 * @return array<string, array{columns: array<string, string>, indexes: array<string, array{bool, string[]}>, primary?: string[]}>
	 */
	protected function tables(): array {
		$table = LedgerTables::TABLES['ai_requests'];

		$table['columns']['reported_model'] = 'varchar(191) NULL';

		return array( 'ai_requests' => $table );
	}
}
