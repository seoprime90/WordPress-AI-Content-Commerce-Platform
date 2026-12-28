<?php
/**
 * Separate PHP worker process with its own database connection for budget concurrency tests.
 *
 * Usage: php budget-worker.php reserve|f1|idempotent|fake <start_time> <worker_id> [<extra>]
 *
 * @package Aiw
 */

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\ReservationRequest;
use Aiw\Gateway\Budget\SettlementInput;

$_SERVER['HTTP_HOST'] = 'example.test';

require __DIR__ . '/wp-tests-config.php';
require ABSPATH . 'wp-settings.php';
require dirname( __DIR__, 2 ) . '/plugin/src/Autoloader.php';
Aiw\Autoloader::register( dirname( __DIR__, 2 ) . '/plugin/src/' );

list( , $aiw_mode, $aiw_start, $aiw_worker_id ) = $argv;
$aiw_extra                                      = $argv[4] ?? '';

// Fixed timestamp so all workers target the exact same period keys.
$aiw_fixed_now = gmmktime( 12, 0, 0, 12, 15, 2026 );
$aiw_ledger    = new BudgetLedger(
	new BudgetConfigStore(),
	new CostCalculator(),
	new LedgerTransaction(),
	new PeriodClock(
		static fn(): int => $aiw_fixed_now,
		static fn(): DateTimeZone => new DateTimeZone( 'UTC' )
	)
);

$aiw_price = new Price( 1000000, 1000000, '2026-12-01' );

// Synchronize start across all processes.
while ( microtime( true ) < (float) $aiw_start ) {
	usleep( 1000 );
}

try {
	if ( 'fake' === $aiw_mode ) {
		$aiw_req = new ReservationRequest(
			'fake-' . $aiw_worker_id,
			1,
			'core',
			new AiRequest( 'content.draft', 2, '', '', 1000 ),
			new ModelInfo( 'fake', 'fake', 'primary', array( 'text_generation' ) ),
			false,
			null
		);
		$aiw_res = $aiw_ledger->reserve( $aiw_req );
		$aiw_ls  = $aiw_ledger->acquire_and_mark_sent( $aiw_res, 30 );
		usleep( 50000 );
		$aiw_set = $aiw_ledger->settle( $aiw_ls, SettlementInput::succeeded( null, 50 ) );
		echo $aiw_set->applied ? 'ok' : 'not_applied';
		exit( 0 );
	}

	$aiw_idem = 'idempotent' === $aiw_mode ? $aiw_extra : null;
	$aiw_req  = new ReservationRequest(
		$aiw_mode . '-' . $aiw_worker_id,
		1,
		'core',
		new AiRequest( 'content.draft', 2, '', '', 1000, idempotencyKey: $aiw_idem ),
		new ModelInfo( 'ai-client', 'provider', 'model-a', array( 'text_generation' ), $aiw_price ),
		true,
		$aiw_price
	);

	$aiw_res = $aiw_ledger->reserve( $aiw_req );

	if ( 'reserve' === $aiw_mode || 'idempotent' === $aiw_mode ) {
		echo 'reserved:' . (int) $aiw_res->attempt_id;
		exit( 0 );
	}

	if ( 'f1' === $aiw_mode ) {
		$aiw_lease = $aiw_ledger->acquire_and_mark_sent( $aiw_res, 30 );
		// Hold the lock briefly so all sibling processes collide against the active lock.
		usleep( 600000 );
		echo 'sent:' . (int) $aiw_lease->attempt_id();
		exit( 0 );
	}

	echo 'unknown_mode';
	exit( 2 );
} catch ( GatewayError $aiw_error ) {
	echo 'error:' . esc_html( $aiw_error->error->value );
	exit( 0 );
} catch ( Throwable $aiw_thrown ) {
	echo 'exception:' . esc_html( get_class( $aiw_thrown ) . ':' . $aiw_thrown->getMessage() );
	exit( 1 );
}
