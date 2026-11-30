<?php

namespace RevisionsDigest\Tests;

/**
 * Regression tests for the subscription, test email and unsubscribe hardening.
 *
 * @group subscriptions
 * @group security
 */
class Test_Subscription_Security extends TestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( 'revisions_digest_subscriptions' );
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		reset_phpmailer_instance();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tear_down();
	}

	/**
	 * Create a user with the given role and make them the current user.
	 *
	 * @param string $role The role to assign.
	 * @return \WP_User The created user.
	 */
	private function act_as( string $role ): \WP_User {
		$user_id = self::factory()->user->create( [ 'role' => $role ] );
		wp_set_current_user( $user_id );

		$user = get_userdata( $user_id );
		$this->assertInstanceOf( \WP_User::class, $user );

		return $user;
	}

	/**
	 * Dispatch one of the plugin's AJAX actions and return the decoded JSON response.
	 *
	 * @param string               $action The AJAX action name, without the wp_ajax_ prefix.
	 * @param array<string, mixed> $post   The POST fields.
	 * @return array{success: bool, data: array<string, mixed>} The decoded response.
	 */
	private function do_ajax( string $action, array $post ): array {
		$post['nonce'] = wp_create_nonce( 'revisions_digest_subscription' );
		$_POST         = $post;
		$_REQUEST      = $post;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function (): callable {
				return static function (): void {
					throw new \WPDieException( 'ajax die' );
				};
			}
		);

		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
		} catch ( \WPDieException $e ) {
			// Expected: wp_send_json() ends the request through wp_die().
			unset( $e );
		}
		$output = (string) ob_get_clean();

		$response = json_decode( $output, true );
		$this->assertIsArray( $response, 'AJAX handler did not return JSON: ' . $output );

		/** @var array<string, mixed> $data */
		$data = is_array( $response['data'] ?? null ) ? $response['data'] : [];

		return [
			'success' => true === ( $response['success'] ?? null ),
			'data'    => $data,
		];
	}

	/**
	 * Store a subscription directly, bypassing the creation checks.
	 *
	 * @param int    $user_id The owning user ID.
	 * @param string $email   The recipient address.
	 * @return string The subscription ID.
	 */
	private function seed_subscription( int $user_id, string $email ): string {
		$subscriptions = \RevisionsDigest\get_email_subscriptions();
		$id            = 'sub_seed' . count( $subscriptions );

		$subscriptions[ $id ] = [
			'email'      => $email,
			'frequency'  => 'daily',
			'post_types' => [ 'page' ],
			'created'    => time(),
			'last_sent'  => 0,
			'user_id'    => $user_id,
		];
		update_option( 'revisions_digest_subscriptions', $subscriptions );

		return $id;
	}

	/**
	 * Get the recipient addresses of every email sent during the test.
	 *
	 * @return string[] Recipient addresses.
	 */
	private function get_mail_recipients(): array {
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertInstanceOf( \MockPHPMailer::class, $mailer );

		/** @var array<int, array{to: array<int, array{0: string, 1: string}>}> $mock_sent */
		$mock_sent  = $mailer->mock_sent;
		$recipients = [];

		foreach ( $mock_sent as $sent ) {
			foreach ( $sent['to'] as $to ) {
				$recipients[] = $to[0];
			}
		}

		return $recipients;
	}

	/**
	 * Store a subscription the plugin cannot read next to the given ones.
	 *
	 * @return array<string, mixed> The malformed entry, keyed by its ID.
	 */
	private function seed_malformed_subscription(): array {
		$malformed = [
			'sub_broken' => [
				'email'     => 'broken@example.com',
				'frequency' => [ 'daily' ],
				'last_sent' => 0,
				'user_id'   => self::factory()->user->create( [ 'role' => 'administrator' ] ),
			],
		];
		$stored    = get_option( 'revisions_digest_subscriptions', [] );
		update_option( 'revisions_digest_subscriptions', array_merge( is_array( $stored ) ? $stored : [], $malformed ) );

		return $malformed;
	}

	public function test_malformed_subscription_survives_changes_to_other_subscriptions(): void {
		$admin     = $this->act_as( 'administrator' );
		$malformed = $this->seed_malformed_subscription();

		$id = \RevisionsDigest\add_email_subscription(
			[
				'email'     => $admin->user_email,
				'frequency' => 'weekly',
			]
		);
		$this->assertIsString( $id );
		$this->assertSame( $malformed['sub_broken'], get_option( 'revisions_digest_subscriptions' )['sub_broken'] ?? null, 'after add' );

		$this->assertTrue( \RevisionsDigest\update_email_subscription( $id, [ 'frequency' => 'daily' ] ) );
		$this->assertSame( $malformed['sub_broken'], get_option( 'revisions_digest_subscriptions' )['sub_broken'] ?? null, 'after update' );

		\RevisionsDigest\delete_email_subscription( $id );
		$stored = get_option( 'revisions_digest_subscriptions' );
		$this->assertSame( [ 'sub_broken' ], array_keys( $stored ), 'after delete' );

		// The plugin never offers it for sending or display.
		$this->assertArrayNotHasKey( 'sub_broken', \RevisionsDigest\get_email_subscriptions() );
		$this->assertWPError( \RevisionsDigest\update_email_subscription( 'sub_broken', [ 'frequency' => 'daily' ] ) );
	}

	public function test_malformed_subscription_is_not_sent(): void {
		$admin = $this->act_as( 'administrator' );
		$this->seed_malformed_subscription();
		$this->seed_subscription( $admin->ID, $admin->user_email );

		do_action( 'revisions_digest_send_emails' );

		$recipients = $this->get_mail_recipients();
		$this->assertContains( $admin->user_email, $recipients );
		$this->assertNotContains( 'broken@example.com', $recipients );
	}

	public function test_subscribe_ignores_non_string_email_and_frequency(): void {
		$admin = $this->act_as( 'administrator' );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => [ $admin->user_email ],
				'frequency' => [ 'daily' ],
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( [], \RevisionsDigest\get_email_subscriptions() );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => $admin->user_email,
				'frequency' => [ 'daily' ],
			]
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( [ 'weekly' ], array_column( \RevisionsDigest\get_email_subscriptions(), 'frequency' ) );
	}

	public function test_editor_cannot_subscribe_an_external_address(): void {
		$this->act_as( 'editor' );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => 'victim@external.test',
				'frequency' => 'daily',
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( [], \RevisionsDigest\get_email_subscriptions() );
	}

	public function test_editor_can_subscribe_their_own_address(): void {
		$user = $this->act_as( 'editor' );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => strtoupper( $user->user_email ),
				'frequency' => 'daily',
			]
		);

		$this->assertTrue( $response['success'] );
		$this->assertCount( 1, \RevisionsDigest\get_email_subscriptions() );
	}

	public function test_administrator_can_subscribe_any_address(): void {
		$this->act_as( 'administrator' );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => 'team@external.test',
				'frequency' => 'weekly',
			]
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'team@external.test', $response['data']['email'] );
	}

	public function test_editor_cannot_update_subscription_to_an_external_address(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'        => $id,
				'email'     => 'victim@external.test',
				'frequency' => 'weekly',
			]
		);

		$this->assertFalse( $response['success'] );

		$stored = \RevisionsDigest\get_subscription( $id );
		$this->assertIsArray( $stored );
		$this->assertSame( $user->user_email, $stored['email'] );
		$this->assertSame( 'daily', $stored['frequency'] );
	}

	public function test_subscriptions_are_capped_per_user(): void {
		$user = $this->act_as( 'editor' );

		add_filter(
			'revisions_digest_max_subscriptions_per_user',
			static function (): int {
				return 2;
			}
		);

		$request = [
			'email'     => $user->user_email,
			'frequency' => 'daily',
		];

		$this->assertTrue( $this->do_ajax( 'revisions_digest_add_subscription', $request )['success'] );
		$this->assertTrue( $this->do_ajax( 'revisions_digest_add_subscription', $request )['success'] );
		$this->assertFalse( $this->do_ajax( 'revisions_digest_add_subscription', $request )['success'] );
		$this->assertCount( 2, \RevisionsDigest\get_email_subscriptions() );
	}

	public function test_subscription_cap_counts_each_user_separately(): void {
		add_filter(
			'revisions_digest_max_subscriptions_per_user',
			static function (): int {
				return 1;
			}
		);

		$first = $this->act_as( 'editor' );
		$this->seed_subscription( $first->ID, $first->user_email );

		$second   = $this->act_as( 'editor' );
		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => $second->user_email,
				'frequency' => 'daily',
			]
		);

		$this->assertTrue( $response['success'] );
	}

	public function test_cron_skips_subscription_whose_owner_no_longer_exists(): void {
		$id = $this->seed_subscription( 999999, 'victim@external.test' );

		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [], $this->get_mail_recipients() );
		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ) );
	}

	public function test_cron_pauses_subscription_while_owner_lacks_the_capability(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$user->set_role( 'subscriber' );
		wp_set_current_user( 0 );

		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [], $this->get_mail_recipients() );
		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ), 'A temporary loss of the capability must not delete the subscription.' );

		// Sending resumes once the capability is back.
		$user->set_role( 'editor' );

		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [ $user->user_email ], $this->get_mail_recipients() );
	}

	public function test_subscription_cannot_be_created_without_an_owner(): void {
		wp_set_current_user( 0 );

		$result = \RevisionsDigest\add_email_subscription(
			[
				'email'     => 'cli-created@example.test',
				'frequency' => 'daily',
			]
		);

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_owner', $result->get_error_code() );
		$this->assertSame( [], \RevisionsDigest\get_email_subscriptions() );
	}

	public function test_subscription_cannot_be_created_for_a_user_that_does_not_exist(): void {
		wp_set_current_user( 0 );

		$result = \RevisionsDigest\add_email_subscription(
			[
				'email'     => 'cli-created@example.test',
				'frequency' => 'daily',
				'user_id'   => 999999,
			]
		);

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_owner', $result->get_error_code() );
	}

	public function test_code_can_create_a_subscription_for_an_explicit_owner(): void {
		$admin = $this->act_as( 'administrator' );
		wp_set_current_user( 0 );

		$id = \RevisionsDigest\add_email_subscription(
			[
				'email'     => 'cli-created@example.test',
				'frequency' => 'daily',
				'user_id'   => $admin->ID,
			]
		);

		$this->assertIsString( $id );

		$stored = \RevisionsDigest\get_subscription( $id );
		$this->assertIsArray( $stored );
		$this->assertSame( $admin->ID, $stored['user_id'] );

		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [ 'cli-created@example.test' ], $this->get_mail_recipients() );
	}

	public function test_explicit_owner_is_still_held_to_their_own_address(): void {
		$editor = $this->act_as( 'editor' );
		wp_set_current_user( 0 );

		$result = \RevisionsDigest\add_email_subscription(
			[
				'email'     => 'victim@external.test',
				'frequency' => 'daily',
				'user_id'   => $editor->ID,
			]
		);

		$this->assertWPError( $result );
		$this->assertSame( 'email_not_allowed', $result->get_error_code() );
	}

	public function test_ajax_request_cannot_choose_another_owner(): void {
		$admin = $this->act_as( 'administrator' );
		$user  = $this->act_as( 'editor' );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => 'victim@external.test',
				'frequency' => 'daily',
				'user_id'   => (string) $admin->ID,
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( [], \RevisionsDigest\get_user_subscription_ids( $admin->ID ) );
		$this->assertSame( [], \RevisionsDigest\get_user_subscription_ids( $user->ID ) );
	}

	/**
	 * @dataProvider data_ownerless_records
	 *
	 * @param array<string, mixed> $record The stored subscription.
	 */
	public function test_cron_skips_but_keeps_an_ownerless_subscription( array $record ): void {
		update_option( 'revisions_digest_subscriptions', [ 'sub_legacy' => $record ] );

		$this->assertFalse( \RevisionsDigest\is_subscription_owner_valid( $record ) );

		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [], $this->get_mail_recipients() );
		$this->assertFalse( \RevisionsDigest\send_digest_email( 'sub_legacy' ) );
		$this->assertSame( [], $this->get_mail_recipients() );
		$this->assertIsArray( \RevisionsDigest\get_subscription( 'sub_legacy' ), 'Cron must not delete the record.' );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function data_ownerless_records(): array {
		$record = [
			'email'      => 'legacy@external.test',
			'frequency'  => 'daily',
			'post_types' => [ 'page' ],
			'created'    => 1700000000,
			'last_sent'  => 0,
		];

		return [
			'no user_id key'      => [ $record ],
			'user_id zero'        => [ $record + [ 'user_id' => 0 ] ],
			'user_id not numeric' => [ $record + [ 'user_id' => 'admin' ] ],
			'user_id negative'    => [ $record + [ 'user_id' => -1 ] ],
		];
	}

	public function test_ownerless_subscription_cannot_be_given_a_new_address(): void {
		$id = $this->seed_subscription( 0, 'legacy@external.test' );

		$result = \RevisionsDigest\update_email_subscription( $id, [ 'email' => 'other@external.test' ] );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_owner', $result->get_error_code() );
	}

	public function test_cron_still_sends_to_a_valid_owner(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );
		wp_set_current_user( 0 );

		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [ $user->user_email ], $this->get_mail_recipients() );
		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ) );
	}

	public function test_send_digest_email_refuses_an_orphaned_subscription(): void {
		$id = $this->seed_subscription( 999999, 'victim@external.test' );

		$this->assertFalse( \RevisionsDigest\send_digest_email( $id ) );
		$this->assertSame( [], $this->get_mail_recipients() );
	}

	public function test_deleting_a_user_removes_their_subscriptions(): void {
		$user  = $this->act_as( 'editor' );
		$other = $this->act_as( 'editor' );
		$gone  = $this->seed_subscription( $user->ID, $user->user_email );
		$kept  = $this->seed_subscription( $other->ID, $other->user_email );

		wp_delete_user( $user->ID );

		$this->assertNull( \RevisionsDigest\get_subscription( $gone ) );
		$this->assertIsArray( \RevisionsDigest\get_subscription( $kept ) );
	}

	public function test_removing_a_user_from_the_site_removes_their_subscriptions(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		do_action( 'remove_user_from_blog', $user->ID, get_current_blog_id(), 0 );

		$this->assertNull( \RevisionsDigest\get_subscription( $id ) );
	}

	public function test_administrator_sees_every_subscription(): void {
		$editor = $this->act_as( 'editor' );
		$this->seed_subscription( $editor->ID, $editor->user_email );

		$this->act_as( 'administrator' );

		ob_start();
		\RevisionsDigest\render_subscription_section();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( $editor->user_email, $html );
		$this->assertStringContainsString( $editor->display_name, $html );
	}

	public function test_editor_sees_only_their_own_subscriptions(): void {
		$other = $this->act_as( 'editor' );
		$this->seed_subscription( $other->ID, $other->user_email );

		$user = $this->act_as( 'editor' );
		$mine = $this->seed_subscription( $user->ID, $user->user_email );

		ob_start();
		\RevisionsDigest\render_subscription_section();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-id="' . $mine . '"', $html );
		$this->assertStringNotContainsString( $other->user_email, $html );
	}

	public function test_test_email_is_throttled_per_subscription(): void {
		$owner = $this->act_as( 'editor' );
		$id    = $this->seed_subscription( $owner->ID, $owner->user_email );

		$first = $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] );
		$this->assertTrue( $first['success'] );

		// A different user who manages the site hits the same subscription.
		$this->act_as( 'administrator' );
		$second = $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] );

		$this->assertFalse( $second['success'] );
		$this->assertSame( [ $owner->user_email ], $this->get_mail_recipients() );
	}

	public function test_test_email_is_throttled_per_user(): void {
		$user   = $this->act_as( 'editor' );
		$first  = $this->seed_subscription( $user->ID, $user->user_email );
		$second = $this->seed_subscription( $user->ID, $user->user_email );

		$this->assertTrue( $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $first ] )['success'] );
		$this->assertFalse( $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $second ] )['success'] );
		$this->assertCount( 1, $this->get_mail_recipients() );
	}

	public function test_test_email_throttle_can_be_disabled(): void {
		add_filter( 'revisions_digest_test_email_throttle', '__return_zero' );

		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$this->assertTrue( $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] )['success'] );
		$this->assertTrue( $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] )['success'] );
		$this->assertCount( 2, $this->get_mail_recipients() );
	}

	public function test_timeframe_timestamp_is_rounded_down_to_the_hour(): void {
		$hour = 1700000000 - ( 1700000000 % HOUR_IN_SECONDS );

		$this->assertSame( $hour, \RevisionsDigest\normalize_timeframe_timestamp( $hour ) );
		$this->assertSame( $hour, \RevisionsDigest\normalize_timeframe_timestamp( $hour + 1 ) );
		$this->assertSame( $hour, \RevisionsDigest\normalize_timeframe_timestamp( $hour + HOUR_IN_SECONDS - 1 ) );
		$this->assertSame( $hour + HOUR_IN_SECONDS, \RevisionsDigest\normalize_timeframe_timestamp( $hour + HOUR_IN_SECONDS ) );
	}

	public function test_test_emails_in_the_same_hour_share_one_cache_key(): void {
		$start = \RevisionsDigest\get_test_email_window_start( 'weekly' );
		$this->assertSame( 0, $start % HOUR_IN_SECONDS );

		$hour   = 1700000000 - ( 1700000000 % HOUR_IN_SECONDS );
		$first  = new \RevisionsDigest\Digest(
			\RevisionsDigest\Digest::PERIOD_WEEK,
			\RevisionsDigest\Digest::GROUP_BY_POST,
			\RevisionsDigest\normalize_timeframe_timestamp( $hour + 10 )
		);
		$second = new \RevisionsDigest\Digest(
			\RevisionsDigest\Digest::PERIOD_WEEK,
			\RevisionsDigest\Digest::GROUP_BY_POST,
			\RevisionsDigest\normalize_timeframe_timestamp( $hour + 11 )
		);

		$this->assertSame( $first->get_cache_key(), $second->get_cache_key() );
	}

	public function test_scheduled_digest_starts_where_the_previous_one_stopped(): void {
		$last_sent = time() - DAY_IN_SECONDS - 1234;

		$this->assertSame(
			$last_sent,
			\RevisionsDigest\get_subscription_window_start(
				[
					'frequency' => 'daily',
					'last_sent' => $last_sent,
				]
			)
		);
	}

	public function test_first_scheduled_digest_covers_one_interval(): void {
		$start = \RevisionsDigest\get_subscription_window_start(
			[
				'frequency' => 'daily',
				'last_sent' => 0,
			]
		);

		$this->assertEqualsWithDelta( time() - DAY_IN_SECONDS, $start, 5 );
	}

	/**
	 * Create a page published a week before the given time, with one edit at that time.
	 *
	 * @param string $title The page title.
	 * @param int    $when  The Unix timestamp of the edit.
	 */
	private function create_page_edited_at( string $title, int $when ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$page = self::post_factory(
			[
				'post_title'   => $title,
				'post_content' => 'Draft wording',
			]
		);

		foreach ( [ 'Original wording zebra', 'Revised wording quokka' ] as $content ) {
			wp_update_post(
				[
					'ID'           => $page->ID,
					'post_content' => $content,
				]
			);
		}

		$published = gmdate( 'Y-m-d H:i:s', $when - WEEK_IN_SECONDS );
		$edited    = gmdate( 'Y-m-d H:i:s', $when );
		$local     = static function ( string $gmt ): string {
			return get_date_from_gmt( $gmt );
		};
		$revisions = array_keys( wp_get_post_revisions( $page->ID, [ 'order' => 'ASC' ] ) );
		$this->assertGreaterThanOrEqual( 2, count( $revisions ) );

		// The page and its earlier revisions date from publication, the last revision from the edit.
		$dates = array_fill_keys( $revisions, [ $published, $published ] );

		$dates[ $page->ID ]                         = [ $published, $edited ];
		$dates[ $revisions[ count( $revisions ) - 1 ] ] = [ $edited, $edited ];

		foreach ( $dates as $post_id => list( $date, $modified ) ) {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_date'         => $local( $date ),
					'post_date_gmt'     => $date,
					'post_modified'     => $local( $modified ),
					'post_modified_gmt' => $modified,
				],
				[ 'ID' => $post_id ]
			);
			clean_post_cache( $post_id );
		}

		\RevisionsDigest\Digest::flush_cache();
	}

	/**
	 * Run the scheduled sender and return the body of the one email it sent.
	 *
	 * @return string The email body.
	 */
	private function run_cron_and_get_body(): string {
		$bodies = $this->run_cron_and_get_bodies();
		$this->assertCount( 1, $bodies );

		return $bodies[0];
	}

	/**
	 * Run the scheduled sender and return the body of every email sent during the test.
	 *
	 * @return string[] The email bodies.
	 */
	private function run_cron_and_get_bodies(): array {
		wp_set_current_user( 0 );
		do_action( 'revisions_digest_send_emails' );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertInstanceOf( \MockPHPMailer::class, $mailer );

		/** @var array<int, array{body: string}> $mock_sent */
		$mock_sent = $mailer->mock_sent;

		return array_column( $mock_sent, 'body' );
	}

	public function test_scheduled_digest_does_not_repeat_an_edit_already_sent(): void {
		$user = $this->act_as( 'administrator' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		// The previous digest went out just over a day ago and already covered this edit.
		$last_sent = time() - DAY_IN_SECONDS - ( 30 * MINUTE_IN_SECONDS );
		\RevisionsDigest\update_email_subscription( $id, [ 'last_sent' => $last_sent ] );
		$this->create_page_edited_at( 'Already reported page', $last_sent - ( 15 * MINUTE_IN_SECONDS ) );

		$this->assertStringNotContainsString( 'Already reported page', $this->run_cron_and_get_body() );
	}

	public function test_scheduled_digest_includes_an_edit_made_since_the_previous_one(): void {
		$user = $this->act_as( 'administrator' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		// Cron ran late: the edit is older than one interval but newer than the previous digest.
		$last_sent = time() - DAY_IN_SECONDS - ( 3 * HOUR_IN_SECONDS );
		\RevisionsDigest\update_email_subscription( $id, [ 'last_sent' => $last_sent ] );
		$this->create_page_edited_at( 'Not yet reported page', $last_sent + ( 15 * MINUTE_IN_SECONDS ) );

		$body = $this->run_cron_and_get_body();

		$this->assertStringContainsString( 'Not yet reported page', $body );
		$this->assertStringContainsString( 'quokka', $body, 'The email should carry the diff of the edit.' );
	}

	public function test_each_subscription_records_the_time_its_own_digest_was_computed(): void {
		$user   = $this->act_as( 'editor' );
		$first  = $this->seed_subscription( $user->ID, $user->user_email );
		$second = $this->seed_subscription( $user->ID, $user->user_email );

		// Let a second pass while the first digest is computed, as in a long cron run.
		$computed = 0;
		add_filter(
			'revisions_digest_cache_ttl',
			static function ( $ttl ) use ( &$computed ) {
				if ( 1 === ++$computed ) {
					sleep( 1 );
				}
				return $ttl;
			}
		);

		$before = time();
		do_action( 'revisions_digest_send_emails' );

		$first_sub  = \RevisionsDigest\get_subscription( $first );
		$second_sub = \RevisionsDigest\get_subscription( $second );
		$this->assertIsArray( $first_sub );
		$this->assertIsArray( $second_sub );
		$this->assertSame( 2, $computed );
		$this->assertGreaterThanOrEqual( $before, $first_sub['last_sent'] );
		$this->assertGreaterThan( $first_sub['last_sent'], $second_sub['last_sent'], 'The second digest was computed after the pause.' );
	}

	public function test_scheduled_digest_is_not_cached(): void {
		$user = $this->act_as( 'editor' );
		$this->seed_subscription( $user->ID, $user->user_email );

		// Without an external object cache each new transient is a new option.
		$cached = [];
		add_action(
			'added_option',
			static function ( string $option ) use ( &$cached ): void {
				if ( 0 === strpos( $option, '_transient_revisions_digest_' ) ) {
					$cached[] = $option;
				}
			}
		);

		do_action( 'revisions_digest_send_emails' );

		$this->assertCount( 1, $this->get_mail_recipients() );
		$this->assertSame( [], $cached, 'The window of a scheduled digest never recurs, so caching it only leaves rows behind.' );
	}

	/**
	 * Simulate a request to an unsubscribe link and return the resulting wp_die() message.
	 *
	 * @param string $method The HTTP request method.
	 * @param string $id     The subscription ID.
	 * @param string $token  The unsubscribe token.
	 * @return string The message passed to wp_die().
	 */
	private function request_unsubscribe( string $method, string $id, string $token ): string {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET                      = [
			'revisions_digest_unsubscribe' => $id,
			'token'                        => $token,
		];

		try {
			\RevisionsDigest\handle_unsubscribe_request();
		} catch ( \WPDieException $e ) {
			return $e->getMessage();
		}

		$this->fail( 'The unsubscribe handler did not end the request.' );
	}

	public function test_unsubscribe_handler_is_hooked(): void {
		$this->assertNotFalse( has_action( 'template_redirect', 'RevisionsDigest\handle_unsubscribe_request' ) );
		$this->assertNotFalse( has_action( 'deleted_user', 'RevisionsDigest\delete_user_subscriptions' ) );
	}

	public function test_unsubscribe_request_without_parameters_is_ignored(): void {
		$_GET = [];

		\RevisionsDigest\handle_unsubscribe_request();

		$this->assertSame( [], \RevisionsDigest\get_email_subscriptions() );
	}

	public function test_unsubscribe_link_does_not_unsubscribe_on_get(): void {
		$id = $this->seed_subscription( 1, 'reader@example.test' );

		$message = $this->request_unsubscribe( 'GET', $id, \RevisionsDigest\get_unsubscribe_token( $id ) );

		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ) );
		$this->assertStringContainsString( '<form method="post"', $message );
	}

	public function test_unsubscribe_link_does_not_unsubscribe_on_head(): void {
		$id = $this->seed_subscription( 1, 'reader@example.test' );

		$this->request_unsubscribe( 'HEAD', $id, \RevisionsDigest\get_unsubscribe_token( $id ) );

		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ) );
	}

	public function test_unsubscribe_confirmation_post_unsubscribes(): void {
		$id = $this->seed_subscription( 1, 'reader@example.test' );

		// Mail clients send this body for one-click unsubscribe (RFC 8058).
		$_POST = [ 'List-Unsubscribe' => 'One-Click' ];

		$message = $this->request_unsubscribe( 'POST', $id, \RevisionsDigest\get_unsubscribe_token( $id ) );

		$this->assertNull( \RevisionsDigest\get_subscription( $id ) );
		$this->assertStringNotContainsString( '<form', $message );
	}

	/**
	 * @dataProvider data_request_methods
	 *
	 * @param string $method The HTTP request method.
	 */
	public function test_unsubscribe_rejects_an_invalid_token( string $method ): void {
		$id = $this->seed_subscription( 1, 'reader@example.test' );

		$message = $this->request_unsubscribe( $method, $id, 'not-the-token' );

		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ) );
		$this->assertStringNotContainsString( '<form', $message );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_request_methods(): array {
		return [
			'GET'  => [ 'GET' ],
			'POST' => [ 'POST' ],
		];
	}

	public function test_add_response_returns_the_stored_frequency(): void {
		$user = $this->act_as( 'editor' );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => $user->user_email,
				'frequency' => '<b>hourly</b>',
			]
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'weekly', $response['data']['frequency'] );
	}

	public function test_update_response_returns_the_stored_values(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'        => $id,
				'frequency' => 'hourly',
			]
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'daily', $response['data']['frequency'] );
		$this->assertSame( $user->user_email, $response['data']['email'] );
	}

	public function test_expiring_lock_is_taken_only_once(): void {
		$this->assertSame( 0, \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 ) );

		$wait = \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 );
		$this->assertGreaterThan( 0, $wait );
		$this->assertLessThanOrEqual( 60, $wait );

		\RevisionsDigest\release_expiring_lock( 'revisions_digest_test_lock' );
		$this->assertSame( 0, \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 ) );
	}

	public function test_expiring_lock_can_be_taken_again_after_it_expires(): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$this->assertSame( 0, \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 ) );

		// Age the lock past its expiry.
		$wpdb->update(
			$wpdb->options,
			[ 'option_value' => (string) ( time() - 1 ) ],
			[ 'option_name' => 'revisions_digest_test_lock' ]
		);

		$this->assertSame( 0, \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 ) );
		$this->assertGreaterThan( 0, \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 ) );
	}

	public function test_expiring_lock_uses_the_object_cache_when_it_is_persistent(): void {
		$previous = wp_using_ext_object_cache( true );

		$first  = \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 );
		$second = \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 );
		\RevisionsDigest\release_expiring_lock( 'revisions_digest_test_lock' );
		$third = \RevisionsDigest\acquire_expiring_lock( 'revisions_digest_test_lock', 60 );

		wp_using_ext_object_cache( (bool) $previous );

		$this->assertSame( 0, $first );
		$this->assertGreaterThan( 0, $second );
		$this->assertSame( 0, $third );
	}

	public function test_blocked_subscription_does_not_lock_the_user_out(): void {
		$owner = $this->act_as( 'editor' );
		$first = $this->seed_subscription( $owner->ID, $owner->user_email );
		$other = $this->seed_subscription( $owner->ID, $owner->user_email );
		$admin = $this->act_as( 'administrator' );

		$this->assertSame( 0, \RevisionsDigest\claim_test_email_slot( $first, $owner->ID ) );
		$this->assertGreaterThan( 0, \RevisionsDigest\claim_test_email_slot( $first, $admin->ID ) );
		$this->assertSame( 0, \RevisionsDigest\claim_test_email_slot( $other, $admin->ID ) );
	}

	public function test_failed_test_email_does_not_start_the_wait(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		// Make the first send fail.
		add_filter( 'pre_wp_mail', '__return_false' );
		$failed = $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] );
		remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertFalse( $failed['success'] );

		$retry = $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] );

		$this->assertTrue( $retry['success'] );
		$this->assertSame( [ $user->user_email ], $this->get_mail_recipients() );
	}

	public function test_throttle_message_reports_the_configured_wait(): void {
		add_filter(
			'revisions_digest_test_email_throttle',
			static function (): int {
				return 10 * MINUTE_IN_SECONDS;
			}
		);

		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] );
		$throttled = $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] );

		$this->assertFalse( $throttled['success'] );
		$this->assertIsString( $throttled['data']['message'] );
		$this->assertStringNotContainsString( 'a minute', $throttled['data']['message'] );
		$this->assertMatchesRegularExpression( '/\b(59\d|600) seconds\b/', $throttled['data']['message'] );
	}

	public function test_digest_follows_the_owner_to_their_new_address(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		wp_update_user(
			[
				'ID'         => $user->ID,
				'user_email' => 'moved@example.test',
			]
		);
		reset_phpmailer_instance();

		ob_start();
		\RevisionsDigest\render_subscription_section();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'moved@example.test', $html );

		$this->assertTrue( $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] )['success'] );

		wp_set_current_user( 0 );
		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [ 'moved@example.test', 'moved@example.test' ], $this->get_mail_recipients() );
	}

	public function test_administrator_owned_subscription_keeps_its_stored_address(): void {
		$admin = $this->act_as( 'administrator' );
		$this->seed_subscription( $admin->ID, 'team@external.test' );

		wp_set_current_user( 0 );
		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [ 'team@external.test' ], $this->get_mail_recipients() );
	}

	public function test_administrator_cannot_repoint_a_editor_subscription(): void {
		$editor = $this->act_as( 'editor' );
		$id          = $this->seed_subscription( $editor->ID, $editor->user_email );

		$this->act_as( 'administrator' );
		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'        => $id,
				'email'     => 'elsewhere@external.test',
				'frequency' => 'weekly',
			]
		);

		$this->assertFalse( $response['success'] );

		$stored = \RevisionsDigest\get_subscription( $id );
		$this->assertIsArray( $stored );
		$this->assertSame( $editor->user_email, $stored['email'] );
	}

	public function test_administrator_can_change_the_frequency_of_a_editor_subscription(): void {
		$editor = $this->act_as( 'editor' );
		$id          = $this->seed_subscription( $editor->ID, $editor->user_email );

		$this->act_as( 'administrator' );
		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'        => $id,
				'email'     => $editor->user_email,
				'frequency' => 'monthly',
			]
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'monthly', $response['data']['frequency'] );
		$this->assertSame( $editor->user_email, $response['data']['email'] );
	}

	public function test_stored_address_follows_a_profile_email_change(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		wp_update_user(
			[
				'ID'         => $user->ID,
				'user_email' => 'moved@example.test',
			]
		);

		$stored = \RevisionsDigest\get_subscription( $id );
		$this->assertIsArray( $stored );
		$this->assertSame( 'moved@example.test', $stored['email'] );

		// Becoming an administrator must not bring the old address back.
		$user->set_role( 'administrator' );
		reset_phpmailer_instance();
		wp_set_current_user( 0 );
		do_action( 'revisions_digest_send_emails' );

		$this->assertSame( [ 'moved@example.test' ], $this->get_mail_recipients() );
	}

	public function test_administrator_address_change_leaves_their_subscriptions_alone(): void {
		$admin = $this->act_as( 'administrator' );
		$id    = $this->seed_subscription( $admin->ID, 'team@external.test' );

		wp_update_user(
			[
				'ID'         => $admin->ID,
				'user_email' => 'admin-moved@example.test',
			]
		);

		$stored = \RevisionsDigest\get_subscription( $id );
		$this->assertIsArray( $stored );
		$this->assertSame( 'team@external.test', $stored['email'] );
	}

	public function test_expired_test_email_slot_is_not_released(): void {
		$user = $this->act_as( 'editor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$this->assertSame( 0, \RevisionsDigest\claim_test_email_slot( $id, $user->ID ) );

		// A request that claimed its slot two minutes ago no longer owns the locks.
		\RevisionsDigest\release_test_email_slot( $id, $user->ID, time() - ( 2 * MINUTE_IN_SECONDS ) );
		$this->assertGreaterThan( 0, \RevisionsDigest\claim_test_email_slot( $id, $user->ID ) );

		\RevisionsDigest\release_test_email_slot( $id, $user->ID, time() );
		$this->assertSame( 0, \RevisionsDigest\claim_test_email_slot( $id, $user->ID ) );
	}

	public function test_add_reports_an_error_when_the_subscription_is_not_saved(): void {
		$user = $this->act_as( 'editor' );

		// Make the option write a no-op, as a failed database write would be.
		add_filter(
			'pre_update_option_revisions_digest_subscriptions',
			static function ( $value, $old_value ) {
				return $old_value;
			},
			10,
			2
		);

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => $user->user_email,
				'frequency' => 'daily',
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertArrayNotHasKey( 'id', $response['data'] );
	}

	/**
	 * @dataProvider data_timezones
	 *
	 * @param string $timezone The site timezone.
	 */
	public function test_digest_window_is_exact_on_a_site_that_is_not_on_utc( string $timezone ): void {
		update_option( 'timezone_string', $timezone );

		$user = $this->act_as( 'administrator' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$last_sent = time() - DAY_IN_SECONDS - ( 3 * HOUR_IN_SECONDS );
		\RevisionsDigest\update_email_subscription( $id, [ 'last_sent' => $last_sent ] );
		$this->create_page_edited_at( 'Edited before the last digest', $last_sent - ( 15 * MINUTE_IN_SECONDS ) );
		$this->create_page_edited_at( 'Edited after the last digest', $last_sent + ( 15 * MINUTE_IN_SECONDS ) );

		$body = $this->run_cron_and_get_body();

		$this->assertStringContainsString( 'Edited after the last digest', $body, 'An edit since the last digest was skipped.' );
		$this->assertStringNotContainsString( 'Edited before the last digest', $body, 'An edit already sent was repeated.' );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_timezones(): array {
		return [
			'behind UTC'   => [ 'America/Los_Angeles' ],
			'ahead of UTC' => [ 'Pacific/Auckland' ],
		];
	}

	public function test_emails_only_contain_changes_the_owner_can_edit(): void {
		update_option( 'revisions_digest_post_types', [ 'post', 'page' ] );

		// An author can edit their own posts, but not pages.
		$author = $this->act_as( 'author' );
		$id     = $this->seed_subscription( $author->ID, $author->user_email );
		$this->create_page_edited_at( 'Page the author cannot edit', time() - HOUR_IN_SECONDS );

		$this->assertTrue( $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] )['success'] );
		$scheduled = $this->run_cron_and_get_bodies();

		$this->assertCount( 2, $scheduled );
		foreach ( $scheduled as $body ) {
			$this->assertStringNotContainsString( 'Page the author cannot edit', $body );
			$this->assertStringNotContainsString( 'quokka', $body );
		}
	}

	public function test_emails_contain_changes_the_owner_can_edit(): void {
		$editor = $this->act_as( 'editor' );
		$id     = $this->seed_subscription( $editor->ID, $editor->user_email );
		$this->create_page_edited_at( 'Page the editor can edit', time() - HOUR_IN_SECONDS );

		$this->assertTrue( $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] )['success'] );
		$bodies = $this->run_cron_and_get_bodies();

		$this->assertCount( 2, $bodies );
		foreach ( $bodies as $body ) {
			$this->assertStringContainsString( 'Page the editor can edit', $body );
		}
	}

	public function test_user_who_cannot_view_the_digest_cannot_manage_subscriptions(): void {
		// The default digest covers pages, which a contributor cannot edit.
		$user = $this->act_as( 'contributor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$requests = [
			'revisions_digest_add_subscription'    => [
				'email'     => $user->user_email,
				'frequency' => 'daily',
			],
			'revisions_digest_update_subscription' => [
				'id'        => $id,
				'frequency' => 'monthly',
			],
			'revisions_digest_send_test_email'     => [ 'id' => $id ],
		];

		foreach ( $requests as $action => $post ) {
			$this->assertFalse( $this->do_ajax( $action, $post )['success'], "$action should be refused." );
		}

		$stored = \RevisionsDigest\get_subscription( $id );
		$this->assertIsArray( $stored );
		$this->assertSame( 'daily', $stored['frequency'] );
		$this->assertSame( [], $this->get_mail_recipients() );

		// The subscription is paused, not sent.
		do_action( 'revisions_digest_send_emails' );
		$this->assertSame( [], $this->get_mail_recipients() );
	}

	public function test_view_capability_filter_decides_who_can_subscribe(): void {
		add_filter(
			'revisions_digest_view_capability',
			static function (): string {
				return 'edit_posts';
			}
		);

		$user = $this->act_as( 'contributor' );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'     => $user->user_email,
				'frequency' => 'daily',
			]
		);

		$this->assertTrue( $response['success'] );

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'revisions-digest-add-subscription', $html );

		do_action( 'revisions_digest_send_emails' );
		$this->assertSame( [ $user->user_email ], $this->get_mail_recipients() );
	}

	public function test_subscription_form_is_hidden_from_users_who_cannot_view_the_digest(): void {
		$this->act_as( 'contributor' );

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'revisions-digest-add-subscription', $html );

		wp_dequeue_script( 'revisions-digest-subscriptions' );
		\RevisionsDigest\enqueue_dashboard_assets( 'index.php' );
		$this->assertFalse( wp_script_is( 'revisions-digest-subscriptions', 'enqueued' ) );
	}

	/**
	 * @dataProvider data_paused_owners
	 *
	 * @param string $owner Which kind of owner the subscription has.
	 */
	public function test_send_test_is_refused_for_a_paused_subscription( string $owner ): void {
		$demoted = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$owners  = [
			'none'    => 0,
			'missing' => 999999,
			'demoted' => $demoted,
		];
		$id      = $this->seed_subscription( $owners[ $owner ], 'paused@external.test' );

		$this->act_as( 'administrator' );
		$response = $this->do_ajax( 'revisions_digest_send_test_email', [ 'id' => $id ] );

		$this->assertFalse( $response['success'] );
		$this->assertSame( [], $this->get_mail_recipients() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_paused_owners(): array {
		return [
			'no owner'                   => [ 'none' ],
			'owner does not exist'       => [ 'missing' ],
			'owner cannot view the digest' => [ 'demoted' ],
		];
	}

	public function test_administrator_can_change_the_frequency_of_an_ownerless_subscription(): void {
		$id = $this->seed_subscription( 0, 'legacy@external.test' );

		$this->act_as( 'administrator' );
		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'        => $id,
				'email'     => 'legacy@external.test',
				'frequency' => 'monthly',
			]
		);

		$this->assertTrue( $response['success'] );

		$stored = \RevisionsDigest\get_subscription( $id );
		$this->assertIsArray( $stored );
		$this->assertSame( 'monthly', $stored['frequency'] );
		$this->assertSame( 'legacy@external.test', $stored['email'] );
	}

	/**
	 * @dataProvider data_window_limits
	 *
	 * @param string $frequency The subscription frequency.
	 * @param int    $limit     The furthest back a digest may reach, in seconds.
	 */
	public function test_digest_window_is_capped_after_a_long_pause( string $frequency, int $limit ): void {
		$start = \RevisionsDigest\get_subscription_window_start(
			[
				'frequency' => $frequency,
				'last_sent' => time() - YEAR_IN_SECONDS,
			]
		);

		$this->assertEqualsWithDelta( time() - $limit, $start, 5 );
	}

	/**
	 * @return array<string, array{0: string, 1: int}>
	 */
	public function data_window_limits(): array {
		return [
			'daily'   => [ 'daily', 3 * DAY_IN_SECONDS ],
			'weekly'  => [ 'weekly', 3 * WEEK_IN_SECONDS ],
			'monthly' => [ 'monthly', 3 * MONTH_IN_SECONDS ],
		];
	}

	public function test_owner_who_cannot_view_the_digest_can_still_delete_their_subscription(): void {
		// The default digest covers pages, which a contributor cannot edit.
		$user = $this->act_as( 'contributor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$response = $this->do_ajax( 'revisions_digest_delete_subscription', [ 'id' => $id ] );

		$this->assertTrue( $response['success'] );
		$this->assertNull( \RevisionsDigest\get_subscription( $id ) );
	}

	public function test_user_who_cannot_view_the_digest_cannot_delete_another_subscription(): void {
		$owner = $this->act_as( 'editor' );
		$id    = $this->seed_subscription( $owner->ID, $owner->user_email );

		$this->act_as( 'contributor' );
		$response = $this->do_ajax( 'revisions_digest_delete_subscription', [ 'id' => $id ] );

		$this->assertFalse( $response['success'] );
		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ) );
	}

	public function test_delete_still_requires_a_valid_nonce(): void {
		$user = $this->act_as( 'contributor' );
		$id   = $this->seed_subscription( $user->ID, $user->user_email );

		$_POST    = [
			'id'    => $id,
			'nonce' => 'not-a-nonce',
		];
		$_REQUEST = $_POST;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function (): callable {
				return static function (): void {
					throw new \WPDieException( 'ajax die' );
				};
			}
		);

		ob_start();
		try {
			do_action( 'wp_ajax_revisions_digest_delete_subscription' );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		ob_end_clean();

		$this->assertIsArray( \RevisionsDigest\get_subscription( $id ) );
	}

	/**
	 * Read an option row straight from the database, bypassing the options cache.
	 *
	 * @param string $name The option name.
	 * @return string|null The stored value, or null if there is no row.
	 */
	private function get_option_row( string $name ): ?string {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$value = $wpdb->get_var(
			(string) $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name )
		);

		return is_string( $value ) ? $value : null;
	}

	public function test_cron_deletes_expired_test_email_locks(): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$expired = [ 'revisions_digest_test_user_101', 'revisions_digest_test_sub_' . md5( 'sub_old' ) ];
		$live    = [ 'revisions_digest_test_user_102', 'revisions_digest_test_sub_' . md5( 'sub_new' ) ];

		foreach ( array_merge( $expired, $live ) as $key ) {
			$this->assertSame( 0, \RevisionsDigest\acquire_expiring_lock( $key, 60 ) );
		}
		foreach ( $expired as $key ) {
			$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( time() - 1 ) ], [ 'option_name' => $key ] );
		}

		// Options that are not locks must be left alone, whatever they hold.
		add_option( 'revisions_digest_testXuser_1', '1', '', false );
		add_option( 'unrelated_old_timestamp', '1', '', false );

		do_action( 'revisions_digest_send_emails' );

		foreach ( $expired as $key ) {
			$this->assertNull( $this->get_option_row( $key ), "$key has expired and should be deleted." );
		}
		foreach ( $live as $key ) {
			$this->assertNotNull( $this->get_option_row( $key ), "$key is still held and should be kept." );
		}
		$this->assertSame( '1', $this->get_option_row( 'revisions_digest_testXuser_1' ) );
		$this->assertSame( '1', $this->get_option_row( 'unrelated_old_timestamp' ) );
	}
}
