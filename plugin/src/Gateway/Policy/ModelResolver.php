<?php
/**
 * Picks the models for a task.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Policy;

use Aiw\Contracts\Ai\AdapterRegistry;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TaskDefinition;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a task's policy (task, then studio, then global), keeps the models that are configured
 * and capable, and puts our price on each.
 *
 * The most specific level that exists wins as a whole; levels are never merged. A level that exists
 * but cannot be read refuses the task, so a mistake never hands it to another, maybe dearer, model.
 * Nothing is chosen automatically: without a policy there is no model.
 *
 * Stored shapes:
 * aiw_ai_policy: tasks[task id], studios[module id] and global, each
 *   array( 'models' => list of array( adapter, provider, model ), 'max_cost_micros' => int, optional ).
 * aiw_ai_prices: [adapter][provider][model] = array( 'input' => int, 'output' => int, 'date' => 'Y-m-d' ),
 *   micro-dollars per million tokens (a currency other than USD makes it unreadable).
 */
final class ModelResolver {

	/**
	 * Creates the resolver from stored values, which are checked here.
	 *
	 * @param AdapterRegistry $adapters Adapters.
	 * @param mixed           $policy   The policy option.
	 * @param mixed           $prices   The price option.
	 */
	public function __construct(
		private readonly AdapterRegistry $adapters,
		private readonly mixed $policy,
		private readonly mixed $prices
	) {
	}

	/**
	 * Creates the resolver from the site's options.
	 *
	 * @param AdapterRegistry $adapters Adapters.
	 * @return self
	 */
	public static function from_options( AdapterRegistry $adapters ): self {
		return new self( $adapters, get_option( 'aiw_ai_policy', array() ), get_option( 'aiw_ai_prices', array() ) );
	}

