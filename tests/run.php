<?php
/**
 * Runs every tests/{unit,integration}/*-test.php file in its own PHP process.
 *
 *   php tests/run.php
 *
 * Database tests need a throwaway MySQL/MariaDB database, e.g.:
 *   SERV_TEST_DB_NAME=serv_test SERV_TEST_DB_USER=root SERV_TEST_DB_PASSWORD=secret php tests/run.php
 */

declare(strict_types=1);

$files = array_merge( glob( __DIR__ . '/unit/*-test.php' ) ?: [], glob( __DIR__ . '/integration/*-test.php' ) ?: [] );
$fail  = 0;
foreach ( $files as $file ) {
	echo '== ' . substr( $file, strlen( dirname( __DIR__ ) ) + 1 ) . "\n";
	passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ), $code );
	if ( 0 !== $code ) {
		++$fail;
	}
}
echo $fail ? "\n{$fail} test file(s) failed.\n" : "\nAll tests passed.\n";
exit( $fail ? 1 : 0 );
