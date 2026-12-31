<?php
/**
 * REST routes of the Skills module.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills;

use Aiw\Contracts\Rest\RestError;
use Aiw\Contracts\Rest\Route;
use Aiw\Contracts\Skills\SkillContext;
use Aiw\Contracts\Skills\SkillsTooLarge;
use Aiw\Modules\Skills\Format\SkillIssue;
use Aiw\Modules\Skills\Format\SkillParser;
use Aiw\Modules\Skills\Format\SkillValidationResult;
use Closure;
use InvalidArgumentException;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the Skills screens do. Every route needs aiw_manage_skills. A Skill file travels as
 * text: import posts it, export reads it back.
 */
final class SkillRoutes {

	/**
	 * Creates the description.
	 *
	 * @param SkillStore $store Skills.
	 */
	public function __construct( private readonly SkillStore $store ) {
	}

	/**
	 * All routes.
	 *
	 * @return Route[]
	 */
	public function routes(): array {
		$source  = array(
			'type'      => 'string',
			'required'  => true,
			// Characters; the store holds the limit in bytes.
			'maxLength' => SkillParser::DEFAULT_MAX_BYTES,
		);
		$number  = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$paging  = array(
			'page'     => $number + array( 'maximum' => 100000 ),
			'per_page' => $number + array( 'maximum' => 100 ),
		);
		$ids     = array(
			'type'     => 'array',
			'maxItems' => 100,
			'items'    => $number,
		);
		$text    = array(
			'type'      => 'string',
			'maxLength' => 191,
		);
		$preview = array(
			'task'                 => $text + array(
				'required'  => true,
				'minLength' => 1,
			),
			'language'             => $text + array(
				'required'  => true,
				'minLength' => 1,
			),
			'content_category_ids' => $ids,
			'product_type'         => $text,
			'product_category_ids' => $ids,
			'brand_id'             => $number,
			'request_instructions' => array(
				'type'      => 'string',
				'maxLength' => SkillParser::DEFAULT_MAX_BYTES,
			),
			'skill'                => $number,
			'version'              => $number,
		);
		$one     = '/skills/(?P<id>\d+)';

		return array(
			$this->route( 'GET', '/skills', $paging, fn( array $args ): WP_REST_Response => $this->page( $this->store->skills( $args['page'] ?? 1, $args['per_page'] ?? 20 ), $args ) ),
			$this->route( 'POST', '/skills', array( 'source' => $source ), fn( array $args, int $user ): array => $this->save( null, $args['source'], $user ) ),
			$this->route( 'POST', '/skills/validate', array( 'source' => $source ), fn( array $args ): array => $this->issues( $this->store->validate( $args['source'] ) ) ),
			$this->route( 'POST', '/skills/preview', $preview, fn( array $args ): array => $this->preview( $args ) ),
			$this->route( 'GET', $one, array(), fn( array $args ): array => $this->store->skill( (int) $args['id'] ) ),
			$this->route( 'DELETE', $one, array(), fn( array $args, int $user ): array => $this->delete( (int) $args['id'], $user ) ),
			$this->route( 'GET', $one . '/versions', $paging, fn( array $args ): WP_REST_Response => $this->page( $this->store->versions( (int) $args['id'], $args['page'] ?? 1, $args['per_page'] ?? 20 ), $args ) ),
			$this->route( 'POST', $one . '/versions', array( 'source' => $source ), fn( array $args, int $user ): array => $this->save( (int) $args['id'], $args['source'], $user ) ),
			$this->route( 'GET', $one . '/versions/(?P<version>\d+)', array(), fn( array $args ): array => $this->version( (int) $args['id'], (int) $args['version'] ) ),
			$this->route(
				'POST',
				$one . '/activate',
				array( 'version' => $number + array( 'required' => true ) ),
				function ( array $args, int $user ): array {
					$this->store->activate( (int) $args['id'], $args['version'], $user );

					return $this->store->skill( (int) $args['id'] );
				}
			),
			$this->route(
				'PUT',
				$one . '/enabled',
				array(
					'enabled' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
				function ( array $args, int $user ): array {
					$this->store->set_enabled( (int) $args['id'], $args['enabled'], $user );

					return $this->store->skill( (int) $args['id'] );
				}
			),
		);
	}

	/**
	 * A route for Skill managers that turns a refusal into an answer.
	 *
	 * @param string                              $method  Method.
	 * @param string                              $path    Path.
	 * @param array<string, array<string, mixed>> $args    Arguments.
	 * @param Closure                             $handler Handler.
	 * @return Route
	 */
	private function route( string $method, string $path, array $args, Closure $handler ): Route {
		// The platform hands over only declared arguments, those from the path included.
		foreach ( array( 'id', 'version' ) as $name ) {
			if ( str_contains( $path, "(?P<$name>" ) ) {
				$args[ $name ] = array(
					'type'    => 'integer',
					'minimum' => 1,
				);
			}
		}

		return new Route(
			$method,
			$path,
			$args,
			array( 'aiw_manage_skills' ),
			function ( array $given, int $user ) use ( $handler ) {
				try {
					return $handler( $given, $user );
				} catch ( SkillRejected $rejected ) {
					throw $this->error( $rejected ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
				}
			}
		);
	}

	/**
	 * The answer to a refusal.
	 *
	 * @param SkillRejected $rejected Refusal.
	 * @return RestError
	 */
	private function error( SkillRejected $rejected ): RestError {
		switch ( $rejected->reason ) {
			case SkillRejected::NOT_FOUND:
				return new RestError( 'aiw_not_found', __( 'There is no such Skill or version.', 'aiw-platform' ), 404 );
			case SkillRejected::ID_TAKEN:
				return new RestError( 'aiw_skill_id_taken', __( 'Another Skill already uses this id.', 'aiw-platform' ), 409 );
			case SkillRejected::CONFLICT:
				return new RestError( 'aiw_conflict', __( 'The Skill was saved at the same time. Try again.', 'aiw-platform' ), 409 );
			default:
				$reasons = array_map( static fn( SkillIssue $issue ): string => $issue->message, $rejected->result->errors ?? array() );

				return new RestError( 'aiw_skill_invalid', $reasons ? implode( ' ', $reasons ) : __( 'The Skill file cannot be stored.', 'aiw-platform' ), 422 );
		}
	}

	/**
	 * Saves a draft and reports what validation found.
	 *
	 * @param int|null $skill  Skill, or null for a new one.
	 * @param string   $source File.
	 * @param int      $user   Acting user.
	 * @return array<string, mixed>
	 */
	private function save( ?int $skill, string $source, int $user ): array {
		$saved = $this->store->save( $skill, $source, $user );

		return array(
			'skill'   => $saved['skill'],
			'version' => $saved['version'],
		) + $this->issues( $saved['result'] );
	}

	/**
	 * Errors and warnings.
	 *
	 * @param SkillValidationResult $result Validation.
	 * @return array<string, mixed>
	 */
	private function issues( SkillValidationResult $result ): array {
		$plain = static fn( SkillIssue $issue ): array => array(
			'code'    => $issue->code->value,
			'message' => $issue->message,
			'line'    => $issue->line,
		);

		return array(
			'valid'    => $result->is_valid(),
			'errors'   => array_map( $plain, $result->errors ),
			'warnings' => array_map( $plain, $result->warnings ),
		);
	}

	/**
	 * One version with its text.
	 *
	 * @param int $skill   Skill.
	 * @param int $version Version.
	 * @return array<string, mixed>
	 */
	private function version( int $skill, int $version ): array {
		$source = $this->store->body( $skill, $version );

		return array(
			'version' => $version,
			'source'  => $source,
		) + $this->issues( $this->store->validate( $source ) );
	}

	/**
	 * Deletes a Skill.
	 *
	 * @param int $skill Skill.
	 * @param int $user  Acting user.
	 * @return array<string, bool>
	 */
	private function delete( int $skill, int $user ): array {
		$this->store->delete( $skill, $user );

		return array( 'deleted' => true );
	}

	/**
	 * The composed text for a chosen case. Free: nothing is sent to a provider. Naming a Skill and a
	 * version previews that version in place of the active one, before activating it.
	 *
	 * @param array<string, mixed> $args Case.
	 * @return array<string, mixed>
	 * @throws RestError     When the text is too long or the instructions cannot be read.
	 * @throws SkillRejected When the named version does not exist or has errors.
	 */
	private function preview( array $args ): array {
		if ( isset( $args['skill'] ) !== isset( $args['version'] ) ) {
			throw new RestError( 'aiw_invalid_request', __( 'Give both skill and version, or neither.', 'aiw-platform' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
		}

		$instead = null;

		if ( isset( $args['skill'] ) ) {
			$source = $this->store->body( $args['skill'], $args['version'] );
			$result = $this->store->validate( $source );

			if ( ! $result->is_valid() ) {
				throw new SkillRejected( SkillRejected::INVALID, $result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An object for the caller, not output.
			}

			$instead = array(
				'post_id' => (string) $args['skill'],
				'version' => (string) $args['version'],
				'body'    => $source,
			);
		}

		try {
			$resolved = ( new StoredSkillResolver() )->compose(
				new SkillContext(
					$args['task'],
					$args['language'],
					$args['content_category_ids'] ?? array(),
					$args['product_type'] ?? null,
					$args['product_category_ids'] ?? array(),
					$args['brand_id'] ?? null,
					$args['request_instructions'] ?? ''
				),
				$instead
			);
		} catch ( SkillsTooLarge $error ) {
			throw new RestError( 'aiw_skills_too_large', $error->getMessage(), 422 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Our own message, sent as JSON.
		} catch ( InvalidArgumentException $error ) {
			throw new RestError( 'aiw_invalid_request', __( 'The request instructions cannot be read.', 'aiw-platform' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
		}

		return array(
			'instructions' => $resolved->instructions,
			'versions'     => (object) $resolved->versions,
			'checksum'     => $resolved->checksum,
			'warnings'     => $resolved->warnings,
		);
	}

	/**
	 * A page with WordPress's total headers.
	 *
	 * @param array{array<int, array<string, mixed>>, int} $page Rows and total.
	 * @param array<string, mixed>                         $args Paging.
	 * @return WP_REST_Response
	 */
	private function page( array $page, array $args ): WP_REST_Response {
		list( $rows, $total ) = $page;

		$response = new WP_REST_Response( $rows );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / ( $args['per_page'] ?? 20 ) ) );

		return $response;
	}
}
