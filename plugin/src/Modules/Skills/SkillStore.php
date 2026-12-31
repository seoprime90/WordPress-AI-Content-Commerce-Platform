<?php
/**
 * Skills and their versions.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills;

use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Contracts\Ai\TaskRegistry;
use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Modules\Skills\Format\SkillParser;
use Aiw\Modules\Skills\Format\SkillValidationResult;
use Aiw\Modules\Skills\Format\ValidationContext;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A Skill is a private post; its text is in numbered versions that are never edited. One post meta
 * points at the active version, so activating and rolling back are one write. Callers check
 * aiw_manage_skills.
 */
final class SkillStore {

	public const POST_TYPE = 'aiw_skill';
	public const ACTIVE    = '_aiw_skill_active';
	public const ENABLED   = '_aiw_skill_enabled';

	/**
	 * Creates the store.
	 *
	 * @param AuditLog     $audit Audit log.
	 * @param TaskRegistry $tasks Declared tasks, for warnings.
	 */
	public function __construct( private readonly AuditLog $audit, private readonly TaskRegistry $tasks ) {
	}

	/**
	 * Checks a Skill file. Free; stores nothing.
	 *
	 * @param string $source Skill file.
	 * @return SkillValidationResult
	 */
	public function validate( string $source ): SkillValidationResult {
		return ( new SkillParser() )->parse( $source, $this->context() );
	}

