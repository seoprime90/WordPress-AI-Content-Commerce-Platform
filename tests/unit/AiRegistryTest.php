<?php
/**
 * The task and adapter registries.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\ProviderAdapter;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Gateway\AdapterList;
use Aiw\Gateway\TaskList;
use Aiw\Tests\Fixtures\Ai\FakeAdapter;
use InvalidArgumentException;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;

/**
 * Covers TaskList and AdapterList.
 */
final class AiRegistryTest extends TestCase {

	/**
	 * Task is found by id.
	 */
	public function test_task_is_found_by_id(): void {
		$tasks = new TaskList();
		$task  = $this->task( 'demo.write' );
		$tasks->add( $task );
		$tasks->add( $this->task( 'demo.other' ) );

		$this->assertSame( $task, $tasks->get( 'demo.write' ) );
	}

	/**
	 * Unknown task is refused.
	 */
	public function test_unknown_task_is_refused(): void {
		$this->expectException( OutOfBoundsException::class );
		( new TaskList() )->get( 'demo.missing' );
	}

	/**
	 * Task cannot be replaced.
	 */
	public function test_task_cannot_be_replaced(): void {
		$tasks = new TaskList();
		$tasks->add( $this->task( 'demo.write' ) );

		$this->expectException( InvalidArgumentException::class );
		$tasks->add( $this->task( 'demo.write' ) );
	}

	/**
	 * Adapter is resolved by the model it offers.
	 */
	public function test_adapter_is_resolved_by_the_model_it_offers(): void {
		$adapters = new AdapterList();
		$fake     = new FakeAdapter();
		$adapters->add( $fake );

		$this->assertSame( $fake, $adapters->get( $fake->models()[0]->adapter ) );
		$this->assertNull( $adapters->get( 'ai-client' ) );
	}

	/**
	 * Adapter cannot be replaced.
	 */
	public function test_adapter_cannot_be_replaced(): void {
		$adapters = new AdapterList();
		$adapters->add( new FakeAdapter() );

		$this->expectException( InvalidArgumentException::class );
		$adapters->add( new FakeAdapter() );
	}

	/**
	 * An adapter without an id is refused.
	 */
	public function test_adapter_needs_an_id(): void {
		$nameless = $this->createStub( ProviderAdapter::class );
		$nameless->method( 'id' )->willReturn( '' );

		$this->expectException( InvalidArgumentException::class );
		( new AdapterList() )->add( $nameless );
	}

	/**
	 * A task.
	 *
	 * @param string $id Task id.
	 */
	private function task( string $id ): TaskDefinition {
		return new TaskDefinition( $id, 'demo', array( 'text_generation' ), OutputKind::Text, 100, false );
	}
}
