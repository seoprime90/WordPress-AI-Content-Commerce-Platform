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

# Exceptions cover single lines only. File-wide and open-ended suppressions are refused anywhere in plugin/src.
require_single_line_suppressions() {
	if grep -rniE 'phpcs:(disable|ignoreFile)' plugin/src; then
		echo "FAIL: only narrowly scoped, single-line phpcs:ignore exceptions are permitted in plugin/src;" \
			"phpcs:disable and phpcs:ignoreFile are not"
		return 1
	fi
}
require_single_line_suppressions

# Proof that a file which switches checking off is refused. The trap above removes it on any exit.
printf '<?php\n// phpcs:ignoreFile\n$aiw_probe = 1;\n' > plugin/src/GateProbe/IgnoreFile.php
if report=$(require_single_line_suppressions) || ! grep -q 'GateProbe/IgnoreFile.php' <<<"$report"; then
	echo "FAIL: a file containing phpcs:ignoreFile was not rejected"; exit 1
fi
rm plugin/src/GateProbe/IgnoreFile.php
echo "ok: phpcs:ignoreFile is rejected"

# An unrelated bad name added to a file that has exceptions is still rejected. Each such file is copied,
# gets a bad variable and method after its approved declarations, and must report both.
count=0
for file in $(grep -rl 'phpcs:ignore WordPress.NamingConventions' plugin/src --exclude-dir=GateProbe); do
	count=$((count + 1))
	probe=plugin/src/GateProbe/Appended$count.php
	cp "$file" "$probe"
	printf '\ninterface Aiw_Gate_Appended {\n\tpublic function unrelatedBadName();\n}\n$unrelatedBadValue = 1;\n' >> "$probe"
	report=$(vendor/bin/phpcs --standard=phpcs.xml --report=csv --sniffs=WordPress.NamingConventions.ValidFunctionName,WordPress.NamingConventions.ValidVariableName "$probe" || true)
	for name in unrelatedBadName unrelatedBadValue; do
		if ! grep -q "$name" <<<"$report"; then
			echo "FAIL: a new bad name '$name' in a copy of $file was not rejected"; exit 1
		fi
	done
done
if [ "$count" -eq 0 ]; then
	echo "FAIL: no files with naming exceptions were probed"; exit 1
fi
echo "ok: new bad names are rejected in all $count files that have naming exceptions"
