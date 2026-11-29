<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;

/**
 * The digest queries have an explicit limit, and say so when it is reached.
 *
 * @group result-cap
 */
class Test_Result_Cap extends TestCase {

	public function set_up(): void {
		parent::set_up();
		// The widget and REST output only show what the viewer can edit.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		delete_option( 'revisions_digest_watch' );
		delete_option( 'revisions_digest_post_types' );
		Digest::flush_cache();
	}

	/**
	 * Create a long-published page with an edit at the given time.
	 *
	 * @param int                  $edited_timestamp When the latest revision was saved.
	 * @param array<string, mixed> $args             Optional. Extra post arguments.
	 * @return int The page ID.
	 */
	private function create_edited_page( int $edited_timestamp, array $args = [] ): int {
		global $wpdb;

		$page = self::post_factory( array_merge( [
			'post_content' => 'Original content',
			'post_date'    => date( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
		], $args ) );
		wp_save_post_revision( $page->ID );
		wp_update_post( [
			'ID'           => $page->ID,
			'post_content' => 'Updated content',
		] );
		wp_save_post_revision( $page->ID );

		$revisions = wp_get_post_revisions( $page->ID );
		$newest    = reset( $revisions );
		$this->assertInstanceOf( \WP_Post::class, $newest );

		foreach ( [ $page->ID, $newest->ID ] as $id ) {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_modified'     => date( 'Y-m-d H:i:s', $edited_timestamp ),
					'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $edited_timestamp ),
				],
				[ 'ID' => $id ]
			);
			clean_post_cache( $id );
		}

