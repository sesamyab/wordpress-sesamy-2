<?php
/**
 * DCR registration request: the API grant is pinned on the Initial Access
 * Token at `connect/start`, so `/oidc/register` must not send it.
 *
 * @package Sesamy2
 */

use PHPUnit\Framework\TestCase;
use SesamyPlugin\Connect\AuthHeroClient;

class AuthHeroClientTest extends TestCase {

	/**
	 * Arguments of the last `wp_remote_post` call.
	 *
	 * @var array<string, mixed>|null
	 */
	private $captured_args = null;

	protected function setUp(): void {
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		$this->captured_args = null;
	}

	private function setupCommonMocks(): void {
		WP_Mock::userFunction( 'wp_get_environment_type', [ 'return' => 'production' ] );
		WP_Mock::userFunction( 'home_url', [ 'return' => fn( $path = '' ) => 'https://example.com' . $path ] );
		WP_Mock::userFunction( 'get_option', [ 'return' => fn( $name, $default_value = false ) => $default_value ] );
		WP_Mock::userFunction( 'wp_json_encode', [ 'return' => fn( $value ) => json_encode( $value ) ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test double for wp_json_encode itself.
		WP_Mock::userFunction(
			'wp_remote_post',
			[
				'return' => function ( $url, $args ) {
					$this->captured_args = $args;
					return [ 'stub_response' => true ];
				},
			]
		);
		WP_Mock::userFunction( 'is_wp_error', [ 'return' => false ] );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code', [ 'return' => 201 ] );
		WP_Mock::userFunction(
			'wp_remote_retrieve_body',
			[ 'return' => '{"client_id":"cid","client_secret":"secret"}' ]
		);
	}

	/**
	 * AuthHero answers 400 "Field \"audience\" can only be set by an Initial
	 * Access Token constraint" when the body carries `audience` or `scope`.
	 */
	public function test_register_body_carries_no_audience_or_scope() {
		$this->setupCommonMocks();

		$result = AuthHeroClient::register( 'iat', 'ACME site' );

		$this->assertIsArray( $result );
		$body = json_decode( (string) $this->captured_args['body'], true );
		$this->assertSame( 'ACME site', $body['client_name'] );
		$this->assertSame( [ 'client_credentials' ], $body['grant_types'] );
		$this->assertArrayNotHasKey( 'audience', $body );
		$this->assertArrayNotHasKey( 'scope', $body );
	}

	public function test_register_forwards_the_picked_tenant() {
		$this->setupCommonMocks();

		AuthHeroClient::register( 'iat', 'ACME site', 'acme' );

		$this->assertSame( 'acme', $this->captured_args['headers']['tenant-id'] );
		$this->assertSame( 'Bearer iat', $this->captured_args['headers']['Authorization'] );
	}
}
