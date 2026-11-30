<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;
use function RevisionsDigest\add_email_subscription;
use function RevisionsDigest\get_subscription;
use function RevisionsDigest\get_subscription_changes;
use function RevisionsDigest\get_subscription_scope;
use function RevisionsDigest\get_subscription_scope_summary;
use function RevisionsDigest\sanitize_subscription_scope;
use function RevisionsDigest\send_digest_email;

/**
 * Tests for the "changes to my content" view and subscription option.
 *
 * @group my-content
 */
class Test_My_Content extends TestCase {

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static array $users = [];

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		foreach ( [ 'administrator', 'editor', 'author' ] as $role ) {
			self::$users[ $role ] = $factory->user->create(
				[
					'role'         => $role,
					'display_name' => ucfirst( $role ) . ' User',
				]
			);
		}
		self::$users['other_author'] = $factory->user->create( [ 'role' => 'author' ] );
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( 'revisions_digest_subscriptions' );
		delete_option( 'revisions_digest_watch' );
		update_option( 'revisions_digest_post_types', [ 'post', 'page' ] );
		reset_phpmailer_instance();
		Digest::flush_cache();
		wp_set_current_user( self::$users['administrator'] );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		reset_phpmailer_instance();
		remove_all_filters( 'revisions_digest_my_content_change' );
		remove_all_filters( 'revisions_digest_my_content_query_args' );
		remove_all_filters( 'revisions_digest_max_posts' );
		parent::tear_down();
	}

	/**
	 * Publish a post a few days ago, then edit it now as the given user.
	 *
	 * @param int    $author The post author.
	 * @param int    $editor The user who makes the edit.
	 * @param string $marker Text unique to this post's edit.
	 * @param string $type   The post type.
	 * @return int The post ID.
	 */
	private function edited_post( int $author, int $editor, string $marker, string $type = 'post' ): int {
		global $wpdb;

		wp_set_current_user( $author );
		$post_id = self::factory()->post->create(
			[
				'post_type'    => $type,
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
	 * The post IDs in a "my content" digest for a user.
	 *
	 * @param int $user_id The user.
	 * @return int[]
	 */
	private function my_post_ids( int $user_id ): array {
		$digest = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, strtotime( '-1 day' ), [ 'mine' => $user_id ] );
		$ids    = array_map( 'intval', wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Request the digest endpoint.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return \WP_REST_Response
	 */
	private function rest( array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	// Digest.

	public function test_includes_my_posts_edited_by_someone_else(): void {
		$mine = $this->edited_post( self::$users['author'], self::$users['editor'], 'mine-by-editor' );

		$this->assertSame( [ $mine ], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_leaves_out_my_posts_only_i_edited(): void {
		$this->edited_post( self::$users['author'], self::$users['author'], 'mine-by-me' );

		$this->assertSame( [], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_leaves_out_other_peoples_posts(): void {
		$this->edited_post( self::$users['other_author'], self::$users['editor'], 'theirs' );

		$this->assertSame( [], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_includes_an_edit_where_i_and_someone_else_both_changed_my_post(): void {
		$post_id = $this->edited_post( self::$users['author'], self::$users['editor'], 'shared' );
		wp_set_current_user( self::$users['author'] );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Edited again by me',
			]
		);
		Digest::flush_cache();

		$this->assertSame( [ $post_id ], $this->my_post_ids( self::$users['author'] ) );
	}

	/**
	 * Publish a new post now, with the given author, as the given user.
	 *
	 * @param int $author    The post author.
	 * @param int $publisher The user who publishes it, 0 for none (eg. cron).
	 * @return int The post ID.
	 */
	private function published_post( int $author, int $publisher ): int {
		wp_set_current_user( $publisher );
		$post_id = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_author' => $author,
			]
		);
		wp_set_current_user( self::$users['administrator'] );
		Digest::flush_cache();

		return $post_id;
	}

	/**
	 * Trash a post as the given user.
	 *
	 * @param int $post_id The post ID.
	 * @param int $user_id The user who trashes it.
	 */
	private function trash_as( int $post_id, int $user_id ): void {
		wp_set_current_user( $user_id );
		wp_trash_post( $post_id );
		wp_set_current_user( self::$users['administrator'] );
		Digest::flush_cache();
	}

	public function test_includes_my_new_post_someone_else_published(): void {
		$by_editor = $this->published_post( self::$users['author'], self::$users['editor'] );
		$this->published_post( self::$users['author'], self::$users['author'] );

		$this->assertSame( (string) self::$users['editor'], get_post_meta( $by_editor, Digest::PUBLISHED_BY_META, true ) );
		$this->assertSame( [ $by_editor ], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_leaves_out_my_new_post_published_with_no_user(): void {
		// A scheduled post is published by cron, with no user logged in.
		$this->published_post( self::$users['author'], 0 );

		$this->assertSame( [], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_publisher_is_only_recorded_once_and_for_digest_post_types(): void {
		$post_id = $this->published_post( self::$users['author'], self::$users['editor'] );
		wp_set_current_user( self::$users['administrator'] );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Updated while published',
			]
		);
		$this->assertSame( (string) self::$users['editor'], get_post_meta( $post_id, Digest::PUBLISHED_BY_META, true ), 'A later update is not a new publish.' );

		update_option( 'revisions_digest_post_types', [ 'page' ] );
		$untracked = $this->published_post( self::$users['author'], self::$users['editor'] );
		$this->assertFalse( metadata_exists( 'post', $untracked, Digest::PUBLISHED_BY_META ) );
	}

	public function test_leaves_out_my_post_i_trashed_myself(): void {
		$post_id = $this->edited_post( self::$users['author'], self::$users['author'], 'self-trashed' );
		$this->trash_as( $post_id, self::$users['author'] );

		$this->assertSame( [], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_includes_my_post_someone_else_trashed(): void {
		$post_id = $this->edited_post( self::$users['author'], self::$users['author'], 'editor-trashed' );
		$this->trash_as( $post_id, self::$users['editor'] );

		$this->assertSame( (string) self::$users['editor'], get_post_meta( $post_id, Digest::TRASHED_BY_META, true ) );
		$this->assertSame( [ $post_id ], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_includes_my_trashed_post_when_nobody_is_recorded(): void {
		$post_id = $this->edited_post( self::$users['author'], self::$users['author'], 'unknown-trasher' );
		$this->trash_as( $post_id, self::$users['author'] );

		// As for a post trashed before 1.1.0.
		delete_post_meta( $post_id, Digest::TRASHED_BY_META );
		Digest::flush_cache();

		$this->assertSame( [ $post_id ], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_restoring_a_post_forgets_who_trashed_it(): void {
		$post_id = $this->edited_post( self::$users['author'], self::$users['author'], 'restored' );
		$this->trash_as( $post_id, self::$users['editor'] );
		wp_untrash_post( $post_id );

		$this->assertFalse( metadata_exists( 'post', $post_id, Digest::TRASHED_BY_META ) );
	}

	public function test_edit_saved_with_no_user_counts_as_someone_else(): void {
		$post_id = $this->edited_post( self::$users['author'], 0, 'cron-edit' );

		$this->assertSame( [ $post_id ], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_uninstall_removes_the_publisher_and_trasher_meta(): void {
		$published = $this->published_post( self::$users['author'], self::$users['editor'] );
		$this->trash_as( $published, self::$users['editor'] );

		if ( function_exists( 'RevisionsDigest\\uninstall' ) ) {
			\RevisionsDigest\uninstall();
		} else {
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'revisions-digest/revisions-digest.php' );
			}
			require dirname( __DIR__ ) . '/uninstall.php';
		}

		$this->assertFalse( metadata_exists( 'post', $published, Digest::PUBLISHED_BY_META ) );
		$this->assertFalse( metadata_exists( 'post', $published, Digest::TRASHED_BY_META ) );
	}

	public function test_change_filter_decides_what_is_included(): void {
		$own_edit = $this->edited_post( self::$users['author'], self::$users['author'], 'filtered-in' );
		add_filter(
			'revisions_digest_my_content_change',
			static function ( bool $include, array $change ) use ( $own_edit ): bool {
				return $include || $own_edit === $change['post_id'];
			},
			10,
			2
		);

		$this->assertSame( [ $own_edit ], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_query_args_filter_decides_what_counts_as_mine(): void {
		$co_authored = $this->edited_post( self::$users['other_author'], self::$users['editor'], 'co-authored' );
		add_filter(
			'revisions_digest_my_content_query_args',
			static function () use ( $co_authored ): array {
				return [ 'post__in' => [ $co_authored ] ];
			}
		);

		$this->assertSame( [ $co_authored ], $this->my_post_ids( self::$users['author'] ) );
	}

	public function test_my_content_is_applied_before_the_query_limit(): void {
		$mine = $this->edited_post( self::$users['author'], self::$users['editor'], 'mine-older' );
		$this->edited_post( self::$users['other_author'], self::$users['editor'], 'theirs-newer' );
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 1;
			}
		);

		$digest = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, strtotime( '-1 day' ), [ 'mine' => self::$users['author'] ] );

		$this->assertSame( [ $mine ], array_map( 'intval', wp_list_pluck( $digest->get_changes(), 'post_id' ) ) );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_cache_key_depends_on_the_user(): void {
		$timestamp = strtotime( '-1 day' );
		$plain     = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp );
		$off       = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [ 'mine' => 0 ] );
		$one       = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [ 'mine' => 2 ] );
		$two       = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, [ 'mine' => 3 ] );

		$this->assertSame( $plain->get_cache_key(), $off->get_cache_key() );
		$this->assertNotSame( $plain->get_cache_key(), $one->get_cache_key() );
		$this->assertNotSame( $one->get_cache_key(), $two->get_cache_key() );
	}

	// REST API.

	public function test_rest_mine_limits_to_the_current_users_content(): void {
		$mine   = $this->edited_post( self::$users['author'], self::$users['editor'], 'rest-mine' );
		$theirs = $this->edited_post( self::$users['other_author'], self::$users['editor'], 'rest-theirs' );
		wp_set_current_user( self::$users['author'] );

		$response = $this->rest( [ 'mine' => true ] );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['mine'] );
		$this->assertSame( [ $mine ], wp_list_pluck( $data['changes'], 'post_id' ) );
		unset( $theirs );
	}

	public function test_rest_without_mine_is_unchanged(): void {
		$this->edited_post( self::$users['author'], self::$users['editor'], 'rest-all-1' );
		$this->edited_post( self::$users['other_author'], self::$users['editor'], 'rest-all-2' );
		wp_set_current_user( self::$users['editor'] );

		$data = $this->rest( [] )->get_data();

		$this->assertFalse( $data['mine'] );
		$this->assertCount( 2, $data['changes'] );
	}

	public function test_rest_mine_accepts_string_flags_and_rejects_junk(): void {
		wp_set_current_user( self::$users['author'] );

		$this->assertSame( 200, $this->rest( [ 'mine' => '1' ] )->get_status() );
		$this->assertSame( 400, $this->rest( [ 'mine' => 'someone-else' ] )->get_status() );
	}

	public function test_ability_mine_matches_the_rest_parameter(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available.' );
		}

		$mine = $this->edited_post( self::$users['author'], self::$users['editor'], 'ability-mine' );
		$this->edited_post( self::$users['other_author'], self::$users['editor'], 'ability-theirs' );
		wp_set_current_user( self::$users['author'] );

		$result = \RevisionsDigest\Abilities::get_digest( [ 'mine' => true ] );
		$rest   = $this->rest(
			[
				'mine'     => true,
				'per_page' => 100,
			]
		)->get_data();

		$this->assertTrue( $result['mine'] );
		$this->assertSame( [ $mine ], wp_list_pluck( $result['changes'], 'post_id' ) );
		unset( $rest['split_view'], $rest['authors'] );
		$this->assertSame( $rest, $result );
	}

	// Subscriptions.

	public function test_sanitize_stores_mine_as_a_boolean(): void {
		$this->assertTrue( sanitize_subscription_scope( [ 'mine' => '1' ], self::$users['author'] )['mine'] );
		$this->assertFalse( sanitize_subscription_scope( [ 'mine' => [] ], self::$users['author'] )['mine'] );
		$this->assertFalse( sanitize_subscription_scope( [ 'mine' => 'nope' ], self::$users['author'] )['mine'] );
	}

	public function test_subscription_email_has_only_others_changes_to_the_owners_content(): void {
		$this->edited_post( self::$users['author'], self::$users['editor'], 'EMAIL-MINE' );
		$this->edited_post( self::$users['author'], self::$users['author'], 'EMAIL-OWN-EDIT' );
		$this->edited_post( self::$users['other_author'], self::$users['editor'], 'EMAIL-THEIRS' );

		$id = add_email_subscription(
			[
				'email'   => get_userdata( self::$users['author'] )->user_email,
				'user_id' => self::$users['author'],
				'scope'   => [ 'mine' => '1' ],
			]
		);
		$this->assertIsString( $id );
		$this->assertTrue( send_digest_email( $id ) );

		$body = (string) tests_retrieve_phpmailer_instance()->get_sent()->body;
		$this->assertStringContainsString( 'EMAIL-MINE', $body );
		$this->assertStringNotContainsString( 'EMAIL-OWN-EDIT', $body );
		$this->assertStringNotContainsString( 'EMAIL-THEIRS', $body );
	}

	public function test_mine_on_a_subscription_means_the_owner_not_whoever_set_it(): void {
		$owners = $this->edited_post( self::$users['author'], self::$users['editor'], 'owners' );
		$admins = $this->edited_post( self::$users['administrator'], self::$users['editor'], 'admins' );

		// An administrator sets up a subscription for the author.
		$id = add_email_subscription(
			[
				'email'   => get_userdata( self::$users['author'] )->user_email,
				'user_id' => self::$users['author'],
				'scope'   => [ 'mine' => true ],
			]
		);

		$changes = get_subscription_changes( get_subscription( $id ), strtotime( '-1 day' ), false );
		$this->assertSame( [ $owners ], array_map( 'intval', wp_list_pluck( $changes, 'post_id' ) ) );
		unset( $admins );
	}

	public function test_mine_combines_with_other_scope_parts(): void {
		$this->edited_post( self::$users['author'], self::$users['editor'], 'combo-post' );
		$page = $this->edited_post( self::$users['editor'], self::$users['administrator'], 'combo-page', 'page' );

		$id = add_email_subscription(
			[
				'email'   => get_userdata( self::$users['editor'] )->user_email,
				'user_id' => self::$users['editor'],
				'scope'   => [
					'mine'       => true,
					'post_types' => [ 'page' ],
				],
			]
		);

		$changes = get_subscription_changes( get_subscription( $id ), strtotime( '-1 day' ), false );
		$this->assertSame( [ $page ], array_map( 'intval', wp_list_pluck( $changes, 'post_id' ) ) );
	}

	public function test_summary_describes_mine(): void {
		$sub = [
			'user_id' => self::$users['author'],
			'scope'   => [ 'mine' => true ],
		];

		wp_set_current_user( self::$users['author'] );
		$this->assertSame( "Others' changes to my content", get_subscription_scope_summary( $sub ) );

		wp_set_current_user( self::$users['administrator'] );
		$this->assertSame( "Others' changes to the owner's content", get_subscription_scope_summary( $sub ) );
	}

	public function test_scope_without_mine_reads_as_off(): void {
		$this->assertFalse( get_subscription_scope( [ 'scope' => [ 'post_types' => [ 'page' ] ] ] )['mine'] );
		$this->assertFalse( get_subscription_scope( [ 'scope' => [ 'mine' => 'yes' ] ] )['mine'], 'Only a stored true counts.' );
	}

	// Widget.

	public function test_widget_and_form_render_the_my_content_controls(): void {
		ob_start();
		\RevisionsDigest\widget( null, [] );
		$widget = (string) ob_get_clean();

		ob_start();
		\RevisionsDigest\render_subscription_scope_fields( 'revisions-digest' );
		$form = (string) ob_get_clean();

		$this->assertStringContainsString( 'revisions-digest-mine-toggle', $widget );
		$this->assertStringNotContainsString( 'checked', substr( $widget, strpos( $widget, 'revisions-digest-mine-toggle' ), 80 ) );
		$this->assertStringContainsString( 'name="mine"', $form );
	}

	public function test_widget_renders_my_content_on_the_first_load_when_remembered(): void {
		global $_updated_user_settings;

		$this->edited_post( self::$users['author'], self::$users['editor'], 'WIDGET-MINE' );
		$this->edited_post( self::$users['other_author'], self::$users['editor'], 'WIDGET-THEIRS' );
		wp_set_current_user( self::$users['author'] );
		$_updated_user_settings = [ \RevisionsDigest\WIDGET_MINE_SETTING => '1' ];

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$widget = (string) ob_get_clean();
		$_updated_user_settings = null;

		$this->assertMatchesRegularExpression( '/class="revisions-digest-mine-toggle"\s+checked/', $widget );
		$this->assertStringContainsString( 'Title WIDGET-MINE', $widget );
		$this->assertStringNotContainsString( 'Title WIDGET-THEIRS', $widget );
		$this->assertStringContainsString( 'mine=1', $widget, 'The link to the Content Changes screen keeps the view.' );
	}

	public function test_subscription_section_sits_outside_the_results_the_toggle_replaces(): void {
		ob_start();
		\RevisionsDigest\widget( null, [] );
		$html = (string) ob_get_clean();

		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $dom );

		$this->assertSame( 1, $xpath->query( '//*[contains(@class, "revisions-digest-subscriptions")]' )->length );
		$this->assertSame( 0, $xpath->query( '//*[contains(@class, "revisions-digest-results")]//*[contains(@class, "revisions-digest-subscriptions")]' )->length );
	}
}