	/**
	 * Saves a file as a new draft version of a Skill. A file with errors is kept as a draft too.
	 *
	 * @param int|null $skill  Skill post, or null for a new Skill.
	 * @param string   $source Skill file.
	 * @param int      $user   Acting user.
	 * @return array{skill: int, version: int, result: SkillValidationResult}
	 * @throws SkillRejected    When the Skill does not exist, the text cannot be stored, or another save won.
	 * @throws RuntimeException When the database refuses the post.
	 */
	public function save( ?int $skill, string $source, int $user ): array {
		global $wpdb;

		$result = $this->validate( $source );

		// Too large or not UTF-8 cannot be kept faithfully.
		if ( strlen( $source ) > SkillParser::DEFAULT_MAX_BYTES || str_contains( $source, "\0" ) || 1 !== preg_match( '//u', $source ) ) {
			throw new SkillRejected( SkillRejected::INVALID, $result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An object for the caller, not output.
		}

		if ( null === $skill ) {
			$skill = wp_insert_post(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'private',
					'post_author' => 0,
					'post_title'  => wp_slash( $result->skill->name ?? __( 'Untitled Skill', 'aiw-platform' ) ),
					'meta_input'  => array( self::ENABLED => '1' ),
				),
				true
			);

			if ( is_wp_error( $skill ) ) {
				throw new RuntimeException( 'The Skill could not be created.' );
			}
		} else {
			$this->must_exist( $skill );
		}

		$table   = $wpdb->prefix . 'aiw_' . SkillVersionsTable::TABLE;
		$version = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(version) FROM %i WHERE post_id = %d', $table, $skill ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
		$quiet   = $wpdb->suppress_errors( true );
		$stored  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
			$table,
			array(
				'post_id'    => $skill,
				'version'    => $version,
				'body'       => $source,
				'checksum'   => hash( 'sha256', $source ),
				'created_by' => $user,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$wpdb->suppress_errors( $quiet );

		// The unique index refuses a second version with the same number.
		if ( false === $stored ) {
			throw new SkillRejected( SkillRejected::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed word.
		}

		$this->record( $user, 'skill_saved', $skill, array(), array( 'version' => $version ) );

		return array(
			'skill'   => $skill,
			'version' => $version,
			'result'  => $result,
		);
	}

	/**
	 * Makes a version live. Activating an older one is the rollback.
	 *
	 * @param int $skill   Skill post.
	 * @param int $version Version.
	 * @param int $user    Acting user.
	 * @return void
	 * @throws SkillRejected When there is no such version, it has errors, or its id belongs to another Skill.
	 */
	public function activate( int $skill, int $version, int $user ): void {
		$source = $this->body( $skill, $version );
		$result = $this->validate( $source );

		if ( ! $result->is_valid() ) {
			throw new SkillRejected( SkillRejected::INVALID, $result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An object for the caller, not output.
		}

		foreach ( StoredSkillResolver::active_versions( false ) as $other ) {
			if ( (int) $other['post_id'] !== $skill && ( new SkillParser() )->parse( $other['body'] )->skill?->id === $result->skill?->id ) {
				throw new SkillRejected( SkillRejected::ID_TAKEN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed word.
			}
		}

		$before = (int) get_post_meta( $skill, self::ACTIVE, true );

		// Audit first, so a change is never left without its record.
		$this->record( $user, 'skill_activated', $skill, array( 'version' => $before ), array( 'version' => $version ) );
		update_post_meta( $skill, self::ACTIVE, $version );
		wp_update_post(
			array(
				'ID'         => $skill,
				'post_title' => wp_slash( $result->skill->name ?? '' ),
			)
		);
	}

	/**
	 * Switches a Skill on or off. New requests see it at once.
	 *
	 * @param int  $skill   Skill post.
	 * @param bool $enabled Whether it takes part.
	 * @param int  $user    Acting user.
	 * @return void
	 */
	public function set_enabled( int $skill, bool $enabled, int $user ): void {
		$this->must_exist( $skill );

		$this->record( $user, 'skill_switched', $skill, array(), array( 'enabled' => $enabled ) );
		update_post_meta( $skill, self::ENABLED, $enabled ? '1' : '0' );
	}

	/**
	 * Deletes a Skill and every version.
	 *
	 * @param int $skill Skill post.
	 * @param int $user  Acting user.
	 * @return void
	 */
	public function delete( int $skill, int $user ): void {
		$this->must_exist( $skill );

		$this->record( $user, 'skill_deleted', $skill, array(), array() );
		wp_delete_post( $skill, true );
	}

	/**
	 * A page of Skills, newest first.
	 *
	 * @param int $page     From 1.
	 * @param int $per_page Rows.
	 * @return array{array<int, array<string, mixed>>, int} Rows and total.
	 */
	public function skills( int $page, int $per_page ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		);

		return array( $this->describe( (array) $query->posts ), (int) $query->found_posts );
	}

	/**
	 * One Skill.
	 *
	 * @param int $skill Skill post.
	 * @return array<string, mixed>
	 */
	public function skill( int $skill ): array {
		$this->must_exist( $skill );

		return $this->describe( array( get_post( $skill ) ) )[0];
	}

	/**
	 * A page of a Skill's versions, newest first, without their text.
	 *
	 * @param int $skill    Skill post.
	 * @param int $page     From 1.
	 * @param int $per_page Rows.
	 * @return array{array<int, array<string, mixed>>, int} Rows and total.
	 */
	public function versions( int $skill, int $page, int $per_page ): array {
		global $wpdb;

		$this->must_exist( $skill );

		$table = $wpdb->prefix . 'aiw_' . SkillVersionsTable::TABLE;
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $table, $skill ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT version, checksum, created_by, created_at FROM %i WHERE post_id = %d ORDER BY version DESC LIMIT %d OFFSET %d', $table, $skill, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.

		foreach ( $rows as &$row ) {
			$row['version']    = (int) $row['version'];
			$row['created_by'] = (int) $row['created_by'];
		}
		unset( $row );

		return array( $rows, $total );
	}

	/**
	 * What lists show. Type, targets, language and tasks come from the active version, or from the
	 * latest one while none is active. Two queries for any number of Skills.
	 *
	 * @param array<int, mixed> $posts Skill posts.
	 * @return array<int, array<string, mixed>>
	 */
	private function describe( array $posts ): array {
		global $wpdb;

		if ( ! $posts ) {
			return array();
		}

		$ids    = array_map( static fn( $post ): int => (int) $post->ID, $posts );
		$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$table  = $wpdb->prefix . 'aiw_' . SkillVersionsTable::TABLE;
		$latest = array_column( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, MAX(version) AS latest FROM %i WHERE post_id IN ($in) GROUP BY post_id", $table, ...$ids ), ARRAY_A ), 'latest', 'post_id' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
		$pairs  = array();

		foreach ( $ids as $id ) {
			$shown = (int) get_post_meta( $id, self::ACTIVE, true );
			$shown = 0 === $shown ? (int) ( $latest[ $id ] ?? 0 ) : $shown;
			array_push( $pairs, $id, $shown );
		}

		$where  = implode( ' OR ', array_fill( 0, count( $ids ), '( post_id = %d AND version = %d )' ) );
		$bodies = array_column( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, body FROM %i WHERE $where", $table, ...$pairs ), ARRAY_A ), 'body', 'post_id' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
		$parser = new SkillParser();
		$rows   = array();

		foreach ( $posts as $post ) {
			$id     = (int) $post->ID;
			$parsed = isset( $bodies[ $id ] ) ? $parser->parse( $bodies[ $id ] )->skill : null;
			$active = (int) get_post_meta( $id, self::ACTIVE, true );
			$rows[] = array(
				'id'             => $id,
				'name'           => $post->post_title,
				'enabled'        => '1' === (string) get_post_meta( $id, self::ENABLED, true ),
				'active_version' => 0 === $active ? null : $active,
				'latest_version' => (int) ( $latest[ $id ] ?? 0 ),
				'skill_id'       => $parsed?->id,
				'type'           => $parsed?->type->value,
				'targets'        => $parsed->targets ?? array(),
				'language'       => $parsed?->language->value,
				'tasks'          => $parsed->tasks ?? array(),
			);
		}

		return $rows;
	}

	/**
	 * The text of one version.
	 *
	 * @param int $skill   Skill post.
	 * @param int $version Version.
	 * @return string
	 * @throws SkillRejected When there is none.
	 */
	public function body( int $skill, int $version ): string {
		global $wpdb;

		$this->must_exist( $skill );

		$body = $wpdb->get_var( $wpdb->prepare( 'SELECT body FROM %i WHERE post_id = %d AND version = %d', $wpdb->prefix . 'aiw_' . SkillVersionsTable::TABLE, $skill, $version ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.

		if ( null === $body ) {
			throw new SkillRejected( SkillRejected::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed word.
		}

		return (string) $body;
	}

	/**
	 * Removes the versions of a Skill being deleted. Runs for any deletion of the post.
	 *
	 * @param int $post Post.
	 * @return void
	 */
	public function forget_versions( $post ): void {
		global $wpdb;

		if ( self::POST_TYPE === get_post_type( (int) $post ) ) {
			$wpdb->delete( $wpdb->prefix . 'aiw_' . SkillVersionsTable::TABLE, array( 'post_id' => (int) $post ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
		}
	}

	/**
	 * Refuses a post that is not a Skill.
	 *
	 * @param int $skill Post.
	 * @return void
	 * @throws SkillRejected When it is not.
	 */
	private function must_exist( int $skill ): void {
		if ( self::POST_TYPE !== get_post_type( $skill ) ) {
			throw new SkillRejected( SkillRejected::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed word.
		}
	}

	/**
	 * Audits a change. No Skill text goes into the log.
	 *
	 * @param int                  $user   Acting user.
	 * @param string               $action Action.
	 * @param int                  $skill  Skill post.
	 * @param array<string, mixed> $before Before.
	 * @param array<string, mixed> $after  After.
	 * @return void
	 */
	private function record( int $user, string $action, int $skill, array $before, array $after ): void {
		$this->audit->record( $user, $action, new ObjectRef( 'skill', (string) $skill ), $before, $after );
	}

	/**
	 * What exists on this site, for warnings about unknown tasks and targets.
	 *
	 * @return ValidationContext
	 */
	private function context(): ValidationContext {
		$slugs = static function ( string $taxonomy ): ?array {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				return null;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'id=>slug',
				)
			);

			return is_array( $terms ) ? array_values( array_map( 'urldecode', $terms ) ) : null;
		};

		return new ValidationContext(
			array_map( static fn( TaskDefinition $task ): string => $task->id, $this->tasks->all() ),
			$slugs( 'category' ),
			function_exists( 'wc_get_product_types' ) ? array_map( 'strval', array_keys( wc_get_product_types() ) ) : null,
			$slugs( 'product_cat' ),
			$slugs( 'product_brand' )
		);
	}
}
