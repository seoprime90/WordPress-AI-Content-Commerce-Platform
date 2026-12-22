#!/usr/bin/env bash
# Proves that each quality gate fails when it should. A gate that cannot fail is no gate.
set -euo pipefail
cd "$(dirname "$0")/.."

dir=tests/gate-probe
mkdir -p "$dir" plugin/src/GateProbe plugin/src/Core/GateProbe
trap 'rm -rf "$dir" plugin/src/GateProbe plugin/src/Core/GateProbe' EXIT

cat > "$dir/FailingTest.php" <<'PHP'
<?php
final class FailingTest extends \PHPUnit\Framework\TestCase {
	public function test_fails(): void {
		$this->assertTrue( false );
	}
}
PHP
printf '<?php\n$badName=$_GET["x"];echo $badName;\n' > plugin/src/GateProbe/Style.php
printf '<?php\nfunction aiw_gate_probe(): int { return "not a number"; }\n' > plugin/src/GateProbe/Types.php

printf '<?php\nnamespace Aiw\\Core\\GateProbe;\nuse Aiw\\Core\\Container\\ServiceContainer;\n' > plugin/src/Core/GateProbe/Direction.php

# One probe per check that has local exceptions: a file without its own line is still rejected.
printf '<?php\ninterface Aiw_Gate_Names {\n\tpublic function camelCase();\n}\n' > plugin/src/GateProbe/Method.php
printf '<?php\n$camelCase = 1;\n' > plugin/src/GateProbe/Variable.php
printf '<?php\nthrow new RuntimeException( $aiw_message );\n' > plugin/src/GateProbe/Escape.php

expect_failure() {
	if "$@" >/dev/null 2>&1; then
		echo "FAIL: '$*' passed on deliberately bad input"; exit 1
	fi
	echo "ok: '$1' rejects bad input"
}

expect_failure vendor/bin/phpunit --bootstrap tests/unit/bootstrap.php "$dir/FailingTest.php"
expect_failure vendor/bin/phpcs --standard=phpcs.xml plugin/src/GateProbe/Style.php
expect_failure vendor/bin/phpstan analyse --no-progress -c phpstan.neon plugin/src/GateProbe/Types.php
expect_failure php tools/check-dependencies.php
expect_failure vendor/bin/phpcs --standard=phpcs.xml --sniffs=WordPress.NamingConventions.ValidFunctionName plugin/src/GateProbe/Method.php
expect_failure vendor/bin/phpcs --standard=phpcs.xml --sniffs=WordPress.NamingConventions.ValidVariableName plugin/src/GateProbe/Variable.php
expect_failure vendor/bin/phpcs --standard=phpcs.xml --sniffs=WordPress.Security.EscapeOutput plugin/src/GateProbe/Escape.php
