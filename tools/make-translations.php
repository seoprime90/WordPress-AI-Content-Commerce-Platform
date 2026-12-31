<?php
/**
 * Writes the template and the file WordPress loads from the sources and fa_IR.po.
 * Run after changing a string: php tools/make-translations.php
 *
 * @package Aiw
 */

namespace Aiw\Tools;

require __DIR__ . '/Translations.php';

$aiw_plugin    = dirname( __DIR__ ) . '/plugin';
$aiw_languages = $aiw_plugin . '/languages';
$aiw_strings   = Translations::source_strings( $aiw_plugin );
$aiw_persian   = Translations::catalogue( $aiw_languages . '/aiw-platform-fa_IR.po' );
$aiw_template  = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n";
$aiw_messages  = array();
$aiw_missing   = array();

foreach ( $aiw_strings as $aiw_message => $aiw_file ) {
	$aiw_template .= "\n#: {$aiw_file}\nmsgid \"" . addcslashes( $aiw_message, "\"\\\n" ) . "\"\nmsgstr \"\"\n";

	if ( '' === ( $aiw_persian[ $aiw_message ] ?? '' ) ) {
		$aiw_missing[] = $aiw_message;
	} else {
		$aiw_messages[ $aiw_message ] = $aiw_persian[ $aiw_message ];
	}
}

file_put_contents( $aiw_languages . '/aiw-platform.pot', $aiw_template );
file_put_contents(
	$aiw_languages . '/aiw-platform-fa_IR.l10n.php',
	"<?php\n/**\n * Written by tools/make-translations.php from aiw-platform-fa_IR.po.\n *\n * @package Aiw\n */\n\nreturn " . var_export( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- This writes a PHP file.
		array(
			'language'     => 'fa_IR',
			'plural-forms' => 'nplurals=2; plural=(n > 1);',
			'messages'     => $aiw_messages,
		),
		true
	) . ";\n"
);

foreach ( Translations::script_strings( $aiw_plugin ) as $aiw_script => $aiw_used ) {
	file_put_contents( "{$aiw_languages}/aiw-platform-fa_IR-aiw-{$aiw_script}.json", Translations::script_catalogue( $aiw_used, $aiw_persian ) );
}

if ( $aiw_missing ) {
	echo "Missing in fa_IR.po:\n" . implode( "\n", $aiw_missing ) . "\n";
	exit( 1 );
}

echo count( $aiw_messages ) . " strings translated.\n";
