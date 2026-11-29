<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use function RevisionsDigest\add_email_subscription;
use function RevisionsDigest\get_subscription;
use function RevisionsDigest\get_subscription_changes;
use function RevisionsDigest\get_subscription_scope;
use function RevisionsDigest\get_subscription_scope_summary;
use function RevisionsDigest\sanitize_subscription_scope;
use function RevisionsDigest\send_digest_email;
use function RevisionsDigest\update_email_subscription;

/**
 * Tests for the per-subscription scope.
 *
 * @group subscriptions
 * @group scope
 */
class Test_Subscription_Scope extends TestCase {

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static array $users = [];

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		foreach ( [ 'administrator', 'editor', 'author', 'contributor' ] as $role ) {
			self::$users[ $role ] = $factory->user->create(
				[
					'role'         => $role,
					'display_name' => ucfirst( $role ) . ' User',
				]
			);
		}
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( 'revisions_digest_subscriptions' );
		delete_option( 'revisions_digest_watch' );
		update_option( 'revisions_digest_post_types', [ 'post', 'page' ] );
		reset_phpmailer_instance();
		Digest::flush_cache();
		wp_set_current_user( self::$users['administrator'] );
	}

	public function tear_down(): void {
		reset_phpmailer_instance();
		remove_all_filters( 'revisions_digest_subscription_scope' );
		$_POST    = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	/**
	 * Publish a post and edit it as the given user, so it shows up as modified.
	 *
	 * @param string $post_type The post type.
	 * @param int    $editor    The user who makes the edit.
	 * @param string $marker    Text unique to this post's edit.
	 * @param int    $author    The post author. Defaults to the administrator.
	 * @return int The post ID.
	 */
	private function edited_post( string $post_type, int $editor, string $marker, int $author = 0 ): int {
		$author = $author ? $author : self::$users['administrator'];
		wp_set_current_user( $author );
		$post_id = self::factory()->post->create(
			[
				'post_type'    => $post_type,
				'post_status'  => 'publish',
				'post_title'   => 'Title ' . $marker,
				'post_content' => 'Original text',
				'post_author'  => $author,
			]
		);

		if ( ! wp_get_post_revisions( $post_id ) ) {
			wp_save_post_revision( $post_id );
		}

		// Published a while ago, so the edit below is shown as a change, not as a new post.
		global $wpdb;
		$past = gmdate( 'Y-m-d H:i:s', strtotime( '-3 days' ) );
		foreach ( array_merge( [ $post_id ], array_keys( wp_get_post_revisions( $post_id ) ) ) as $id ) {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_date'         => get_date_from_gmt( $past ),
					'post_date_gmt'     => $past,
					'post_modified'     => get_date_from_gmt( $past ),
					'post_modified_gmt' => $past,
				],
				[ 'ID' => $id ]
			);
			clean_post_cache( $id );
		}

		wp_set_current_user( $editor );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Edited ' . $marker,
			]
		);

		wp_set_current_user( self::$users['administrator'] );
		Digest::flush_cache();

		return $post_id;
	}

	/**
	 * Store a subscription directly, as it was stored before scopes existed.
	 *
	 * @param int $user_id The owning user ID.
	 * @return string The subscription ID.
	 */
	private function seed_legacy_subscription( int $user_id ): string {
		$subscriptions = \RevisionsDigest\get_email_subscriptions();
		$id            = 'sub_legacy' . count( $subscriptions );

		$subscriptions[ $id ] = [
			'email'      => get_userdata( $user_id )->user_email,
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
	 * Add a subscription for a user with a scope.
	 *
	 * @param int                  $user_id The owner.
	 * @param array<string, mixed> $scope   The scope.
	 * @return string The subscription ID.
	 */
	private function subscribe( int $user_id, array $scope ): string {
		$id = add_email_subscription(
			[
				'email'     => get_userdata( $user_id )->user_email,
				'frequency' => 'daily',
				'user_id'   => $user_id,
				'scope'     => $scope,
			]
		);
		$this->assertIsString( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );

		return $id;
	}

	/**
	 * The post IDs in a subscription's digest.
	 *
	 * @param string $id The subscription ID.
	 * @return int[]
	 */
	private function digest_post_ids( string $id ): array {
		$changes = get_subscription_changes( get_subscription( $id ), strtotime( '-1 day' ), false );
		$ids     = array_map( 'intval', wp_list_pluck( $changes, 'post_id' ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * The body of the only email sent during the test.
	 */
	private function sent_email_body(): string {
		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = $mailer->get_sent();
		$this->assertNotFalse( $sent, 'No email was sent.' );

		return (string) $sent->body;
	}

	/**
	 * Dispatch one of the plugin's AJAX actions and return the decoded JSON response.
	 *
	 * @param string               $action The AJAX action name, without the wp_ajax_ prefix.
	 * @param array<string, mixed> $post   The POST fields.
	 * @return array{success: bool, data: array<string, mixed>}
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
			unset( $e );
		}
		$output = (string) ob_get_clean();

		remove_all_filters( 'wp_die_ajax_handler' );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$response = json_decode( $output, true );
		$this->assertIsArray( $response, 'AJAX handler did not return JSON: ' . $output );

		return [
			'success' => true === ( $response['success'] ?? null ),
			'data'    => is_array( $response['data'] ?? null ) ? $response['data'] : [],
		];
	}

	// Storage.

	public function test_new_subscription_stores_an_empty_scope_by_default(): void {
		$id  = add_email_subscription( [ 'email' => 'a@example.com' ] );
		$sub = get_subscription( $id );

		$this->assertSame( \RevisionsDigest\get_empty_subscription_scope(), $sub['scope'] );
		$this->assertArrayNotHasKey( 'post_types', $sub, 'The unused legacy key is no longer written.' );
	}

	public function test_scope_is_stored_with_the_subscription(): void {
		$post_id = $this->edited_post( 'page', self::$users['editor'], 'stored' );
		$term_id = self::factory()->category->create();

		$id = $this->subscribe(
			self::$users['administrator'],
			[
				'post_types' => [ 'page' ],
				'authors'    => [ (string) self::$users['editor'] ],
				'post_ids'   => (string) $post_id,
				'term_ids'   => $term_id . ', ' . $term_id,
			]
		);

		$this->assertSame(
			[
				'post_types' => [ 'page' ],
				'authors'    => [ self::$users['editor'] ],
				'post_ids'   => [ $post_id ],
				'term_ids'   => [ $term_id ],
				'mine'       => false,
			],
			get_subscription( $id )['scope']
		);
	}

	public function test_post_types_shorthand_sets_the_scope(): void {
		$id = add_email_subscription(
			[
				'email'      => 'a@example.com',
				'post_types' => [ 'post' ],
			]
		);

		$this->assertSame( [ 'post' ], get_subscription_scope( get_subscription( $id ) )['post_types'] );
	}

	public function test_update_replaces_the_scope(): void {
		$id = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'page' ] ] );

		$this->assertTrue( update_email_subscription( $id, [ 'scope' => [ 'authors' => [ self::$users['author'] ] ] ] ) );

		$scope = get_subscription_scope( get_subscription( $id ) );
		$this->assertSame( [], $scope['post_types'] );
		$this->assertSame( [ self::$users['author'] ], $scope['authors'] );
	}

	public function test_update_without_scope_keeps_the_scope(): void {
		$id = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'page' ] ] );

		update_email_subscription( $id, [ 'frequency' => 'weekly' ] );

		$this->assertSame( [ 'page' ], get_subscription_scope( get_subscription( $id ) )['post_types'] );
	}

	public function test_invalid_scope_on_update_leaves_the_subscription_unchanged(): void {
		$id = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'page' ] ] );

		$result = update_email_subscription( $id, [ 'scope' => [ 'post_types' => [ 'nope' ] ] ] );

		$this->assertWPError( $result );
		$this->assertSame( [ 'page' ], get_subscription_scope( get_subscription( $id ) )['post_types'] );
	}

	public function test_saving_a_scope_drops_the_legacy_post_types_key(): void {
		$id = $this->seed_legacy_subscription( self::$users['administrator'] );

		update_email_subscription( $id, [ 'scope' => [] ] );

		$this->assertArrayNotHasKey( 'post_types', get_subscription( $id ) );
	}

	// Sanitizing.

	public function test_sanitize_accepts_an_empty_value(): void {
		$this->assertSame( \RevisionsDigest\get_empty_subscription_scope(), sanitize_subscription_scope( null, self::$users['editor'] ) );
		$this->assertSame( \RevisionsDigest\get_empty_subscription_scope(), sanitize_subscription_scope( [], self::$users['editor'] ) );
	}

	public function test_sanitize_rejects_a_non_array(): void {
		$this->assertWPError( sanitize_subscription_scope( 'pages', self::$users['editor'] ) );
	}

	public function test_sanitize_rejects_post_types_outside_the_site_wide_list(): void {
		register_post_type( 'rd_widget', [ 'public' => true ] );

		$result = sanitize_subscription_scope( [ 'post_types' => [ 'rd_widget' ] ], self::$users['administrator'] );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_scope_post_type', $result->get_error_code() );

		unregister_post_type( 'rd_widget' );
	}

	public function test_sanitize_rejects_post_types_the_owner_cannot_edit(): void {
		// Contributors can edit posts but not pages.
		$result = sanitize_subscription_scope( [ 'post_types' => [ 'page' ] ], self::$users['contributor'] );
		$this->assertWPError( $result );

		$this->assertSame( [ 'post' ], sanitize_subscription_scope( [ 'post_types' => [ 'post' ] ], self::$users['contributor'] )['post_types'] );
	}

	public function test_sanitize_rejects_unknown_authors(): void {
		$result = sanitize_subscription_scope( [ 'authors' => [ 999999 ] ], self::$users['editor'] );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_scope_author', $result->get_error_code() );
	}

	public function test_sanitize_rejects_authors_who_cannot_view_the_digest_like_missing_ones(): void {
		$subscriber = self::factory()->user->create(
			[
				'role'         => 'subscriber',
				'display_name' => 'Hidden Subscriber',
			]
		);

		$disallowed = sanitize_subscription_scope( [ 'authors' => [ $subscriber ] ], self::$users['editor'] );
		$missing    = sanitize_subscription_scope( [ 'authors' => [ 999999 ] ], self::$users['editor'] );

		$this->assertWPError( $disallowed );
		$this->assertWPError( $missing );
		$this->assertSame( $missing->get_error_code(), $disallowed->get_error_code() );
		$this->assertSame( $missing->get_error_message(), $disallowed->get_error_message(), 'An existing but disallowed user looks the same as a missing one.' );
	}

	public function test_ajax_does_not_reveal_disallowed_author_names(): void {
		$subscriber = self::factory()->user->create(
			[
				'role'         => 'subscriber',
				'display_name' => 'Hidden Subscriber',
			]
		);
		wp_set_current_user( self::$users['author'] );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'        => get_userdata( self::$users['author'] )->user_email,
				'scope_fields' => '1',
				'authors'      => [ (string) $subscriber ],
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertStringNotContainsString( 'Hidden Subscriber', (string) wp_json_encode( $response ) );
		$this->assertSame( [], \RevisionsDigest\get_email_subscriptions() );
	}

	public function test_summary_and_widget_do_not_name_authors_who_can_no_longer_be_picked(): void {
		$demoted = self::factory()->user->create(
			[
				'role'         => 'editor',
				'display_name' => 'Demoted Editor',
			]
		);
		$id      = $this->subscribe( self::$users['administrator'], [ 'authors' => [ $demoted ] ] );
		( new \WP_User( $demoted ) )->set_role( 'subscriber' );

		$this->assertStringNotContainsString( 'Demoted Editor', get_subscription_scope_summary( get_subscription( $id ) ) );

		ob_start();
		\RevisionsDigest\render_subscription_section();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Demoted Editor', $html );
	}

	public function test_sanitize_rejects_ids_that_are_not_numbers(): void {
		foreach ( [ 'authors', 'post_ids', 'term_ids' ] as $key ) {
			$this->assertWPError( sanitize_subscription_scope( [ $key => '12, abc' ], self::$users['editor'] ), $key );
			$this->assertWPError( sanitize_subscription_scope( [ $key => [ '-3' ] ], self::$users['editor'] ), $key );
		}
	}

	public function test_sanitize_rejects_posts_the_owner_cannot_edit(): void {
		$others_page = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_author' => self::$users['administrator'],
			]
		);

		$result = sanitize_subscription_scope( [ 'post_ids' => [ $others_page ] ], self::$users['author'] );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_scope_post', $result->get_error_code() );

		$missing = sanitize_subscription_scope( [ 'post_ids' => [ 999999 ] ], self::$users['author'] );
		$this->assertSame( $result->get_error_message(), $missing->get_error_message(), 'A missing post and an uneditable one look the same.' );
	}

	public function test_sanitize_rejects_unknown_terms(): void {
		$result = sanitize_subscription_scope( [ 'term_ids' => [ 999999 ] ], self::$users['editor'] );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_scope_term', $result->get_error_code() );
	}

	public function test_sanitize_rejects_terms_in_internal_taxonomies_like_missing_ones(): void {
		$menu    = wp_create_nav_menu( 'Main menu' );
		$hidden  = sanitize_subscription_scope( [ 'term_ids' => [ $menu ] ], self::$users['administrator'] );
		$missing = sanitize_subscription_scope( [ 'term_ids' => [ 999999 ] ], self::$users['administrator'] );

		$this->assertWPError( $hidden );
		$this->assertSame( $missing->get_error_message(), $hidden->get_error_message(), 'An internal term looks the same as a missing one.' );

		$category = self::factory()->category->create();
		$this->assertSame( [ $category ], sanitize_subscription_scope( [ 'term_ids' => [ $category ] ], self::$users['editor'] )['term_ids'] );
	}

	public function test_sanitize_rejects_terms_the_owner_cannot_assign(): void {
		register_taxonomy(
			'rd_locked',
			'post',
			[
				'public'       => true,
				'capabilities' => [ 'assign_terms' => 'manage_options' ],
			]
		);
		$term = self::factory()->term->create( [ 'taxonomy' => 'rd_locked' ] );

		$this->assertWPError( sanitize_subscription_scope( [ 'term_ids' => [ $term ] ], self::$users['editor'] ) );
		$this->assertSame( [ $term ], sanitize_subscription_scope( [ 'term_ids' => [ $term ] ], self::$users['administrator'] )['term_ids'] );

		unregister_taxonomy( 'rd_locked' );
	}

	public function test_watched_post_the_owner_can_no_longer_edit_does_not_block_other_changes(): void {
		$post_id = $this->edited_post( 'post', self::$users['author'], 'lost-access', self::$users['author'] );
		$id      = $this->subscribe( self::$users['author'], [ 'post_ids' => [ $post_id ] ] );

		// The post moves to another author, so the owner can no longer edit it.
		wp_update_post(
			[
				'ID'          => $post_id,
				'post_author' => self::$users['administrator'],
			]
		);
		Digest::flush_cache();

		$result = update_email_subscription(
			$id,
			[
				'frequency' => 'weekly',
				'scope'     => [ 'post_ids' => (string) $post_id ],
			]
		);

		$this->assertTrue( $result );
		$this->assertSame( [ $post_id ], get_subscription_scope( get_subscription( $id ) )['post_ids'] );
		$this->assertSame( [], $this->digest_post_ids( $id ), 'The post no longer matches, and nothing else does either.' );
	}

	public function test_stored_items_do_not_let_new_disallowed_items_in(): void {
		$own    = $this->edited_post( 'post', self::$users['author'], 'own-stored', self::$users['author'] );
		$others = self::factory()->post->create( [ 'post_author' => self::$users['administrator'] ] );
		$id     = $this->subscribe( self::$users['author'], [ 'post_ids' => [ $own ] ] );

		$result = update_email_subscription( $id, [ 'scope' => [ 'post_ids' => [ $own, $others ] ] ] );

		$this->assertWPError( $result );
		$this->assertSame( [ $own ], get_subscription_scope( get_subscription( $id ) )['post_ids'] );
	}

	public function test_sanitize_limits_the_size_of_each_list(): void {
		$result = sanitize_subscription_scope( [ 'term_ids' => range( 1, \RevisionsDigest\SCOPE_MAX_ITEMS + 1 ) ], self::$users['editor'] );

		$this->assertWPError( $result );
		$this->assertSame( 'scope_too_large', $result->get_error_code() );
	}

	public function test_sanitize_checks_against_the_owner_not_the_current_user(): void {
		$others_page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_set_current_user( self::$users['administrator'] );

		$this->assertWPError( sanitize_subscription_scope( [ 'post_types' => [ 'page' ] ], self::$users['contributor'] ) );
		$this->assertWPError( sanitize_subscription_scope( [ 'post_ids' => [ $others_page ] ], self::$users['contributor'] ) );
	}

	// Fallback.

	public function test_legacy_subscription_falls_back_to_the_site_wide_settings(): void {
		$page = $this->edited_post( 'page', self::$users['editor'], 'legacy-page' );
		$post = $this->edited_post( 'post', self::$users['editor'], 'legacy-post' );

		// The stored legacy `post_types` of [ 'page' ] was never a choice, so it is ignored.
		$id = $this->seed_legacy_subscription( self::$users['administrator'] );

		$this->assertSame( [ $page, $post ], $this->digest_post_ids( $id ) );
	}

	public function test_empty_scope_matches_the_site_wide_digest(): void {
		$page = $this->edited_post( 'page', self::$users['editor'], 'empty-page' );
		$post = $this->edited_post( 'post', self::$users['author'], 'empty-post' );
		update_option( 'revisions_digest_watch', [ 'post_ids' => [ $page ], 'term_ids' => [] ] );

		$id = $this->subscribe( self::$users['administrator'], [] );

		$this->assertSame( [ $page ], $this->digest_post_ids( $id ), 'The site-wide watch list applies.' );
		unset( $post );
	}

	public function test_each_empty_part_falls_back_on_its_own(): void {
		$page = $this->edited_post( 'page', self::$users['editor'], 'part-page' );
		$this->edited_post( 'post', self::$users['editor'], 'part-post' );
		$this->edited_post( 'page', self::$users['author'], 'part-other-author', self::$users['author'] );

		// Only authors are set, so post types and the watch list stay site-wide.
		$id = $this->subscribe( self::$users['administrator'], [ 'authors' => [ self::$users['editor'] ] ] );
		$this->assertCount( 2, $this->digest_post_ids( $id ) );
		$this->assertContains( $page, $this->digest_post_ids( $id ) );
	}

	// Email content per scope.

	public function test_post_type_scope_limits_the_email(): void {
		$this->edited_post( 'page', self::$users['editor'], 'PAGE-MARKER' );
		$this->edited_post( 'post', self::$users['editor'], 'POST-MARKER' );

		$id = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'post' ] ] );
		$this->assertTrue( send_digest_email( $id ) );

		$body = $this->sent_email_body();
		$this->assertStringContainsString( 'POST-MARKER', $body );
		$this->assertStringNotContainsString( 'PAGE-MARKER', $body );
	}

	public function test_author_scope_limits_the_email(): void {
		$this->edited_post( 'page', self::$users['editor'], 'EDITOR-MARKER' );
		$this->edited_post( 'page', self::$users['administrator'], 'ADMIN-MARKER' );

		$id = $this->subscribe( self::$users['administrator'], [ 'authors' => [ self::$users['editor'] ] ] );
		$this->assertTrue( send_digest_email( $id ) );

		$body = $this->sent_email_body();
		$this->assertStringContainsString( 'EDITOR-MARKER', $body );
		$this->assertStringNotContainsString( 'ADMIN-MARKER', $body );
	}

	public function test_watched_posts_limit_the_email(): void {
		$watched = $this->edited_post( 'page', self::$users['editor'], 'WATCHED-MARKER' );
		$this->edited_post( 'page', self::$users['editor'], 'UNWATCHED-MARKER' );

		$id = $this->subscribe( self::$users['administrator'], [ 'post_ids' => (string) $watched ] );
		$this->assertTrue( send_digest_email( $id ) );

		$body = $this->sent_email_body();
		$this->assertStringContainsString( 'WATCHED-MARKER', $body );
		$this->assertStringNotContainsString( 'UNWATCHED-MARKER', $body );
	}

	public function test_watched_terms_limit_the_digest(): void {
		$term_id  = self::factory()->category->create();
		$in_term  = $this->edited_post( 'post', self::$users['editor'], 'in-term' );
		$off_term = $this->edited_post( 'post', self::$users['editor'], 'off-term' );
		wp_set_post_categories( $in_term, [ $term_id ] );
		Digest::flush_cache();

		$id = $this->subscribe( self::$users['administrator'], [ 'term_ids' => [ $term_id ] ] );

		$this->assertSame( [ $in_term ], $this->digest_post_ids( $id ) );
		unset( $off_term );
	}

	public function test_subscription_watch_list_narrows_the_site_wide_one(): void {
		$site_only = $this->edited_post( 'page', self::$users['editor'], 'site-only' );
		$both      = $this->edited_post( 'page', self::$users['editor'], 'both' );
		$sub_only  = $this->edited_post( 'page', self::$users['editor'], 'sub-only' );
		update_option( 'revisions_digest_watch', [ 'post_ids' => [ $site_only, $both ], 'term_ids' => [] ] );

		$id = $this->subscribe( self::$users['administrator'], [ 'post_ids' => [ $both, $sub_only ] ] );

		$this->assertSame( [ $both ], $this->digest_post_ids( $id ), 'Only posts on both watch lists are included.' );
	}

	public function test_subscription_watch_list_respects_the_site_watch_filter(): void {
		$filtered = $this->edited_post( 'page', self::$users['editor'], 'filtered' );
		$other    = $this->edited_post( 'page', self::$users['editor'], 'other' );
		add_filter(
			'revisions_digest_watch',
			static function () use ( $filtered ): array {
				return [ 'post_ids' => [ $filtered ], 'term_ids' => [] ];
			}
		);

		$id = $this->subscribe( self::$users['administrator'], [ 'post_ids' => [ $other ] ] );
		$this->assertSame( [], $this->digest_post_ids( $id ) );

		remove_all_filters( 'revisions_digest_watch' );
	}

	public function test_scoped_digest_respects_the_query_limit(): void {
		$this->edited_post( 'page', self::$users['editor'], 'limit-one' );
		$this->edited_post( 'page', self::$users['editor'], 'limit-two' );
		$this->edited_post( 'post', self::$users['editor'], 'limit-post' );
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 1;
			}
		);

		$id      = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'page' ] ] );
		$omitted = 0;
		$changes = get_subscription_changes( get_subscription( $id ), strtotime( '-1 day' ), false, $omitted );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'page', get_post_type( $changes[0]['post_id'] ) );
		$this->assertSame( 1, $omitted, 'Only the other page counts as left out, not the post outside the scope.' );

		remove_all_filters( 'revisions_digest_max_posts' );
	}

	public function test_scope_watch_list_is_applied_before_the_query_limit(): void {
		$watched = $this->edited_post( 'page', self::$users['editor'], 'watched-older' );
		$this->edited_post( 'page', self::$users['editor'], 'unwatched-newer' );
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 1;
			}
		);

		$id      = $this->subscribe( self::$users['administrator'], [ 'post_ids' => [ $watched ] ] );
		$omitted = 0;
		$changes = get_subscription_changes( get_subscription( $id ), strtotime( '-1 day' ), false, $omitted );

		$this->assertSame( [ $watched ], array_map( 'intval', wp_list_pluck( $changes, 'post_id' ) ), 'A newer unwatched post does not use up the limit.' );
		$this->assertSame( 0, $omitted );

		remove_all_filters( 'revisions_digest_max_posts' );
	}

	public function test_both_watch_lists_are_applied_before_the_query_limit(): void {
		$term_id = self::factory()->category->create();
		$both    = $this->edited_post( 'post', self::$users['editor'], 'on-both' );
		$site    = $this->edited_post( 'post', self::$users['editor'], 'site-list-only' );
		wp_set_post_categories( $both, [ $term_id ] );
		update_option( 'revisions_digest_watch', [ 'post_ids' => [ $site, $both ], 'term_ids' => [] ] );
		Digest::flush_cache();
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 1;
			}
		);

		$id = $this->subscribe( self::$users['administrator'], [ 'term_ids' => [ $term_id ] ] );

		$this->assertSame( [ $both ], $this->digest_post_ids( $id ) );

		remove_all_filters( 'revisions_digest_max_posts' );
	}

	public function test_two_subscriptions_get_different_digests(): void {
		$page = $this->edited_post( 'page', self::$users['editor'], 'two-page' );
		$post = $this->edited_post( 'post', self::$users['editor'], 'two-post' );

		$pages = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'page' ] ] );
		$posts = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'post' ] ] );

		// Cached digests must not leak between scopes.
		$this->assertSame( [ $page ], array_map( 'intval', wp_list_pluck( get_subscription_changes( get_subscription( $pages ), strtotime( '-1 day' ) ), 'post_id' ) ) );
		$this->assertSame( [ $post ], array_map( 'intval', wp_list_pluck( get_subscription_changes( get_subscription( $posts ), strtotime( '-1 day' ) ), 'post_id' ) ) );
	}

	// Permissions.

	public function test_scope_never_shows_posts_the_owner_cannot_edit(): void {
		$own    = $this->edited_post( 'post', self::$users['author'], 'own', self::$users['author'] );
		$others = $this->edited_post( 'post', self::$users['editor'], 'others' );

		// The watch list may only name the owner's posts, but even a scope stored
		// by other means is held to what the owner can edit.
		$id                              = $this->subscribe( self::$users['author'], [ 'post_ids' => [ $own ] ] );
		$subscriptions                   = \RevisionsDigest\get_email_subscriptions();
		$subscriptions[ $id ]['scope']['post_ids'][] = $others;
		update_option( 'revisions_digest_subscriptions', $subscriptions );

		$this->assertSame( [ $own ], $this->digest_post_ids( $id ) );
	}

	public function test_post_type_the_owner_can_no_longer_edit_includes_nothing(): void {
		$this->edited_post( 'page', self::$users['editor'], 'demoted-page' );
		$this->edited_post( 'post', self::$users['editor'], 'demoted-post' );

		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$id    = $this->subscribe( $owner, [ 'post_types' => [ 'page' ] ] );

		// Demoted to a role that cannot edit pages: the scope does not widen to posts.
		( new \WP_User( $owner ) )->set_role( 'contributor' );

		$this->assertSame( [], $this->digest_post_ids( $id ) );
	}

	public function test_post_type_removed_site_wide_includes_nothing(): void {
		$this->edited_post( 'page', self::$users['editor'], 'removed-page' );
		$this->edited_post( 'post', self::$users['editor'], 'removed-post' );

		$id = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'post' ] ] );
		update_option( 'revisions_digest_post_types', [ 'page' ] );

		$this->assertSame( [], $this->digest_post_ids( $id ) );
	}

	public function test_digest_scope_cannot_widen_the_site_wide_post_types(): void {
		update_option( 'revisions_digest_post_types', [ 'page' ] );
		$this->edited_post( 'post', self::$users['editor'], 'wide-post' );

		$digest  = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, strtotime( '-1 day' ), [ 'post_types' => [ 'post' ] ] );
		$changes = $digest->get_changes();

		$this->assertSame( [], $changes );
	}

	public function test_scope_filter_cannot_widen_post_types(): void {
		update_option( 'revisions_digest_post_types', [ 'page' ] );
		$this->edited_post( 'post', self::$users['editor'], 'filter-post' );

		add_filter(
			'revisions_digest_subscription_scope',
			static function (): array {
				return [ 'post_types' => [ 'post' ] ];
			}
		);
		$id = $this->subscribe( self::$users['administrator'], [] );

		$this->assertSame( [], $this->digest_post_ids( $id ) );
	}

	public function test_cache_key_depends_on_the_scope(): void {
		$timestamp = strtotime( '-1 day' );
		$plain     = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp );
		$empty     = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [] );
		$pages     = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [ 'post_types' => [ 'page' ] ] );
		$authors   = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [ 'authors' => [ 3, 2 ] ] );
		$authors2  = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [ 'authors' => [ 2, 3, 3 ] ] );
		$watch     = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [ 'watch' => [ 'post_ids' => [ 5 ] ] ] );

		$this->assertSame( $plain->get_cache_key(), $empty->get_cache_key() );
		$this->assertNotSame( $plain->get_cache_key(), $pages->get_cache_key() );
		$this->assertNotSame( $plain->get_cache_key(), $authors->get_cache_key() );
		$this->assertNotSame( $plain->get_cache_key(), $watch->get_cache_key() );
		$this->assertSame( $authors->get_cache_key(), $authors2->get_cache_key(), 'Equivalent scopes share a cache entry.' );
	}

	public function test_ajax_add_stores_the_submitted_scope(): void {
		wp_set_current_user( self::$users['editor'] );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'        => get_userdata( self::$users['editor'] )->user_email,
				'frequency'    => 'weekly',
				'scope_fields' => '1',
				'post_types'   => [ 'page' ],
				'authors'      => [ (string) self::$users['author'] ],
				'post_ids'     => '',
				'term_ids'     => '',
			]
		);

		$this->assertTrue( $response['success'], wp_json_encode( $response ) );
		$this->assertSame( [ 'page' ], $response['data']['scope']['post_types'] );
		$this->assertSame( [ 'page' ], get_subscription_scope( get_subscription( $response['data']['id'] ) )['post_types'] );
		$this->assertStringContainsString( 'Author User', $response['data']['scope_summary'] );
	}

	public function test_ajax_add_rejects_a_scope_the_user_may_not_use(): void {
		wp_set_current_user( self::$users['contributor'] );

		$response = $this->do_ajax(
			'revisions_digest_add_subscription',
			[
				'email'        => get_userdata( self::$users['contributor'] )->user_email,
				'scope_fields' => '1',
				'post_types'   => [ 'page' ],
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( [], \RevisionsDigest\get_email_subscriptions(), 'Nothing is stored.' );
	}

	public function test_ajax_update_without_scope_fields_keeps_the_scope(): void {
		$id = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'page' ] ] );

		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'        => $id,
				'frequency' => 'monthly',
			]
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( [ 'page' ], get_subscription_scope( get_subscription( $id ) )['post_types'] );
	}

	public function test_ajax_edit_keeps_a_post_type_the_form_no_longer_offers(): void {
		$this->edited_post( 'page', self::$users['editor'], 'kept-page' );
		$this->edited_post( 'post', self::$users['editor'], 'kept-post' );
		$id = $this->subscribe( self::$users['administrator'], [ 'post_types' => [ 'post' ] ] );

		// Posts leave the site-wide list, so the form shows no Posts checkbox.
		update_option( 'revisions_digest_post_types', [ 'page' ] );
		$this->assertSame( [], $this->digest_post_ids( $id ) );

		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'           => $id,
				'frequency'    => 'weekly',
				'scope_fields' => '1',
				'post_ids'     => '',
				'term_ids'     => '',
			]
		);

		$this->assertTrue( $response['success'], wp_json_encode( $response ) );
		$this->assertSame( [ 'post' ], get_subscription_scope( get_subscription( $id ) )['post_types'] );
		$this->assertSame( [], $this->digest_post_ids( $id ), 'The scope still matches nothing instead of every type.' );
	}

	public function test_ajax_edit_keeps_an_author_the_form_no_longer_offers(): void {
		$demoted = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->edited_post( 'page', self::$users['editor'], 'by-someone-else' );
		$id = $this->subscribe( self::$users['administrator'], [ 'authors' => [ $demoted ] ] );
		( new \WP_User( $demoted ) )->set_role( 'subscriber' );

		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'           => $id,
				'frequency'    => 'monthly',
				'scope_fields' => '1',
				'authors'      => [ (string) self::$users['author'] ],
			]
		);

		$this->assertTrue( $response['success'], wp_json_encode( $response ) );
		$authors = get_subscription_scope( get_subscription( $id ) )['authors'];
		sort( $authors );
		$expected = [ $demoted, self::$users['author'] ];
		sort( $expected );
		$this->assertSame( $expected, $authors );
		$this->assertSame( [], $this->digest_post_ids( $id ), 'Neither author made a change, so nothing matches.' );
	}

	public function test_ajax_update_of_another_users_subscription_is_denied(): void {
		$id = $this->subscribe( self::$users['editor'], [] );
		wp_set_current_user( self::$users['author'] );

		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'           => $id,
				'scope_fields' => '1',
				'post_types'   => [ 'post' ],
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( [], get_subscription_scope( get_subscription( $id ) )['post_types'] );
	}

	public function test_ajax_update_by_an_admin_is_checked_against_the_owner(): void {
		$id = $this->subscribe( self::$users['contributor'], [] );

		$response = $this->do_ajax(
			'revisions_digest_update_subscription',
			[
				'id'           => $id,
				'scope_fields' => '1',
				'post_types'   => [ 'page' ],
			]
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( [], get_subscription_scope( get_subscription( $id ) )['post_types'] );
	}

	public function test_ajax_requires_a_valid_nonce(): void {
		$_POST    = [
			'nonce'        => 'bad',
			'email'        => 'a@example.com',
			'scope_fields' => '1',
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

		$died = false;
		ob_start();
		try {
			do_action( 'wp_ajax_revisions_digest_add_subscription' );
		} catch ( \WPDieException $e ) {
			$died = true;
		}
		ob_end_clean();

		$this->assertTrue( $died );
		$this->assertSame( [], \RevisionsDigest\get_email_subscriptions() );
	}

	// Display.

	public function test_summary_describes_the_scope(): void {
		$this->assertSame( 'All tracked content', get_subscription_scope_summary( [] ) );

		$summary = get_subscription_scope_summary(
			[
				'scope' => [
					'post_types' => [ 'page' ],
					'authors'    => [ self::$users['editor'] ],
					'post_ids'   => [ 1, 2 ],
					'term_ids'   => [ 3 ],
				],
			]
		);

		$this->assertSame( 'Pages; by Editor User; 3 watched items', $summary );
	}

	public function test_widget_form_offers_only_allowed_post_types(): void {
		wp_set_current_user( self::$users['contributor'] );

		ob_start();
		\RevisionsDigest\render_subscription_scope_fields( 'revisions-digest' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'value="post"', $html );
		$this->assertStringNotContainsString( 'value="page"', $html );
		$this->assertStringContainsString( 'name="scope_fields"', $html );
	}
}
