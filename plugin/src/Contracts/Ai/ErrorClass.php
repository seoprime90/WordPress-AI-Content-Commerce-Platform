<?php
/**
 * Kinds of provider failure.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Kinds of provider failure.
 */
enum ErrorClass: string {

	/**
	 * Sign-in or setup.
	 */
	case SignIn = 'sign_in';

	/**
	 * The request was wrong.
	 */
	case InvalidRequest = 'invalid_request';

	/**
	 * The model cannot do this.
	 */
	case CapabilityNotSupported = 'capability_not_supported';

	/**
	 * Too many requests.
	 */
	case RateLimited = 'rate_limited';

	/**
	 * Provider quota used up.
	 */
	case QuotaExhausted = 'quota_exhausted';

	/**
	 * The provider was not reached.
	 */
	case Network = 'network';

	/**
	 * The provider failed.
	 */
	case ProviderDown = 'provider_down';

	/**
	 * No answer in time.
	 */
	case Timeout = 'timeout';

	/**
	 * The provider refused the content.
	 */
	case ContentRefused = 'content_refused';

	/**
	 * The output had the wrong format.
	 */
	case BadOutput = 'bad_output';

	/**
	 * Our budget or rate limit.
	 */
	case OwnLimit = 'own_limit';

	/**
	 * Anything else.
	 */
	case Unknown = 'unknown';
}
