<?php
use PHPUnit\Framework\TestCase;
use SesamyPlugin\Proxy\Router;

class RouterTest extends TestCase {
	/**
	 * Snapshot of $_SERVER, restored after each test.
	 *
	 * @var array<string, mixed>
	 */
	private $server;

	/**
	 * Stored `sesamy_routing` option returned by the get_option mock.
	 *
	 * @var array<string, mixed>
	 */
	private $routing = [];

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->server  = $_SERVER;
		$this->routing = [];
		unset( $_SERVER['HTTP_VENDOR_ID'] );

		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::passthruFunction( 'sanitize_text_field' );
		WP_Mock::userFunction( 'is_ssl', [ 'return' => true ] );
		WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ 'sesamy_routing', [] ],
				'return' => fn() => $this->routing,
			]
		);
	}

	protected function tearDown(): void {
		$_SERVER = $this->server;
		WP_Mock::tearDown();
	}

	/**
	 * Mock the stored connection bundle; `tenant` is the vendor id.
	 *
	 * @param string|null $tenant Configured vendor id, or null for not connected.
	 */
	private function mockVendor( $tenant ) {
		WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ 'sesamy_connection' ],
				'return' => null === $tenant ? false : [ 'tenant' => $tenant ],
			]
		);
		WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ 'sesamy_settings' ],
				'return' => false,
			]
		);
	}

	private function collectHeaders() {
		$method = new ReflectionMethod( Router::class, 'collect_request_headers' );
		return $method->invoke( new Router() );
	}

	public function test_sets_vendor_id_from_configured_vendor() {
		$this->mockVendor( 'acme' );

		$headers = $this->collectHeaders();

		$this->assertSame( 'acme', $headers['Vendor-Id'] );
	}

	public function test_configured_vendor_overrides_browser_vendor_id() {
		$this->mockVendor( 'acme' );
		$_SERVER['HTTP_VENDOR_ID'] = 'other';

		$headers = $this->collectHeaders();

		$this->assertSame( 'acme', $headers['Vendor-Id'] );
	}

	public function test_forwards_browser_vendor_id_when_no_vendor_is_configured() {
		$this->mockVendor( null );
		$_SERVER['HTTP_VENDOR_ID'] = 'acme';

		$headers = $this->collectHeaders();

		$this->assertSame( 'acme', $headers['Vendor-Id'] );
	}

	public function test_omits_vendor_id_when_neither_is_present() {
		$this->mockVendor( null );

		$headers = $this->collectHeaders();

		$this->assertArrayNotHasKey( 'Vendor-Id', $headers );
	}

	/**
	 * Mock the helpers the unprefixed-auth redirect needs.
	 *
	 * @param bool $proxy Whether first-party proxy routing is on.
	 */
	private function mockRedirectEnv( $proxy = true ) {
		WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ 'sesamy_settings' ],
				'return' => [ 'use_first_party_proxy' => $proxy ],
			]
		);
		WP_Mock::userFunction( 'wp_parse_url', [ 'return' => fn( $url, $component = -1 ) => self::wpParseUrl( $url, $component ) ] );
		WP_Mock::userFunction( 'home_url', [ 'return' => fn( $path = '' ) => 'https://example.com/' . ltrim( $path, '/' ) ] );
	}

	/**
	 * Test double for wp_parse_url() that mirrors core's handling of
	 * relative URLs: core prepends a placeholder scheme and host before
	 * calling parse_url(), so e.g. `/auth/acme:80` parses as a path instead
	 * of failing the way plain parse_url() does.
	 *
	 * @param string $url       URL to parse.
	 * @param int    $component PHP_URL_* constant, or -1 for all parts.
	 * @return mixed
	 */
	public static function wpParseUrl( $url, $component = -1 ) {
		$url      = (string) $url;
		$to_unset = [];
		if ( str_starts_with( $url, '//' ) ) {
			$to_unset[] = 'scheme';
			$url        = 'placeholder:' . $url;
		} elseif ( str_starts_with( $url, '/' ) ) {
			$to_unset[] = 'scheme';
			$to_unset[] = 'host';
			$url        = 'placeholder://placeholder' . $url;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- test double for wp_parse_url itself.
		if ( false === $parts ) {
			return false;
		}
		foreach ( $to_unset as $key ) {
			unset( $parts[ $key ] );
		}
		if ( -1 === $component ) {
			return $parts;
		}
		$keys = [
			PHP_URL_SCHEME   => 'scheme',
			PHP_URL_HOST     => 'host',
			PHP_URL_PORT     => 'port',
			PHP_URL_USER     => 'user',
			PHP_URL_PASS     => 'pass',
			PHP_URL_PATH     => 'path',
			PHP_URL_QUERY    => 'query',
			PHP_URL_FRAGMENT => 'fragment',
		];
		return $parts[ $keys[ $component ] ] ?? null;
	}

	private function redirectTarget( $uri ) {
		$method = new ReflectionMethod( Router::class, 'unprefixed_auth_redirect_target' );
		return $method->invoke( new Router(), $uri );
	}

	public function test_redirect_keeps_percent_encoded_query_intact() {
		$this->mockRedirectEnv();

		$this->assertSame(
			'https://example.com/sesamy/auth/acme/login?login_hint=prefill-probe%40example.com&return_to=https%3A%2F%2Fexample.com%2Fa%2Fb',
			$this->redirectTarget( '/auth/acme/login?login_hint=prefill-probe%40example.com&return_to=https%3A%2F%2Fexample.com%2Fa%2Fb' )
		);
	}

	public function test_redirect_without_query() {
		$this->mockRedirectEnv();

		$this->assertSame( 'https://example.com/sesamy/auth/acme/callback', $this->redirectTarget( '/auth/acme/callback' ) );
	}

	public function test_redirect_target_matches_the_registered_proxy_rewrite() {
		$this->mockRedirectEnv();
		$this->routing = [ 'proxy_base_path' => '/custom/' ];
		$regex         = null;
		WP_Mock::userFunction( 'add_rewrite_tag' );
		WP_Mock::userFunction(
			'add_rewrite_rule',
			[
				'return' => function ( $rule ) use ( &$regex ) {
					$regex = $rule;
				},
			]
		);
		( new Router() )->register_rewrites();

		$path = ltrim( (string) parse_url( $this->redirectTarget( '/auth/acme/callback?code=x' ), PHP_URL_PATH ), '/' );

		$this->assertMatchesRegularExpression( '#' . $regex . '#', $path );
	}

	/**
	 * Plain parse_url() returns false for this URI; wp_parse_url() parses it
	 * as a path, so WordPress does redirect it.
	 */
	public function test_redirect_handles_a_colon_in_the_last_segment() {
		$this->mockRedirectEnv();

		$this->assertSame( 'https://example.com/sesamy/auth/acme:80', $this->redirectTarget( '/auth/acme:80' ) );
	}

	public function test_forwarded_prefix_is_the_proxy_prefix() {
		$this->mockVendor( 'acme' );
		// A stale stored `proxy_base_path` no longer moves the prefix: the
		// rewrite rule only serves `/sesamy`.
		$this->routing = [ 'proxy_base_path' => '/custom' ];

		$headers = $this->collectHeaders();

		$this->assertSame( '/sesamy', $headers['X-Forwarded-Prefix'] );
	}

	public function test_redirect_ignores_non_auth_paths() {
		$this->mockRedirectEnv();

		$this->assertNull( $this->redirectTarget( '/' ) );
		$this->assertNull( $this->redirectTarget( '/auth/' ) );
		$this->assertNull( $this->redirectTarget( '/authors/x' ) );
		$this->assertNull( $this->redirectTarget( '/sesamy/auth/acme/login?a=1' ) );
		$this->assertNull( $this->redirectTarget( '/blog/auth/acme' ) );
	}

	public function test_redirect_rejects_control_characters() {
		$this->mockRedirectEnv();

		$this->assertNull( $this->redirectTarget( "/auth/acme/login?a=1\r\nLocation: https://evil.example" ) );
		$this->assertNull( $this->redirectTarget( "/auth/acme\n/login" ) );
	}

	public function test_redirect_stays_on_site_host() {
		$this->mockRedirectEnv();

		$this->assertSame( 'https://example.com/sesamy/auth//evil.example/x', $this->redirectTarget( '/auth//evil.example/x' ) );
		$this->assertStringStartsWith( 'https://example.com/sesamy/auth/', $this->redirectTarget( '/auth/x?next=//evil.example' ) );
	}

	public function test_no_redirect_for_non_auth_path_in_proxy_mode() {
		$this->mockRedirectEnv();
		$_SERVER['REQUEST_URI'] = '/blog/post?x=%40';
		WP_Mock::userFunction( 'wp_safe_redirect', [ 'times' => 0 ] );

		// Returning at all (no exit) plus the times=0 expectation is the assertion.
		( new Router() )->maybe_redirect_unprefixed_auth();

		$this->addToAssertionCount( 1 );
	}

	public function test_no_redirect_when_proxy_mode_is_off() {
		$this->mockRedirectEnv( false );
		$_SERVER['REQUEST_URI'] = '/auth/acme/login?login_hint=a%40b.com';
		WP_Mock::userFunction( 'wp_safe_redirect', [ 'times' => 0 ] );

		( new Router() )->maybe_redirect_unprefixed_auth();

		$this->addToAssertionCount( 1 );
	}
}
