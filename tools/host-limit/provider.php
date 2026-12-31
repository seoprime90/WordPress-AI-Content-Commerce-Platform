<?php
/**
 * A local, deliberately slow OpenAI-compatible provider. No real provider is involved.
 * Delays in seconds come from delay.json beside the working directory: {"list":0,"reply":0}.
 *
 * @package Aiw
 */

// Plain PHP, not WordPress: a stand-in for a remote service.
$aiw_delay = is_file( '/tmp/delay.json' ) ? (array) json_decode( (string) file_get_contents( '/tmp/delay.json' ), true ) : array();
$aiw_list  = isset( $_SERVER['REQUEST_URI'] ) && str_ends_with( (string) $_SERVER['REQUEST_URI'], '/models' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared only; no WordPress here.

sleep( (int) ( $aiw_delay[ $aiw_list ? 'list' : 'reply' ] ?? 0 ) );
header( 'Content-Type: application/json' );

if ( $aiw_list ) {
	echo '{"data":[{"id":"fake-alpha"},{"id":"fake-beta"}]}';
} else {
	echo '{"id":"r1","object":"chat.completion","model":"fake-alpha","choices":[{"index":0,"message":{"role":"assistant","content":"ok"},"finish_reason":"stop"}],"usage":{"prompt_tokens":5,"completion_tokens":2,"total_tokens":7}}';
}
