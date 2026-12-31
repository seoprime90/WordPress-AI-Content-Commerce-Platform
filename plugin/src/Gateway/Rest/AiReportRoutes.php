<?php
/**
 * Read-only routes the management screens need.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Rest;

use Aiw\Contracts\Ai\AdapterRegistry;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Contracts\Ai\TaskRegistry;
use Aiw\Contracts\Rest\Route;
use Aiw\Gateway\Budget\BudgetConfig;
use Aiw\Gateway\Budget\PeriodClock;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Declared tasks, provider status and usage totals. None of them spends money.
 */
final class AiReportRoutes {

	/**
	 * What usage can be totalled by, and the columns that name each.
	 */
	private const DIMENSIONS = array(
		'studios' => array( 'module' ),
		'tasks'   => array( 'task' ),
		'models'  => array( 'adapter', 'provider', 'model' ),
		'users'   => array( 'user_id' ),
	);

	private const ROWS = 100;

	/**
	 * Creates the description.
	 *
	 * @param AdapterRegistry $adapters Adapters.
	 * @param TaskRegistry    $tasks    Declared tasks.
	 * @param PeriodClock     $clock    Clock the ledger uses.
	 */
	public function __construct(
		private readonly AdapterRegistry $adapters,
		private readonly TaskRegistry $tasks,
		private readonly PeriodClock $clock
	) {
	}

	/**
	 * All routes.
	 *
	 * @return Route[]
	 */
	public function routes(): array {
		$period = array(
			'period' => array(
				'type'    => 'string',
				'pattern' => '^\\d{4}-(0[1-9]|1[0-2])$',
			),
		);

		return array(
			new Route( 'GET', '/ai/tasks', array(), array( 'aiw_manage_ai' ), fn(): array => $this->tasks() ),
			new Route( 'GET', '/ai/providers', array(), array( 'aiw_manage_ai' ), fn(): array => $this->providers() ),
			new Route( 'GET', '/ai/usage', $period, array( 'aiw_view_usage' ), fn( array $args ): array => $this->usage( $args['period'] ?? $this->clock->site_period() ) ),
		);
	}

	/**
	 * Tasks a policy can name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function tasks(): array {
		return array_map(
			static fn( TaskDefinition $task ): array => array(
				'id'                => $task->id,
				'studio'            => $task->module,
				'capabilities'      => $task->requiredCapabilities, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'max_output_tokens' => $task->defaultMaxOutputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'background'        => $task->background,
			),
			$this->tasks->all()
		);
	}

	/**
	 * Which providers can be used. Uses only the free model list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function providers(): array {
		$list = array();

		foreach ( $this->adapters->all() as $adapter ) {
			$configured = $adapter->isConfigured();
			$models     = array();

			foreach ( $configured ? $adapter->models() : array() as $model ) {
				$models[ $model->provider ] = ( $models[ $model->provider ] ?? 0 ) + 1;
			}

			$providers = array();

			foreach ( $models as $provider => $count ) {
				$providers[] = array(
					'id'     => (string) $provider,
					'models' => $count,
				);
			}

			$list[] = array(
				'adapter'    => $adapter->id(),
				'configured' => $configured,
				'costed'     => $adapter->incursCost(),
				'providers'  => $providers,
			);
		}

		return $list;
	}

	/**
	 * One month's totals. Attempts that were never sent are left out. A cost that is not known is
	 * counted, never shown as zero.
	 *
	 * Shortcut: reads the whole month, and lists the 100 dearest of each kind; add an index on
	 * site_period and pages when a site's ledger makes this slow.
	 *
	 * @param string $period Month, YYYY-MM in the site's time zone.
	 * @return array<string, mixed>
	 * @throws RuntimeException When the ledger cannot be read.
	 */
	private function usage( string $period ): array {
		global $wpdb;

		$sums = 'COUNT(*) AS attempts, COALESCE(SUM(cost_micros), 0) AS cost_micros, SUM(cost_micros IS NULL) AS unknown_cost_attempts,'
			. ' COALESCE(SUM(input_tokens), 0) AS input_tokens, COALESCE(SUM(output_tokens), 0) AS output_tokens';
		$out  = array(
			'period'   => $period,
			'currency' => BudgetConfig::CURRENCY,
		);

		foreach ( self::DIMENSIONS as $name => $columns ) {
			$group = implode( ', ', $columns );
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
				$wpdb->prepare(
					"SELECT {$group}, {$sums} FROM %i WHERE site_period = %s AND state <> 'released' GROUP BY {$group} ORDER BY cost_micros DESC, {$group} LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant column lists.
					$wpdb->prefix . 'aiw_ai_requests',
					$period,
					self::ROWS
				),
				ARRAY_A
			);

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'The request ledger cannot be read.' );
			}

			$out[ $name ] = array_map(
				static function ( array $row ): array {
					foreach ( array( 'user_id', 'attempts', 'cost_micros', 'unknown_cost_attempts', 'input_tokens', 'output_tokens' ) as $column ) {
						if ( isset( $row[ $column ] ) ) {
							$row[ $column ] = (int) $row[ $column ];
						}
					}

					if ( isset( $row['user_id'] ) ) {
						$user        = get_userdata( $row['user_id'] );
						$row['name'] = false === $user ? null : $user->display_name;
					}

					return $row;
				},
				$rows
			);
		}

		return $out;
	}
}
