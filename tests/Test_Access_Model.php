<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Regression tests for what the digest includes and who can see it.
 *
 * @group access
 */
class Test_Access_Model extends TestCase {

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static array $users = [];

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		foreach ( [ 'administrator', 'editor', 'author', 'contributor', 'subscriber' ] as $role ) {
			self::$users[ $role ] = $factory->user->create( [ 'role' => $role ] );
		}
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( 'revisions_digest_post_types' );
		delete_option( 'timezone_string' );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		remove_all_filters( 'revisions_digest_view_capability' );
		parent::tear_down();
	}

	/**
	 * Move a post's publish date.
	 */
	private function set_post_date( int $post_id, int $timestamp ): void {
		global $wpdb;

		$gmt = gmdate( 'Y-m-d H:i:s', $timestamp );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );
	}

	/**
	 * Move a post's last modified time.
	 */
	private function set_post_modified( int $post_id, int $timestamp ): void {
		global $wpdb;

		$gmt = gmdate( 'Y-m-d H:i:s', $timestamp );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_modified'     => get_date_from_gmt( $gmt ),
				'post_modified_gmt' => $gmt,
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );
	}

	/**
	 * Move the given revisions to a point in time.
	 *
	 * @param int[] $revision_ids Revision IDs.
	 */
	private function set_revision_time( array $revision_ids, int $timestamp ): void {
		foreach ( $revision_ids as $revision_id ) {
			$this->set_post_date( $revision_id, $timestamp );
			$this->set_post_modified( $revision_id, $timestamp );
		}
	}

	/**
	 * Drop what was recorded when a post became public, as for a post
	 * published before the plugin was active.
	 */
	private function forget_public_revision( int $post_id ): void {
		delete_post_meta( $post_id, Digest::PUBLIC_REVISION_META );
	}

	/**
	 * Age a post's last edit and its revisions, as if everything so far had
	 * happened earlier.
	 */
	private function age_history( int $post_id, int $seconds ): void {
		$post = get_post( $post_id );
		$this->set_post_modified( $post_id, strtotime( $post->post_modified_gmt . ' UTC' ) - $seconds );

		foreach ( wp_get_post_revisions( $post_id ) as $revision ) {
			$this->set_revision_time( [ $revision->ID ], strtotime( $revision->post_modified_gmt . ' UTC' ) - $seconds );
		}
	}

	/**
	 * Move the revisions saved since the given ones to a point in time.
	 *
	 * @param int   $post_id The post ID.
	 * @param int[] $known   Revision IDs that already existed.
	 * @return int[] All revision IDs of the post.
	 */
	private function stamp_new_revisions( int $post_id, array $known, int $timestamp ): array {
		$all = array_keys( wp_get_post_revisions( $post_id ) );
		$this->set_revision_time( array_diff( $all, $known ), $timestamp );

		return $all;
	}

	/**
	 * The recorded revision floor of a post.
	 */
	private function public_revision( int $post_id ): int {
		return (int) get_post_meta( $post_id, Digest::PUBLIC_REVISION_META, true );
	}

	/**
	 * Create a post that was drafted five days ago, published four days ago
	 * and edited just now.
	 *
	 * The draft revisions carry the DRAFT-ERA-SECRET marker, the published
	 * versions carry the PUBLISHEDONE and PUBLISHEDTWO markers.
	 *
	 * @param array<string, mixed> $args      Extra post arguments.
	 * @param int|null             $post_date Publish date to give the post. Defaults to
	 *                                        the moment it was published.
	 * @return int The post ID.
	 */
	private function create_post_with_history( array $args = [], ?int $post_date = null ): int {
		$author = (int) ( $args['post_author'] ?? self::$users['administrator'] );
		wp_set_current_user( $author );

		$post_id = wp_insert_post(
			array_merge(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => 'Launch plan',
					'post_content' => 'DRAFT-ERA-SECRET one',
					'post_author'  => $author,
				],
				$args
			)
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'DRAFT-ERA-SECRET two',
			]
		);
		$draft_revisions = array_keys( wp_get_post_revisions( $post_id ) );
		$this->set_revision_time( $draft_revisions, strtotime( '-5 days' ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'PUBLISHEDONE text',
			]
		);
		$published_at     = strtotime( '-4 days' );
		$publish_revision = array_diff( array_keys( wp_get_post_revisions( $post_id ) ), $draft_revisions );
		$this->assertCount( 1, $publish_revision, 'Publishing should create exactly one revision.' );
		$this->set_revision_time( $publish_revision, $published_at );
		$this->set_post_date( $post_id, $post_date ?? $published_at );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDTWO text',
			]
		);

		Digest::flush_cache();

		return $post_id;
	}

	/**
	 * Find the digest entry for a post.
	 *
	 * @param array<int|string, mixed> $changes Digest changes.
	 * @return array<string, mixed>|null
	 */
	private function entry_for( array $changes, int $post_id ): ?array {
		foreach ( $changes as $change ) {
			if ( (int) ( $change['post_id'] ?? 0 ) === $post_id ) {
				return $change;
			}
		}
		return null;
	}

	private function render_widget(): string {
		ob_start();
		\RevisionsDigest\widget( null, [] );
		return (string) ob_get_clean();
	}

	private function render_feed(): string {
		ob_start();
		try {
			\RevisionsDigest\render_feed();
		} finally {
			$output = (string) ob_get_clean();
		}
		return $output;
	}

	private function rest_request( array $params = [] ): \WP_REST_Response {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_query_params( $params );
		$response = $wp_rest_server->dispatch( $request );

		$wp_rest_server = null;

		return $response;
	}

	/*
	 * What the digest computes, whoever is looking.
	 */

	public function test_diff_does_not_reach_back_past_publication(): void {
		$post_id = $this->create_post_with_history();
		$entry   = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertStringContainsString( 'PUBLISHEDONE', $entry['rendered'] );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $entry['rendered'] );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
		$this->assertSame( 'PUBLISHEDONE text', $entry['earliest']->post_content );
	}

	public function test_revision_floor_is_recorded_when_a_post_is_published(): void {
		wp_set_current_user( self::$users['administrator'] );

		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Launch plan',
				'post_content' => 'Draft',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Draft, second save',
			]
		);
		$this->assertNotEmpty( wp_get_post_revisions( $post_id ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, Digest::PUBLIC_REVISION_META ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'Published',
			]
		);

		// The revision saved on publish is the first one that may be diffed.
		$newest = get_post( max( array_keys( wp_get_post_revisions( $post_id ) ) ) );
		$this->assertSame( 'Published', $newest->post_content );
		$this->assertSame( $newest->ID, $this->public_revision( $post_id ) );
	}

	public function test_post_published_with_a_password_is_marked_not_public(): void {
		$post_id = $this->create_post_with_history( [ 'post_password' => 'hunter2' ] );

		$this->assertSame( Digest::NOT_PUBLIC, $this->public_revision( $post_id ) );
	}

	public function test_adding_a_password_marks_the_post_not_public(): void {
		$post_id = $this->create_post_with_history();
		$this->assertGreaterThan( 0, $this->public_revision( $post_id ) );

		wp_update_post(
			[
				'ID'            => $post_id,
				'post_password' => 'hunter2',
			]
		);

		$this->assertSame( Digest::NOT_PUBLIC, $this->public_revision( $post_id ) );
	}

	public function test_unpublishing_marks_the_post_not_public(): void {
		foreach ( [ 'draft', 'private', 'pending', 'trash' ] as $status ) {
			$post_id = $this->create_post_with_history();
			$this->assertGreaterThan( 0, $this->public_revision( $post_id ) );

			if ( 'trash' === $status ) {
				wp_trash_post( $post_id );
			} else {
				wp_update_post(
					[
						'ID'          => $post_id,
						'post_status' => $status,
					]
				);
			}

			$this->assertSame( Digest::NOT_PUBLIC, $this->public_revision( $post_id ), $status );
		}
	}

	/**
	 * A published page that gets a password, is edited twice while protected
	 * and has not had the password removed yet. The first protected edit, two
	 * days ago, carries the PASSWORD-ERA-SECRET marker.
	 */
	private function create_post_edited_under_a_password(): int {
		$post_id = $this->create_post_with_history();
		$this->age_history( $post_id, 3 * DAY_IN_SECONDS );
		$known = array_keys( wp_get_post_revisions( $post_id ) );

		wp_update_post(
			[
				'ID'            => $post_id,
				'post_password' => 'hunter2',
				'post_content'  => 'PASSWORD-ERA-SECRET text',
			]
		);
		$this->stamp_new_revisions( $post_id, $known, strtotime( '-2 days' ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDTHREE text',
			]
		);

		return $post_id;
	}

	/**
	 * Rendered diffs of every entry in the daily digest, as one string.
	 */
	private function daily_digest_text(): string {
		Digest::flush_cache();

		return (string) wp_json_encode( wp_list_pluck( ( new Digest( Digest::PERIOD_DAY ) )->get_changes(), 'rendered' ) );
	}

	public function test_password_removed_without_after_insert_hooks_does_not_expose_protected_revisions(): void {
		$post_id = $this->create_post_edited_under_a_password();

		// The fourth argument skips wp_after_insert_post, so the removal goes unseen.
		wp_update_post(
			[
				'ID'            => $post_id,
				'post_password' => '',
			],
			false,
			false
		);

		$this->assertStringNotContainsString( 'PASSWORD-ERA-SECRET', $this->daily_digest_text() );
		$this->assertSame( Digest::NOT_PUBLIC, $this->public_revision( $post_id ) );

		// The next ordinary save notices the post is public and starts from there.
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDFOUR text',
			]
		);
		$this->assertGreaterThan( 0, $this->public_revision( $post_id ) );
		$this->assertStringNotContainsString( 'PASSWORD-ERA-SECRET', $this->daily_digest_text() );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDFIVE text',
			]
		);
		$entry = $this->entry_for( ( new Digest( Digest::PERIOD_DAY ) )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'PUBLISHEDFOUR text', $entry['earliest']->post_content );
	}

	public function test_password_removed_with_no_previous_post_passed_does_not_expose_protected_revisions(): void {
		$post_id = $this->create_post_edited_under_a_password();

		wp_update_post(
			[
				'ID'            => $post_id,
				'post_password' => '',
			],
			false,
			false
		);

		// Code that fires the hook itself may leave out the previous post.
		Digest::track_public_state( $post_id, get_post( $post_id ), true );

		$this->assertStringNotContainsString( 'PASSWORD-ERA-SECRET', $this->daily_digest_text() );
		$this->assertSame( max( array_keys( wp_get_post_revisions( $post_id ) ) ), $this->public_revision( $post_id ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDFOUR text',
			]
		);
		$entry = $this->entry_for( ( new Digest( Digest::PERIOD_DAY ) )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'PUBLISHEDTHREE text', $entry['earliest']->post_content );
		$this->assertStringNotContainsString( 'PASSWORD-ERA-SECRET', $entry['rendered'] );
	}

	public function test_legacy_named_draft_revisions_are_not_diffed_after_publishing(): void {
		global $wpdb;

		wp_set_current_user( self::$users['administrator'] );

		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Old page',
				'post_content' => 'DRAFT-ERA-SECRET one',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'DRAFT-ERA-SECRET two',
			]
		);

		// Name the draft's revisions the way WordPress did before 3.6.
		$legacy = array_keys( wp_get_post_revisions( $post_id ) );
		$this->assertNotEmpty( $legacy );
		foreach ( array_values( $legacy ) as $index => $revision_id ) {
			$wpdb->update(
				$wpdb->posts,
				[ 'post_name' => 0 === $index ? "{$post_id}-revision" : "{$post_id}-revision-" . ( $index + 1 ) ],
				[ 'ID' => $revision_id ]
			);
			clean_post_cache( $revision_id );
		}

		foreach ( [ 'publish' => 'PUBLISHEDONE text', '' => 'PUBLISHEDTWO text' ] as $status => $content ) {
			wp_update_post(
				array_filter(
					[
						'ID'           => $post_id,
						'post_status'  => $status,
						'post_content' => $content,
					]
				)
			);
		}
		$this->set_post_date( $post_id, strtotime( '-1 month' ) );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
		$this->assertSame( 'PUBLISHEDONE text', $entry['earliest']->post_content );
		$this->assertGreaterThan( max( $legacy ), $this->public_revision( $post_id ) );
	}

	public function test_autosaves_do_not_count_as_the_newest_revision(): void {
		$post_id = $this->create_post_with_history();
		$newest  = max( array_keys( wp_get_post_revisions( $post_id ) ) );

		// An autosave has a higher ID than any saved revision.
		wp_set_current_user( self::$users['editor'] );
		$autosave_id = wp_create_post_autosave(
			[
				'post_ID'      => $post_id,
				'post_type'    => 'page',
				'post_title'   => 'Launch plan',
				'post_content' => 'UNPUBLISHED-AUTOSAVE text',
				'post_excerpt' => '',
			]
		);
		$this->assertGreaterThan( $newest, $autosave_id );

		foreach ( [ 'draft', 'publish' ] as $status ) {
			wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => $status,
				]
			);
		}

		// Republished unchanged: the newest saved revision is what went public.
		$this->assertSame( $newest, $this->public_revision( $post_id ) );
	}

	public function test_query_filters_cannot_hide_revisions_from_the_floor(): void {
		$post_id = $this->create_post_with_history();
		$newest  = max( array_keys( wp_get_post_revisions( $post_id ) ) );
		$this->assertSame( $newest - 1, $this->public_revision( $post_id ) );

		wp_update_post(
			[
				'ID'          => $post_id,
				'post_status' => 'draft',
			]
		);

		// As a plugin that restricts every query would: nothing matches.
		$hide_everything = static function ( \WP_Query $query ): void {
			$query->set( 'post__in', [ 0 ] );
			$query->set( 'suppress_filters', false );
		};
		$match_nothing   = static function ( string $where ): string {
			return $where . ' AND 1 = 0';
		};
		add_action( 'pre_get_posts', $hide_everything );
		add_filter( 'posts_where', $match_nothing );
		$this->assertSame( [], get_posts( [ 'post_type' => 'page' ] ), 'The filters should empty an ordinary query.' );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'PUBLISHEDTHREE text',
			]
		);

		remove_action( 'pre_get_posts', $hide_everything );
		remove_filter( 'posts_where', $match_nothing );

		// Every earlier revision is still below the floor.
		$this->assertGreaterThan( $newest, $this->public_revision( $post_id ) );
	}

	public function test_after_save_handler_ignores_malformed_arguments(): void {
		$post_id = $this->create_post_with_history();
		$floor   = $this->public_revision( $post_id );

		Digest::track_public_state( $post_id, null );
		Digest::track_public_state( $post_id, (object) [ 'ID' => $post_id ] );
		Digest::track_public_state( null, get_post( $post_id ), 'yes', (object) [ 'post_status' => 'publish' ] );

		$this->assertSame( $floor, $this->public_revision( $post_id ) );
	}

	public function test_status_change_handler_ignores_malformed_arguments(): void {
		$post_id = $this->create_post_with_history();
		$floor   = $this->public_revision( $post_id );

		// Plugins call wp_transition_post_status() with database rows and missing statuses.
		Digest::track_status_change( 'draft', 'publish', (object) [ 'ID' => $post_id ] );
		Digest::track_status_change( null, 'publish', get_post( $post_id ) );
		Digest::track_status_change( 'draft', null, get_post( $post_id ) );
		Digest::track_status_change( 'draft', 'publish', null );

		$this->assertSame( $floor, $this->public_revision( $post_id ) );
	}

	public function test_saving_a_published_post_does_not_load_its_revisions(): void {
		global $wpdb;

		$post_id = $this->create_post_with_history();

		// Start cold, with only the post and its meta loaded.
		wp_cache_flush();
		$post  = get_post( $post_id );
		$floor = $this->public_revision( $post_id );

		$before = $wpdb->num_queries;
		Digest::track_public_state( $post_id, $post, true, $post );
		$this->assertSame( $before, $wpdb->num_queries, 'An ordinary save should not query revisions.' );
		$this->assertSame( $floor, $this->public_revision( $post_id ) );
	}

	public function test_republishing_after_a_private_spell_never_caches_private_content(): void {
		// Published a week ago, last edited three days ago.
		$post_id = $this->create_post_with_history();
		$this->age_history( $post_id, 3 * DAY_IN_SECONDS );
		$known = array_keys( wp_get_post_revisions( $post_id ) );

		// Taken private and edited two days ago.
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'private',
				'post_content' => 'PRIVATE-ERA-SECRET text',
			]
		);
		$this->stamp_new_revisions( $post_id, $known, strtotime( '-2 days' ) );

		// A digest is built part way through the save that makes it public again.
		$during  = null;
		$capture = static function () use ( &$during ): void {
			$during = ( new Digest( Digest::PERIOD_DAY ) )->get_changes();
		};
		add_action( 'save_post', $capture, 999 );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'PUBLISHEDTHREE text',
			]
		);
		remove_action( 'save_post', $capture, 999 );

		$this->assertIsArray( $during );
		$this->assertStringNotContainsString( 'PRIVATE-ERA-SECRET', (string) wp_json_encode( wp_list_pluck( $during, 'rendered' ) ) );

		// What that request cached must not outlive the save.
		$after = ( new Digest( Digest::PERIOD_DAY ) )->get_changes();
		$this->assertStringNotContainsString( 'PRIVATE-ERA-SECRET', (string) wp_json_encode( wp_list_pluck( $after, 'rendered' ) ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDFOUR text',
			]
		);
		$entry = $this->entry_for( ( new Digest( Digest::PERIOD_DAY ) )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'PUBLISHEDTHREE text', $entry['earliest']->post_content );
	}

	public function test_republishing_without_after_insert_hooks_does_not_expose_draft_revisions(): void {
		$post_id = $this->create_post_with_history();
		$this->age_history( $post_id, 3 * DAY_IN_SECONDS );
		$known = array_keys( wp_get_post_revisions( $post_id ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'draft',
				'post_content' => 'DRAFT-AGAIN-SECRET text',
			]
		);
		$this->stamp_new_revisions( $post_id, $known, strtotime( '-2 days' ) );

		// The fourth argument skips wp_after_insert_post.
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'PUBLISHEDTHREE text',
			],
			false,
			false
		);
		foreach ( [ 'PUBLISHEDFOUR text', 'PUBLISHEDFIVE text' ] as $content ) {
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => $content,
				]
			);
		}
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest( Digest::PERIOD_DAY ) )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertStringStartsWith( 'PUBLISHED', $entry['earliest']->post_content );
		$this->assertSame( 'PUBLISHEDFIVE text', $entry['latest']->post_content );
		$this->assertStringNotContainsString( 'DRAFT-AGAIN-SECRET', $entry['rendered'] );
	}

	public function test_publishing_save_that_wrote_no_revision_does_not_use_the_draft_as_baseline(): void {
		wp_set_current_user( self::$users['administrator'] );

		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Launch plan',
				'post_content' => 'DRAFT-ERA-SECRET one',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'DRAFT-ERA-SECRET two',
			]
		);
		$draft_revision = max( array_keys( wp_get_post_revisions( $post_id ) ) );

		// Published with new content, but no revision is saved for it.
		remove_action( 'post_updated', 'wp_save_post_revision', 10 );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'PUBLISHEDONE text',
			]
		);
		add_action( 'post_updated', 'wp_save_post_revision', 10, 1 );

		$this->assertSame( $draft_revision, max( array_keys( wp_get_post_revisions( $post_id ) ) ) );
		$this->assertSame( $draft_revision + 1, $this->public_revision( $post_id ) );

		foreach ( [ 'PUBLISHEDTWO text', 'PUBLISHEDTHREE text' ] as $content ) {
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => $content,
				]
			);
		}
		$this->set_post_date( $post_id, strtotime( '-1 month' ) );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'PUBLISHEDTWO text', $entry['earliest']->post_content );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
	}

	public function test_post_inserted_as_published_and_edited_in_the_same_second_is_reported(): void {
		wp_set_current_user( self::$users['administrator'] );

		// As an importer would: straight to published, then updated at once.
		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Imported page',
				'post_content' => 'IMPORTONE text',
			]
		);
		foreach ( [ 'IMPORTTWO text', 'IMPORTTHREE text' ] as $content ) {
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => $content,
				]
			);
		}

		$published_at = strtotime( get_post( $post_id )->post_date_gmt . ' UTC' );
		$this->set_revision_time( array_keys( wp_get_post_revisions( $post_id ) ), $published_at );
		$this->set_post_modified( $post_id, $published_at );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'IMPORTTHREE text', $entry['latest']->post_content );
		$this->assertStringContainsString( 'IMPORTTHREE', $entry['rendered'] );
	}

	public function test_after_insert_hook_tolerates_missing_arguments(): void {
		$post_id = $this->create_post_with_history();
		$floor   = $this->public_revision( $post_id );

		// Third parties fire the hook with fewer arguments than core does.
		Digest::track_public_state( $post_id, get_post( $post_id ) );
		Digest::track_public_state( $post_id, get_post( $post_id ), true );

		// An update with no previous state says nothing about when the post went public.
		$this->assertSame( $floor, $this->public_revision( $post_id ) );
	}

	public function test_backdated_publish_date_does_not_expose_draft_revisions(): void {
		// Drafted five days ago, published four days ago with the date set to last year.
		$post_id = $this->create_post_with_history( [], strtotime( '-1 year' ) );
		$entry   = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $entry['rendered'] );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
		$this->assertSame( 'PUBLISHEDONE text', $entry['earliest']->post_content );
	}

	public function test_private_post_made_public_does_not_expose_private_revisions(): void {
		// Private posts keep the date they were created with when they go public.
		$post_id = $this->create_post_with_history( [ 'post_status' => 'private' ], strtotime( '-6 days' ) );
		$entry   = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $entry['rendered'] );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
	}

	public function test_removing_a_password_does_not_expose_protected_revisions(): void {
		$post_id = $this->create_post_with_history( [ 'post_password' => 'hunter2' ] );

		wp_update_post(
			[
				'ID'            => $post_id,
				'post_password' => '',
			]
		);
		$this->age_history( $post_id, HOUR_IN_SECONDS );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );
		$this->assertStringNotContainsString( 'PUBLISHEDONE', (string) ( $entry['rendered'] ?? '' ) );

		// Edits made once the post is public are reported against the content that went public.
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDTHREE text',
			]
		);
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'PUBLISHEDTWO text', $entry['earliest']->post_content );
		$this->assertStringContainsString( 'PUBLISHEDTHREE', $entry['rendered'] );
		$this->assertStringNotContainsString( 'PUBLISHEDONE', $entry['rendered'] );
	}

	public function test_post_with_nothing_recorded_falls_back_to_its_publish_date(): void {
		wp_set_current_user( self::$users['administrator'] );

		// Published last year, before the plugin was recording anything.
		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Handbook',
				'post_content' => 'VERSIONZERO text',
			]
		);
		wp_save_post_revision( $post_id );
		$stamped = array_keys( wp_get_post_revisions( $post_id ) );
		$this->set_revision_time( $stamped, strtotime( '-1 year' ) );
		$this->set_post_date( $post_id, strtotime( '-1 year' ) );
		$this->forget_public_revision( $post_id );

		// Edited three times this week, by three people.
		$edits = [
			'-3 days' => [ 'VERSIONONE text', self::$users['administrator'] ],
			'-2 days' => [ 'VERSIONTWO text', self::$users['editor'] ],
			'-1 day'  => [ 'VERSIONTHREE text', self::$users['author'] ],
		];
		foreach ( $edits as $when => $edit ) {
			wp_set_current_user( $edit[1] );
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => $edit[0],
				]
			);
			$new = array_diff( array_keys( wp_get_post_revisions( $post_id ) ), $stamped );
			$this->set_revision_time( $new, strtotime( $when ) );
			$stamped = array_merge( $stamped, $new );
		}
		$this->set_post_modified( $post_id, strtotime( '-1 day' ) );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry, 'The first digest on an existing site should report this week\'s edits.' );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'VERSIONZERO text', $entry['earliest']->post_content );
		$this->assertSame( 'VERSIONTHREE text', $entry['latest']->post_content );
		$this->assertContains( self::$users['editor'], $entry['authors'] );
		$this->assertContains( self::$users['author'], $entry['authors'] );
		$this->assertFalse(
			metadata_exists( 'post', $post_id, Digest::PUBLIC_REVISION_META ),
			'Building a digest should not write post meta.'
		);
	}

	public function test_recorded_revision_wins_over_a_later_publish_date(): void {
		// Published six days ago, edited two days ago.
		$post_id = $this->create_post_with_history();
		$this->age_history( $post_id, 2 * DAY_IN_SECONDS );

		// The publish date is then moved to yesterday, after the edit.
		$this->set_post_date( $post_id, strtotime( '-1 day' ) );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'PUBLISHEDONE text', $entry['earliest']->post_content );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $entry['rendered'] );
	}

	public function test_draft_publish_and_edit_in_the_same_second_use_the_publish_revision(): void {
		wp_set_current_user( self::$users['administrator'] );

		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Imported page',
				'post_content' => 'DRAFT-ERA-SECRET one',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'DRAFT-ERA-SECRET two',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'PUBLISHEDONE text',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDTWO text',
			]
		);

		// Pin every save to one second, as an importer would produce. Time
		// alone cannot tell the draft revisions from the published ones.
		$published_at = strtotime( get_post( $post_id )->post_date_gmt . ' UTC' );
		$this->set_revision_time( array_keys( wp_get_post_revisions( $post_id ) ), $published_at );
		$this->set_post_modified( $post_id, $published_at );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'], 'The edit made after publishing should be reported.' );
		$this->assertSame( 'PUBLISHEDONE text', $entry['earliest']->post_content );
		$this->assertSame( 'PUBLISHEDTWO text', $entry['latest']->post_content );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
	}

	public function test_same_second_revisions_are_not_diffed_when_nothing_is_recorded(): void {
		$post_id = $this->create_post_with_history();
		$this->forget_public_revision( $post_id );

		// With only the publish date to go on, the newest revision of that second is the baseline.
		$published_at = strtotime( get_post( $post_id )->post_date_gmt . ' UTC' );
		$this->set_revision_time( array_keys( wp_get_post_revisions( $post_id ) ), $published_at );
		$this->set_post_modified( $post_id, $published_at );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', (string) ( $entry['rendered'] ?? '' ) );
		$this->assertNotSame( 'modified', $entry['type'] ?? '' );
	}

	public function test_pruned_floor_revision_leaves_the_next_one_as_baseline(): void {
		$post_id = $this->create_post_with_history();

		// The publish revision is gone, eg. trimmed by a revisions limit.
		wp_delete_post_revision( $this->public_revision( $post_id ) );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDTHREE text',
			]
		);
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'PUBLISHEDTWO text', $entry['earliest']->post_content );
		$this->assertSame( 'PUBLISHEDTHREE text', $entry['latest']->post_content );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
	}

	public function test_editing_a_published_post_records_nothing(): void {
		$post_id = $this->create_post_with_history();
		$this->forget_public_revision( $post_id );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDTHREE text',
			]
		);

		$this->assertFalse( metadata_exists( 'post', $post_id, Digest::PUBLIC_REVISION_META ) );
	}

	public function test_date_grouping_uses_the_site_calendar_date(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );

		$post_id   = $this->create_post_with_history();
		$revisions = array_values( wp_get_post_revisions( $post_id ) );

		// 20:00 GMT yesterday is already today in Tokyo.
		$edited_at = strtotime( gmdate( 'Y-m-d', strtotime( '-1 day' ) ) . ' 20:00:00 UTC' );
		if ( $edited_at > time() ) {
			$edited_at -= DAY_IN_SECONDS;
		}
		$this->set_revision_time( [ $revisions[0]->ID ], $edited_at );
		$this->set_post_modified( $post_id, $edited_at );
		Digest::flush_cache();

		$grouped = ( new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_DATE ) )->get_changes();

		$this->assertSame( [ wp_date( 'Y-m-d', $edited_at ) ], array_keys( $grouped ) );
		$this->assertNotSame( gmdate( 'Y-m-d', $edited_at ), wp_date( 'Y-m-d', $edited_at ) );
	}

	public function test_last_draft_revision_is_the_baseline_when_publishing_changed_nothing(): void {
		wp_set_current_user( self::$users['administrator'] );

		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Launch plan',
				'post_content' => 'Early draft',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Final draft',
			]
		);
		$this->set_revision_time( array_keys( wp_get_post_revisions( $post_id ) ), strtotime( '-5 days' ) );
		$this->set_post_modified( $post_id, strtotime( '-5 days' ) );

		// Publishing without touching the content saves no new revision.
		wp_publish_post( $post_id );
		$this->set_post_date( $post_id, strtotime( '-4 days' ) );
		$this->assertSame(
			max( array_keys( wp_get_post_revisions( $post_id ) ) ),
			$this->public_revision( $post_id ),
			'Publishing unchanged content should point at the last draft revision.'
		);

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Edited after publishing',
			]
		);
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'Final draft', $entry['earliest']->post_content );
		$this->assertStringNotContainsString( 'Early draft', $entry['rendered'] );
	}

	public function test_autosaves_are_not_diffed(): void {
		$post_id = $this->create_post_with_history();

		wp_set_current_user( self::$users['editor'] );
		$autosave_id = wp_create_post_autosave(
			[
				'post_ID'      => $post_id,
				'post_type'    => 'page',
				'post_title'   => 'Launch plan',
				'post_content' => 'UNPUBLISHED-AUTOSAVE text',
				'post_excerpt' => '',
			]
		);
		$this->assertIsInt( $autosave_id );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertStringNotContainsString( 'UNPUBLISHED-AUTOSAVE', $entry['rendered'] );
		$this->assertSame( 'PUBLISHEDTWO text', $entry['latest']->post_content );
	}

	public function test_password_protected_posts_are_left_out(): void {
		$modified = $this->create_post_with_history( [ 'post_password' => 'hunter2' ] );
		$added    = self::post_factory(
			[
				'post_title'    => 'Protected and new',
				'post_password' => 'hunter2',
			]
		);
		$removed  = self::post_factory(
			[
				'post_title'    => 'Protected and trashed',
				'post_password' => 'hunter2',
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);
		wp_trash_post( $removed->ID );
		Digest::flush_cache();

		$changes = ( new Digest() )->get_changes();

		$this->assertNull( $this->entry_for( $changes, $modified ) );
		$this->assertNull( $this->entry_for( $changes, $added->ID ) );
		$this->assertNull( $this->entry_for( $changes, $removed->ID ) );
	}

	public function test_removed_only_lists_posts_that_were_published(): void {
		wp_set_current_user( self::$users['administrator'] );

		$ids = [];
		foreach ( [ 'publish', 'draft', 'private', 'pending' ] as $status ) {
			$ids[ $status ] = self::post_factory(
				[
					'post_status' => $status,
					'post_title'  => 'Trashed ' . $status,
					'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
				]
			)->ID;
			wp_trash_post( $ids[ $status ] );
		}
		Digest::flush_cache();

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( 'removed', $this->entry_for( $changes, $ids['publish'] )['type'] ?? null );
		$this->assertNull( $this->entry_for( $changes, $ids['draft'] ) );
		$this->assertNull( $this->entry_for( $changes, $ids['private'] ) );
		$this->assertNull( $this->entry_for( $changes, $ids['pending'] ) );
	}

	public function test_period_is_measured_in_gmt_on_a_site_behind_utc(): void {
		update_option( 'timezone_string', 'America/Los_Angeles' );

		$post_id   = $this->create_post_with_history();
		$revisions = array_values( wp_get_post_revisions( $post_id ) );

		// The last edit was 20 hours ago, inside the daily window.
		$edited_at = strtotime( '-20 hours' );
		$this->set_revision_time( [ $revisions[0]->ID ], $edited_at );
		$this->set_post_modified( $post_id, $edited_at );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest( Digest::PERIOD_DAY ) )->get_changes(), $post_id );

		$this->assertNotNull( $entry, 'An edit from 20 hours ago belongs in the daily digest.' );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'PUBLISHEDONE text', $entry['earliest']->post_content );
	}

	public function test_period_is_measured_in_gmt_on_a_site_ahead_of_utc(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );

		$post_id   = $this->create_post_with_history();
		$revisions = array_values( wp_get_post_revisions( $post_id ) );

		// The last edit was 30 hours ago, outside the daily window.
		$edited_at = strtotime( '-30 hours' );
		$this->set_revision_time( [ $revisions[0]->ID ], $edited_at );
		$this->set_post_modified( $post_id, $edited_at );
		Digest::flush_cache();

		$this->assertNull( $this->entry_for( ( new Digest( Digest::PERIOD_DAY ) )->get_changes(), $post_id ) );
	}

	public function test_digests_cached_before_the_access_model_are_not_served(): void {
		$digest = new Digest();

		$legacy_key = 'revisions_digest_' . md5(
			(string) wp_json_encode(
				[
					'v'  => (int) get_option( Digest::CACHE_VERSION_OPTION, 1 ),
					'p'  => Digest::PERIOD_WEEK,
					'g'  => Digest::GROUP_BY_POST,
					't'  => null,
					'pt' => [ 'page' ],
					'w'  => [
						'post_ids' => [],
						'term_ids' => [],
					],
				]
			)
		);
		set_transient( $legacy_key, [ [ 'post_id' => 999999 ] ], HOUR_IN_SECONDS );

		$this->assertNotSame( $legacy_key, $digest->get_cache_key() );
		$this->assertNull( $this->entry_for( $digest->get_changes(), 999999 ) );
	}

	/*
	 * Who gets to see which entries.
	 */

	public function test_filter_for_user_requires_edit_post_on_each_entry(): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );

		$page       = $this->create_post_with_history();
		$own_post   = $this->create_post_with_history(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['author'],
			]
		);
		$other_post = $this->create_post_with_history(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['editor'],
			]
		);

		$changes = ( new Digest() )->get_changes();
		$this->assertCount( 3, $changes );

		$for_editor = Digest::filter_for_user( $changes, self::$users['editor'] );
		$this->assertCount( 3, $for_editor );

		$for_author = Digest::filter_for_user( $changes, self::$users['author'] );
		$this->assertSame( [ $own_post ], array_column( $for_author, 'post_id' ) );

		$this->assertSame( [], Digest::filter_for_user( $changes, self::$users['contributor'] ) );
		$this->assertSame( [], Digest::filter_for_user( $changes, self::$users['subscriber'] ) );
		$this->assertSame( [], Digest::filter_for_user( $changes, 0 ) );

		$this->assertNotNull( $this->entry_for( $for_editor, $page ) );
		$this->assertNotNull( $this->entry_for( $for_editor, $other_post ) );
	}

	public function test_filter_for_user_defaults_to_the_current_user(): void {
		$page    = $this->create_post_with_history();
		$changes = ( new Digest() )->get_changes();

		wp_set_current_user( self::$users['editor'] );
		$this->assertNotNull( $this->entry_for( Digest::filter_for_user( $changes ), $page ) );

		wp_set_current_user( self::$users['contributor'] );
		$this->assertSame( [], Digest::filter_for_user( $changes ) );
	}

	public function test_filter_for_user_handles_grouped_changes(): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );

		$this->create_post_with_history();
		$own_post = $this->create_post_with_history(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['author'],
			]
		);

		$grouped  = ( new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_USER ) )->get_changes();
		$filtered = Digest::filter_for_user( $grouped, self::$users['author'] );

		$this->assertCount( 2, $grouped );
		$this->assertSame( [ (string) self::$users['author'] ], array_map( 'strval', array_keys( $filtered ) ) );
		$this->assertSame( [ $own_post ], array_column( $filtered[ self::$users['author'] ], 'post_id' ) );
	}

	public function test_filter_for_user_does_not_pass_on_group_descriptions(): void {
		$this->create_post_with_history();

		// The shape get_grouped_changes() returns for a grouped digest.
		$described = [];
		foreach ( ( new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_USER ) )->get_changes() as $key => $group ) {
			$described[ $key ] = [
				'changes'     => $group,
				'description' => 'Someone changed "Launch plan" today',
			];
		}
		$this->assertNotEmpty( $described );

		// A description is written for the whole group and can name hidden posts.
		$this->assertSame( [], Digest::filter_for_user( $described, self::$users['contributor'] ) );
		$this->assertStringNotContainsString(
			'description',
			(string) wp_json_encode( Digest::filter_for_user( $described, self::$users['editor'] ) )
		);
	}

	public function test_view_capability_defaults_to_edit_posts_and_is_filterable(): void {
		$this->assertSame( [ 'edit_pages' ], \RevisionsDigest\get_view_capabilities() );

		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		$this->assertSame( [ 'edit_pages', 'edit_posts' ], \RevisionsDigest\get_view_capabilities() );

		wp_set_current_user( self::$users['contributor'] );
		$this->assertTrue( \RevisionsDigest\current_user_can_view_digest() );

		wp_set_current_user( self::$users['subscriber'] );
		$this->assertFalse( \RevisionsDigest\current_user_can_view_digest() );

		add_filter(
			'revisions_digest_view_capability',
			static function (): string {
				return 'manage_options';
			}
		);
		$this->assertSame( [ 'manage_options' ], \RevisionsDigest\get_view_capabilities() );

		wp_set_current_user( self::$users['editor'] );
		$this->assertFalse( \RevisionsDigest\current_user_can_view_digest() );

		wp_set_current_user( self::$users['administrator'] );
		$this->assertTrue( \RevisionsDigest\current_user_can_view_digest() );
	}

	public function test_view_gate_follows_the_capabilities_of_the_digest_post_types(): void {
		register_post_type(
			'book',
			[
				'public'          => true,
				'supports'        => [ 'title', 'editor', 'revisions' ],
				'capability_type' => 'book',
				'map_meta_cap'    => true,
			]
		);
		add_role(
			'librarian',
			'Librarian',
			[
				'read'                 => true,
				'edit_books'           => true,
				'edit_published_books' => true,
				'publish_books'        => true,
			]
		);
		$librarian = self::factory()->user->create( [ 'role' => 'librarian' ] );

		// Pages only: a librarian has nothing to see.
		wp_set_current_user( $librarian );
		$this->assertFalse( current_user_can( 'edit_posts' ) );
		$this->assertFalse( \RevisionsDigest\current_user_can_view_digest() );

		update_option( 'revisions_digest_post_types', [ 'book' ] );
		$this->assertTrue( \RevisionsDigest\current_user_can_view_digest() );

		$book = $this->create_post_with_history(
			[
				'post_type'   => 'book',
				'post_author' => $librarian,
			]
		);
		wp_set_current_user( $librarian );

		$this->assertStringContainsString( 'PUBLISHEDTWO', $this->render_widget() );
		$this->assertSame( 200, $this->rest_request()->get_status() );
		$this->assertSame( [ $book ], array_column( $this->rest_request()->get_data()['changes'], 'post_id' ) );

		// Editors cannot edit books, so the same digest has nothing for them.
		wp_set_current_user( self::$users['editor'] );
		$this->assertFalse( \RevisionsDigest\current_user_can_view_digest() );

		remove_role( 'librarian' );
		unregister_post_type( 'book' );
	}

	public function test_widget_is_only_registered_for_users_who_can_view_the_digest(): void {
		global $wp_meta_boxes;

		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		set_current_screen( 'dashboard' );

		$wp_meta_boxes = [];
		wp_set_current_user( self::$users['subscriber'] );
		\RevisionsDigest\register_dashboard_widget();
		$this->assertStringNotContainsString( 'revisions_digest_dashboard', (string) wp_json_encode( $wp_meta_boxes ) );

		$wp_meta_boxes = [];
		wp_set_current_user( self::$users['editor'] );
		\RevisionsDigest\register_dashboard_widget();
		$this->assertStringContainsString( 'revisions_digest_dashboard', (string) wp_json_encode( $wp_meta_boxes ) );

		$wp_meta_boxes = [];
		set_current_screen( 'front' );
	}

	public function test_widget_shows_only_entries_the_viewer_can_edit(): void {
		$this->create_post_with_history();

		wp_set_current_user( self::$users['editor'] );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $this->render_widget() );

		foreach ( [ 'contributor', 'subscriber' ] as $role ) {
			wp_set_current_user( self::$users[ $role ] );
			$output = $this->render_widget();

			$this->assertStringNotContainsString( 'PUBLISHEDTWO', $output, $role );
			$this->assertStringNotContainsString( 'Launch plan', $output, $role );
		}
	}

	public function test_cache_primed_by_an_editor_is_filtered_for_a_lower_role(): void {
		// Contributors can edit posts but not pages, so they pass the gate and see no page.
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		$this->create_post_with_history();

		wp_set_current_user( self::$users['editor'] );
		$digest = new Digest();
		$this->assertStringContainsString( 'PUBLISHEDTWO', $this->render_widget() );
		$this->assertIsArray( get_transient( $digest->get_cache_key() ), 'The editor request should have primed the shared cache.' );

		wp_set_current_user( self::$users['contributor'] );
		$this->assertStringNotContainsString( 'PUBLISHEDTWO', $this->render_widget() );

		$response = $this->rest_request();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $response->get_data()['changes'] );

		$this->assertStringNotContainsString( 'PUBLISHEDTWO', $this->render_feed() );

		// The shared cache still serves the full digest to the editor.
		wp_set_current_user( self::$users['editor'] );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $this->render_widget() );
	}

	public function test_feed_requires_the_view_capability(): void {
		$this->create_post_with_history();

		wp_set_current_user( self::$users['editor'] );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $this->render_feed() );

		wp_set_current_user( self::$users['subscriber'] );
		$this->expectException( \WPDieException::class );
		$this->render_feed();
	}

	public function test_feed_is_denied_to_logged_out_visitors(): void {
		$this->create_post_with_history();

		wp_set_current_user( 0 );
		$this->expectException( \WPDieException::class );
		$this->render_feed();
	}

	public function test_rest_totals_are_counted_after_filtering(): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );

		$this->create_post_with_history();
		$this->create_post_with_history(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['editor'],
			]
		);
		$own_post = $this->create_post_with_history(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['author'],
			]
		);

		wp_set_current_user( self::$users['editor'] );
		$response = $this->rest_request( [ 'per_page' => 1 ] );
		$this->assertSame( '3', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '3', $response->get_headers()['X-WP-TotalPages'] );

		wp_set_current_user( self::$users['author'] );
		$response = $this->rest_request( [ 'per_page' => 1 ] );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '1', $response->get_headers()['X-WP-TotalPages'] );
		$this->assertSame( [ $own_post ], array_column( $response->get_data()['changes'], 'post_id' ) );

		$response = $this->rest_request(
			[
				'per_page' => 1,
				'group_by' => Digest::GROUP_BY_USER,
			]
		);
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( [ $own_post ], array_column( $response->get_data()['changes'], 'post_id' ) );
	}

	public function test_rest_honours_the_view_capability_filter(): void {
		wp_set_current_user( self::$users['editor'] );
		$this->assertSame( 200, $this->rest_request()->get_status() );

		add_filter(
			'revisions_digest_view_capability',
			static function (): string {
				return 'manage_options';
			}
		);

		$this->assertSame( 403, $this->rest_request()->get_status() );
	}
}
