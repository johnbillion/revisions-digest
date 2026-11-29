<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;

/**
 * Ordering of digest entries.
 *
 * @group ordering
 */
class Test_Ordering extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
	}

	/**
	 * Create a page with a revision, with both dated at the given time.
	 *
	 * @param string $title    Page title.
	 * @param int    $modified Timestamp of the latest change.
	 * @return int Page ID.
	 */
	private function create_changed_page( string $title, int $modified ): int {
		global $wpdb;

		$page = self::post_factory(
			[
				'post_title'   => $title,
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

	public function test_changes_are_ordered_most_recently_modified_first(): void {
		$older  = $this->create_changed_page( 'Older change', strtotime( '-5 days' ) );
		$newest = $this->create_changed_page( 'Newest change', strtotime( '-1 day' ) );
		$middle = $this->create_changed_page( 'Middle change', strtotime( '-3 days' ) );

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( [ $newest, $middle, $older ], wp_list_pluck( $changes, 'post_id' ) );
	}

	public function test_added_content_is_ordered_alongside_modified_content(): void {
		$modified = $this->create_changed_page( 'Changed page', strtotime( '-4 days' ) );
		$added    = self::post_factory(
			[
				'post_title' => 'Brand new page',
				'post_date'  => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
			]
		);

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( [ $added->ID, $modified ], wp_list_pluck( $changes, 'post_id' ) );
	}

	/**
	 * An added entry sorts by when it was published, the time it shows, even
	 * when its modified date is older, as with a scheduled post.
	 */
	public function test_added_content_is_ordered_by_publication_date(): void {
		global $wpdb;

		$modified = $this->create_changed_page( 'Changed page', strtotime( '-2 days' ) );
		$added    = $this->create_added_page( strtotime( '-1 hour' ) );

		// Written days before it went live.
		$wpdb->update(
			$wpdb->posts,
			[
				'post_modified'     => date( 'Y-m-d H:i:s', strtotime( '-5 days' ) ),
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '-5 days' ) ),
			],
			[ 'ID' => $added ]
		);
		clean_post_cache( $added );
		Digest::flush_cache();

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( [ $added, $modified ], wp_list_pluck( $changes, 'post_id' ) );
	}

	/**
	 * Create a page published at one time and edited (with revisions) at another.
	 *
	 * @param int $published_timestamp When the page was published.
	 * @param int $edited_timestamp    When the latest revision was saved.
	 * @return int The page ID.
	 */
	private function create_edited_page( int $published_timestamp, int $edited_timestamp ): int {
		global $wpdb;

		$page = self::post_factory( [
			'post_content' => 'Original content',
			'post_date'    => date( 'Y-m-d H:i:s', $published_timestamp ),
		] );
		wp_save_post_revision( $page->ID );
		wp_update_post( [
			'ID'           => $page->ID,
			'post_content' => 'Updated content',
		] );
		wp_save_post_revision( $page->ID );

		$revisions = wp_get_post_revisions( $page->ID );
		$newest    = reset( $revisions );
		$this->assertInstanceOf( \WP_Post::class, $newest );

		// Backdate the edit on both the page and its newest revision.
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
	 * Create a page published at the given time, with no revisions.
	 *
	 * @param int $published_timestamp When the page was published.
	 * @return int The page ID.
	 */
	private function create_added_page( int $published_timestamp ): int {
		return self::post_factory( [
			'post_date' => date( 'Y-m-d H:i:s', $published_timestamp ),
		] )->ID;
	}

	/**
	 * Create a long-published page that was trashed at the given time.
	 *
	 * @param int $trashed_timestamp When the page was trashed.
	 * @return int The page ID.
	 */
	private function create_trashed_page( int $trashed_timestamp ): int {
		global $wpdb;

		$page = self::post_factory( [
			'post_date' => date( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
		] );
		wp_trash_post( $page->ID );

		// wp_trash_post() stamps the modified date with the current time.
		$wpdb->update(
			$wpdb->posts,
			[
				'post_modified'     => date( 'Y-m-d H:i:s', $trashed_timestamp ),
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $trashed_timestamp ),
			],
			[ 'ID' => $page->ID ]
		);
		clean_post_cache( $page->ID );

		return $page->ID;
	}

	/**
	 * Create one entry of each type at staggered times.
	 *
	 * @return int[] Post IDs in the expected digest order, most recent change first.
	 */
	private function create_mixed_changes(): array {
		// Created oldest change first, so neither creation order nor post ID
		// order matches the expected result.
		$edited_early = $this->create_edited_page( strtotime( '-1 month' ), strtotime( '-4 days' ) );
		$added        = $this->create_added_page( strtotime( '-2 days' ) );
		$removed      = $this->create_trashed_page( strtotime( '-3 hours' ) );
		$edited_late  = $this->create_edited_page( strtotime( '-2 months' ), strtotime( '-1 hour' ) );

		return [ $edited_late, $removed, $added, $edited_early ];
	}

	public function test_mixed_change_types_are_ordered_by_most_recent_change(): void {
		$expected = $this->create_mixed_changes();

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( $expected, wp_list_pluck( $changes, 'post_id' ) );
		$this->assertSame(
			[ 'modified', 'removed', 'added', 'modified' ],
			wp_list_pluck( $changes, 'type' )
		);
	}

	public function test_old_page_edited_recently_precedes_newer_page_edited_earlier(): void {
		$old_page = $this->create_edited_page( strtotime( '-2 years' ), strtotime( '-1 hour' ) );
		$new_page = $this->create_edited_page( strtotime( '-2 weeks' ), strtotime( '-3 days' ) );

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( [ $old_page, $new_page ], wp_list_pluck( $changes, 'post_id' ) );
	}

	public function test_ties_are_broken_by_newest_post_id_first(): void {
		$timestamp = strtotime( '-2 days' );
		$first     = $this->create_added_page( $timestamp );
		$second    = $this->create_added_page( $timestamp );
		$edited    = $this->create_edited_page( strtotime( '-1 month' ), $timestamp );
		$removed   = $this->create_trashed_page( $timestamp );

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( [ $removed, $edited, $second, $first ], wp_list_pluck( $changes, 'post_id' ) );
	}

	public function test_recent_edit_is_not_crowded_out_by_newer_posts(): void {
		// More newly published pages than a single query page returns.
		$per_page = (int) get_option( 'posts_per_page' );
		for ( $i = 0; $i < $per_page; $i++ ) {
			$this->create_added_page( strtotime( '-3 days' ) );
		}
		$old_page = $this->create_edited_page( strtotime( '-2 years' ), strtotime( '-1 hour' ) );

		$changes = ( new Digest() )->get_changes();

		$this->assertNotEmpty( $changes );
		$this->assertSame( $old_page, $changes[0]['post_id'] );
		$this->assertSame( 'modified', $changes[0]['type'] );
	}

	public function test_query_limit_keeps_newest_post_ids_when_modified_dates_tie(): void {
		// More pages changed in the same second than a digest query returns.
		$per_page = 10;
		add_filter(
			'revisions_digest_max_posts',
			static function () use ( $per_page ): int {
				return $per_page;
			}
		);
		Digest::flush_cache();

		$timestamp = strtotime( '-1 hour' );
		$ids       = [];
		for ( $i = 0; $i < $per_page + 3; $i++ ) {
			$ids[] = $this->create_edited_page( strtotime( '-1 month' ), $timestamp );
		}

		$changes = ( new Digest() )->get_changes();

		$this->assertSame(
			array_slice( array_reverse( $ids ), 0, $per_page ),
			wp_list_pluck( $changes, 'post_id' )
		);
	}

	public function test_grouped_by_date_lists_most_recent_group_first(): void {
		$this->create_mixed_changes();

		$changes = ( new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_DATE ) )->get_changes();

		$dates  = array_keys( $changes );
		$sorted = $dates;
		rsort( $sorted );

		$this->assertGreaterThan( 1, count( $dates ) );
		$this->assertSame( $sorted, $dates );
	}

	public function test_described_changes_keep_the_order(): void {
		$expected = $this->create_mixed_changes();

		$grouped = ( new Digest() )->get_grouped_changes();
		$ids     = [];
		foreach ( $grouped as $group ) {
			$ids[] = $group['changes'][0]['post_id'];
		}

		$this->assertSame( $expected, $ids );
	}

	public function test_cached_changes_keep_the_order(): void {
		$expected = $this->create_mixed_changes();

		( new Digest() )->get_changes();
		$this->assertIsArray( get_transient( ( new Digest() )->get_cache_key() ) );

		$this->assertSame( $expected, wp_list_pluck( ( new Digest() )->get_changes(), 'post_id' ) );
	}

	public function test_rest_response_keeps_the_order(): void {
		$expected = $this->create_mixed_changes();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, wp_list_pluck( $response->get_data()['changes'], 'post_id' ) );
	}
}
