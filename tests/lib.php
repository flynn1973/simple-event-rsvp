<?php
/**
 * A very small test harness (no PHPUnit needed, so the tests run on any PHP 8.1+).
 *
 *   test( 'name', function () { check_same( 1, 1 ); } );
 *
 * Results are printed when the script ends; the exit code is 1 if anything failed.
 */

declare(strict_types=1);

final class TestFailure extends Exception {}
final class TestSkipped extends Exception {}

$GLOBALS['__tests'] = [];

function test( string $name, callable $fn ): void {
	$GLOBALS['__tests'][] = [ $name, $fn ];
}

function check( bool $condition, string $message = 'Expected true' ): void {
	if ( ! $condition ) {
		throw new TestFailure( $message );
	}
}

function check_same( mixed $expected, mixed $actual, string $message = '' ): void {
	if ( $expected !== $actual ) {
		throw new TestFailure( ( '' !== $message ? $message . ': ' : '' ) . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function skip_all( string $reason ): never {
	echo 'SKIP ' . basename( $_SERVER['SCRIPT_NAME'] ?? 'tests' ) . ": {$reason}\n";
	exit( 0 );
}

register_shutdown_function(
	static function (): void {
		$failed = 0;
		$setup  = $GLOBALS['__setup'] ?? null;
		foreach ( $GLOBALS['__tests'] as [ $name, $fn ] ) {
			try {
				if ( is_callable( $setup ) ) {
					$setup();
				}
				$fn();
				echo "  ok    {$name}\n";
			} catch ( TestSkipped $e ) {
				echo "  skip  {$name}: {$e->getMessage()}\n";
			} catch ( Throwable $e ) {
				++$failed;
				echo "  FAIL  {$name}\n        " . get_class( $e ) . ': ' . $e->getMessage() . "\n";
				if ( ! $e instanceof TestFailure ) {
					echo '        at ' . $e->getFile() . ':' . $e->getLine() . "\n";
				}
			}
		}
		if ( $failed ) {
			exit( 1 );
		}
	}
);

/** Run before every test (reset fakes etc.). */
function before_each( callable $fn ): void {
	$GLOBALS['__setup'] = $fn;
}
