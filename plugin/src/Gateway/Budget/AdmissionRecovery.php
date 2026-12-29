<?php
/**
 * Seam for AIW-604 recovery before costed admission.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by AIW-604 to recover expired reservations and stale execution locks before admission.
 */
interface AdmissionRecovery {

	/**
	 * Runs synchronous recovery before a costed request is admitted or refused for budget.
	 *
	 * @return void
	 */
	public function recover_before_admission(): void;
}
