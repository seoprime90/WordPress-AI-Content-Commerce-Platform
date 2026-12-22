<?php
/**
 * The only way to run AI in this plugin.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Contract names are camelCase.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

/**
 * The only way to run AI in this plugin.
 */
interface AiGateway {

	/**
	 * Runs a request.
	 *
	 * @param AiRequest $request The request.
	 * @return AiResult The result.
	 * @throws GatewayError When refused or failed.
	 */
	public function run( AiRequest $request ): AiResult;

	/**
	 * Worst-case cost.
	 *
	 * @param AiRequest $request The request.
	 * @return CostEstimate The estimate.
	 */
	public function estimate( AiRequest $request ): CostEstimate;

	/**
	 * Whether a task can run. Never performs a paid check.
	 *
	 * @param string $taskId Task.
	 * @return bool True when it can.
	 */
	public function isAvailable( string $taskId ): bool;
}
