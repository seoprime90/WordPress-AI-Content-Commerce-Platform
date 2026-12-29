<?php
/**
 * Policy and prices as WordPress stores them.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Gateway\AdapterList;
use Aiw\Gateway\Policy\ModelResolver;
use Aiw\Tests\Fixtures\Ai\FakeAdapter;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/Ai/CrashPoint.php';
require_once dirname( __DIR__ ) . '/fixtures/Ai/SimulatedCrash.php';
require_once dirname( __DIR__ ) . '/fixtures/Ai/FakeAdapter.php';

/**
 * Covers ModelResolver::from_options().
 */
final class ModelResolverTest extends WP_UnitTestCase {

	/**
	 * Options keep their types through the database, so limits and prices stay integers.
	 */
	public function test_reads_the_stored_options(): void {
		update_option(
			'aiw_ai_policy',
			array(
				'global' => array(
					'models'          => array(
						array(
							'adapter'  => 'fake',
							'provider' => 'fake',
							'model'    => 'primary',
						),
					),
					'max_cost_micros' => 900,
				),
			),
			false
		);
		update_option(
			'aiw_ai_prices',
			array(
				'fake' => array(
					'fake' => array(
						'primary' => array(
							'input'  => 1,
							'output' => 2,
							'date'   => '2026-12-01',
						),
					),
				),
			),
			false
		);
		wp_cache_flush();

		$adapters = new AdapterList();
		$adapters->add( new FakeAdapter() );

		$selection = ModelResolver::from_options( $adapters )->resolve(
			new TaskDefinition( 'demo.write', 'demo', array( 'text_generation' ), OutputKind::Text, 100, false )
		);

		$this->assertSame( 900, $selection->max_cost_micros );
		$this->assertSame( 2, $selection->models[0]->price->outputMicrosPerMillion );
	}
}
