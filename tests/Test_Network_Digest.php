<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use RevisionsDigest\Network_Digest;

/**
 * Tests for the network-wide digest.
 *
 * @group ms-required
 * @group network
 */
class Test_Network_Digest extends TestCase {

	private static int $super_admin = 0;

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		if ( ! is_multisite() ) {
			return;
		}

		self::$super_admin = $factory->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( self::$super_admin );
	}

	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'The network digest needs multisite.' );
		}

		require_once ABSPATH . 'wp-admin/includes/dashboard.php';

		add_filter( 'revisions_digest_network_enabled', '__return_true' );
		add_filter( 'revisions_digest_network_spawn_cron', '__return_false' );
		wp_set_current_user( self::$super_admin );
	}

	public function tear_down(): void {
		remove_all_filters( 'revisions_digest_network_enabled' );
		remove_all_filters( 'revisions_digest_network_spawn_cron' );
		remove_all_filters( 'revisions_digest_network_capability' );
		remove_all_filters( 'revisions_digest_network_max_sites' );
		remove_all_filters( 'revisions_digest_network_entries_per_site' );
		remove_all_filters( 'revisions_digest_network_site_query_args' );
		unset( $GLOBALS['wp_meta_boxes'] );
		parent::tear_down();
	}

	/**
	 * Create a site with one page edited this week.
	 *
	 * @return array{0: int, 1: int} Site ID and page ID.
	 */
	private function create_site_with_change( string $name, int $edits = 2 ): array {
		$site_id = (int) self::factory()->blog->create( [ 'title' => $name ] );

		switch_to_blog( $site_id );

		// New sites come with a sample post and page published just now.
		foreach ( get_posts( [ 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] ) as $default_id ) {
			wp_delete_post( (int) $default_id, true );
		}

		$post = self::post_factory(
			[
				'post_title'   => $name . ' page',
				'post_content' => 'Original content',
			]
		);
		$this->edit( $post->ID, $edits );
		restore_current_blog();

		return [ $site_id, $post->ID ];
	}

	private function edit( int $post_id, int $edits ): void {
		for ( $i = 1; $i <= $edits; $i++ ) {
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => "Changed content $i " . wp_generate_password( 6, false ),
				]
			);
		}
	}

	/**
	 * Run the site's build event, as its cron runner would.
	 */
	private function build( int $site_id ): void {
		switch_to_blog( $site_id );
		Network_Digest::build_site_cache();
		restore_current_blog();
	}

	private function set_last_updated( int $site_id, int $timestamp ): void {
		update_blog_details( $site_id, [ 'last_updated' => gmdate( 'Y-m-d H:i:s', $timestamp ) ] );
	}

	private function register_widget(): bool {
		set_current_screen( 'dashboard-network' );
		Network_Digest::register_widget();

		return isset( $GLOBALS['wp_meta_boxes']['dashboard-network']['normal']['core'][ Network_Digest::WIDGET_ID ] );
	}

	public function test_widget_is_registered_for_super_admins(): void {
		$this->assertTrue( $this->register_widget() );
	}

	public function test_widget_is_not_registered_for_site_admins(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertFalse( $this->register_widget() );
	}

	public function test_widget_is_not_registered_when_disabled(): void {
		remove_all_filters( 'revisions_digest_network_enabled' );

		// The plugin is loaded by the test bootstrap, not network activated.
		$this->assertFalse( Network_Digest::is_enabled() );
		$this->assertFalse( $this->register_widget() );
	}

	public function test_capability_is_filterable(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		add_filter(
			'revisions_digest_network_capability',
			static function (): string {
				return 'edit_pages';
			}
		);

		$this->assertTrue( Network_Digest::current_user_can_view() );
	}

	public function test_site_ids_are_recently_updated_active_sites_newest_first(): void {
		[ $older ] = $this->create_site_with_change( 'Older' );
		[ $newer ] = $this->create_site_with_change( 'Newer' );
		[ $stale ] = $this->create_site_with_change( 'Stale' );
		[ $spam ]  = $this->create_site_with_change( 'Spam' );

		$this->set_last_updated( $older, time() - 2 * WEEK_IN_SECONDS );
		$this->set_last_updated( $newer, time() - HOUR_IN_SECONDS );
		$this->set_last_updated( $stale, time() - 2 * MONTH_IN_SECONDS );
		update_blog_status( $spam, 'spam', '1' );

		$ids = Network_Digest::get_site_ids();

		$this->assertNotContains( $stale, $ids );
		$this->assertNotContains( $spam, $ids );
		$this->assertContains( $older, $ids, 'A site on a monthly period is still covered.' );
		$this->assertLessThan( array_search( $older, $ids, true ), array_search( $newer, $ids, true ) );
	}

	public function test_site_ids_are_bounded_by_max_sites(): void {
		$this->create_site_with_change( 'One' );
		$this->create_site_with_change( 'Two' );
		$this->create_site_with_change( 'Three' );
		add_filter(
			'revisions_digest_network_max_sites',
			static function (): int {
				return 2;
			}
		);

		$this->assertCount( 2, Network_Digest::get_site_ids() );
	}

	public function test_core_marks_the_site_updated_when_published_content_is_edited(): void {
		[ $site_id, $post_id ] = $this->create_site_with_change( 'Touched', 0 );
		$old                   = time() - 2 * MONTH_IN_SECONDS;
		$this->set_last_updated( $site_id, $old );

		switch_to_blog( $site_id );
		$this->edit( $post_id, 1 );
		restore_current_blog();

		$this->assertGreaterThan( $old + MONTH_IN_SECONDS, strtotime( get_site( $site_id )->last_updated . ' +0000' ) );
		$this->assertContains( $site_id, Network_Digest::get_site_ids() );
	}

	public function test_uncached_site_is_pending_and_asked_to_build_on_the_site(): void {
		[ $site_id ] = $this->create_site_with_change( 'Cold' );
		$current     = get_current_blog_id();

		$summary = Network_Digest::get_site_summary( $site_id );

		$this->assertSame( $current, get_current_blog_id(), 'The current site must be restored.' );
		$this->assertSame( Network_Digest::STATUS_PENDING, $summary['status'] );
		$this->assertSame( [], $summary['entries'] );

		switch_to_blog( $site_id );
		$scheduled = wp_next_scheduled( Network_Digest::BUILD_HOOK );
		$pointer   = get_option( Network_Digest::CACHE_POINTER_OPTION );
		restore_current_blog();

		$this->assertNotFalse( $scheduled, 'The build is scheduled on the site itself.' );
		$this->assertFalse( $pointer, 'Nothing is built from the network context.' );
		$this->assertFalse( wp_next_scheduled( Network_Digest::BUILD_HOOK ), 'Nothing is scheduled on the current site.' );
	}

	public function test_built_site_summary_lists_changes_with_links_to_the_site(): void {
		[ $site_id, $post_id ] = $this->create_site_with_change( 'Summarised' );
		$this->build( $site_id );
		$current = get_current_blog_id();

		$summary = Network_Digest::get_site_summary( $site_id );

		$this->assertSame( $current, get_current_blog_id(), 'The current site must be restored.' );
		$this->assertSame( Network_Digest::STATUS_READY, $summary['status'] );
		$this->assertSame( 'Summarised', $summary['name'] );
		$this->assertSame( 1, $summary['total'] );
		$this->assertSame( $post_id, $summary['entries'][0]['post_id'] );
		$this->assertSame( 'Summarised page', $summary['entries'][0]['title'] );
		$this->assertStringStartsWith( get_admin_url( $site_id ), $summary['entries'][0]['edit_url'] );
		$this->assertStringStartsWith( get_admin_url( $site_id ), $summary['dashboard_url'] );
	}

	public function test_trashed_post_has_no_edit_link_in_the_site_summary(): void {
		[ $site_id, $post_id ] = $this->create_site_with_change( 'Trashed' );
		switch_to_blog( $site_id );
		wp_trash_post( $post_id );
		restore_current_blog();
		$this->build( $site_id );

		$summary = Network_Digest::get_site_summary( $site_id );
		$entries = array_column( $summary['entries'], null, 'post_id' );

		$this->assertArrayHasKey( $post_id, $entries );
		$this->assertSame( '', $entries[ $post_id ]['edit_url'] );
	}

	public function test_build_uses_the_sites_period_and_the_site_widgets_cache(): void {
		[ $site_id ] = $this->create_site_with_change( 'Monthly' );

		switch_to_blog( $site_id );
		update_option( 'revisions_digest_period', Digest::PERIOD_MONTH );
		Network_Digest::build_site_cache();
		$pointer    = get_option( Network_Digest::CACHE_POINTER_OPTION );
		$widget_key = ( new Digest( \RevisionsDigest\get_configured_period() ) )->get_cache_key();
		restore_current_blog();

		$this->assertSame( $widget_key, $pointer['key'], 'The network view reads the same cache as the site widget.' );
		$this->assertSame( Digest::PERIOD_MONTH, Network_Digest::get_site_summary( $site_id )['period'] );
		$this->assertStringContainsString( 'This Month', Network_Digest::render_site( Network_Digest::get_site_summary( $site_id ) ) );
	}

	public function test_summary_goes_back_to_pending_when_the_cache_schema_changes(): void {
		[ $site_id ] = $this->create_site_with_change( 'Upgraded' );
		$this->build( $site_id );

		// A pointer recorded by an older plugin version, whose payload shape may differ.
		switch_to_blog( $site_id );
		$pointer           = get_option( Network_Digest::CACHE_POINTER_OPTION );
		$pointer['schema'] = Digest::CACHE_SCHEMA - 1;
		update_option( Network_Digest::CACHE_POINTER_OPTION, $pointer, false );
		restore_current_blog();

		$this->assertSame( Network_Digest::STATUS_PENDING, Network_Digest::get_site_summary( $site_id )['status'] );
	}

	public function test_summary_goes_back_to_pending_when_the_sites_period_changes(): void {
		[ $site_id ] = $this->create_site_with_change( 'Repointed' );
		$this->build( $site_id );

		switch_to_blog( $site_id );
		update_option( 'revisions_digest_period', Digest::PERIOD_DAY );
		restore_current_blog();

		$this->assertSame( Network_Digest::STATUS_PENDING, Network_Digest::get_site_summary( $site_id )['status'] );
	}

	public function test_summary_goes_back_to_pending_when_the_site_cache_is_flushed(): void {
		[ $site_id, $post_id ] = $this->create_site_with_change( 'Flushed' );
		$this->build( $site_id );

		switch_to_blog( $site_id );
		$this->edit( $post_id, 1 );
		restore_current_blog();

		$this->assertSame( Network_Digest::STATUS_PENDING, Network_Digest::get_site_summary( $site_id )['status'] );
	}

	public function test_post_types_registered_only_on_the_site_are_left_out(): void {
		[ $site_id, $page_id ] = $this->create_site_with_change( 'Library' );

		// The post type exists only while the site's own code runs.
		switch_to_blog( $site_id );
		register_post_type( 'rd_book', [ 'public' => true ] );
		update_option( 'revisions_digest_post_types', [ 'page', 'rd_book' ] );
		$book = self::post_factory(
			[
				'post_type'    => 'rd_book',
				'post_content' => 'Chapter one',
			]
		);
		$this->edit( $book->ID, 2 );
		Network_Digest::build_site_cache();
		$built = ( new Digest( \RevisionsDigest\get_configured_period() ) )->get_changes();
		unregister_post_type( 'rd_book' );
		restore_current_blog();

		$this->assertCount( 2, $built, 'The site itself sees both changes.' );

		// Any _doing_it_wrong() from map_meta_cap fails the test.
		$summary = Network_Digest::get_site_summary( $site_id );

		$this->assertSame( 1, $summary['total'] );
		$this->assertSame( $page_id, $summary['entries'][0]['post_id'] );
	}

	public function test_summary_is_limited_to_posts_the_viewer_can_edit(): void {
		[ $site_id ] = $this->create_site_with_change( 'Private' );
		$this->build( $site_id );
		$user_id = self::factory()->user->create();
		add_user_to_blog( $site_id, $user_id, 'subscriber' );
		wp_set_current_user( $user_id );

		$summary = Network_Digest::get_site_summary( $site_id );

		$this->assertSame( Network_Digest::STATUS_READY, $summary['status'] );
		$this->assertSame( 0, $summary['total'] );
		$this->assertSame( '', Network_Digest::render_site( $summary ) );
	}

	public function test_entries_per_site_is_filterable(): void {
		[ $site_id ] = $this->create_site_with_change( 'Busy' );
		switch_to_blog( $site_id );
		$second = self::post_factory( [ 'post_content' => 'Second original' ] );
		$this->edit( $second->ID, 1 );
		restore_current_blog();
		$this->build( $site_id );
		add_filter(
			'revisions_digest_network_entries_per_site',
			static function (): int {
				return 1;
			}
		);

		$summary = Network_Digest::get_site_summary( $site_id );
		$html    = Network_Digest::render_site( $summary );

		$this->assertSame( 2, $summary['total'] );
		$this->assertCount( 1, $summary['entries'] );
		$this->assertStringContainsString( 'View 1 more on the site dashboard', $html );
	}

	public function test_widget_renders_built_sites_and_placeholders_for_the_rest(): void {
		[ $warm ] = $this->create_site_with_change( 'Warm' );
		[ $cold ] = $this->create_site_with_change( 'Cold' );
		$this->build( $warm );
		$current = get_current_blog_id();

		ob_start();
		Network_Digest::render_widget();
		$html = (string) ob_get_clean();

		$this->assertSame( $current, get_current_blog_id() );
		$this->assertStringContainsString( 'Warm page', $html );
		$this->assertStringNotContainsString( 'Cold page', $html );
		$this->assertStringContainsString( 'is-pending" data-site-id="' . $cold . '"', $html );
		$this->assertStringContainsString( get_admin_url( $cold, 'index.php' ), $html, 'A pending site links to its dashboard.' );
	}

	public function test_ajax_response_reports_pending_then_ready(): void {
		[ $site_id ] = $this->create_site_with_change( 'Lazy' );

		$pending = Network_Digest::get_ajax_response( $site_id );
		$this->build( $site_id );
		$ready = Network_Digest::get_ajax_response( $site_id );

		$this->assertSame( Network_Digest::STATUS_PENDING, $pending['status'] );
		$this->assertSame( Network_Digest::STATUS_READY, $ready['status'] );
		$this->assertStringContainsString( 'Lazy page', $ready['html'] );
	}

	public function test_ajax_response_rejects_users_without_the_capability(): void {
		[ $site_id ] = $this->create_site_with_change( 'Forbidden' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$response = Network_Digest::get_ajax_response( $site_id );

		$this->assertWPError( $response );
		$this->assertSame( 'forbidden', $response->get_error_code() );
	}

	public function test_ajax_response_rejects_sites_outside_the_digest(): void {
		[ $site_id ] = $this->create_site_with_change( 'Stale' );
		$this->set_last_updated( $site_id, time() - 2 * MONTH_IN_SECONDS );

		$response = Network_Digest::get_ajax_response( $site_id );

		$this->assertWPError( $response );
		$this->assertSame( 'invalid_site', $response->get_error_code() );
	}

	public function test_ajax_response_accepts_a_site_shown_before_it_dropped_out(): void {
		[ $site_id ] = $this->create_site_with_change( 'Dropped' );

		ob_start();
		Network_Digest::render_widget();
		ob_end_clean();

		$this->set_last_updated( $site_id, time() - 2 * MONTH_IN_SECONDS );

		$this->assertIsArray( Network_Digest::get_ajax_response( $site_id ) );
	}

	public function test_cli_rows_list_built_sites_and_report_pending_ones(): void {
		[ $built, $post_id ] = $this->create_site_with_change( 'Listed' );
		[ $cold ]            = $this->create_site_with_change( 'Unlisted' );
		$this->build( $built );

		$result = Network_Digest::get_cli_rows();
		$rows   = array_values(
			array_filter(
				$result['rows'],
				static function ( array $row ) use ( $built ): bool {
					return $row['site_id'] === $built;
				}
			)
		);

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Listed', $rows[0]['site'] );
		$this->assertSame( $post_id, $rows[0]['post_id'] );
		$this->assertSame( Digest::PERIOD_WEEK, $rows[0]['period'] );
		$this->assertContains( $cold, $result['pending'] );
	}

	public function test_uninstall_removes_the_shown_sites_lists(): void {
		set_site_transient( Network_Digest::SHOWN_SITES_TRANSIENT . self::$super_admin, [ 1 ], MINUTE_IN_SECONDS );
		set_site_transient( 'unrelated_plugin_list', [ 2 ], MINUTE_IN_SECONDS );

		if ( function_exists( 'RevisionsDigest\\uninstall' ) ) {
			\RevisionsDigest\uninstall();
		} else {
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'revisions-digest/revisions-digest.php' );
			}
			require dirname( __DIR__ ) . '/uninstall.php';
		}

		$this->assertFalse( get_site_transient( Network_Digest::SHOWN_SITES_TRANSIENT . self::$super_admin ) );
		$this->assertSame( [ 2 ], get_site_transient( 'unrelated_plugin_list' ) );
	}
}
