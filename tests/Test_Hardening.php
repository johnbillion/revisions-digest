<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Regression tests for the 1.0.0 security hardening pass.
 *
 * @group hardening
 */
class Test_Hardening extends TestCase {

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static int $editor_id;

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		self::$editor_id = $factory->user->create( [ 'role' => 'editor' ] );
	}

	public function set_up(): void {
		parent::set_up();

		// The webhook URL check remembers results for the request.
		\RevisionsDigest\webhook_status_memo()->exchangeArray( [] );
	}

	/**
	 * Dispatch a digest REST request as an editor.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 */
	private function dispatch_digest_request( array $params ): \WP_REST_Response {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::$editor_id );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_query_params( $params );

		$response       = $wp_rest_server->dispatch( $request );
		$wp_rest_server = null;

		return $response;
	}

	/**
	 * @dataProvider data_invalid_rest_params
	 *
	 * @param array<string, mixed> $params Query parameters.
	 */
	public function test_rest_rejects_out_of_range_params( array $params ): void {
		$response = $this->dispatch_digest_request( $params );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function data_invalid_rest_params(): array {
		return [
			'per_page zero'         => [ [ 'per_page' => '0' ] ],
			'per_page negative'     => [ [ 'per_page' => '-5' ] ],
			'per_page over max'     => [ [ 'per_page' => '101' ] ],
			'per_page not a number' => [ [ 'per_page' => 'abc' ] ],
			'page zero'             => [ [ 'page' => '0' ] ],
			'unknown group_by'      => [ [ 'group_by' => 'banana' ] ],
			'unknown period'        => [ [ 'period' => 'fortnight' ] ],
		];
	}

	public function test_rest_accepts_numeric_string_pagination(): void {
		$response = $this->dispatch_digest_request(
			[
				'per_page' => '100',
				'page'     => '2',
			]
		);

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_digest_falls_back_to_defaults_for_unknown_period_and_group_by(): void {
		$default = new Digest();
		$junk    = new Digest( 'fortnight', 'banana' );

		$this->assertSame( $default->get_cache_key(), $junk->get_cache_key() );
		$this->assertNotSame(
			$default->get_cache_key(),
			( new Digest( Digest::PERIOD_DAY, Digest::GROUP_BY_USER ) )->get_cache_key()
		);
	}

	/**
	 * @dataProvider data_unsafe_webhook_urls
	 */
	public function test_webhook_setting_rejects_internal_urls( string $url ): void {
		$this->assertSame(
			[ 'https://93.184.216.34/hook' ],
			\RevisionsDigest\sanitize_webhook_urls_setting( "https://93.184.216.34/hook\n" . $url )
		);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_unsafe_webhook_urls(): array {
		return [
			'loopback IP'       => [ 'http://127.0.0.1/hook' ],
			'loopback hostname' => [ 'http://localhost/hook' ],
			'private range'     => [ 'http://10.0.0.5/hook' ],
			'link-local'        => [ 'http://169.254.169.254/latest/meta-data/' ],
			'credentials'       => [ 'https://user:pass@93.184.216.34/hook' ],
			'unusual port'      => [ 'https://93.184.216.34:6379/' ],
		];
	}

	public function test_webhooks_are_sent_with_safe_request_args(): void {
		update_option( 'revisions_digest_webhook_urls', [ 'https://93.184.216.34/hook' ] );
		delete_option( 'revisions_digest_webhook_last_sent' );

		$captured = [];
		$capture  = static function ( $pre, array $args ) use ( &$captured ): array {
			$captured[] = $args;
			return [
				'response' => [ 'code' => 200 ],
				'body'     => 'ok',
			];
		};
		add_filter( 'pre_http_request', $capture, 10, 2 );

		\RevisionsDigest\send_digest_webhooks();

		remove_filter( 'pre_http_request', $capture, 10 );

		$this->assertCount( 1, $captured );
		$this->assertTrue( $captured[0]['reject_unsafe_urls'] );
		$this->assertSame( 0, $captured[0]['redirection'] );
	}

	/**
	 * A URL saved before the setting validated hosts must still reach the
	 * HTTP API, which is what refuses it, rather than being silently dropped.
	 */
	public function test_stored_internal_webhook_url_is_refused_at_send_time(): void {
		update_option( 'revisions_digest_webhook_urls', [ 'http://127.0.0.1/hook' ] );
		delete_option( 'revisions_digest_webhook_last_sent' );

		$responses = [];
		$record    = static function ( $response ) use ( &$responses ) {
			$responses[] = $response;
		};
		add_action( 'http_api_debug', $record );

		\RevisionsDigest\send_digest_webhooks();

		remove_action( 'http_api_debug', $record );

		$this->assertCount( 1, $responses );
		$this->assertWPError( $responses[0] );
		$this->assertSame( 'A valid URL was not provided.', $responses[0]->get_error_message() );
	}

	/**
	 * @dataProvider data_shipped_php_files
	 */
	public function test_shipped_php_file_exits_when_loaded_directly( string $file ): void {
		$path = dirname( __DIR__ ) . '/' . $file;

		$this->assertFileExists( $path );

		$output = [];
		$status = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $path ) . ' 2>&1', $output, $status );

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertSame( [], $output );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_shipped_php_files(): array {
		$root  = dirname( __DIR__ );
		$files = array_merge(
			(array) glob( $root . '/*.php' ),
			(array) glob( $root . '/includes/*.php' )
		);

		$data = [];
		foreach ( $files as $file ) {
			$relative = ltrim( str_replace( $root, '', (string) $file ), '/' );

			// Development-only, excluded from the release by .distignore.
			if ( 'phpstan-bootstrap.php' === $relative ) {
				continue;
			}

			$data[ $relative ] = [ $relative ];
		}

		return $data;
	}

	public function test_deactivation_clears_every_scheduled_event(): void {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'revisions_digest_send_emails' );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, 'revisions_digest_send_emails' );

		\RevisionsDigest\deactivate_cron_events();

		$this->assertFalse( wp_next_scheduled( 'revisions_digest_send_emails' ) );
	}

	/**
	 * Every option name the plugin reads or writes.
	 *
	 * Collected from the source so an option added later without uninstall
	 * cleanup fails the test below.
	 *
	 * @return string[]
	 */
	private function get_option_names_used_by_plugin(): array {
		$root   = dirname( __DIR__ );
		$source = '';
		foreach ( array_merge( [ $root . '/revisions-digest.php' ], (array) glob( $root . '/includes/*.php' ) ) as $file ) {
			$source .= file_get_contents( (string) $file );
		}

		preg_match_all(
			"/(?:(?:get|update|add|delete)_option\\(\\s*|register_setting\\(\\s*'[a-z_]+',\\s*|_OPTION\\s*=\\s*)'(revisions_digest_[a-z0-9_]+)'/",
			$source,
			$matches
		);

		$names = array_values( array_unique( $matches[1] ) );
		sort( $names );

		return $names;
	}

	/**
	 * Run the uninstall routine. The file declares functions, so it can only
	 * be loaded once per process.
	 */
	private function run_uninstall(): void {
		if ( function_exists( 'RevisionsDigest\\uninstall' ) ) {
			\RevisionsDigest\uninstall();
			return;
		}

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'revisions-digest/revisions-digest.php' );
		}
		require dirname( __DIR__ ) . '/uninstall.php';
	}

	/**
	 * Digests cached before an external object cache was enabled are still
	 * rows in the options table, and core's own cleanup skips them.
	 */
	public function test_uninstall_removes_database_transients_with_external_object_cache(): void {
		$key = 'revisions_digest_' . md5( 'left behind' );
		add_option( '_transient_' . $key, [ 'cached' ], '', false );
		add_option( '_transient_timeout_' . $key, time() + HOUR_IN_SECONDS, '', false );
		add_option( '_transient_unrelated_plugin', 'keep', '', false );

		$previous = wp_using_ext_object_cache( true );
		try {
			$this->run_uninstall();
		} finally {
			wp_using_ext_object_cache( (bool) $previous );
		}

		$this->assertFalse( get_option( '_transient_' . $key ) );
		$this->assertFalse( get_option( '_transient_timeout_' . $key ) );
		$this->assertSame( 'keep', get_option( '_transient_unrelated_plugin' ) );
	}

	/**
	 * Test email locks are option rows named after a user or a subscription,
	 * so they can only be found by prefix.
	 */
	public function test_uninstall_removes_test_email_locks(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$this->assertSame( 0, \RevisionsDigest\claim_test_email_slot( 'sub_example', $user_id ) );

		$user_lock         = 'revisions_digest_test_user_' . $user_id;
		$subscription_lock = 'revisions_digest_test_sub_' . md5( 'sub_example' );
		$this->assertNotFalse( get_option( $user_lock ) );
		$this->assertNotFalse( get_option( $subscription_lock ) );
		wp_cache_flush();

		// An underscore is a wildcard in LIKE. Names that only match that way must survive.
		add_option( 'revisions_digest_testXuser_1', 'keep', '', false );
		add_option( 'unrelated_revisions_digest_test_user_1', 'keep', '', false );

		$this->run_uninstall();
		wp_cache_flush();

		$this->assertFalse( get_option( $user_lock ) );
		$this->assertFalse( get_option( $subscription_lock ) );
		$this->assertSame( 'keep', get_option( 'revisions_digest_testXuser_1' ) );
		$this->assertSame( 'keep', get_option( 'unrelated_revisions_digest_test_user_1' ) );
	}

	public function test_uninstall_removes_post_meta(): void {
		$tracked = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$marked  = self::factory()->post->create( [ 'post_type' => 'page' ] );

		update_post_meta( $tracked, \RevisionsDigest\Digest::PUBLIC_REVISION_META, 123 );
		update_post_meta( $marked, \RevisionsDigest\Digest::PUBLIC_REVISION_META, \RevisionsDigest\Digest::NOT_PUBLIC );
		update_post_meta( $tracked, 'unrelated_meta', 'keep' );

		$this->assertSame( '_revisions_digest_public_revision', \RevisionsDigest\Digest::PUBLIC_REVISION_META );

		$this->run_uninstall();

		$this->assertFalse( metadata_exists( 'post', $tracked, \RevisionsDigest\Digest::PUBLIC_REVISION_META ) );
		$this->assertFalse( metadata_exists( 'post', $marked, \RevisionsDigest\Digest::PUBLIC_REVISION_META ) );
		$this->assertSame( 'keep', get_post_meta( $tracked, 'unrelated_meta', true ) );
	}

	public function test_uninstall_removes_revision_snapshots(): void {
		$page     = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$revision = self::factory()->post->create(
			[
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $page,
			]
		);
		add_metadata( 'post', $revision, \RevisionsDigest\Meta_Changes::SNAPSHOT_META, [ 'v' => 1 ] );

		$this->assertSame( '_revisions_digest_snapshot', \RevisionsDigest\Meta_Changes::SNAPSHOT_META );

		$this->run_uninstall();

		$this->assertFalse( metadata_exists( 'post', $revision, \RevisionsDigest\Meta_Changes::SNAPSHOT_META ) );
	}

	public function test_uninstall_removes_all_plugin_data(): void {
		$names = $this->get_option_names_used_by_plugin();

		$this->assertContains( 'revisions_digest_subscriptions', $names );
		$this->assertContains( 'revisions_digest_webhook_urls', $names );
		$this->assertContains( 'revisions_digest_cache_version', $names );

		foreach ( $names as $name ) {
			update_option( $name, 'value' );
		}
		update_option( 'unrelated_option', 'keep' );
		set_transient( 'revisions_digest_' . md5( 'cached' ), [ 'cached' ], HOUR_IN_SECONDS );
		set_transient( 'unrelated_transient', 'keep', HOUR_IN_SECONDS );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'revisions_digest_send_emails' );

		$this->run_uninstall();

		foreach ( $names as $name ) {
			$this->assertFalse( get_option( $name ), "$name should be deleted on uninstall." );
		}
		// With an external object cache the transient lives in the cache and
		// is left to expire, so it is only gone at once when database-backed.
		if ( ! wp_using_ext_object_cache() ) {
			$this->assertFalse( get_transient( 'revisions_digest_' . md5( 'cached' ) ) );
		}
		$this->assertFalse( wp_next_scheduled( 'revisions_digest_send_emails' ) );
		$this->assertSame( 'keep', get_option( 'unrelated_option' ) );
		$this->assertSame( 'keep', get_transient( 'unrelated_transient' ) );
	}

	public function test_subscriptions_option_is_not_autoloaded(): void {
		delete_option( 'revisions_digest_subscriptions' );

		// Every subscription needs an owner.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$id = \RevisionsDigest\add_email_subscription( [ 'email' => 'reader@example.org' ] );

		$this->assertIsString( $id );
		$this->assertArrayNotHasKey( 'revisions_digest_subscriptions', wp_load_alloptions( true ) );
		$this->assertArrayHasKey( $id, \RevisionsDigest\get_email_subscriptions() );
	}

	public function test_existing_sensitive_options_stop_being_autoloaded(): void {
		$options = [ 'revisions_digest_subscriptions', 'revisions_digest_webhook_urls' ];

		foreach ( $options as $option ) {
			delete_option( $option );
			add_option( $option, [ 'stored' ], '', true );
			$this->assertArrayHasKey( $option, wp_load_alloptions( true ) );
		}

		\RevisionsDigest\disable_sensitive_option_autoload();

		foreach ( $options as $option ) {
			// Before WordPress 6.4 there is no API for this and nothing changes.
			if ( function_exists( 'wp_set_options_autoload' ) ) {
				$this->assertArrayNotHasKey( $option, wp_load_alloptions( true ) );
			} else {
				$this->assertArrayHasKey( $option, wp_load_alloptions( true ) );
			}
			$this->assertSame( [ 'stored' ], get_option( $option ) );
		}
	}

	/**
	 * @dataProvider data_rss_enabled_values
	 *
	 * @param mixed $submitted The submitted value.
	 */
	public function test_rss_enabled_setting_is_stored_as_boolean( $submitted, bool $expected ): void {
		global $wp_registered_settings;
		unset( $wp_registered_settings['revisions_digest_rss_enabled'] );
		remove_all_filters( 'sanitize_option_revisions_digest_rss_enabled' );

		\RevisionsDigest\register_settings();

		$this->assertSame( $expected, sanitize_option( 'revisions_digest_rss_enabled', $submitted ) );
	}

	/**
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public function data_rss_enabled_values(): array {
		return [
			'checked'   => [ '1', true ],
			'unchecked' => [ '0', false ],
			'markup'    => [ '<script>alert(1)</script>', true ],
			'array'     => [ [ 'x' ], true ],
			'empty'     => [ '', false ],
		];
	}

	public function test_post_types_setting_keeps_only_public_types_with_revisions(): void {
		register_post_type(
			'rd_public_rev',
			[
				'public'   => true,
				'supports' => [ 'title', 'editor', 'revisions' ],
			]
		);
		register_post_type(
			'rd_public_norev',
			[
				'public'   => true,
				'supports' => [ 'title', 'editor' ],
			]
		);
		register_post_type(
			'rd_private_rev',
			[
				'public'   => false,
				'supports' => [ 'title', 'editor', 'revisions' ],
			]
		);

		$result = \RevisionsDigest\sanitize_post_types_setting(
			[ 'page', 'post', 'rd_public_rev', 'rd_public_norev', 'rd_private_rev', 'attachment', 'not_registered', '<b>x</b>', [ 'nested' ] ]
		);

		unregister_post_type( 'rd_public_rev' );
		unregister_post_type( 'rd_public_norev' );
		unregister_post_type( 'rd_private_rev' );

		$this->assertSame( [ 'page', 'post', 'rd_public_rev' ], $result );
	}

	public function test_post_types_setting_defaults_for_non_array(): void {
		$this->assertSame( [ 'page' ], \RevisionsDigest\sanitize_post_types_setting( 'page' ) );
	}

	/**
	 * Make webhook host lookups return a fixed answer instead of using DNS.
	 *
	 * @param array<string, string|false> $map Host to IPv4 address, or false for a failed lookup.
	 */
	private function stub_webhook_dns( array $map ): void {
		add_filter(
			'revisions_digest_pre_resolve_webhook_host',
			static function ( $ip, string $host ) use ( $map ) {
				return array_key_exists( $host, $map ) ? $map[ $host ] : $ip;
			},
			10,
			2
		);
	}

	public function test_webhook_setting_keeps_url_when_dns_lookup_fails(): void {
		$this->stub_webhook_dns( [ 'hooks.example.test' => false ] );

		$this->assertSame(
			[ 'https://hooks.example.test/services/AAA' ],
			\RevisionsDigest\sanitize_webhook_urls_setting( 'https://hooks.example.test/services/AAA' )
		);
		$this->assertSame(
			'unresolved',
			\RevisionsDigest\get_webhook_url_status( 'https://hooks.example.test/services/AAA' )
		);
	}

	public function test_webhook_setting_drops_host_that_resolves_to_private_address(): void {
		$this->stub_webhook_dns( [ 'intranet.example.test' => '10.0.0.5' ] );

		$this->assertSame( [], \RevisionsDigest\sanitize_webhook_urls_setting( 'https://intranet.example.test/hook' ) );
		$this->assertSame( 'unsafe', \RevisionsDigest\get_webhook_url_status( 'https://intranet.example.test/hook' ) );
	}

	public function test_webhook_url_status_for_ip_literals(): void {
		$this->assertSame( 'safe', \RevisionsDigest\get_webhook_url_status( 'https://93.184.216.34/hook' ) );
		$this->assertSame( 'unsafe', \RevisionsDigest\get_webhook_url_status( 'http://127.0.0.1/hook' ) );
	}

	/**
	 * Count the requests that reach the HTTP API, answering each with a 200.
	 *
	 * The filter runs before core validates the URL, so a request counted here
	 * was not stopped by the plugin.
	 *
	 * @param string[] $requested Collects the requested URLs.
	 */
	private function capture_http_requests( array &$requested ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, array $args, string $url ) use ( &$requested ): array {
				$requested[] = $url;
				return [
					'headers'  => [],
					'response' => [ 'code' => 200 ],
					'body'     => 'ok',
				];
			},
			10,
			3
		);
	}

	/**
	 * Core only started refusing 169.254.0.0/16 well after WordPress 6.0, so
	 * the plugin has to refuse the cloud metadata range itself.
	 *
	 * @dataProvider data_link_local_webhook_urls
	 *
	 * @param array<string, string|false> $dns Stubbed host lookups.
	 */
	public function test_link_local_webhook_is_refused_before_the_http_api( string $url, array $dns ): void {
		$this->stub_webhook_dns( $dns );
		update_option( 'revisions_digest_webhook_urls', [ $url ] );
		delete_option( 'revisions_digest_webhook_last_sent' );

		$requested = [];
		$this->capture_http_requests( $requested );

		\RevisionsDigest\send_digest_webhooks();

		$this->assertSame( [], $requested );
		$this->assertTrue( \RevisionsDigest\webhook_url_is_link_local( $url ) );
		$this->assertSame( 'unsafe', \RevisionsDigest\get_webhook_url_status( $url ) );
	}

	/**
	 * @return array<string, array{0: string, 1: array<string, string|false>}>
	 */
	public function data_link_local_webhook_urls(): array {
		return [
			'metadata IP literal' => [ 'http://169.254.169.254/latest/meta-data/', [] ],
			'host resolving to it' => [ 'http://metadata.example.test/', [ 'metadata.example.test' => '169.254.169.254' ] ],
		];
	}

	public function test_public_webhook_is_not_link_local(): void {
		$this->assertFalse( \RevisionsDigest\webhook_url_is_link_local( 'https://93.184.216.34/hook' ) );
	}

	/**
	 * Answer webhook requests from a map of URL to response, recording each request.
	 *
	 * @param array<string, array<string, mixed>|\WP_Error> $responses Response per URL.
	 * @param array<int, array{url: string, body: mixed}>   $requests  Collects the requests made.
	 */
	private function stub_webhook_responses( array $responses, array &$requests ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, array $args, string $url ) use ( $responses, &$requests ) {
				$requests[] = [
					'url'  => $url,
					'body' => $args['body'],
				];
				return $responses[ $url ] ?? new \WP_Error( 'unexpected', 'Unexpected request to ' . $url );
			},
			10,
			3
		);
	}

	/**
	 * @param array<string, string> $headers Response headers.
	 * @return array<string, mixed>
	 */
	private static function http_response( int $code, array $headers = [] ): array {
		return [
			'headers'  => $headers,
			'response' => [ 'code' => $code ],
			'body'     => '',
		];
	}

	/**
	 * @param string[] $urls Webhook URLs to configure.
	 */
	private function configure_webhooks( array $urls ): void {
		update_option( 'revisions_digest_webhook_urls', $urls );
		delete_option( 'revisions_digest_webhook_last_sent' );
		delete_option( 'revisions_digest_webhook_failures' );
		delete_option( 'revisions_digest_webhook_retry' );
	}

	/**
	 * @dataProvider data_failed_webhook_responses
	 *
	 * @param array<string, mixed>|\WP_Error $response The endpoint's response.
	 */
	public function test_failed_webhook_delivery_is_recorded_and_retried( $response, string $expected_message ): void {
		$url = 'https://93.184.216.34/hook';
		$this->configure_webhooks( [ $url ] );

		$requests = [];
		$this->stub_webhook_responses( [ $url => $response ], $requests );

		$before = time();
		\RevisionsDigest\send_digest_webhooks();

		$this->assertCount( 1, $requests );
		$this->assertFalse( get_option( 'revisions_digest_webhook_last_sent' ), 'A failed digest must stay due.' );

		$failures = \RevisionsDigest\get_webhook_failures();
		$this->assertArrayHasKey( $url, $failures );
		$this->assertStringContainsString( $expected_message, $failures[ $url ]['message'] );
		$this->assertGreaterThanOrEqual( $before, $failures[ $url ]['time'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>|\WP_Error, 1: string}>
	 */
	public function data_failed_webhook_responses(): array {
		return [
			'transport error'           => [ new \WP_Error( 'http_request_failed', 'Connection refused' ), 'Connection refused' ],
			'server error'              => [ self::http_response( 500 ), '500' ],
			'not found'                 => [ self::http_response( 404 ), '404' ],
			'redirect without location' => [ self::http_response( 301 ), '301' ],
		];
	}

	public function test_refused_webhook_url_is_recorded_as_failure(): void {
		$this->configure_webhooks( [ 'http://127.0.0.1:8065/hooks/abc' ] );

		\RevisionsDigest\send_digest_webhooks();

		$this->assertFalse( get_option( 'revisions_digest_webhook_last_sent' ) );
		$this->assertArrayHasKey( 'http://127.0.0.1:8065/hooks/abc', \RevisionsDigest\get_webhook_failures() );
	}

	/**
	 * A redirect is never followed: the digest would otherwise be POSTed to a
	 * host the admin did not configure.
	 *
	 * @dataProvider data_webhook_redirects
	 */
	public function test_webhook_redirect_is_a_failure_that_names_the_location( int $code, string $location ): void {
		$url = 'https://93.184.216.34/hook';
		$this->configure_webhooks( [ $url ] );

		$requests = [];
		$this->stub_webhook_responses(
			[
				$url => self::http_response( $code, [ 'location' => $location ] ),
			],
			$requests
		);

		\RevisionsDigest\send_digest_webhooks();

		$this->assertSame( [ $url ], wp_list_pluck( $requests, 'url' ) );
		$this->assertFalse( get_option( 'revisions_digest_webhook_last_sent' ) );

		$failures = \RevisionsDigest\get_webhook_failures();
		$this->assertArrayHasKey( $url, $failures );
		$this->assertStringContainsString( (string) $code, $failures[ $url ]['message'] );
		$this->assertStringContainsString( $location, $failures[ $url ]['message'] );
	}

	/**
	 * @return array<string, array{0: int, 1: string}>
	 */
	public function data_webhook_redirects(): array {
		return [
			'another host'     => [ 302, 'https://198.51.100.7/collect' ],
			'https downgrade'  => [ 301, 'http://93.184.216.34/hook' ],
			'internal address' => [ 307, 'http://169.254.169.254/latest/meta-data/' ],
			'same host'        => [ 308, 'https://93.184.216.34/v2/hook' ],
		];
	}

	public function test_webhook_redirect_message_resolves_a_relative_location(): void {
		$url = 'https://93.184.216.34/hook';
		$this->configure_webhooks( [ $url ] );

		$requests = [];
		$this->stub_webhook_responses( [ $url => self::http_response( 301, [ 'location' => '/v2/hook' ] ) ], $requests );

		\RevisionsDigest\send_digest_webhooks();

		$this->assertStringContainsString(
			'https://93.184.216.34/v2/hook',
			\RevisionsDigest\get_webhook_failures()[ $url ]['message']
		);
	}

	public function test_webhook_redirect_with_unusable_location_reports_the_status_only(): void {
		$url = 'https://93.184.216.34/hook';
		$this->configure_webhooks( [ $url ] );

		$requests = [];
		$this->stub_webhook_responses( [ $url => self::http_response( 302, [ 'location' => 'javascript:alert(1)' ] ) ], $requests );

		\RevisionsDigest\send_digest_webhooks();

		$this->assertSame(
			'The endpoint responded with HTTP status 302.',
			\RevisionsDigest\get_webhook_failures()[ $url ]['message']
		);
	}

	public function test_partial_webhook_success_advances_the_schedule_and_clears_old_failures(): void {
		$good = 'https://93.184.216.34/good';
		$bad  = 'https://93.184.216.34/bad';
		$this->configure_webhooks( [ $good, $bad ] );
		update_option(
			'revisions_digest_webhook_failures',
			[
				$good => [
					'time'    => 1,
					'message' => 'stale',
				],
			]
		);

		$requests = [];
		$this->stub_webhook_responses(
			[
				$good => self::http_response( 200 ),
				$bad  => self::http_response( 502 ),
			],
			$requests
		);

		\RevisionsDigest\send_digest_webhooks();

		$this->assertNotEmpty( get_option( 'revisions_digest_webhook_last_sent' ) );
		$this->assertSame( [ $bad ], array_keys( \RevisionsDigest\get_webhook_failures() ) );
		$this->assertArrayNotHasKey( 'revisions_digest_webhook_failures', wp_load_alloptions( true ) );
	}

	public function test_webhook_setting_shows_the_last_failure(): void {
		$url = 'https://93.184.216.34/hook?a=1&b=2';
		update_option( 'revisions_digest_webhook_urls', [ $url ] );
		update_option(
			'revisions_digest_webhook_failures',
			[
				$url                           => [
					'time'    => time(),
					'message' => 'A valid URL was not provided. <script>',
				],
				'https://93.184.216.34/removed' => [
					'time'    => time(),
					'message' => 'No longer configured',
				],
			]
		);

		ob_start();
		\RevisionsDigest\render_webhook_urls_setting();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'A valid URL was not provided. &lt;script&gt;', $output );
		$this->assertStringNotContainsString( '<script>', $output );
		$this->assertStringNotContainsString( 'No longer configured', $output );
	}

	/**
	 * WP_Query treats an empty post type list as "post", so an empty result
	 * would silently switch the digest to posts.
	 *
	 * @dataProvider data_post_types_filtered_to_nothing
	 *
	 * @param array<int, mixed> $submitted The submitted post types.
	 */
	public function test_post_types_setting_never_stores_an_empty_list( array $submitted ): void {
		$this->assertSame( [ 'page' ], \RevisionsDigest\sanitize_post_types_setting( $submitted ) );
	}

	/**
	 * @return array<string, array{0: array<int, mixed>}>
	 */
	public function data_post_types_filtered_to_nothing(): array {
		return [
			'empty'             => [ [] ],
			'unregistered type' => [ [ 'not_registered' ] ],
			'no revisions'      => [ [ 'attachment' ] ],
		];
	}

	/**
	 * The field is the rendered title, as core's title.rendered is: it can
	 * hold entities and markup. The dashboard script decodes it before escaping.
	 */
	public function test_rest_post_title_is_the_rendered_title(): void {
		Digest::flush_cache();

		$page = self::post_factory(
			[
				'post_title' => "Adam's 5 &lt; 6 Guide",
				'post_date'  => gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) ),
			]
		);

		$response = $this->dispatch_digest_request( [ 'per_page' => '100' ] );
		$titles   = wp_list_pluck( $response->get_data()['changes'], 'post_title', 'post_id' );

		$this->assertArrayHasKey( $page->ID, $titles );
		$this->assertSame( get_the_title( $page->ID ), $titles[ $page->ID ] );
		$this->assertStringContainsString( '&lt;', $titles[ $page->ID ] );
	}

	/**
	 * A failed lookup only excuses a host that otherwise looks fine: the
	 * checks that need no DNS still apply.
	 *
	 * @dataProvider data_unresolvable_but_invalid_webhook_urls
	 */
	public function test_unresolved_host_does_not_bypass_static_checks( string $url ): void {
		add_filter( 'revisions_digest_pre_resolve_webhook_host', '__return_false' );

		$this->assertSame( 'unsafe', \RevisionsDigest\get_webhook_url_status( $url ) );
		$this->assertSame( [], \RevisionsDigest\sanitize_webhook_urls_setting( [ $url ] ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_unresolvable_but_invalid_webhook_urls(): array {
		return [
			'IPv6 loopback literal' => [ 'http://[::1]/hook' ],
			'disallowed port'       => [ 'https://typo.example.test:9999/hook' ],
			'credentials'           => [ 'https://user:pass@typo.example.test/hook' ],
			'private IP literal'    => [ 'http://192.168.1.10/hook' ],
			'link-local IP literal' => [ 'http://169.254.169.254/hook' ],
		];
	}

	public function test_allowed_port_filter_applies_to_unresolved_host(): void {
		add_filter( 'revisions_digest_pre_resolve_webhook_host', '__return_false' );
		$allow = static function ( array $ports ): array {
			$ports[] = 8065;
			return $ports;
		};
		add_filter( 'http_allowed_safe_ports', $allow );

		$status = \RevisionsDigest\get_webhook_url_status( 'https://chat.example.test:8065/hooks/abc' );

		remove_filter( 'http_allowed_safe_ports', $allow );

		$this->assertSame( 'unresolved', $status );
	}

	/**
	 * "localhost" resolves from the hosts file, so this needs no network.
	 */
	public function test_external_host_filter_allows_an_internal_webhook_host(): void {
		$this->assertSame( 'unsafe', \RevisionsDigest\get_webhook_url_status( 'http://localhost/hooks/abc' ) );

		$allow = static function ( bool $external, string $host ): bool {
			return 'localhost' === $host ? true : $external;
		};
		add_filter( 'http_request_host_is_external', $allow, 10, 2 );

		$status = \RevisionsDigest\get_webhook_url_status( 'http://localhost/hooks/abc' );

		remove_filter( 'http_request_host_is_external', $allow, 10 );

		$this->assertSame( 'safe', $status );
	}

	/**
	 * A URL the HTTP API will refuse on delivery must not pass the save-time
	 * check. Here the host resolves to the IP the site itself is served
	 * from, which core exempts only when the URL names that IP directly.
	 */
	public function test_webhook_status_matches_what_the_http_api_will_accept(): void {
		update_option( 'home', 'http://127.0.0.1' );

		$this->assertSame( 'unsafe', \RevisionsDigest\get_webhook_url_status( 'http://localhost/hook' ) );
		$this->assertSame( 'safe', \RevisionsDigest\get_webhook_url_status( 'http://127.0.0.1/hook' ) );
	}

	/**
	 * Make the pending digest's next retry due now.
	 */
	private function make_webhook_retry_due(): void {
		$retry                 = \RevisionsDigest\get_webhook_retry();
		$retry['next_attempt'] = time() - 1;
		update_option( 'revisions_digest_webhook_retry', $retry );
	}

	/**
	 * A long outage must not lose a digest: retries slow down but the digest
	 * stays due until it is delivered.
	 */
	public function test_failing_webhook_is_retried_hourly_then_daily_until_delivered(): void {
		update_option( 'revisions_digest_period', Digest::PERIOD_MONTH );
		$url = 'https://93.184.216.34/hook';
		$this->configure_webhooks( [ $url ] );

		$requests = [];
		$response = self::http_response( 500 );
		add_filter(
			'pre_http_request',
			static function ( $pre, array $args, string $requested ) use ( &$requests, &$response ): array {
				$requests[] = $requested;
				return $response;
			},
			10,
			3
		);

		\RevisionsDigest\send_digest_webhooks();
		\RevisionsDigest\send_digest_webhooks();
		$this->assertCount( 2, $requests, 'The first failed runs are retried on the next hourly run.' );
		$this->assertSame( 2, \RevisionsDigest\get_webhook_retry()['failed_runs'] );

		\RevisionsDigest\send_digest_webhooks();
		$retry = \RevisionsDigest\get_webhook_retry();
		$this->assertSame( 3, $retry['failed_runs'] );
		$this->assertGreaterThan( time() + 20 * HOUR_IN_SECONDS, $retry['next_attempt'], 'After three failed runs the retry is daily.' );

		\RevisionsDigest\send_digest_webhooks();
		$this->assertCount( 3, $requests, 'Nothing is sent while waiting for the daily retry.' );
		$this->assertFalse( get_option( 'revisions_digest_webhook_last_sent' ), 'The digest is still owed.' );

		$this->make_webhook_retry_due();
		\RevisionsDigest\send_digest_webhooks();
		$this->assertCount( 4, $requests );
		$this->assertSame( 4, \RevisionsDigest\get_webhook_retry()['failed_runs'] );
		$this->assertFalse( get_option( 'revisions_digest_webhook_last_sent' ) );

		$response = self::http_response( 200 );
		$this->make_webhook_retry_due();
		\RevisionsDigest\send_digest_webhooks();

		$this->assertCount( 5, $requests );
		$this->assertNotEmpty( get_option( 'revisions_digest_webhook_last_sent' ) );
		$this->assertSame( 0, \RevisionsDigest\get_webhook_retry()['failed_runs'] );
		$this->assertFalse( get_option( 'revisions_digest_webhook_retry' ) );
		$this->assertSame( [], \RevisionsDigest\get_webhook_failures() );
	}

	public function test_webhook_retry_record_moves_to_the_new_digest(): void {
		$url = 'https://93.184.216.34/hook';
		$this->configure_webhooks( [ $url ] );
		update_option(
			'revisions_digest_webhook_retry',
			[
				'failed_runs'  => 9,
				'next_attempt' => time() - 1,
				'since'        => time() - 2 * WEEK_IN_SECONDS,
			]
		);

		$requests = [];
		$this->stub_webhook_responses( [ $url => self::http_response( 500 ) ], $requests );

		\RevisionsDigest\send_digest_webhooks();

		$retry = \RevisionsDigest\get_webhook_retry();
		$this->assertSame( 10, $retry['failed_runs'], 'The count carries over so the daily cadence holds.' );
		$this->assertGreaterThan( time() + 20 * HOUR_IN_SECONDS, $retry['next_attempt'] );
		$this->assertGreaterThanOrEqual( time() - 5, $retry['since'], 'The record now belongs to the new digest.' );
	}

	/**
	 * Without this a corrected URL would wait up to a day for its first try.
	 */
	public function test_changing_the_webhook_urls_clears_the_retry_wait(): void {
		update_option( 'revisions_digest_webhook_urls', [ 'https://93.184.216.34/typo' ] );
		update_option(
			'revisions_digest_webhook_retry',
			[
				'failed_runs'  => 3,
				'next_attempt' => time() + DAY_IN_SECONDS,
				'since'        => time(),
			]
		);

		update_option( 'revisions_digest_webhook_urls', [ 'https://93.184.216.34/hook' ] );

		$this->assertFalse( get_option( 'revisions_digest_webhook_retry' ) );
	}

	/**
	 * Core's URL check does its own lookup. When that fails for a host the
	 * plugin resolved to a public address, the URL is kept, not dropped.
	 */
	public function test_webhook_url_is_kept_when_only_cores_lookup_fails(): void {
		$this->stub_webhook_dns( [ 'hooks.example.test' => '93.184.216.34' ] );

		$this->assertSame( 'unresolved', \RevisionsDigest\get_webhook_url_status( 'https://hooks.example.test/services/AAA' ) );
		$this->assertSame(
			[ 'https://hooks.example.test/services/AAA' ],
			\RevisionsDigest\sanitize_webhook_urls_setting( 'https://hooks.example.test/services/AAA' )
		);
	}

	/**
	 * @dataProvider data_webhook_failure_notices
	 *
	 * @param array<string, int>|null $retry The stored retry record, if any.
	 */
	public function test_webhook_failure_notice_says_when_the_next_attempt_is( ?array $retry, bool $sent, string $expected ): void {
		$url = 'https://93.184.216.34/hook';
		update_option( 'revisions_digest_webhook_urls', [ $url ] );
		if ( $sent ) {
			update_option( 'revisions_digest_webhook_last_sent', time() );
		} else {
			delete_option( 'revisions_digest_webhook_last_sent' );
		}
		update_option(
			'revisions_digest_webhook_failures',
			[
				$url => [
					'time'    => time(),
					'message' => 'The endpoint responded with HTTP status 500.',
				],
			]
		);
		if ( null === $retry ) {
			delete_option( 'revisions_digest_webhook_retry' );
		} else {
			update_option( 'revisions_digest_webhook_retry', $retry );
		}

		ob_start();
		\RevisionsDigest\render_webhook_urls_setting();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( $expected, $output );
	}

	/**
	 * @return array<string, array{0: array<string, int>|null, 1: bool, 2: string}>
	 */
	public function data_webhook_failure_notices(): array {
		$now = time();

		return [
			'retrying hourly'                 => [
				[
					'failed_runs'  => 1,
					'next_attempt' => $now,
					'since'        => $now,
				],
				false,
				'It will be tried again within the hour.',
			],
			'retrying daily'                  => [
				[
					'failed_runs'  => 3,
					'next_attempt' => $now + DAY_IN_SECONDS,
					'since'        => $now,
				],
				false,
				'It will be tried again within a day.',
			],
			'other webhooks got through'      => [ null, true, 'It will be tried again with the next digest.' ],
			'retry cleared by a URL change'   => [ null, false, 'It will be tried again within the hour.' ],
		];
	}

	public function test_removing_a_webhook_url_clears_its_failure(): void {
		$kept    = 'https://93.184.216.34/kept';
		$removed = 'https://93.184.216.34/removed';
		update_option( 'revisions_digest_webhook_urls', [ $kept, $removed ] );
		update_option(
			'revisions_digest_webhook_failures',
			[
				$kept    => [
					'time'    => 5,
					'message' => 'kept',
				],
				$removed => [
					'time'    => 5,
					'message' => 'removed',
				],
			]
		);

		update_option( 'revisions_digest_webhook_urls', [ $kept ] );
		$this->assertSame( [ $kept ], array_keys( \RevisionsDigest\get_webhook_failures() ) );

		update_option( 'revisions_digest_webhook_urls', [] );
		$this->assertFalse( get_option( 'revisions_digest_webhook_failures' ) );
	}

	/**
	 * WP_Query treats an empty post type list as "post".
	 *
	 * @dataProvider data_empty_post_type_values
	 *
	 * @param mixed $stored The stored or filtered value.
	 */
	public function test_empty_post_types_fall_back_to_pages_when_read( $stored ): void {
		$filter = static function () use ( $stored ) {
			return $stored;
		};
		add_filter( 'revisions_digest_post_types', $filter );
		Digest::flush_cache();

		$page = self::post_factory(
			[
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) ),
			]
		);
		$post = self::post_factory(
			[
				'post_type' => 'post',
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) ),
			]
		);

		$digest_ids = wp_list_pluck( ( new Digest() )->get_changes(), 'post_id' );
		$legacy_ids = \RevisionsDigest\get_updated_posts( (int) strtotime( '-1 week' ) );

		remove_filter( 'revisions_digest_post_types', $filter );

		$this->assertContains( $page->ID, $digest_ids );
		$this->assertNotContains( $post->ID, $digest_ids );
		$this->assertContains( $page->ID, $legacy_ids );
		$this->assertNotContains( $post->ID, $legacy_ids );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function data_empty_post_type_values(): array {
		return [
			'empty array'       => [ [] ],
			'empty string'      => [ '' ],
			'only empty values' => [ [ '', null ] ],
		];
	}

	/**
	 * A filter that returns a single slug as a string is honoured rather
	 * than replaced by the default.
	 */
	public function test_post_types_filter_may_return_a_string(): void {
		add_filter( 'revisions_digest_post_types', static fn(): string => 'post' );
		Digest::flush_cache();

		$page = self::post_factory(
			[
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) ),
			]
		);
		$post = self::post_factory(
			[
				'post_type' => 'post',
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) ),
			]
		);

		$digest_ids = wp_list_pluck( ( new Digest() )->get_changes(), 'post_id' );
		$legacy_ids = \RevisionsDigest\get_updated_posts( (int) strtotime( '-1 week' ) );

		remove_all_filters( 'revisions_digest_post_types' );

		$this->assertContains( $post->ID, $digest_ids );
		$this->assertNotContains( $page->ID, $digest_ids );
		$this->assertContains( $post->ID, $legacy_ids );
		$this->assertNotContains( $page->ID, $legacy_ids );
	}

	/**
	 * Record the hosts the plugin looks up while sanitizing webhook URLs.
	 *
	 * Each lookup fails, so the URLs are kept as unresolved and no real DNS
	 * query is made.
	 *
	 * @param string[] $hosts Collects the hosts looked up.
	 */
	private function record_webhook_lookups( array &$hosts ): void {
		add_filter(
			'revisions_digest_pre_resolve_webhook_host',
			static function ( $ip, string $host ) use ( &$hosts ): bool {
				$hosts[] = $host;
				return false;
			},
			10,
			2
		);
	}

	/**
	 * Saving Settings > Reading re-submits every webhook URL. Only new or
	 * changed ones should cost a DNS lookup.
	 */
	public function test_saving_does_not_look_up_webhook_urls_that_are_already_stored(): void {
		$stored = [ 'https://one.example.test/hook', 'https://two.example.test/hook' ];
		update_option( 'revisions_digest_webhook_urls', $stored );

		$hosts = [];
		$this->record_webhook_lookups( $hosts );

		$result = \RevisionsDigest\sanitize_webhook_urls_setting(
			"https://one.example.test/hook\nhttps://two.example.test/hook\nhttps://three.example.test/hook"
		);

		$this->assertSame( [ 'three.example.test' ], $hosts );
		$this->assertSame( array_merge( $stored, [ 'https://three.example.test/hook' ] ), $result );
	}

	public function test_changed_webhook_url_is_checked_again(): void {
		update_option( 'revisions_digest_webhook_urls', [ 'https://one.example.test/hook' ] );

		$hosts = [];
		$this->record_webhook_lookups( $hosts );

		$result = \RevisionsDigest\sanitize_webhook_urls_setting( 'https://one.example.test/hook-v2' );

		$this->assertSame( [ 'one.example.test' ], $hosts );
		$this->assertSame( [ 'https://one.example.test/hook-v2' ], $result );
	}

	/**
	 * Only the DNS-backed part is skipped for a stored URL. The checks that
	 * need no lookup still run, so a stored URL that fails them is dropped.
	 */
	public function test_stored_webhook_url_still_gets_the_checks_that_need_no_lookup(): void {
		update_option(
			'revisions_digest_webhook_urls',
			[
				'http://192.168.1.10/hook',
				'https://one.example.test:9999/hook',
				'https://user:pass@one.example.test/hook',
				'https://one.example.test/hook',
			]
		);

		$hosts = [];
		$this->record_webhook_lookups( $hosts );

		$result = \RevisionsDigest\sanitize_webhook_urls_setting(
			"http://192.168.1.10/hook\nhttps://one.example.test:9999/hook\nhttps://user:pass@one.example.test/hook\nhttps://one.example.test/hook"
		);

		$this->assertSame( [ 'https://one.example.test/hook' ], $result );
		$this->assertSame( [], $hosts );
	}

	/**
	 * The remembered result must not outlive the request, or a stale answer
	 * would survive a DNS change.
	 */
	public function test_webhook_status_memo_is_not_kept_in_the_object_cache(): void {
		delete_option( 'revisions_digest_webhook_urls' );

		$hosts = [];
		$this->record_webhook_lookups( $hosts );

		\RevisionsDigest\sanitize_webhook_urls_setting( 'https://one.example.test/hook' );
		\RevisionsDigest\webhook_status_memo()->exchangeArray( [] );
		\RevisionsDigest\sanitize_webhook_urls_setting( 'https://one.example.test/hook' );

		$this->assertSame( [ 'one.example.test', 'one.example.test' ], $hosts, 'A new request looks the host up again.' );
	}

	/**
	 * WordPress runs the sanitize callback twice when the option is new.
	 */
	public function test_sanitizing_the_same_webhook_url_twice_looks_it_up_once(): void {
		delete_option( 'revisions_digest_webhook_urls' );

		$hosts = [];
		$this->record_webhook_lookups( $hosts );

		$first  = \RevisionsDigest\sanitize_webhook_urls_setting( 'https://one.example.test/hook' );
		$second = \RevisionsDigest\sanitize_webhook_urls_setting( 'https://one.example.test/hook' );

		$this->assertSame( [ 'one.example.test' ], $hosts );
		$this->assertSame( [ 'https://one.example.test/hook' ], $first );
		$this->assertSame( $first, $second );
	}

	/**
	 * The cache key has to follow the filtered post types, or a filter
	 * change is served a digest cached for different post types.
	 */
	public function test_cache_key_follows_the_filtered_post_types(): void {
		Digest::flush_cache();

		$post = self::post_factory(
			[
				'post_type' => 'post',
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) ),
			]
		);

		$pages_key = ( new Digest() )->get_cache_key();
		$this->assertNotContains( $post->ID, wp_list_pluck( ( new Digest() )->get_changes(), 'post_id' ) );

		add_filter( 'revisions_digest_post_types', static fn(): array => [ 'post' ] );

		$posts_key = ( new Digest() )->get_cache_key();
		$ids       = wp_list_pluck( ( new Digest() )->get_changes(), 'post_id' );

		remove_all_filters( 'revisions_digest_post_types' );

		$this->assertNotSame( $pages_key, $posts_key );
		$this->assertContains( $post->ID, $ids, 'The digest cached for pages must not be served.' );
	}
}
