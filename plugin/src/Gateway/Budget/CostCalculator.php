<?php
/**
 * Exact integer micro-dollar cost estimation and settlement arithmetic.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\CostEstimate;
use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TokenUsage;
use InvalidArgumentException;
use OverflowException;

defined( 'ABSPATH' ) || exit;

/**
 * Computes worst-case estimates and actual costs in integer micro-dollars without floating point.
 *
 * Every fractional micro-dollar rounds up (ceiling) so small priced requests never round down to zero.
 */
final class CostCalculator {

	/**
	 * Divisor for prices expressed per one million tokens.
	 */
	private const TOKENS_PER_MILLION = 1000000;

	/**
	 * Estimates input tokens as one token per input character (deliberately high for Persian and English).
	 *
	 * Includes instructions, input text, and any JSON schema sent to the model.
	 *
	 * @param AiRequest $request Request to estimate.
	 * @return int Non-negative estimated input token count.
	 */
	public function estimate_input_tokens( AiRequest $request ): int {
		$tokens = $this->char_count( $request->instructions );
		$tokens = $this->safe_add( $tokens, $this->char_count( $request->input ) );

		if ( null !== $request->jsonSchema ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$encoded = json_encode( $request->jsonSchema, JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure unit-testable arithmetic, no WP required.

			if ( is_string( $encoded ) ) {
				$tokens = $this->safe_add( $tokens, $this->char_count( $encoded ) );
			}
		}

		return $tokens;
	}

	/**
	 * Estimates worst-case cost before a call.
	 *
	 * @param AiRequest  $request Request to estimate.
	 * @param Price|null $price   Model price, or null when unknown.
	 * @return CostEstimate
	 * @phpstan-throws OverflowException
	 */
	public function estimate( AiRequest $request, ?Price $price ): CostEstimate {
		if ( null === $price ) {
			return new CostEstimate( null );
		}

		$input_tokens  = $this->estimate_input_tokens( $request );
		$output_tokens = $request->maxOutputTokens; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$micros        = $this->calculate_micros( $input_tokens, $output_tokens, $price );

		return new CostEstimate( $micros );
	}

	/**
	 * Calculates settlement cost from reported usage, falling back to the reserved amount when usage is unknown.
	 *
	 * Unknown usage (null, or both input and output tokens zero) settles at reserved_micros with source estimated.
	 * Thought tokens are already part of outputTokens per Contracts\Ai\TokenUsage and are not added twice.
	 *
	 * @param TokenUsage|null $usage           Reported token usage, or null when unknown.
	 * @param Price|null      $price           Price snapshot in force at reservation time, or null when unknown.
	 * @param int             $reserved_micros Reserved amount in micro-dollars.
	 * @return SettledCost
	 * @throws InvalidArgumentException When reserved_micros is negative.
	 * @phpstan-throws OverflowException
	 */
	public function actual_cost( ?TokenUsage $usage, ?Price $price, int $reserved_micros ): SettledCost {
		if ( $reserved_micros < 0 ) {
			throw new InvalidArgumentException( 'Reserved cost cannot be negative.' );
		}

		if ( null === $price ) {
			return new SettledCost( null, CostSource::Unknown );
		}

		if ( null === $usage || ( 0 === $usage->inputTokens && 0 === $usage->outputTokens ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return new SettledCost( $reserved_micros, CostSource::Estimated );
		}

		$cost = $this->calculate_micros(
			$usage->inputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$usage->outputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$price
		);

		// A generation reads and writes something, so a zero on one side is a missing count: never bill below the reservation.
		if ( 0 === $usage->inputTokens || 0 === $usage->outputTokens ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return new SettledCost( max( $cost, $reserved_micros ), CostSource::Estimated );
		}

		return new SettledCost( $cost, CostSource::Reported );
	}

	/**
	 * Exact integer ceiling of (input_tokens * input_rate + output_tokens * output_rate) / 1_000_000.
	 *
	 * @param int   $input_tokens  Non-negative input token count.
	 * @param int   $output_tokens Non-negative output token count.
	 * @param Price $price         Model price in micro-dollars per million tokens.
	 * @return int Whole micro-dollars, rounded up.
	 * @throws InvalidArgumentException When token counts are negative.
	 * @phpstan-throws OverflowException
	 */
	public function calculate_micros( int $input_tokens, int $output_tokens, Price $price ): int {
		if ( $input_tokens < 0 || $output_tokens < 0 ) {
			throw new InvalidArgumentException( 'Token counts cannot be negative.' );
		}

		list( $in_whole, $in_rem )   = $this->scaled_parts( $input_tokens, $price->inputMicrosPerMillion ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		list( $out_whole, $out_rem ) = $this->scaled_parts( $output_tokens, $price->outputMicrosPerMillion ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$rem_sum = $in_rem + $out_rem;
		$whole   = $this->safe_add( $in_whole, $out_whole );
		$whole   = $this->safe_add( $whole, intdiv( $rem_sum, self::TOKENS_PER_MILLION ) );

		if ( 0 !== ( $rem_sum % self::TOKENS_PER_MILLION ) ) {
			$whole = $this->safe_add( $whole, 1 );
		}

		return $whole;
	}

	/**
	 * Decomposes (tokens * rate) / 1_000_000 into (whole_micros, remainder_pico_units) without float or overflow.
	 *
	 * @param int $tokens Non-negative token count.
	 * @param int $rate   Non-negative micro-dollars per million tokens.
	 * @return array{0: int, 1: int} Whole micro-dollars and remainder in [0, 999999].
	 * @phpstan-throws OverflowException
	 */
	private function scaled_parts( int $tokens, int $rate ): array {
		if ( 0 === $tokens || 0 === $rate ) {
			return array( 0, 0 );
		}

		$m  = self::TOKENS_PER_MILLION;
		$tq = intdiv( $tokens, $m );
		$tr = $tokens % $m;
		$pq = intdiv( $rate, $m );
		$pr = $rate % $m;

		$whole = $this->safe_mul( $this->safe_mul( $tq, $pq ), $m );
		$whole = $this->safe_add( $whole, $this->safe_mul( $tq, $pr ) );
		$whole = $this->safe_add( $whole, $this->safe_mul( $tr, $pq ) );

		// Both $tr and $pr are strictly less than 1_000_000, so their product is below 10^12 and never overflows int64.
		$rem_product = $tr * $pr;
		$whole       = $this->safe_add( $whole, intdiv( $rem_product, $m ) );
		$rem         = $rem_product % $m;

		return array( $whole, $rem );
	}

	/**
	 * Counts UTF-8 characters, falling back to byte length for invalid UTF-8 so input is never underestimated.
	 *
	 * @param string $text Input text.
	 * @return int
	 */
	private function char_count( string $text ): int {
		if ( '' === $text ) {
			return 0;
		}

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_check_encoding' ) && mb_check_encoding( $text, 'UTF-8' ) ) {
			return mb_strlen( $text, 'UTF-8' );
		}

		return strlen( $text );
	}

	/**
	 * Adds two non-negative integers with overflow check.
	 *
	 * @param int $a First value.
	 * @param int $b Second value.
	 * @return int
	 * @throws OverflowException When the sum exceeds PHP_INT_MAX.
	 */
	private function safe_add( int $a, int $b ): int {
		if ( $b > PHP_INT_MAX - $a ) {
			throw new OverflowException( 'Cost calculation overflowed integer bounds.' );
		}

		return $a + $b;
	}

	/**
	 * Multiplies two non-negative integers with overflow check.
	 *
	 * @param int $a First value.
	 * @param int $b Second value.
	 * @return int
	 * @throws OverflowException When the product exceeds PHP_INT_MAX.
	 */
	private function safe_mul( int $a, int $b ): int {
		if ( 0 === $a || 0 === $b ) {
			return 0;
		}

		if ( $a > intdiv( PHP_INT_MAX, $b ) ) {
			throw new OverflowException( 'Cost calculation overflowed integer bounds.' );
		}

		return $a * $b;
	}
}
