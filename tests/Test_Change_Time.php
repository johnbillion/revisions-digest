<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

use function RevisionsDigest\get_change_modified_gmt;
use function RevisionsDigest\get_change_time_ago;
use function RevisionsDigest\render_widget_content;

/**
 * "Time ago" display for digest entries.
 *
 * @group change-time
 */
class Test_Change_Time extends TestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Find the change entry for a post.
	 *
	 * @param array<mixed> $changes Changes to search.
	 * @param int          $post_id Post ID to look for.
	 * @return array<mixed>|null The entry, or null when missing.
	 */
	private function entry_for( array $changes, int $post_id ): ?array {
		foreach ( $changes as $change ) {
			if ( is_array( $change ) && (int) ( $change['post_id'] ?? 0 ) === $post_id ) {
				return $change;
			}
		}
		return null;
	}

	/**
	 * Create a page whose latest revision was saved at the given time.
	 *
	 * @param int $modified Timestamp of the latest change.
	 * @return int Page ID.
	 */
	private function create_changed_page( int $modified ): int {
		global $wpdb;

		$page = self::post_factory(
			[
				'post_content' => 'Original',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);

		wp_save_post_revision( $page->ID );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Updated',
			]
		);

		$date = gmdate( 'Y-m-d H:i:s', $modified );
		$ids  = array_merge( [ $page->ID ], array_keys( wp_get_post_revisions( $page->ID, [ 'numberposts' => 1 ] ) ) );

		foreach ( $ids as $id ) {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_modified'     => $date,
					'post_modified_gmt' => $date,
				],
				[ 'ID' => $id ]
			);
			clean_post_cache( $id );
		}

		return $page->ID;
	}

	/**
	 * Create a page written a month ago that was scheduled and has gone live.
	 *
	 * @param string $published GMT date the page went live, in MySQL format.
	 * @return int Page ID.
	 */
	private function create_scheduled_page( string $published ): int {
		global $wpdb;

		$page = self::post_factory(
			[
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
			]
		);

		$written = gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_date'         => $published,
				'post_date_gmt'     => $published,
				'post_modified'     => $written,
				'post_modified_gmt' => $written,
			],
			[ 'ID' => $page->ID ]
		);
		clean_post_cache( $page->ID );
		wp_publish_post( $page->ID );
		Digest::flush_cache();

		return $page->ID;
	}

	public function test_time_ago_describes_latest_revision(): void {
		$this->create_changed_page( strtotime( '-3 days' ) );

		$changes = ( new Digest() )->get_changes();

		$this->assertCount( 1, $changes );
		$this->assertSame( '3 days ago', get_change_time_ago( $changes[0] ) );
	}

	public function test_time_ago_is_empty_without_a_post(): void {
		$this->assertSame( '', get_change_time_ago( [ 'latest' => null ] ) );
		$this->assertSame( '', get_change_time_ago( [] ) );
	}

	public function test_time_ago_is_empty_for_a_zero_date(): void {
		$post                    = self::post_factory();
		$post->post_modified_gmt = '0000-00-00 00:00:00';

		$this->assertSame( '', get_change_modified_gmt( [ 'latest' => $post ] ) );
		$this->assertSame( '', get_change_time_ago( [ 'latest' => $post ] ) );
	}

	public function test_future_date_reads_as_just_now(): void {
		$post                    = self::post_factory();
		$post->post_modified_gmt = gmdate( 'Y-m-d H:i:s', strtotime( '+2 hours' ) );

		$this->assertSame( '1 second ago', get_change_time_ago( [ 'latest' => $post ] ) );
	}

	public function test_added_entry_uses_publish_date(): void {
		$two_days_ago = gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) );
		$page         = self::post_factory(
			[
				'post_date'     => $two_days_ago,
				'post_modified' => $two_days_ago,
			]
		);

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page->ID );

		$this->assertNotNull( $entry );
		$this->assertSame( 'added', $entry['type'] );
		$this->assertSame( $two_days_ago, get_change_modified_gmt( $entry ) );
		$this->assertSame( '2 days ago', get_change_time_ago( $entry ) );
	}

	/**
	 * Publishing a scheduled post does not touch its modified date, so the
	 * time must come from the publish date.
	 */
	public function test_added_entry_uses_publish_date_for_a_scheduled_post(): void {
		$published = gmdate( 'Y-m-d H:i:s', strtotime( '-1 hour' ) );
		$page_id   = $this->create_scheduled_page( $published );

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'added', $entry['type'] );
		$this->assertSame( $published, get_change_modified_gmt( $entry ) );
		$this->assertSame( '1 hour ago', get_change_time_ago( $entry ) );
	}

	public function test_removed_entry_uses_trash_date(): void {
		$three_weeks_ago = gmdate( 'Y-m-d H:i:s', strtotime( '-3 weeks' ) );
		$page            = self::post_factory(
			[
				'post_date'     => $three_weeks_ago,
				'post_modified' => $three_weeks_ago,
			]
		);
		wp_trash_post( $page->ID );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page->ID );

		$this->assertNotNull( $entry );
		$this->assertSame( 'removed', $entry['type'] );

		$trashed = get_post( $page->ID );
		$this->assertInstanceOf( \WP_Post::class, $trashed );
		$this->assertSame( $trashed->post_modified_gmt, get_change_modified_gmt( $entry ) );
		$this->assertMatchesRegularExpression( '/^\d+ (second|seconds|min|mins) ago$/', get_change_time_ago( $entry ) );
	}

	/**
	 * The relative string must be computed when read, never stored in the cached digest.
	 */
	public function test_relative_time_is_not_cached(): void {
		$page_id = $this->create_changed_page( strtotime( '-3 hours' ) );

		$digest = new Digest();
		$digest->get_changes();

		$cached = get_transient( $digest->get_cache_key() );
		$this->assertIsArray( $cached );

		$entry = $this->entry_for( $cached, $page_id );
		$this->assertNotNull( $entry );
		$this->assertArrayNotHasKey( 'time_ago', $entry );
		$this->assertSame( '3 hours ago', get_change_time_ago( $entry ) );

		// The same cached entry read later reports a later relative time.
		$latest = $entry['latest'];
		$this->assertInstanceOf( \WP_Post::class, $latest );
		$latest->post_modified_gmt = gmdate( 'Y-m-d H:i:s', strtotime( '-5 hours' ) );
		$this->assertSame( '5 hours ago', get_change_time_ago( $entry ) );
	}

	public function test_widget_summary_includes_time_ago(): void {
		$modified = strtotime( '-2 hours' );
		$this->create_changed_page( $modified );

		ob_start();
		render_widget_content( ( new Digest() )->get_changes() );
		$output = (string) ob_get_clean();

		$expected = sprintf(
			'<time class="revisions-digest-time" datetime="%s">2 hours ago</time></summary>',
			gmdate( 'Y-m-d\TH:i:s+00:00', $modified )
		);

		$this->assertStringContainsString( $expected, $output );
	}

	public function test_widget_omits_time_without_a_date(): void {
		$page = self::post_factory();

		ob_start();
		render_widget_content(
			[
				[
					'post_id'  => $page->ID,
					'type'     => 'modified',
					'latest'   => null,
					'rendered' => '',
					'authors'  => [],
				],
			]
		);
		$output = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'revisions-digest-time', $output );
	}

	public function test_rest_response_includes_modified_date_and_time_ago(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$modified = strtotime( '-3 days' );
		$this->create_changed_page( $modified );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();

		$this->assertSame( '3 days ago', $data['changes'][0]['time_ago'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s', $modified ), $data['changes'][0]['modified_gmt'] );
	}

	/**
	 * A post deleted while its cached entry is still served has no permalink.
	 */
	public function test_rest_response_has_null_urls_for_a_deleted_post(): void {
		global $wp_rest_server, $wpdb;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$page_id = $this->create_changed_page( strtotime( '-3 hours' ) );
		( new Digest() )->get_changes();

		// Remove the row directly, so the cached digest is not flushed.
		$wpdb->delete( $wpdb->posts, [ 'ID' => $page_id ] );
		clean_post_cache( $page_id );

		// The access filter drops entries for missing posts, so let this one through.
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $page_id ): array {
				return 'edit_post' === $cap && ( $args[0] ?? 0 ) === $page_id ? [] : $caps;
			},
			10,
			4
		);

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertIsArray( $data );

		$change = $this->entry_for( $data['changes'], $page_id );

		$this->assertNotNull( $change );
		$this->assertNull( $change['post_url'] );
		$this->assertNull( $change['edit_url'] );
	}

	public function test_rest_schema_allows_null_urls(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertIsArray( $data );

		$properties = $data['schema']['properties']['changes']['items']['properties'];

		$this->assertSame( [ 'string', 'null' ], $properties['post_url']['type'] );
		$this->assertSame( [ 'string', 'null' ], $properties['edit_url']['type'] );
	}

	/**
	 * The date group and the description must agree with the time shown.
	 */
	public function test_scheduled_post_is_grouped_and_described_by_its_publish_date(): void {
		$published = gmdate( 'Y-m-d H:i:s', strtotime( '-1 hour' ) );
		$page_id   = $this->create_scheduled_page( $published );

		$by_date = ( new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_DATE ) )->get_changes();
		$this->assertSame( [ substr( $published, 0, 10 ) ], array_keys( $by_date ) );

		$grouped = ( new Digest() )->get_grouped_changes();
		$first   = reset( $grouped );
		$this->assertIsArray( $first );
		$this->assertSame( $page_id, $first['changes'][0]['post_id'] );
		$this->assertStringEndsWith( ' today', $first['description'] );
	}

	public function test_widget_title_is_plain_text_without_a_url(): void {
		ob_start();
		render_widget_content(
			[
				[
					'post_id'  => 999999,
					'type'     => 'modified',
					'latest'   => null,
					'rendered' => '',
					'authors'  => [],
				],
			]
		);
		$output = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'href=""', $output );
		$this->assertStringNotContainsString( 'revisions-digest-edit-link', $output );
		$this->assertStringContainsString( '<h3>', $output );
	}

	public function test_widget_script_has_translations_registered(): void {
		\RevisionsDigest\enqueue_dashboard_assets( 'index.php' );

		$script = wp_scripts()->registered['revisions-digest-widget'];

		$this->assertContains( 'wp-i18n', $script->deps );
		$this->assertSame( 'revisions-digest', $script->textdomain );
	}

	public function test_rest_group_is_a_string_for_numeric_keys(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$this->create_changed_page( strtotime( '-3 hours' ) );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_param( 'group_by', Digest::GROUP_BY_USER );
		$data = $wp_rest_server->dispatch( $request )->get_data();
		$this->assertIsArray( $data );

		$this->assertNotEmpty( $data['changes'] );
		$this->assertIsString( $data['changes'][0]['group'] );
	}

	/**
	 * The schema and the validated request args must list the same values.
	 */
	public function test_rest_schema_enums_match_the_request_args(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertIsArray( $data );

		$args       = $data['endpoints'][0]['args'];
		$properties = $data['schema']['properties'];

		$this->assertSame( Digest::PERIODS, $properties['period']['enum'] );
		$this->assertSame( $args['period']['enum'], $properties['period']['enum'] );
		$this->assertSame( Digest::GROUPINGS, $properties['group_by']['enum'] );
		$this->assertSame( $args['group_by']['enum'], $properties['group_by']['enum'] );
	}

	public function test_rest_schema_describes_time_fields(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertIsArray( $data );

		$properties = $data['schema']['properties']['changes']['items']['properties'];

		$this->assertSame( 'string', $properties['time_ago']['type'] );
		$this->assertSame( [ 'string', 'null' ], $properties['modified_gmt']['type'] );
		$this->assertSame( 'date-time', $properties['modified_gmt']['format'] );
	}
}