		return $page->ID;
	}

	/**
	 * Create edited pages, one hour apart.
	 *
	 * @param int $count How many pages to create.
	 * @return int[] Page IDs, most recently edited first.
	 */
	private function create_edited_pages( int $count ): array {
		$ids = [];
		for ( $i = $count; $i >= 1; $i-- ) {
			$ids[ $i ] = $this->create_edited_page( strtotime( "-{$i} hours" ) );
		}
		ksort( $ids );

		return array_values( $ids );
	}

	/**
	 * Limit each digest query to five posts for the current test.
	 */
	private function limit_to_five(): void {
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 5;
			}
		);
		Digest::flush_cache();
	}

	public function test_more_changes_than_posts_per_page_all_appear(): void {
		$this->assertLessThan( 12, (int) get_option( 'posts_per_page' ) );
		$expected = $this->create_edited_pages( 12 );

		$digest = new Digest();

		$this->assertSame( $expected, wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_edit_is_not_hidden_behind_newly_published_pages(): void {
		// Ten pages published an hour ago, none with revisions.
		for ( $i = 0; $i < 10; $i++ ) {
			self::post_factory( [
				'post_date' => date( 'Y-m-d H:i:s', strtotime( '-1 hour' ) ),
			] );
		}
		$edited = $this->create_edited_page( strtotime( '-2 hours' ) );

		$digest  = new Digest();
		$changes = $digest->get_changes();

		$this->assertCount( 11, $changes );
		$this->assertSame( $edited, $changes[10]['post_id'] );
		$this->assertSame( 'modified', $changes[10]['type'] );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_added_query_limit_keeps_newest_post_ids_when_dates_tie(): void {
		$published = date( 'Y-m-d H:i:s', strtotime( '-1 hour' ) );
		$ids       = [];
		for ( $i = 0; $i < 12; $i++ ) {
			$ids[] = self::post_factory( [ 'post_date' => $published ] )->ID;
		}
		$this->limit_to_five();

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( array_slice( array_reverse( $ids ), 0, 5 ), wp_list_pluck( $changes, 'post_id' ) );
		$this->assertSame( [ 'added' ], array_values( array_unique( wp_list_pluck( $changes, 'type' ) ) ) );
	}

	public function test_filtered_limit_keeps_newest_and_counts_the_rest(): void {
		$expected = $this->create_edited_pages( 12 );
		$this->limit_to_five();

		$digest = new Digest();

		$this->assertSame( array_slice( $expected, 0, 5 ), wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 7, $digest->get_omitted_count() );
	}

	public function test_omitted_count_is_available_without_calling_get_changes(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		$this->assertSame( 2, ( new Digest() )->get_omitted_count() );
	}

	public function test_omitted_count_is_cached_with_the_changes(): void {
		$this->create_edited_pages( 12 );
		$this->limit_to_five();

		( new Digest() )->get_changes();

		// A query now would prove the count was recomputed rather than cached.
		add_filter(
			'posts_pre_query',
			function () {
				$this->fail( 'The digest was not served from the cache.' );
			}
		);

		$this->assertSame( 7, ( new Digest() )->get_omitted_count() );
	}

	public function test_digest_cached_before_upgrade_has_no_omitted_count(): void {
		$digest = new Digest();

		// Before 1.1.0 only the changes were cached.
		set_transient( $digest->get_cache_key(), [], HOUR_IN_SECONDS );

		$this->assertSame( [], $digest->get_changes() );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_limit_is_part_of_the_cache_key(): void {
		$default = ( new Digest() )->get_cache_key();
		$this->limit_to_five();

		$this->assertNotSame( $default, ( new Digest() )->get_cache_key() );
	}

	public function test_limit_below_one_is_raised_to_one(): void {
		$expected = $this->create_edited_pages( 3 );
		add_filter( 'revisions_digest_max_posts', '__return_zero' );
		Digest::flush_cache();

		$digest = new Digest();

		$this->assertSame( [ $expected[0] ], wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 2, $digest->get_omitted_count() );
	}

	/**
	 * A page published in the period is also modified in it, so it matches
	 * both the edited and the added query. It is counted once.
	 */
	public function test_new_posts_matching_two_queries_are_counted_once(): void {
		for ( $i = 1; $i <= 8; $i++ ) {
			$date = date( 'Y-m-d H:i:s', strtotime( "-{$i} hours" ) );
			self::post_factory(
				[
					'post_date'     => $date,
					'post_modified' => $date,
				]
			);
		}
		$this->limit_to_five();

		$digest = new Digest();

		$this->assertCount( 5, $digest->get_changes() );
		$this->assertSame( 3, $digest->get_omitted_count() );
	}

	public function test_omitted_count_mixes_edited_new_and_removed_posts(): void {
		$this->create_edited_pages( 6 );
		for ( $i = 1; $i <= 6; $i++ ) {
			$date = date( 'Y-m-d H:i:s', strtotime( "-{$i} minutes" ) );
			self::post_factory(
				[
					'post_date'     => $date,
					'post_modified' => $date,
				]
			);
		}
		$trashed = [];
		for ( $i = 1; $i <= 7; $i++ ) {
			$trashed[] = self::post_factory( [ 'post_date' => date( 'Y-m-d H:i:s', strtotime( '-2 months' ) ) ] )->ID;
		}
		array_map( 'wp_trash_post', $trashed );
		$this->limit_to_five();

		$digest  = new Digest();
		$changes = $digest->get_changes();

		// 12 published pages match, 5 of them are returned. 7 trashed match, 5 returned.
		$this->assertSame( 7 + 2, $digest->get_omitted_count() );
		$this->assertCount( 10, $changes );
	}

	public function test_limit_of_minus_one_uses_the_ceiling(): void {
		$expected = $this->create_edited_pages( 5 );
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return -1;
			}
		);
		add_filter(
			'revisions_digest_max_posts_ceiling',
			static function (): int {
				return 3;
			}
		);
		Digest::flush_cache();

		$digest = new Digest();

		$this->assertSame( array_slice( $expected, 0, 3 ), wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 2, $digest->get_omitted_count() );
	}

	public function test_limit_is_capped_at_the_ceiling(): void {
		$this->assertSame( 500, Digest::get_max_posts_ceiling() );

		$expected = $this->create_edited_pages( 5 );
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 1000;
			}
		);
		add_filter(
			'revisions_digest_max_posts_ceiling',
			static function (): int {
				return 4;
			}
		);
		Digest::flush_cache();

		$digest = new Digest();

		$this->assertSame( array_slice( $expected, 0, 4 ), wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 1, $digest->get_omitted_count() );
	}

	public function test_notice_text(): void {
		$this->assertSame( '', \RevisionsDigest\get_omitted_changes_notice( 0 ) );
		$this->assertSame( 'Up to 1 more change is not shown.', \RevisionsDigest\get_omitted_changes_notice( 1 ) );
		$this->assertSame( 'Up to 1,234 more changes are not shown.', \RevisionsDigest\get_omitted_changes_notice( 1234 ) );
	}

	public function test_widget_says_when_changes_are_omitted(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$output = (string) ob_get_clean();

		$this->assertSame( 5, substr_count( $output, 'class="activity-block"' ) );
		$this->assertStringContainsString( 'Up to 2 more changes are not shown.', $output );
	}

	public function test_widget_has_no_notice_when_nothing_is_omitted(): void {
		$this->create_edited_pages( 3 );

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$output = (string) ob_get_clean();

		$this->assertSame( 3, substr_count( $output, 'class="activity-block"' ) );
		$this->assertStringNotContainsString( 'revisions-digest-omitted', $output );
	}

	public function test_email_says_when_changes_are_omitted(): void {
		$this->assertStringContainsString(
			'Up to 2 more changes are not shown.',
			\RevisionsDigest\get_email_content( [], '', 2 )
		);
		$this->assertStringNotContainsString( 'not shown', \RevisionsDigest\get_email_content( [] ) );
	}

	/**
	 * @dataProvider data_use_cache
	 *
	 * @param bool $use_cache Whether the digest cache is used.
	 */
	public function test_changes_since_report_the_omitted_count( bool $use_cache ): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		$omitted = 0;
		$changes = \RevisionsDigest\get_digest_changes_since( strtotime( '-1 week' ), $use_cache, $omitted );

		$this->assertCount( 5, $changes );
		$this->assertSame( 2, $omitted );
	}

	/**
	 * @return array<string, array{0: bool}>
	 */
	public function data_use_cache(): array {
		return [
			'cached'   => [ true ],
			'uncached' => [ false ],
		];
	}

	public function test_subscription_changes_report_the_omitted_count(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		$omitted      = 0;
		$subscription = [ 'user_id' => get_current_user_id() ];
		$changes      = \RevisionsDigest\get_subscription_changes( $subscription, strtotime( '-1 week' ), false, $omitted );

		$this->assertCount( 5, $changes );
		$this->assertSame( 2, $omitted );
	}

	public function test_scheduled_email_says_when_changes_are_omitted(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		$id = \RevisionsDigest\add_email_subscription( [ 'email' => wp_get_current_user()->user_email ] );
		$this->assertIsString( $id );

		reset_phpmailer_instance();
		$this->assertTrue( \RevisionsDigest\send_digest_email( $id ) );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertStringContainsString( 'Up to 2 more changes are not shown.', $mailer->get_sent()->body );
	}

	public function test_rest_response_includes_omitted_count(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 5, $data['changes'] );
		$this->assertSame( 2, $data['omitted'] );
	}

	public function test_rest_schema_describes_total_and_omitted(): void {
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertIsArray( $data );

		$properties = $data['schema']['properties'];

		$this->assertSame( 'integer', $properties['total']['type'] );
		$this->assertSame( 'integer', $properties['omitted']['type'] );
		$this->assertSame( 0, $properties['omitted']['minimum'] );
	}

	/**
	 * Limit the dashboard widget to three entries for the current test.
	 */
	private function limit_widget_to_three(): void {
		add_filter(
			'revisions_digest_widget_limit',
			static function (): int {
				return 3;
			}
		);
	}

	/**
	 * Render the dashboard widget.
	 *
	 * @return string The widget HTML.
	 */
	private function render_widget(): string {
		ob_start();
		\RevisionsDigest\widget( null, [] );

		return (string) ob_get_clean();
	}

	public function test_widget_limit_defaults_to_twenty_and_is_at_least_one(): void {
		$this->assertSame( 20, \RevisionsDigest\get_widget_limit() );

		add_filter( 'revisions_digest_widget_limit', '__return_zero' );

		$this->assertSame( 1, \RevisionsDigest\get_widget_limit() );
	}

	public function test_widget_limit_is_at_most_one_hundred(): void {
		$limit = 500;
		add_filter(
			'revisions_digest_widget_limit',
			static function () use ( &$limit ): int {
				return $limit;
			}
		);

		$this->assertSame( 100, \RevisionsDigest\get_widget_limit() );

		$limit = -1;

		$this->assertSame( 100, \RevisionsDigest\get_widget_limit() );
	}

	public function test_widget_shows_newest_entries_up_to_its_limit(): void {
		$ids = $this->create_edited_pages( 7 );
		$this->limit_widget_to_three();

		$output = $this->render_widget();

		$this->assertSame( 3, substr_count( $output, 'class="activity-block"' ) );
		foreach ( $ids as $index => $id ) {
			$link = 'href="' . esc_url( get_permalink( $id ) ) . '"';
			if ( $index < 3 ) {
				$this->assertStringContainsString( $link, $output );
			} else {
				$this->assertStringNotContainsString( $link, $output );
			}
		}
		$this->assertStringContainsString( 'Up to 4 more changes are not shown.', $output );
	}

	public function test_widget_note_adds_entries_past_its_limit_to_the_omitted_count(): void {
		$this->create_edited_pages( 12 );
		$this->limit_to_five();
		$this->limit_widget_to_three();

		// Two of the five digest entries are past the widget limit, seven more never made the digest.
		$this->assertStringContainsString( 'Up to 9 more changes are not shown.', $this->render_widget() );
	}

	public function test_widget_limit_does_not_shorten_the_email_digest(): void {
		$this->create_edited_pages( 7 );
		$this->limit_widget_to_three();

		$omitted = 0;

		$this->assertCount( 7, \RevisionsDigest\get_digest_changes_since( strtotime( '-1 week' ), true, $omitted ) );
		$this->assertSame( 0, $omitted );
	}

	public function test_rest_response_includes_total_for_the_widget_note(): void {
		$this->create_edited_pages( 7 );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_param( 'per_page', 3 );
		$data = rest_do_request( $request )->get_data();

		$this->assertCount( 3, $data['changes'] );
		$this->assertSame( 7, $data['total'] );
		$this->assertSame( 0, $data['omitted'] );
	}

	public function test_widget_script_is_given_the_widget_limit(): void {
		$this->limit_widget_to_three();

		\RevisionsDigest\enqueue_dashboard_assets( 'index.php' );
		$data = (string) wp_scripts()->get_data( 'revisions-digest-widget', 'data' );

		$this->assertStringContainsString( '"widgetLimit":"3"', $data );
	}

	/**
	 * Watch the given posts and terms for the current test.
	 *
	 * @param int[] $post_ids Watched post IDs.
	 * @param int[] $term_ids Watched term IDs.
	 */
	private function watch( array $post_ids, array $term_ids ): void {
		update_option(
			'revisions_digest_watch',
			[
				'post_ids' => $post_ids,
				'term_ids' => $term_ids,
			]
		);
		Digest::flush_cache();
	}

	public function test_watched_posts_past_the_limit_still_appear(): void {
		$ids = $this->create_edited_pages( 7 );
		$this->limit_to_five();
		$this->watch( [ $ids[5], $ids[6] ], [] );

		$digest = new Digest();

		$this->assertSame( [ $ids[5], $ids[6] ], wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_omitted_count_only_covers_watched_terms(): void {
		$ids      = $this->create_edited_pages( 7 );
		$category = self::factory()->category->create();
		foreach ( [ $ids[1], $ids[3], $ids[6] ] as $id ) {
			wp_set_object_terms( $id, [ $category ], 'category' );
		}
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 2;
			}
		);
		$this->watch( [], [ $category ] );

		$digest = new Digest();

		$this->assertSame( [ $ids[1], $ids[3] ], wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 1, $digest->get_omitted_count() );
	}

	public function test_watched_posts_and_terms_are_combined(): void {
		$ids      = $this->create_edited_pages( 7 );
		$category = self::factory()->category->create();
		wp_set_object_terms( $ids[4], [ $category ], 'category' );
		wp_set_object_terms( $ids[6], [ $category ], 'category' );
		$this->limit_to_five();
		$this->watch( [ $ids[5] ], [ $category ] );

		$digest = new Digest();

		$this->assertSame( [ $ids[4], $ids[5], $ids[6] ], wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_watching_only_a_missing_term_matches_nothing(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();
		$this->watch( [], [ 999999 ] );

		$digest = new Digest();

		$this->assertSame( [], $digest->get_changes() );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	/**
	 * Create edited posts, one hour apart, owned by an author or by someone else.
	 *
	 * Posts are used because an author cannot edit pages at all.
	 *
	 * @param int    $author_id The author who owns the posts marked 'own'.
	 * @param string ...$owners 'own' or 'other' for each post, most recently edited first.
	 * @return int[] Post IDs, most recently edited first.
	 */
	private function create_edited_posts_for_author( int $author_id, string ...$owners ): array {
		update_option( 'revisions_digest_post_types', [ 'post' ] );
		$other_id = self::factory()->user->create( [ 'role' => 'editor' ] );

		$ids = [];
		foreach ( $owners as $index => $owner ) {
			$hours         = $index + 1;
			$ids[ $index ] = $this->create_edited_page(
				strtotime( "-{$hours} hours" ),
				[
					'post_type'   => 'post',
					'post_author' => 'own' === $owner ? $author_id : $other_id,
				]
			);
		}
		Digest::flush_cache();

		return $ids;
	}

	public function test_author_note_counts_only_entries_the_author_can_edit(): void {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$ids       = $this->create_edited_posts_for_author( $author_id, 'other', 'own', 'other', 'own', 'own', 'own', 'own' );
		$this->limit_widget_to_three();
		wp_set_current_user( $author_id );

		$output = $this->render_widget();

		// The author's three newest posts are shown.
		$this->assertSame( 3, substr_count( $output, 'class="activity-block"' ) );
		foreach ( [ 1, 3, 4 ] as $index ) {
			$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $ids[ $index ] ) ) . '"', $output );
		}
		// Posts the author cannot edit are neither shown nor counted.
		foreach ( [ 0, 2 ] as $index ) {
			$this->assertStringNotContainsString( 'href="' . esc_url( get_permalink( $ids[ $index ] ) ) . '"', $output );
		}
		// Two more of the author's own posts are past the widget limit.
		$this->assertStringContainsString( 'Up to 2 more changes are not shown.', $output );
	}

	public function test_author_sees_no_note_when_only_other_peoples_entries_are_hidden(): void {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->create_edited_posts_for_author( $author_id, 'other', 'own', 'other', 'other', 'own', 'other' );
		$this->limit_widget_to_three();
		wp_set_current_user( $author_id );

		$output = $this->render_widget();

		$this->assertSame( 2, substr_count( $output, 'class="activity-block"' ) );
		$this->assertStringNotContainsString( 'revisions-digest-omitted', $output );
	}

	public function test_author_note_keeps_site_wide_omissions_as_an_upper_bound(): void {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		// Twelve changes site-wide. The digest keeps the newest five, four of them the author's.
		$this->create_edited_posts_for_author(
			$author_id,
			'own',
			'other',
			'own',
			'own',
			'own',
			'other',
			'other',
			'own',
			'other',
			'other',
			'other',
			'other'
		);
		$this->limit_to_five();
		$this->limit_widget_to_three();
		wp_set_current_user( $author_id );

		$output = $this->render_widget();

		$this->assertSame( 3, substr_count( $output, 'class="activity-block"' ) );
		// One of the author's own entries past the widget limit, plus the seven
		// the digest left out. Only one of those seven is the author's, so the
		// note must read as an upper bound, not as a count of what exists.
		$this->assertStringContainsString( 'Up to 8 more changes are not shown.', $output );
		$this->assertSame( 1, preg_match_all( '/class="revisions-digest-omitted">([^<]*)</', $output, $matches ) );
		$this->assertStringStartsWith( 'Up to ', $matches[1][0] );
	}

	public function test_rest_total_for_an_author_counts_only_their_entries(): void {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->create_edited_posts_for_author( $author_id, 'other', 'own', 'other', 'own', 'own', 'own', 'own' );
		wp_set_current_user( $author_id );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_param( 'per_page', 3 );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 3, $data['changes'] );
		$this->assertSame( 5, $data['total'] );
		$this->assertSame( 0, $data['omitted'] );
	}
}