	/**
	 * The usable models for a task, primary first.
	 *
	 * @param TaskDefinition $task Task.
	 * @return Selection
	 * @throws GatewayError When there is no readable policy, or no model in it can be used.
	 */
	public function resolve( TaskDefinition $task ): Selection {
		$policy  = $this->policy_for( $task );
		$models  = array();
		$offered = array();

		foreach ( $policy['models'] as list( $adapter_id, $provider, $model_id ) ) {
			if ( ! isset( $offered[ $adapter_id ] ) ) {
				$adapter                = $this->adapters->get( $adapter_id );
				$offered[ $adapter_id ] = null !== $adapter && $adapter->isConfigured() ? $adapter->models() : array();
			}

			foreach ( $offered[ $adapter_id ] as $model ) {
				// Exact ids only: a similar model is a different price and a different policy.
				if ( $model->adapter === $adapter_id && $model->provider === $provider && $model->model === $model_id
					&& array() === array_diff( $task->requiredCapabilities, $model->capabilities ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$models[ $adapter_id . "\n" . $provider . "\n" . $model_id ] = $this->priced( $model );
					break;
				}
			}
		}

		if ( array() === $models ) {
			throw new GatewayError( GatewayErrorCode::NoModel, 'No model in the policy is configured and able to do this task.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A code and a fixed message.
		}

		return new Selection( array_values( $models ), $policy['max_cost_micros'] );
	}

	/**
	 * Every (adapter, provider) any readable policy names: the only places content can be sent.
	 * Reads the policy alone, so it makes no provider call.
	 *
	 * @return array<int, array{string, string}>
	 */
	public function providers(): array {
		$all    = is_array( $this->policy ) ? $this->policy : array();
		$stored = array( $all['global'] ?? null );
		$found  = array();

		foreach ( array( 'studios', 'tasks' ) as $level ) {
			$stored = array_merge( $stored, array_values( is_array( $all[ $level ] ?? null ) ? $all[ $level ] : array() ) );
		}

		foreach ( $stored as $policy ) {
			foreach ( $this->read( $policy )['models'] ?? array() as list( $adapter, $provider ) ) {
				$found[ "$adapter:$provider" ] = array( $adapter, $provider );
			}
		}

		return array_values( $found );
	}

	/**
	 * Every model of every configured adapter, with our price.
	 *
	 * @return ModelInfo[]
	 */
	public function catalogue(): array {
		$models = array();

		foreach ( $this->adapters->all() as $adapter ) {
			if ( $adapter->isConfigured() ) {
				foreach ( $adapter->models() as $model ) {
					$models[] = $this->priced( $model );
				}
			}
		}

		return $models;
	}

	/**
	 * The policy of the most specific level that has one, checked.
	 *
	 * @param TaskDefinition $task Task.
	 * @return array{models: array<int, array{string, string, string}>, max_cost_micros: int|null}
	 * @throws GatewayError When no level has one, or the one that does cannot be read.
	 */
	private function policy_for( TaskDefinition $task ): array {
		$all    = is_array( $this->policy ) ? $this->policy : array();
		$levels = array(
			array( array_key_exists( 'tasks', $all ) ? $all['tasks'] : array(), $task->id ),
			array( array_key_exists( 'studios', $all ) ? $all['studios'] : array(), $task->module ),
			array( $all, 'global' ),
		);

		foreach ( $levels as list( $level, $key ) ) {
			if ( is_array( $level ) && ! array_key_exists( $key, $level ) ) {
				continue;
			}

			$policy = is_array( $level ) ? $this->read( $level[ $key ] ) : null;

			if ( null === $policy ) {
				throw new GatewayError( GatewayErrorCode::NoPolicy, 'The AI policy for this task cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A code and a fixed message.
			}

			return $policy;
		}

		throw new GatewayError( GatewayErrorCode::NoPolicy, 'No AI policy covers this task.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A code and a fixed message.
	}

	/**
	 * One stored policy, or null when any part of it is wrong.
	 *
	 * @param mixed $stored Stored value.
	 * @return array{models: array<int, array{string, string, string}>, max_cost_micros: int|null}|null
	 */
	private function read( mixed $stored ): ?array {
		$entries = is_array( $stored ) ? ( $stored['models'] ?? null ) : null;
		$limit   = is_array( $stored ) ? ( $stored['max_cost_micros'] ?? null ) : null;

		if ( ! is_array( $entries ) || array() === $entries || ! array_is_list( $entries ) || ( null !== $limit && ( ! is_int( $limit ) || $limit < 0 ) ) ) {
			return null;
		}

		$models = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				return null;
			}

			$ids = array( $entry['adapter'] ?? null, $entry['provider'] ?? null, $entry['model'] ?? null );

			if ( array_filter( $ids, static fn ( $id ): bool => is_string( $id ) && '' !== $id ) !== $ids ) {
				return null;
			}

			$models[] = $ids;
		}

		return array(
			'models'          => $models,
			'max_cost_micros' => $limit,
		);
	}

	/**
	 * The model with our price. A stored entry replaces what the adapter reports, and a wrong entry
	 * makes the price unknown instead of bringing the replaced one back.
	 *
	 * @param ModelInfo $model Model as the adapter offers it.
	 * @return ModelInfo
	 */
	private function priced( ModelInfo $model ): ModelInfo {
		$entry = $this->prices;
		$price = null;

		foreach ( array( $model->adapter, $model->provider, $model->model ) as $key ) {
			if ( ! is_array( $entry ) ) {
				break;
			}

			if ( ! array_key_exists( $key, $entry ) ) {
				return $model;
			}

			$entry = $entry[ $key ];
		}

		if ( is_array( $entry ) && is_int( $entry['input'] ?? null ) && is_int( $entry['output'] ?? null ) && is_string( $entry['date'] ?? null ) && 'USD' === ( $entry['currency'] ?? 'USD' ) ) {
			try {
				$price = new Price( $entry['input'], $entry['output'], $entry['date'] );
			} catch ( InvalidArgumentException ) {
				$price = null;
			}
		}

		return new ModelInfo( $model->adapter, $model->provider, $model->model, $model->capabilities, $price );
	}
}
