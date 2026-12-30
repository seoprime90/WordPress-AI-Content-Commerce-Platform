<?php
/**
 * A separate PHP process for the interruption gate (AIW-901).
 *
 * Usage: php interrupt-worker.php <mode> <start_time> <argument>
 *   hang   reserved|sent|settling  stops at that point and waits to be killed
 *   settle <base64 lease>          settles the given lease
 *   recover                        runs recovery after every deadline has passed
 *   loop   <rounds>                reserves, sends and settles, one round after another
 *
 * @package Aiw
 */

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\Recovery;
use Aiw\Gateway\Budget\ReservationRequest;
use Aiw\Gateway\Budget\SettlementInput;

$_SERVER['HTTP_HOST'] = 'example.test';

require __DIR__ . '/wp-tests-config.php';
require ABSPATH . 'wp-settings.php';
require dirname( __DIR__, 2 ) . '/plugin/src/Autoloader.php';
Aiw\Autoloader::register( dirname( __DIR__, 2 ) . '/plugin/src/' );

list( , $aiw_mode, $aiw_start ) = $argv;
$aiw_argument                   = $argv[3] ?? '';

// The same fixed day as the parent; recovery runs an hour later, past every deadline.
$aiw_now    = gmmktime( 12, 0, 0, 12, 15, 2026 ) + ( 'recover' === $aiw_mode ? 3600 : 0 );
$aiw_clock  = new PeriodClock(
	static fn(): int => $aiw_now,
	static fn(): DateTimeZone => new DateTimeZone( 'UTC' )
);
$aiw_ledger = new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), new LedgerTransaction(), $aiw_clock );
$aiw_price  = new Price( 1000000, 1000000, '2026-12-01' );

$aiw_request = static fn( string $uuid ): ReservationRequest => new ReservationRequest(
	$uuid,
	1,
	'core',
	new AiRequest( 'content.draft', 2, '', '', 1000 ),
	new ModelInfo( 'ai-client', 'provider', 'model-a', array( 'text_generation' ), $aiw_price ),
	true,
	$aiw_price
);

// Tells the parent the point is reached, then waits to be killed.
$aiw_wait = static function (): void {
	echo "ready\n";
	flush();
	sleep( 60 );
	exit( 3 );
};

while ( microtime( true ) < (float) $aiw_start ) {
	usleep( 1000 );
}

try {
	switch ( $aiw_mode ) {
		case 'hang':
			$aiw_reservation = $aiw_ledger->reserve( $aiw_request( 'killed-' . $aiw_argument ) );

			if ( 'reserved' === $aiw_argument ) {
				$aiw_wait();
			}

			$aiw_lease = $aiw_ledger->acquire_and_mark_sent( $aiw_reservation, 30 );

			if ( 'sent' === $aiw_argument ) {
				$aiw_wait();
			}

			// "settling": every settlement statement has run, the commit has not.
			add_filter(
				'query',
				static function ( string $query ) use ( $aiw_wait ): string {
					if ( 'COMMIT' === $query ) {
						$aiw_wait();
					}

					return $query;
				}
			);
			$aiw_ledger->settle( $aiw_lease, SettlementInput::succeeded( new TokenUsage( 10, 10 ), 1 ) );
			exit( 4 );

		case 'settle':
			$aiw_lease = unserialize( base64_decode( $aiw_argument ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- A test's own object.
			$aiw_done  = $aiw_ledger->settle( $aiw_lease, SettlementInput::succeeded( new TokenUsage( 1000, 500 ), 1 ) );
			echo $aiw_done->applied ? 'applied' : 'ignored';
			exit( 0 );

		case 'recover':
			( new Recovery( new LedgerTransaction(), $aiw_clock ) )->run();
			echo 'recovered';
			exit( 0 );

		case 'loop':
			global $wpdb;

			$aiw_done = 0;

			for ( $aiw_round = 0; $aiw_round < (int) $aiw_argument; $aiw_round++ ) {
				try {
					$aiw_lease = $aiw_ledger->acquire_and_mark_sent( $aiw_ledger->reserve( $aiw_request( getmypid() . '-' . $aiw_round ) ), 30 );
				} catch ( GatewayError $aiw_error ) {
					if ( GatewayErrorCode::Busy === $aiw_error->error ) {
						usleep( random_int( 1000, 20000 ) );
						continue;
					}

					if ( GatewayErrorCode::Budget === $aiw_error->error ) {
						break;
					}

					throw $aiw_error;
				}

				// The moment the provider is being called: ours must be the only sent attempt.
				$aiw_sent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state = 'sent'", $wpdb->prefix . 'aiw_ai_requests' ) );

				if ( 1 !== $aiw_sent ) {
					echo esc_html( 'overlap:' . $aiw_sent );
					exit( 1 );
				}

				usleep( random_int( 1000, 5000 ) );

				if ( ! $aiw_ledger->settle( $aiw_lease, SettlementInput::succeeded( new TokenUsage( 100, 100 ), 1 ) )->applied ) {
					echo 'not_applied';
					exit( 1 );
				}

				++$aiw_done;
			}

			echo esc_html( 'done:' . $aiw_done );
			exit( 0 );
	}

	echo 'unknown_mode';
	exit( 2 );
} catch ( Throwable $aiw_thrown ) {
	echo esc_html( 'exception:' . get_class( $aiw_thrown ) . ':' . $aiw_thrown->getMessage() );
	exit( 1 );
}
