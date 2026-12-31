<?php
/**
 * The /ai REST routes.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Rest;

use Aiw\Contracts\Ai\AdapterRegistry;
use Aiw\Contracts\Ai\AiGateway;
use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Rest\RestError;
use Aiw\Contracts\Rest\Route;
use Aiw\Gateway\Budget\BudgetConfig;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\ResolutionKind;
use Aiw\Gateway\Budget\SpendingLockResolver;
use Aiw\Gateway\Disclosure;
use Aiw\Gateway\Policy\ModelResolver;
use InvalidArgumentException;
use RuntimeException;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Describes the routes. Gating, money and recovery stay in the gateway; these only pass through.
 */
final class AiRoutes {

	/**
	 * The one task the platform declares itself, for an administrator's test request.
	 */
	public const TEST_TASK = 'core.test';

	private const POLICY_OPTION = 'aiw_ai_policy';

	private const PRICES_OPTION = 'aiw_ai_prices';

	private const REQUEST_COLUMNS = 'id, request_uuid, attempt_no, user_id, module, task, adapter, provider, model, reported_model, state, outcome, error_class, cost_micros, cost_source, input_tokens, output_tokens, latency_ms, blocking, created_at, settled_at';

	/**
	 * Writes the settings these routes edit.
	 *
	 * @var OptionWriter
	 */
	private readonly OptionWriter $settings;

	/**
	 * Creates the description.
	 *
	 * @param AiGateway            $gateway    Gateway.
	 * @param AdapterRegistry      $adapters   Adapters.
	 * @param SpendingLockResolver $resolver   Reconciliation.
	 * @param BudgetLedger         $ledger     Reads blocking attempts.
	 * @param Disclosure           $disclosure Warning.
	 * @param AuditLog             $audit      Audit log.
	 * @param PeriodClock          $clock      Clock the ledger uses.
	 */
	public function __construct(
		private readonly AiGateway $gateway,
		private readonly AdapterRegistry $adapters,
		private readonly SpendingLockResolver $resolver,
		private readonly BudgetLedger $ledger,
		private readonly Disclosure $disclosure,
		AuditLog $audit,
		private readonly PeriodClock $clock
	) {
		$this->settings = new OptionWriter( $audit );
	}

	/**
	 * The declaration of the test task.
	 *
	 * @return TaskDefinition
	 */
	public static function test_task(): TaskDefinition {
		return new TaskDefinition( self::TEST_TASK, 'core', array( 'text_generation' ), OutputKind::Text, 256, false );
	}

	/**
	 * All routes.
	 *
	 * @return Route[]
	 */
	public function routes(): array {
		$manage = array( 'aiw_manage_ai' );
		$use    = array( 'aiw_use_ai' );

		return array(
			new Route( 'GET', '/ai/models', array(), $manage, fn(): array => $this->models() ),
			new Route( 'GET', '/ai/policy', array(), $manage, fn(): object => $this->policy() ),
			new Route( 'PUT', '/ai/policy', $this->policy_args(), $manage, fn( array $args, int $user ): object => $this->put_policy( $args, $user ) ),
			new Route( 'GET', '/ai/budgets', array(), $manage, fn(): array => $this->budgets() ),
			new Route( 'PUT', '/ai/budgets', $this->budget_args(), $manage, fn( array $args, int $user ): array => $this->put_budgets( $args, $user ) ),
			new Route( 'GET', '/ai/prices', array(), $manage, fn(): array => $this->prices() ),
			new Route( 'PUT', '/ai/prices', $this->price_args(), $manage, fn( array $args, int $user ): array => $this->put_prices( $args, $user ) ),
			new Route( 'POST', '/ai/test-requests', $this->test_args(), array( 'aiw_manage_ai', 'aiw_use_ai' ), fn( array $args, int $user ): array => $this->test_request( $args, $user ) ),
			new Route( 'GET', '/ai/requests', $this->page_args(), array( 'aiw_view_usage' ), fn( array $args ): WP_REST_Response => $this->requests( $args ) ),
			new Route( 'POST', '/ai/reconciliations/(?P<id>\d+)/resolve', $this->resolve_args(), $manage, fn( array $args, int $user ): array => $this->resolve( $args, $user ) ),
			new Route( 'GET', '/ai/disclosure', array(), $use, fn( array $args, int $user ): array => $this->disclosure_state( $user ) ),
			new Route( 'POST', '/ai/disclosure/acknowledge', $this->acknowledge_args(), $use, fn( array $args, int $user ): array => $this->acknowledge( $args, $user ) ),
		);
	}

