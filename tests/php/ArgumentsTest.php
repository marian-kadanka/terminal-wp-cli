<?php
/** Splitting a typed command into arguments. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

class ArgumentsTest extends PluginTestCase {

	/**
	 * @dataProvider commands
	 * @param string   $line     What the user types after `wp`.
	 * @param string[] $expected Arguments WP-CLI must get.
	 */
	public function test_splits_like_a_shell( $line, array $expected ) {
		$this->assertSame( $expected, $this->call( 'parse_args', $line ) );
	}

	public function commands() {
		return [
			'spaces and tabs'              => [ "  plugin \t list ", [ 'plugin', 'list' ] ],
			'nothing'                      => [ '   ', [] ],
			'empty argument'               => [ "option update blogname ''", [ 'option', 'update', 'blogname', '' ] ],
			'single quotes are literal'    => [ "eval 'echo \"a\\n\";'", [ 'eval', 'echo "a\n";' ] ],
			'double quotes'                => [ '"a b" "c \" d" "e \\\\ f"', [ 'a b', 'c " d', 'e \\ f' ] ],
			'backslash in double quotes'   => [ '"WP_CLI\Utils"', [ 'WP_CLI\Utils' ] ],
			'backslash without quotes'     => [ 'a\ b \"c', [ 'a b', '"c' ] ],
			'backslash at the end'         => [ 'a\\', [ 'a\\' ] ],
			'quotes inside an argument'    => [ '--title="My site"\' 2\'', [ '--title=My site 2' ] ],
			'shell characters are literal' => [ 'a; rm -rf / | $HOME `id` > b && *', [ 'a;', 'rm', '-rf', '/', '|', '$HOME', '`id`', '>', 'b', '&&', '*' ] ],
			'accented letters'             => [ 'post create "Žltý kôň"', [ 'post', 'create', 'Žltý kôň' ] ],
		];
	}

	public function test_refuses_a_quote_without_its_pair() {
		foreach ( [ "eval 'echo 1;", 'option get "home' ] as $line ) {
			$this->assertInstanceOf( WP_Error::class, $this->call( 'parse_args', $line ), $line );
		}
	}

	public function test_request_values_with_nul_bytes_or_arrays_are_dropped() {
		$this->assertSame( "it's", $this->call( 'req_string', [ 'a' => "it\\'s" ], 'a' ) );
		$this->assertSame( '', $this->call( 'req_string', [ 'a' => "x\0y" ], 'a' ) );
		$this->assertSame( '', $this->call( 'req_string', [ 'a' => [ 'x' ] ], 'a' ) );
		$this->assertSame( '', $this->call( 'req_string', [], 'a' ) );
	}
}
