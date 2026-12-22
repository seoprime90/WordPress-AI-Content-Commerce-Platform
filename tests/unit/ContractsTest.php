<?php
/**
 * Data objects refuse impossible values.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\AiResult;
use Aiw\Contracts\Ai\CostEstimate;
use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobOutcome;
use Aiw\Contracts\Jobs\JobOutcomeType;
use Aiw\Contracts\Jobs\JobState;
use Aiw\Contracts\Jobs\JobStatus;
use Aiw\Contracts\Settings\SettingField;
use Aiw\Contracts\Settings\SettingsSchema;
use Aiw\Contracts\Settings\SettingType;
use Aiw\Contracts\Skills\SkillContext;
use Aiw\Core\Skills\NullSkillResolver;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Covers the data objects in Aiw\Contracts.
 */
final class ContractsTest extends TestCase {

	/**
	 * Constructions that must fail.
	 *
	 * @return array<string, array{callable}>
	 */
	public static function impossible(): array {
		return array(
			'request without task'      => array( static fn() => new AiRequest( '', 1, 'i', 'x', 10 ) ),
			'request for negative user' => array( static fn() => new AiRequest( 't', -1, 'i', 'x', 10 ) ),
			'request without limit'     => array( static fn() => new AiRequest( 't', 1, 'i', 'x', 0 ) ),
			'JSON without schema'       => array( static fn() => new AiRequest( 't', 1, 'i', 'x', 10, OutputKind::Json ) ),
			'empty idempotency key'     => array( static fn() => new AiRequest( 't', 1, 'i', 'x', 10, idempotencyKey: '' ) ),
			'negative price'            => array( static fn() => new Price( -1, 0, '2026-12-22' ) ),
			'price in another currency' => array( static fn() => new Price( 1, 1, '2026-12-22', 'EUR' ) ),
			'undated price'             => array( static fn() => new Price( 1, 1, 'today' ) ),
			'model without provider'    => array( static fn() => new ModelInfo( 'a', '', 'm', array() ) ),
			'task without limit'        => array( static fn() => new TaskDefinition( 't', 'm', array(), OutputKind::Text, 0, false ) ),
			'negative tokens'           => array( static fn() => new TokenUsage( -1, 0 ) ),
			'thought above output'      => array( static fn() => new TokenUsage( 1, 1, 2 ) ),
			'negative estimate'         => array( static fn() => new CostEstimate( -1 ) ),
			'result without attempts'   => array( static fn() => new AiResult( 'u', 'o', 'p', 'm', null, null, CostSource::Unknown, 0 ) ),
			'negative delay'            => array( static fn() => JobOutcome::retryAfter( -1 ) ),
			'job attempt zero'          => array( static fn() => new JobContext( 'u', 't', array(), null, 0 ) ),
			'progress over 100'         => array( static fn() => new JobStatus( 'u', 't', JobState::Running, null, 1, 101 ) ),
			'object without id'         => array( static fn() => new ObjectRef( 'post', '' ) ),
			'unnamed setting'           => array( static fn() => new SettingField( '', SettingType::Text, '' ) ),
			'duplicate setting'         => array( static fn() => new SettingsSchema( new SettingField( 'a', SettingType::Text, '' ), new SettingField( 'a', SettingType::Integer, 1 ) ) ),
		);
	}

	/**
	 * Each impossible value is refused.
	 *
	 * @dataProvider impossible
	 *
	 * @param callable $build Constructs the object.
	 */
	public function test_refuses( callable $build ): void {
		$this->expectException( InvalidArgumentException::class );
		$build();
	}

	/**
	 * The job statuses are exactly the five approved ones (D2).
	 */
	public function test_job_states_are_the_approved_five(): void {
		$this->assertSame( array( 'queued', 'running', 'succeeded', 'failed', 'cancelled' ), array_column( JobState::cases(), 'value' ) );
		$this->assertSame( array( false, false, true, true, true ), array_map( static fn( JobState $s ) => $s->isFinal(), JobState::cases() ) );
	}

	/**
	 * Each outcome carries what the queue needs.
	 */
	public function test_job_outcomes(): void {
		$this->assertSame( JobOutcomeType::Done, JobOutcome::done()->type );
		$this->assertSame( array( 'page' => 2 ), JobOutcome::continueFrom( array( 'page' => 2 ) )->cursor );
		$this->assertSame( 30, JobOutcome::retryAfter( 30 )->delaySeconds );
		$this->assertSame( JobOutcomeType::Defer, JobOutcome::deferFor( 5 )->type );
		$this->assertSame( 'gone', JobOutcome::fail( 'gone' )->reason );
	}

	/**
	 * AI output is never marked as verified.
	 */
	public function test_results_are_unverified(): void {
		$result = new AiResult( 'u', 'o', 'p', 'm', null, null, CostSource::Unknown, 1 );
		$this->assertFalse( $result->verified );
	}

	/**
	 * Public error codes are stable.
	 */
	public function test_gateway_error_codes(): void {
		foreach ( GatewayErrorCode::cases() as $case ) {
			$this->assertStringStartsWith( 'aiw_', $case->value );
		}
	}

	/**
	 * With the Skills module off, resolution is empty.
	 */
	public function test_null_skill_resolver(): void {
		$resolved = ( new NullSkillResolver() )->resolve( new SkillContext( 'content.draft', 'fa' ) );
		$this->assertSame( '', $resolved->instructions );
		$this->assertSame( array(), $resolved->versions );
		$this->assertSame( hash( 'sha256', '' ), $resolved->checksum );
	}
}