	/**
	 * Models of configured adapters with our prices. Listing uses only the free model list call.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function models(): array {
		return array_map(
			static fn( ModelInfo $model ): array => array(
				'adapter'      => $model->adapter,
				'provider'     => $model->provider,
				'model'        => $model->model,
				'capabilities' => $model->capabilities,
				'price'        => null === $model->price ? null : array(
					'input'  => $model->price->inputMicrosPerMillion, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					'output' => $model->price->outputMicrosPerMillion, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					'date'   => $model->price->asOf, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				),
			),
			ModelResolver::from_options( $this->adapters )->catalogue()
		);
	}

	/**
	 * The stored policy and its version.
	 *
	 * @return object
	 */
	private function policy(): object {
		list( $policy, $version ) = $this->settings->read( self::POLICY_OPTION );

		return (object) ( array( 'version' => $version ) + $policy );
	}

	/**
	 * Every stored price, including those of providers that are not configured now.
	 *
	 * @return array<string, mixed>
	 */
	private function prices(): array {
		list( $stored, $version ) = $this->settings->read( self::PRICES_OPTION );

		$prices = array();

		foreach ( $stored as $adapter => $providers ) {
			foreach ( is_array( $providers ) ? $providers : array() as $provider => $models ) {
				foreach ( is_array( $models ) ? $models : array() as $model => $price ) {
					if ( is_array( $price ) ) {
						$prices[] = array(
							'adapter'  => (string) $adapter,
							'provider' => (string) $provider,
							'model'    => (string) $model,
							'input'    => $price['input'] ?? null,
							'output'   => $price['output'] ?? null,
							'date'     => $price['date'] ?? null,
						);
					}
				}
			}
		}

		return array(
			'prices'  => $prices,
			'version' => $version,
		);
	}

	/**
	 * Replaces the whole policy. A level left out no longer exists, so its tasks are refused or fall
	 * to a wider level.
	 *
	 * @param array<string, mixed> $args Validated levels.
	 * @param int                  $user Acting user.
	 * @return object
	 * @throws RestError When no level is given, or the policy changed since it was loaded.
	 */
	private function put_policy( array $args, int $user ): object {
		$version = $args['version'];
		unset( $args['version'] );

		if ( ! $args ) {
			throw new RestError( 'aiw_invalid_request', __( 'Give at least one of global, studios or tasks.', 'aiw-platform' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
		}

		$this->settings->replace( self::POLICY_OPTION, $version, static fn(): array => $args, 'ai_policy_updated', $user );

		return $this->policy();
	}

	/**
	 * Saved limits and what this month has used of them.
	 *
	 * @return array<string, mixed>
	 * @throws RuntimeException When the counters cannot be read.
	 */
	private function budgets(): array {
		global $wpdb;

		list( , $version ) = $this->settings->read( BudgetConfigStore::OPTION );

		$config = ( new BudgetConfigStore() )->read();
		$period = $this->clock->site_period();
		$row    = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
			$wpdb->prepare(
				'SELECT spent_micros, reserved_micros FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s',
				$wpdb->prefix . 'aiw_ai_counters',
				BudgetLedger::SCOPE_SITE,
				BudgetLedger::SITE_SCOPE_ID,
				$period
			)
		);

		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'The budget counter cannot be read.' );
		}

