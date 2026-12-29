<?php
/**
 * Policy precedence, model filtering and prices.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Gateway\AdapterList;
use Aiw\Gateway\Policy\ModelResolver;
use Aiw\Gateway\Policy\Selection;
use Aiw\Tests\Fixtures\Ai\FakeAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Table tests for ModelResolver.
 */
final class ModelResolverTest extends TestCase {

	/**
	 * Which levels exist, and whose model must win.
	 *
	 * @return array<string, array{string[], string}>
	 */
	public static function precedence(): array {
		return array(
			'task over all'      => array( array( 'task', 'studio', 'global' ), 'primary' ),
			'task over global'   => array( array( 'task', 'global' ), 'primary' ),
			'studio over global' => array( array( 'studio', 'global' ), 'fallback' ),
			'global alone'       => array( array( 'global' ), 'primary' ),
			'studio alone'       => array( array( 'studio' ), 'fallback' ),
		);
	}

	/**
	 * The most specific level wins.
	 *
	 * @dataProvider precedence
	 * @param string[] $levels   Levels that exist.
	 * @param string   $expected Model id.
	 */
	public function test_precedence( array $levels, string $expected ): void {
		$all    = array(
			'task'   => array( 'tasks' => array( 'demo.write' => $this->policy( 'primary' ) ) ),
			'studio' => array( 'studios' => array( 'demo' => $this->policy( 'fallback' ) ) ),
			'global' => array( 'global' => $this->policy( 'primary' ) ),
		);
		$policy = array_merge( ...array_values( array_intersect_key( $all, array_flip( $levels ) ) ) );

		$this->assertSame( array( $expected ), $this->ids( $this->resolve( $policy ) ) );
	}

	/**
	 * Primary and fallbacks keep their order; unusable and repeated entries drop out.
	 */
	public function test_order_and_filtering(): void {
		$policy = array( 'global' => $this->policy( 'gone', 'fallback', 'primary', 'fallback' ) );

		$policy['global']['models'][]        = array(
			'adapter'  => 'absent',
			'provider' => 'fake',
			'model'    => 'primary',
		);
		$policy['global']['max_cost_micros'] = 500;

		$selection = $this->resolve( $policy );

		$this->assertSame( array( 'fallback', 'primary' ), $this->ids( $selection ) );
		$this->assertSame( 500, $selection->max_cost_micros );
	}

	/**
	 * Policies that must be refused.
	 *
	 * @return array<string, array{mixed, GatewayErrorCode}>
	 */
	public static function refused(): array {
		$good = array(
			'models' => array(
				array(
					'adapter'  => 'fake',
					'provider' => 'fake',
					'model'    => 'primary',
				),
			),
		);

		return array(
			'nothing stored'                 => array( false, GatewayErrorCode::NoPolicy ),
			'other task only'                => array( array( 'tasks' => array( 'x.y' => $good ) ), GatewayErrorCode::NoPolicy ),
			'broken task does not fall back' => array(
				array(
					'tasks'  => array( 'demo.write' => 'x' ),
					'global' => $good,
				),
				GatewayErrorCode::NoPolicy,
			),
			'broken level container'         => array(
				array(
					'studios' => 'x',
					'global'  => $good,
				),
				GatewayErrorCode::NoPolicy,
			),
			'empty model list'               => array( array( 'global' => array( 'models' => array() ) ), GatewayErrorCode::NoPolicy ),
			'incomplete entry'               => array( array( 'global' => array( 'models' => array( array( 'adapter' => 'fake' ) ) ) ), GatewayErrorCode::NoPolicy ),
			'negative limit'                 => array( array( 'global' => $good + array( 'max_cost_micros' => -1 ) ), GatewayErrorCode::NoPolicy ),
			'limit that is not a number'     => array( array( 'global' => $good + array( 'max_cost_micros' => '5' ) ), GatewayErrorCode::NoPolicy ),
		);
	}

