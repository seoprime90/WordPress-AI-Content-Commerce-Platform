<?php
/**
 * The Skills module.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills;

use Aiw\Contracts\Ai\TaskRegistry;
use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Container;
use Aiw\Contracts\Modules\Context;
use Aiw\Contracts\Modules\Module;
use Aiw\Contracts\Modules\ProvidesData;
use Aiw\Contracts\Modules\ProvidesRoutes;
use Aiw\Contracts\Modules\ProvidesSkillResolver;
use Aiw\Contracts\Modules\Requirements;
use Aiw\Contracts\Skills\SkillResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Writing instructions that administrators version and the studios use.
 */
final class SkillsModule implements Module, ProvidesData, ProvidesSkillResolver, ProvidesRoutes {

	/**
	 * The store, once started.
	 *
	 * @var SkillStore|null
	 */
	private ?SkillStore $store = null;

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'skills';
	}

	/**
	 * Module API version.
	 *
	 * @return int
	 */
	public function apiVersion(): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return 1;
	}

	/**
	 * Works on a plain WordPress site.
	 *
	 * @return Requirements
	 */
	public function requirements(): Requirements {
		return new Requirements();
	}

	/**
	 * Binds nothing.
	 *
	 * @param Container $services Services.
	 * @return void
	 */
	public function register( Container $services ): void {
	}

	/**
	 * Registers the private post type and the clean-up of a deleted Skill.
	 *
	 * @param Context $context Services.
	 * @return void
	 */
	public function boot( Context $context ): void {
		$audit = $context->services->get( AuditLog::class );
		$tasks = $context->services->get( TaskRegistry::class );
		assert( $audit instanceof AuditLog && $tasks instanceof TaskRegistry );

		$this->store = new SkillStore( $audit, $tasks );

		register_post_type(
			SkillStore::POST_TYPE,
			array(
				'label'            => __( 'Skills', 'aiw-platform' ),
				'public'           => false,
				'show_in_rest'     => false,
				'rewrite'          => false,
				'query_var'        => false,
				'can_export'       => false,
				'delete_with_user' => false,
				'supports'         => false,
			)
		);
		add_action( 'before_delete_post', array( $this->store, 'forget_versions' ) );
	}

	/**
	 * Core already declares aiw_manage_skills.
	 *
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		return array();
	}

	/**
	 * The versions table.
	 *
	 * @return array<int, \Aiw\Contracts\Database\Migration>
	 */
	public function migrations(): array {
		return array( new SkillVersionsTable() );
	}

	/**
	 * Who wrote which version.
	 *
	 * @return array<int, \Aiw\Contracts\Privacy\PersonalDataHandler>
	 */
	public function personal_data_handlers(): array {
		return array( new SkillsPrivacy() );
	}

	/**
	 * Versions do not expire.
	 *
	 * @return array<int, \Aiw\Contracts\Privacy\PurgeTarget>
	 */
	public function purge_targets(): array {
		return array();
	}

	/**
	 * The routes, once started.
	 *
	 * @return array<int, \Aiw\Contracts\Rest\Route>
	 */
	public function routes(): array {
		return null === $this->store ? array() : ( new SkillRoutes( $this->store ) )->routes();
	}

	/**
	 * The resolver over the active versions.
	 *
	 * @return SkillResolver
	 */
	public function skill_resolver(): SkillResolver {
		return new StoredSkillResolver();
	}
}
