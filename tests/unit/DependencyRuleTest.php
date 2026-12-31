<?php
/**
 * The dependency rule passes what is allowed and fails what is not.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Tools\DependencyRule;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/tools/DependencyRule.php';

/**
 * Covers DependencyRule.
 */
final class DependencyRuleTest extends TestCase {

	/**
	 * Allowed references.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function allowed(): array {
		return array(
			'contracts from core'         => array( 'Core/Jobs/Queue.php', 'namespace Aiw\Core\Jobs; use Aiw\Contracts\Jobs\JobQueue;' ),
			'own component'               => array( 'Core/Jobs/Queue.php', 'namespace Aiw\Core\Jobs; use Aiw\Core\Jobs\Runner;' ),
			'module contracts'            => array( 'Modules/Content/Module.php', 'use Aiw\Modules\Skills\Contracts\Library;' ),
			'kernel wires everything'     => array( 'Kernel.php', 'use Aiw\Core\Jobs\Queue; use Aiw\Gateway\Pipeline;' ),
			'adapter uses the AI Client'  => array( 'Gateway/Adapters/WpAiClient/Adapter.php', 'wp_ai_client_prompt( "x" );' ),
			'adapter makes the call'      => array( 'Gateway/Adapters/OpenAi/Adapter.php', 'wp_safe_remote_post( $url ); new \WP_Http();' ),
			'adapter reads a secret'      => array( 'Gateway/Adapters/OpenAi/Adapter.php', 'use Aiw\Contracts\Ai\CredentialReader;' ),
			'route manages secrets'       => array( 'Gateway/Rest/Routes.php', 'use Aiw\Contracts\Ai\CredentialAdmin;' ),
			'comments are not references' => array( 'Gateway/Pipeline.php', '// wp_ai_client_prompt and Aiw\Core\Jobs\Queue' ),
		);
	}

	/**
	 * Allowed code reports nothing.
	 *
	 * @dataProvider allowed
	 *
	 * @param string $path Source path.
	 * @param string $code Source without the opening tag.
	 */
	public function test_allows( string $path, string $code ): void {
		$this->assertSame( array(), DependencyRule::check( '<?php ' . $code, $path ) );
	}

	/**
	 * Forbidden references.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function forbidden(): array {
		return array(
			'core internals from another'   => array( 'Core/Jobs/Queue.php', 'use Aiw\Core\Audit\Store;' ),
			'fully qualified, no import'    => array( 'Core/Jobs/Queue.php', 'new \Aiw\Core\Audit\Store();' ),
			'implementation from contracts' => array( 'Contracts/Container.php', 'use Aiw\Core\Container\ServiceContainer;' ),
			'module internals'              => array( 'Modules/Content/Module.php', 'use Aiw\Modules\Skills\Store;' ),
			'gateway from its adapter'      => array( 'Gateway/Adapters/WpAiClient/Adapter.php', 'use Aiw\Gateway\Pipeline;' ),
			'the kernel from a component'   => array( 'Core/Jobs/Queue.php', 'use Aiw\Kernel;' ),
			'AI Client in the gateway'      => array( 'Gateway/Pipeline.php', 'wp_ai_client_prompt( "x" );' ),
			'AI Client by class name'       => array( 'Core/Jobs/Queue.php', 'use WordPress\AiClient\AiClient;' ),
			'AI Client by string'           => array( 'Kernel.php', 'call_user_func( "wp_ai_client_prompt" );' ),
			'remote call in a module'       => array( 'Modules/Content/Module.php', 'wp_remote_get( $url );' ),
			'safe remote, fully qualified'  => array( 'Gateway/Pipeline.php', '\\wp_safe_remote_post( $url );' ),
			'remote call by string'         => array( 'Kernel.php', 'call_user_func( "wp_remote_post", $url );' ),
			'curl'                          => array( 'Core/Jobs/Queue.php', 'curl_init();' ),
			'socket'                        => array( 'Core/Jobs/Queue.php', 'fsockopen( $host ); stream_socket_client( $host );' ),
			'WP_Http'                       => array( 'Core/Jobs/Queue.php', 'new \\WP_Http();' ),
			'Requests'                      => array( 'Core/Jobs/Queue.php', 'use WpOrg\\Requests\\Requests;' ),
			'secret read by a module'       => array( 'Modules/Content/Module.php', 'use Aiw\\Contracts\\Ai\\CredentialReader;' ),
			'secret read by a route'        => array( 'Gateway/Rest/Routes.php', 'use Aiw\\Contracts\\Ai\\CredentialReader;' ),
			'secrets managed by a module'   => array( 'Modules/Content/Module.php', 'use Aiw\\Contracts\\Ai\\CredentialAdmin;' ),
			'connector secret'              => array( 'Gateway/Adapters/WpAiClient/Adapter.php', 'get_option( "connectors_ai_openai_api_key" );' ),
			'grouped import'                => array( 'Core/Jobs/Queue.php', 'use Aiw\Core\{Audit\Store};' ),
		);
	}

	/**
	 * Forbidden code is reported.
	 *
	 * @dataProvider forbidden
	 *
	 * @param string $path Source path.
	 * @param string $code Source without the opening tag.
	 */
	public function test_rejects( string $path, string $code ): void {
		$this->assertNotSame( array(), DependencyRule::check( '<?php ' . $code, $path ) );
	}
}