	/**
	 * A missing or unreadable policy refuses the task.
	 *
	 * @dataProvider refused
	 * @param mixed            $policy Stored policy.
	 * @param GatewayErrorCode $code   Expected error.
	 */
	public function test_refused( mixed $policy, GatewayErrorCode $code ): void {
		$this->assert_error( $code, $policy );
	}

	/**
	 * Unconfigured adapters and models lacking a capability are not used.
	 */
	public function test_no_usable_model(): void {
		$policy = array( 'global' => $this->policy( 'primary' ) );

		$off             = new FakeAdapter();
		$off->configured = false;

		$this->assert_error( GatewayErrorCode::NoModel, $policy, $off );
		$this->assert_error( GatewayErrorCode::NoModel, $policy, null, array( 'text_generation', 'image_generation' ) );
		$this->assert_error( GatewayErrorCode::NoModel, array( 'global' => $this->policy( 'PRIMARY' ) ) );
	}

	/**
	 * A stored price is attached to the exact model; a wrong one leaves the price unknown.
	 */
	public function test_prices(): void {
		$policy = array( 'global' => $this->policy( 'primary', 'fallback' ) );
		$prices = array(
			'fake' => array(
				'fake' => array(
					'primary' => array(
						'input'  => 2000000,
						'output' => 8000000,
						'date'   => '2026-12-01',
					),
				),
			),
		);

		$models = $this->resolve( $policy, $prices )->models;
		$this->assertSame( array( 2000000, 8000000, '2026-12-01' ), array( $models[0]->price->inputMicrosPerMillion, $models[0]->price->outputMicrosPerMillion, $models[0]->price->asOf ) );
		$this->assertNull( $models[1]->price );

		foreach ( array( array( 'input', -1 ), array( 'input', 1.5 ), array( 'output', '8' ), array( 'date', 'today' ) ) as list( $key, $value ) ) {
			$bad                                    = $prices;
			$bad['fake']['fake']['primary'][ $key ] = $value;
			$this->assertNull( $this->resolve( $policy, $bad )->models[0]->price, $key );
		}
	}

	/**
	 * A policy naming fake models.
	 *
	 * @param string ...$models Model ids.
	 * @return array{models: array<int, array<string, string>>}
	 */
	private function policy( string ...$models ): array {
		return array(
			'models' => array_map(
				static fn ( string $model ): array => array(
					'adapter'  => 'fake',
					'provider' => 'fake',
					'model'    => $model,
				),
				$models
			),
		);
	}

	/**
	 * Resolves a demo task.
	 *
	 * @param mixed            $policy   Stored policy.
	 * @param mixed            $prices   Stored prices.
	 * @param FakeAdapter|null $adapter  Adapter.
	 * @param string[]         $requires Required capabilities.
	 */
	private function resolve( mixed $policy, mixed $prices = array(), ?FakeAdapter $adapter = null, array $requires = array( 'text_generation' ) ): Selection {
		$adapters = new AdapterList();
		$adapters->add( $adapter ?? new FakeAdapter() );

		return ( new ModelResolver( $adapters, $policy, $prices ) )->resolve(
			new TaskDefinition( 'demo.write', 'demo', $requires, OutputKind::Text, 100, false )
		);
	}

	/**
	 * Expects one gateway error.
	 *
	 * @param GatewayErrorCode $code     Code.
	 * @param mixed            $policy   Stored policy.
	 * @param FakeAdapter|null $adapter  Adapter.
	 * @param string[]         $requires Required capabilities.
	 */
	private function assert_error( GatewayErrorCode $code, mixed $policy, ?FakeAdapter $adapter = null, array $requires = array( 'text_generation' ) ): void {
		try {
			$this->resolve( $policy, array(), $adapter, $requires );
			$this->fail( 'Not refused.' );
		} catch ( GatewayError $error ) {
			$this->assertSame( $code, $error->error );
		}
	}

	/**
	 * Model ids of a selection.
	 *
	 * @param Selection $selection Selection.
	 * @return string[]
	 */
	private function ids( Selection $selection ): array {
		return array_map( static fn ( ModelInfo $model ): string => $model->model, $selection->models );
	}
}