		return array(
			'version'                  => $version,
			'configured'               => $config->has_site_budget(),
			'currency'                 => BudgetConfig::CURRENCY,
			'site_monthly_micros'      => $config->site_monthly_micros,
			'user_daily_micros'        => $config->user_daily_micros,
			'user_requests_per_minute' => $config->user_requests_per_minute,
			'allow_unknown_price'      => $config->allow_unknown_price,
			'current'                  => array(
				'period'          => $period,
				'spent_micros'    => (int) ( $row->spent_micros ?? 0 ),
				'reserved_micros' => (int) ( $row->reserved_micros ?? 0 ),
			),
		);
	}

	/**
	 * Replaces every limit. Each must be named, so none is lifted by leaving it out.
	 *
	 * @param array<string, mixed> $args Validated limits.
	 * @param int                  $user Acting user.
	 * @return array<string, mixed>
	 * @throws RestError When a limit is missing.
	 */
	private function put_budgets( array $args, int $user ): array {
		if ( ! array_key_exists( 'user_daily_micros', $args ) || ! array_key_exists( 'user_requests_per_minute', $args ) ) {
			throw new RestError( 'aiw_invalid_request', __( 'Give user_daily_micros and user_requests_per_minute; null means no limit.', 'aiw-platform' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
		}

		$config = new BudgetConfig( $args['site_monthly_micros'], $args['user_daily_micros'], $args['user_requests_per_minute'], $args['allow_unknown_price'] );

		$this->settings->replace(
			BudgetConfigStore::OPTION,
			$args['version'],
			static fn(): array => $config->to_storage(),
			'ai_budgets_updated',
			$user,
			static function () use ( $config ): void {
				( new BudgetConfigStore() )->save( $config );
			}
		);

		return $this->budgets();
	}

	/**
	 * Replaces the price list. Prices of a provider that is not configured now are kept unless the
	 * list names that provider, so editing what is on screen never drops them.
	 *
	 * @param array<string, mixed> $args Validated list.
	 * @param int                  $user Acting user.
	 * @return array<string, mixed>
	 * @throws RestError When a date is wrong or a model is listed twice.
	 */
	private function put_prices( array $args, int $user ): array {
		$stored = array();

		foreach ( $args['prices'] as $entry ) {
			try {
				new Price( $entry['input'], $entry['output'], $entry['date'] );
			} catch ( InvalidArgumentException $error ) {
				/* translators: %s: which value is wrong, in English. */
				throw new RestError( 'aiw_invalid_request', sprintf( __( 'A value is not valid: %s', 'aiw-platform' ), $error->getMessage() ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
			}

			if ( isset( $stored[ $entry['adapter'] ][ $entry['provider'] ][ $entry['model'] ] ) ) {
				throw new RestError( 'aiw_invalid_request', __( 'A model is listed twice.', 'aiw-platform' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
			}

			$stored[ $entry['adapter'] ][ $entry['provider'] ][ $entry['model'] ] = array(
				'input'  => $entry['input'],
				'output' => $entry['output'],
				'date'   => $entry['date'],
			);
		}

		$offered = array();

		foreach ( ModelResolver::from_options( $this->adapters )->catalogue() as $model ) {
			$offered[ $model->adapter ][ $model->provider ] = true;
		}

		$this->settings->replace(
			self::PRICES_OPTION,
			$args['version'],
			static function ( array $before ) use ( $stored, $offered ): array {
				foreach ( $before as $adapter => $providers ) {
					foreach ( is_array( $providers ) ? $providers : array() as $provider => $models ) {
						if ( ! isset( $offered[ $adapter ][ $provider ] ) && ! isset( $stored[ $adapter ][ $provider ] ) ) {
							$stored[ $adapter ][ $provider ] = $models;
						}
					}
				}

				return $stored;
			},
			'ai_prices_updated',
			$user
		);

		return $this->prices();
	}

	/**
	 * One short request through the gateway, as the caller.
	 *
	 * @param array<string, mixed> $args Input and optional idempotency key.
	 * @param int                  $user Acting user.
	 * @return array<string, mixed>
	 */
	private function test_request( array $args, int $user ): array {
		$task   = self::test_task();
		$result = $this->gateway->run(
			new AiRequest(
				taskId: $task->id,
				userId: $user,
				instructions: 'Reply briefly.',
				input: $args['input'],
				maxOutputTokens: $task->defaultMaxOutputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				idempotencyKey: $args['idempotency_key'] ?? null
			)
		);

		return array(
			'request_uuid' => $result->requestUuid, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'output'       => $result->output,
			'verified'     => $result->verified,
			'provider'     => $result->provider,
			'model'        => $result->model,
			'usage'        => null === $result->usage ? null : array(
				'input_tokens'   => $result->usage->inputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'output_tokens'  => $result->usage->outputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'thought_tokens' => $result->usage->thoughtTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			),
			'cost_micros'  => $result->costMicros, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'cost_source'  => $result->costSource->value, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'attempts'     => $result->attempts,
			'warnings'     => $result->warnings,
		);
	}

	/**
	 * A page of attempts, newest first. No prompt, output, manifest or resolution note.
	 *
	 * @param array<string, mixed> $args Page.
	 * @return WP_REST_Response
	 * @throws RuntimeException When the ledger cannot be read.
	 */
	private function requests( array $args ): WP_REST_Response {
		global $wpdb;

		$page     = $args['page'] ?? 1;
		$per_page = $args['per_page'] ?? 20;
		$table    = $wpdb->prefix . 'aiw_ai_requests';
		$total    = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
		$rows     = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
			$wpdb->prepare(
				'SELECT ' . self::REQUEST_COLUMNS . ' FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A constant column list.
				$table,
				$per_page,
				( $page - 1 ) * $per_page
			),
			ARRAY_A
		);

		if ( null === $total || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'The request ledger cannot be read.' );
		}

		$numbers = array( 'id', 'attempt_no', 'user_id', 'cost_micros', 'input_tokens', 'output_tokens', 'latency_ms' );

		foreach ( $rows as &$row ) {
			foreach ( $numbers as $column ) {
				$row[ $column ] = null === $row[ $column ] ? null : (int) $row[ $column ];
			}

			$row['blocking'] = '1' === (string) $row['blocking'];
		}
		unset( $row );

		$response = new WP_REST_Response( $rows );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( (int) $total / $per_page ) );

		return $response;
	}

	/**
	 * Resolves a blocking attempt through the resolver, which checks, locks and audits.
	 *
	 * @param array<string, mixed> $args Attempt, resolution, note and final cost.
	 * @param int                  $user Acting user.
	 * @return array<string, mixed>
	 * @throws RestError When nothing blocks under that id, or the arguments do not fit the attempt.
	 */
	private function resolve( array $args, int $user ): array {
		$id       = (int) $args['id'];
		$blocking = array_column( $this->ledger->blocking_attempts(), 'id' );

		if ( ! in_array( $id, $blocking, true ) ) {
			throw new RestError( 'aiw_not_found', __( 'There is no blocking attempt with this id.', 'aiw-platform' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
		}

		try {
			$result = $this->resolver->resolve( $id, $user, ResolutionKind::from( $args['resolution'] ), $args['note'], $args['final_cost_micros'] ?? null );
		} catch ( InvalidArgumentException $error ) {
			// The resolver's messages are fixed sentences about the arguments.
			/* translators: %s: which value is wrong, in English. */
			throw new RestError( 'aiw_invalid_request', sprintf( __( 'A value is not valid: %s', 'aiw-platform' ), $error->getMessage() ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
		}

		return array(
			'attempt_id'         => $result->attempt_id,
			'resolution'         => $result->resolution->value,
			'old_cost_micros'    => $result->old_cost_micros,
			'new_cost_micros'    => $result->new_cost_micros,
			'remaining_blocking' => $result->remaining_blocking,
			'unlocked'           => $result->unlocked,
		);
	}

	/**
	 * Each provider's warning and whether this user accepted its current revision.
	 *
	 * @param int $user User.
	 * @return array<string, mixed>
	 */
	private function disclosure_state( int $user ): array {
		$warnings = array();

		foreach ( ModelResolver::from_options( $this->adapters )->providers() as list( $adapter, $provider ) ) {
			$warning = $this->adapters->get( $adapter )?->warning( $provider );

			if ( null !== $warning ) {
				$warnings[] = array(
					'adapter'      => $adapter,
					'provider'     => $provider,
					'text'         => $warning->text,
					'revision'     => $warning->revision,
					'acknowledged' => $this->disclosure->acknowledged( $user, $adapter, $provider, $warning->revision ),
				);
			}
		}

		return array(
			'acknowledged' => ! in_array( false, array_column( $warnings, 'acknowledged' ), true ),
			'warnings'     => $warnings,
		);
	}

	/**
	 * Accepts one provider's warning, only in the revision the caller was shown.
	 *
	 * @param array<string, mixed> $args Adapter, provider and revision.
	 * @param int                  $user Acting user.
	 * @return array<string, mixed>
	 * @throws RestError When there is no such warning, or it changed.
	 */
	private function acknowledge( array $args, int $user ): array {
		foreach ( $this->disclosure_state( $user )['warnings'] as $warning ) {
			if ( $warning['adapter'] !== $args['adapter'] || $warning['provider'] !== $args['provider'] ) {
				continue;
			}

			if ( $warning['revision'] !== $args['revision'] ) {
				throw new RestError( 'aiw_conflict', __( 'The warning has changed. Read it again before accepting.', 'aiw-platform' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
			}

			$this->disclosure->acknowledge( $user, $warning['adapter'], $warning['provider'], $warning['revision'] );

			return $this->disclosure_state( $user );
		}

		throw new RestError( 'aiw_not_found', __( 'There is no warning for this provider.', 'aiw-platform' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
	}


	/**
	 * Schema of PUT /ai/policy.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function policy_args(): array {
		$id     = array(
			'type'      => 'string',
			'required'  => true,
			'minLength' => 1,
		);
		$policy = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'models'          => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'adapter'  => $id,
							'provider' => $id,
							'model'    => $id,
						),
					),
				),
				'max_cost_micros' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
		);
		$levels = array(
			'type'                 => 'object',
			'additionalProperties' => $policy,
		);

		return array(
			'version' => $id,
			'global'  => $policy,
			'studios' => $levels,
			'tasks'   => $levels,
		);
	}

	/**
	 * Schema of POST /ai/disclosure/acknowledge.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function acknowledge_args(): array {
		$id = array(
			'type'      => 'string',
			'required'  => true,
			'minLength' => 1,
		);

		return array(
			'adapter'  => $id,
			'provider' => $id,
			'revision' => $id,
		);
	}

	/**
	 * Schema of PUT /ai/budgets.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function budget_args(): array {
		$optional = array(
			'type'    => array( 'integer', 'null' ),
			'minimum' => 0,
		);

		return array(
			'version'                  => array(
				'type'     => 'string',
				'required' => true,
			),
			'site_monthly_micros'      => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 0,
			),
			'user_daily_micros'        => $optional,
			'user_requests_per_minute' => $optional,
			'allow_unknown_price'      => array(
				'type'     => 'boolean',
				'required' => true,
			),
		);
	}

	/**
	 * Schema of PUT /ai/prices.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function price_args(): array {
		$id    = array(
			'type'      => 'string',
			'required'  => true,
			'minLength' => 1,
		);
		$money = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 0,
		);

		return array(
			'version' => $id,
			'prices'  => array(
				'type'     => 'array',
				'required' => true,
				'items'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'adapter'  => $id,
						'provider' => $id,
						'model'    => $id,
						'input'    => $money,
						'output'   => $money,
						'date'     => $id,
					),
				),
			),
		);
	}

	/**
	 * Schema of POST /ai/test-requests.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function test_args(): array {
		return array(
			'input'           => array(
				'type'      => 'string',
				'required'  => true,
				'minLength' => 1,
				'maxLength' => 2000,
			),
			'idempotency_key' => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 191,
			),
		);
	}

	/**
	 * Schema of GET /ai/requests.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function page_args(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 1000000,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
			),
		);
	}

	/**
	 * Schema of the resolve route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function resolve_args(): array {
		return array(
			'id'                => array( 'type' => 'integer' ),
			'resolution'        => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array_column( ResolutionKind::cases(), 'value' ),
			),
			'note'              => array(
				'type'     => 'string',
				'required' => true,
			),
			'final_cost_micros' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
		);
	}
}
