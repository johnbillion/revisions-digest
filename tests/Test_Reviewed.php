<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use RevisionsDigest\Reviewed;
use WP_REST_Request;
use WP_REST_Server;

use function RevisionsDigest\render_widget_content;
use function RevisionsDigest\widget;

/**
 * Per-user "reviewed" state for digest entries.
 *
 * @group reviewed
 */
class Test_Reviewed extends TestCase {

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static $editor_id;

	/**
	 * Second editor user ID.
	 *
	 * @var int
	 */
	protected static $other_editor_id;

	/**
	 * Set up shared fixtures.
	 *
	 * @param \WP_UnitTest_Factory $factory Factory instance.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$editor_id       = $factory->user->create( [ 'role' => 'editor' ] );
		self::$other_editor_id = $factory->user->create( [ 'role' => 'editor' ] );
	}

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
		wp_set_current_user( self::$editor_id );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Create a page edited in the period, so it shows as a modified entry.
	 *
	 * @return int Page ID.
	 */
	private function create_modified_page(): int {
		$page = self::post_factory(
			[
				'post_content'  => 'First version',
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
			]
		);

		wp_save_post_revision( $page->ID );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Second version',
			]
		);

		return $page->ID;
	}

	/**
	 * Get the only change in the digest for the current user.
	 *
	 * @return array<string, mixed> Change entry.
	 */
	private function get_only_change(): array {
		Digest::flush_cache();
		$changes = Digest::filter_for_user( ( new Digest() )->get_changes() );

		$this->assertCount( 1, $changes );

		return $changes[0];
	}

	/**
	 * Send a request to the reviewed route.
	 *
	 * @param array<string, mixed> $params Body parameters.
	 * @return \WP_REST_Response Response.
	 */
	private function post_reviewed( array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/revisions-digest/v1/reviewed' );
		$request->set_body_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	public function test_modified_entry_is_keyed_on_its_latest_revision(): void {
		$this->create_modified_page();
		$change = $this->get_only_change();

		$this->assertMatchesRegularExpression( '/^modified:' . $change['latest']->ID . ':\d+$/', Reviewed::get_change_key( $change ) );
	}

	public function test_added_entry_is_keyed_on_the_post(): void {
		$page_id = self::post_factory()->ID;
		$change  = $this->get_only_change();

		$this->assertSame( 'added', $change['type'] );
		$this->assertMatchesRegularExpression( '/^added:' . $page_id . ':\d+$/', Reviewed::get_change_key( $change ) );
	}

	public function test_entry_without_a_post_has_no_key(): void {
		$this->assertSame( '', Reviewed::get_change_key( [ 'post_id' => 1 ] ) );
		$this->assertFalse( Reviewed::is_reviewed( [ 'post_id' => 1 ] ) );
	}

	public function test_marking_is_per_user(): void {
		$page_id = $this->create_modified_page();
		$change  = $this->get_only_change();

		Reviewed::set_reviewed( self::$editor_id, $page_id, Reviewed::get_change_key( $change ), true );

		$this->assertTrue( Reviewed::is_reviewed( $change, self::$editor_id ) );
		$this->assertFalse( Reviewed::is_reviewed( $change, self::$other_editor_id ) );
	}

	public function test_a_new_edit_makes_the_entry_unreviewed(): void {
		$page_id = $this->create_modified_page();
		$change  = $this->get_only_change();
		Reviewed::set_reviewed( self::$editor_id, $page_id, Reviewed::get_change_key( $change ), true );

		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => 'Third version',
			]
		);

		$this->assertFalse( Reviewed::is_reviewed( $this->get_only_change() ) );
	}

	public function test_clearing_the_mark(): void {
		$page_id = $this->create_modified_page();
		$change  = $this->get_only_change();
		$key     = Reviewed::get_change_key( $change );

		Reviewed::set_reviewed( self::$editor_id, $page_id, $key, true );
		Reviewed::set_reviewed( self::$editor_id, $page_id, $key, false );

		$this->assertFalse( Reviewed::is_reviewed( $change ) );
		$this->assertFalse( get_user_option( Reviewed::OPTION, self::$editor_id ) );
	}

	public function test_clearing_a_stale_key_keeps_the_current_mark(): void {
		$page_id = $this->create_modified_page();
		$change  = $this->get_only_change();

		Reviewed::set_reviewed( self::$editor_id, $page_id, Reviewed::get_change_key( $change ), true );
		Reviewed::set_reviewed( self::$editor_id, $page_id, 'modified:1:1', false );

		$this->assertTrue( Reviewed::is_reviewed( $change ) );
	}

	public function test_old_records_are_pruned_on_write(): void {
		update_user_option(
			self::$editor_id,
			Reviewed::OPTION,
			[
				123 => [
					'key'  => 'modified:5:5',
					'time' => time() - Reviewed::LIFETIME - 1,
				],
				456 => [
					'key'  => 'modified:6:6',
					'time' => time(),
				],
			]
		);

		Reviewed::set_reviewed( self::$editor_id, 789, 'added:789:1', true );

		$this->assertSame( [ 456, 789 ], array_keys( get_user_option( Reviewed::OPTION, self::$editor_id ) ) );
	}

	public function test_state_is_stored_per_site(): void {
		global $wpdb;

		Reviewed::set_reviewed( self::$editor_id, 789, 'added:789:1', true );

		$this->assertIsArray( get_user_meta( self::$editor_id, $wpdb->get_blog_prefix() . Reviewed::OPTION, true ) );
	}

	public function test_rest_marks_and_clears(): void {
		$page_id = $this->create_modified_page();
		$change  = $this->get_only_change();
		$key     = Reviewed::get_change_key( $change );

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => $key,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['reviewed'] );
		$this->assertTrue( Reviewed::is_reviewed( $change ) );

		$response = $this->post_reviewed(
			[
				'post_id'  => $page_id,
				'key'      => $key,
				'reviewed' => false,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( Reviewed::is_reviewed( $change ) );
	}

	public function test_rest_requires_login(): void {
		$page_id = $this->create_modified_page();
		wp_set_current_user( 0 );

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => 'modified:1:1',
			]
		);

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_rest_refuses_a_user_who_cannot_view_the_digest(): void {
		$page_id = $this->create_modified_page();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => 'modified:1:1',
			]
		);

		$this->assertSame( 403, $response->get_status() );
	}

	public function test_rest_refuses_a_post_the_user_cannot_edit(): void {
		$post_id = self::post_factory(
			[
				'post_type'   => 'post',
				'post_author' => self::$editor_id,
			]
		)->ID;

		// Contributors can view a digest of posts, but not edit a published post.
		add_filter(
			'revisions_digest_post_types',
			static function (): array {
				return [ 'post' ];
			}
		);
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		wp_set_current_user( $contributor );

		$response = $this->post_reviewed(
			[
				'post_id' => $post_id,
				'key'     => 'added:' . $post_id . ':1',
			]
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( get_user_option( Reviewed::OPTION, $contributor ) );
	}

	public function test_rest_refuses_a_missing_post(): void {
		$response = $this->post_reviewed(
			[
				'post_id' => PHP_INT_MAX,
				'key'     => 'modified:1:1',
			]
		);

		$this->assertSame( 403, $response->get_status() );
	}

	public function test_rest_rejects_a_malformed_key(): void {
		$page_id = $this->create_modified_page();

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => '<script>',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( get_user_option( Reviewed::OPTION, self::$editor_id ) );
	}

	public function test_digest_response_carries_the_review_state(): void {
		$page_id = $this->create_modified_page();
		$change  = $this->get_only_change();
		$key     = Reviewed::get_change_key( $change );
		Reviewed::set_reviewed( self::$editor_id, $page_id, $key, true );

		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();

		$this->assertSame( $key, $data['changes'][0]['review_key'] );
		$this->assertTrue( $data['changes'][0]['reviewed'] );

		wp_set_current_user( self::$other_editor_id );
		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();

		$this->assertFalse( $data['changes'][0]['reviewed'] );
	}

	public function test_rest_schema_describes_the_review_state(): void {
		$data       = rest_get_server()->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$properties = $data['schema']['properties']['changes']['items']['properties'];

		$this->assertSame( 'string', $properties['review_key']['type'] );
		$this->assertSame( 'boolean', $properties['reviewed']['type'] );
	}

	public function test_widget_marks_reviewed_entries(): void {
		$page_id  = $this->create_modified_page();
		$reviewed = $this->get_only_change();
		Reviewed::set_reviewed( self::$editor_id, $page_id, Reviewed::get_change_key( $reviewed ), true );
		self::post_factory( [ 'post_title' => 'Brand new' ] );

		Digest::flush_cache();
		ob_start();
		render_widget_content( Digest::filter_for_user( ( new Digest() )->get_changes() ) );
		$output = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $output, 'class="activity-block is-reviewed" data-digest-entry' ) );
		$this->assertSame( 1, substr_count( $output, 'class="activity-block" data-digest-entry' ) );
		// The subscription form is an activity block too, but not an entry. It sits outside the results.
		$this->assertStringNotContainsString( 'revisions-digest-subscriptions', $output );
		$this->assertStringContainsString( 'data-post-id="' . $page_id . '"', $output );
		$this->assertStringContainsString( 'Mark not reviewed<span class="screen-reader-text">', $output );
		$this->assertStringContainsString( 'Mark reviewed<span class="screen-reader-text">: Brand new</span>', $output );
	}

	public function test_widget_offers_no_button_for_a_post_the_user_cannot_edit(): void {
		$this->create_modified_page();
		$changes = ( new Digest() )->get_changes();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		ob_start();
		render_widget_content( $changes );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="activity-block" data-digest-entry>', $output );
		$this->assertStringNotContainsString( 'revisions-digest-review-button', $output );
		$this->assertStringNotContainsString( 'data-review-key', $output );
	}

	public function test_widget_shows_the_toggle_only_when_something_is_reviewed(): void {
		$page_id = $this->create_modified_page();

		ob_start();
		widget( null, [] );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<p class="revisions-digest-reviewed-toggle" hidden>', $output );

		Reviewed::set_reviewed( self::$editor_id, $page_id, Reviewed::get_change_key( $this->get_only_change() ), true );

		ob_start();
		widget( null, [] );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<p class="revisions-digest-reviewed-toggle">', $output );
		$this->assertStringContainsString( 'Show 1 reviewed change', $output );
		// The only entry is reviewed, so the notice shows.
		$this->assertStringContainsString( '<p class="revisions-digest-all-reviewed">', $output );
	}

	public function test_uninstall_removes_the_state(): void {
		global $wpdb;

		Reviewed::set_reviewed( self::$editor_id, 789, 'added:789:1', true );

		if ( function_exists( 'RevisionsDigest\\uninstall' ) ) {
			\RevisionsDigest\uninstall();
		} else {
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'revisions-digest/revisions-digest.php' );
			}
			require dirname( __DIR__ ) . '/uninstall.php';
		}

		$this->assertSame( '', get_user_meta( self::$editor_id, $wpdb->get_blog_prefix() . Reviewed::OPTION, true ) );
	}

	public function test_added_entry_key_survives_a_save_without_content_changes(): void {
		$page_id = self::post_factory()->ID;
		$key     = Reviewed::get_change_key( $this->get_only_change() );

		// Closing comments updates the modified date but changes no content.
		$this->go_forward_one_second();
		wp_update_post(
			[
				'ID'             => $page_id,
				'comment_status' => 'closed',
			]
		);

		$change = $this->get_only_change();
		$this->assertSame( 'added', $change['type'] );
		$this->assertSame( $key, Reviewed::get_change_key( $change ) );
	}

	public function test_removed_entry_is_keyed_on_the_trash_time(): void {
		$page = self::post_factory(
			[
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);
		wp_trash_post( $page->ID );
		update_post_meta( $page->ID, '_wp_trash_meta_time', 1700000000 );

		$change = $this->get_only_change();

		$this->assertSame( 'removed', $change['type'] );
		$this->assertSame( 'removed:' . $page->ID . ':1700000000', Reviewed::get_change_key( $change ) );
	}

	public function test_rest_rejects_an_overlong_key(): void {
		$page_id = $this->create_modified_page();

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => 'added:' . $page_id . ':' . str_repeat( '9', 21 ),
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( get_user_option( Reviewed::OPTION, self::$editor_id ) );
	}

	public function test_rest_rejects_a_key_for_another_post(): void {
		$page_id  = $this->create_modified_page();
		$other_id = self::post_factory()->ID;

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => 'added:' . $other_id . ':1',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( get_user_option( Reviewed::OPTION, self::$editor_id ) );
	}

	public function test_rest_rejects_a_revision_of_another_post(): void {
		$page_id     = $this->create_modified_page();
		$other_id    = $this->create_modified_page();
		$revision_id = array_key_first( wp_get_post_revisions( $other_id ) );

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => 'modified:' . $revision_id . ':1',
			]
		);

		$this->assertSame( 400, $response->get_status() );
	}

	public function test_rest_accepts_the_post_itself_as_the_key_id(): void {
		$page_id = self::post_factory()->ID;

		$response = $this->post_reviewed(
			[
				'post_id' => $page_id,
				'key'     => 'added:' . $page_id . ':1',
			]
		);

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_all_reviewed_notice_waits_for_changes_left_out(): void {
		ob_start();
		Reviewed::render_widget_controls( 2, 2, 3 );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<p class="revisions-digest-all-reviewed" hidden>', $output );

		ob_start();
		Reviewed::render_widget_controls( 2, 2, 0 );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<p class="revisions-digest-all-reviewed">', $output );
	}

	public function test_widget_hides_the_notice_when_entries_are_past_the_limit(): void {
		$page_id = $this->create_modified_page();
		self::post_factory(
			[
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-6 days' ) ),
			]
		);
		Reviewed::set_reviewed( self::$editor_id, $page_id, Reviewed::get_change_key( Digest::filter_for_user( ( new Digest() )->get_changes() )[0] ), true );

		$limit = static function (): int {
			return 1;
		};
		add_filter( 'revisions_digest_widget_limit', $limit );
		Digest::flush_cache();

		ob_start();
		widget( null, [] );
		$output = (string) ob_get_clean();

		remove_filter( 'revisions_digest_widget_limit', $limit );

		$this->assertStringContainsString( 'Show 1 reviewed change', $output );
		$this->assertStringContainsString( 'revisions-digest-omitted', $output );
		$this->assertStringContainsString( '<p class="revisions-digest-all-reviewed" hidden>', $output );
	}

	/**
	 * Move the clock used for post dates forward, so a save gets a new modified time.
	 */
	private function go_forward_one_second(): void {
		sleep( 1 );
	}
}
