<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use RevisionsDigest\Meta_Changes;

/**
 * Term, featured image and custom field changes.
 *
 * @group meta-changes
 */
class Test_Meta_Changes extends TestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		add_theme_support( 'post-thumbnails' );
		// Most tests save term-only changes, which need their own revision.
		add_filter( 'revisions_digest_revision_on_meta_change', '__return_true' );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		unregister_meta_key( 'post', 'subtitle', 'post' );
		unregister_meta_key( 'post', '_secret', 'post' );
		remove_filter( 'revisions_digest_revision_on_meta_change', '__return_true' );
		remove_all_filters( 'wp_revisions_to_keep' );
		if ( taxonomy_exists( 'genre' ) ) {
			unregister_taxonomy( 'genre' );
		}
		parent::tear_down();
	}

	private function entry_for( int $post_id ): ?array {
		Digest::flush_cache();
		foreach ( ( new Digest() )->get_changes() as $change ) {
			if ( (int) ( $change['post_id'] ?? 0 ) === $post_id ) {
				return $change;
			}
		}
		return null;
	}

	/**
	 * A post published a month ago with its first revision saved then.
	 */
	private function old_post( array $args = [] ): \WP_Post {
		$post = self::post_factory(
			array_merge(
				[
					'post_type'    => 'post',
					'post_title'   => 'Announcement',
					'post_content' => 'Hello.',
					'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) ),
				],
				$args
			)
		);
		$this->save_backdated_revision( $post->ID );

		return $post;
	}

	private function save_backdated_revision( int $post_id ): void {
		global $wpdb;

		$revision_id = wp_save_post_revision( $post_id );
		$this->assertIsInt( $revision_id );
		$old = gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_date'         => $old,
				'post_date_gmt'     => $old,
				'post_modified'     => $old,
				'post_modified_gmt' => $old,
			],
			[ 'ID' => $revision_id ]
		);
		clean_post_cache( $revision_id );
	}

	private function find( array $meta_changes, string $kind, string $key ): ?array {
		foreach ( $meta_changes as $meta_change ) {
			if ( $kind === $meta_change['kind'] && $key === $meta_change['key'] ) {
				return $meta_change;
			}
		}
		return null;
	}

	public function test_snapshot_is_stored_on_revisions(): void {
		$post = $this->old_post();
		$news = self::factory()->category->create( [ 'name' => 'News' ] );
		wp_set_post_categories( $post->ID, [ $news ] );

		wp_update_post( [ 'ID' => $post->ID, 'post_content' => 'Changed.' ] );

		$revisions = wp_get_post_revisions( $post->ID );
		$latest    = reset( $revisions );
		$snapshot  = get_metadata( 'post', $latest->ID, Meta_Changes::SNAPSHOT_META, true );

		$this->assertSame( [ $news => 'News' ], $snapshot['terms']['category'] );
		$this->assertSame( '', get_post_meta( $post->ID, Meta_Changes::SNAPSHOT_META, true ), 'The snapshot belongs on the revision, not the post.' );
	}

	public function test_category_only_change_is_in_the_digest(): void {
		$uncategorized = (int) get_option( 'default_category' );
		$post          = $this->old_post();
		$news          = self::factory()->category->create( [ 'name' => 'News' ] );

		wp_update_post(
			[
				'ID'            => $post->ID,
				'post_category' => [ $news ],
			]
		);

		$entry = $this->entry_for( $post->ID );

		$this->assertNotNull( $entry, 'A category change alone should make an entry.' );
		$this->assertSame( '', $entry['rendered'], 'The content did not change.' );

		$change = $this->find( $entry['meta_changes'], 'terms', 'category' );
		$this->assertSame( [ 'News' ], $change['added'] );
		$this->assertSame( [ get_cat_name( $uncategorized ) ], $change['removed'] );
		$this->assertSame( 'Categories', $change['label'] );
	}

	public function test_first_edit_of_a_post_created_published_shows_its_term_change(): void {
		$events = self::factory()->category->create( [ 'name' => 'Events' ] );
		$news   = self::factory()->category->create( [ 'name' => 'News' ] );
		$post   = self::post_factory(
			[
				'post_type'     => 'post',
				'post_content'  => 'Hello.',
				'post_category' => [ $events ],
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) ),
			]
		);
		$this->assertSame( [], wp_get_post_revisions( $post->ID ), 'Precondition: no revision on create.' );

		wp_update_post(
			[
				'ID'            => $post->ID,
				'post_content'  => 'Hello again.',
				'post_category' => [ $news ],
			]
		);

		$change = $this->find( $this->entry_for( $post->ID )['meta_changes'], 'terms', 'category' );
		$this->assertSame( [ 'News' ], $change['added'], 'The baseline snapshot holds the terms from before the edit.' );
		$this->assertSame( [ 'Events' ], $change['removed'] );
	}

	public function test_tags_are_tracked(): void {
		$post = $this->old_post();

		wp_update_post(
			[
				'ID'         => $post->ID,
				'tags_input' => [ 'launch' ],
			]
		);

		$change = $this->find( $this->entry_for( $post->ID )['meta_changes'], 'terms', 'post_tag' );
		$this->assertSame( [ 'launch' ], $change['added'] );
		$this->assertSame( [], $change['removed'] );
	}

	public function test_featured_image_change_is_in_the_digest(): void {
		$old_image = self::factory()->attachment->create( [ 'post_title' => 'Old banner', 'post_mime_type' => 'image/jpeg' ] );
		$new_image = self::factory()->attachment->create( [ 'post_title' => 'New banner', 'post_mime_type' => 'image/jpeg' ] );
		$post      = self::post_factory(
			[
				'post_type' => 'post',
				'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) ),
			]
		);
		update_post_meta( $post->ID, '_thumbnail_id', $old_image );
		$this->save_backdated_revision( $post->ID );

		update_post_meta( $post->ID, '_thumbnail_id', $new_image );
		wp_update_post( [ 'ID' => $post->ID ] );

		$change = $this->find( $this->entry_for( $post->ID )['meta_changes'], 'featured_image', '_thumbnail_id' );
		$this->assertSame( 'Old banner', $change['before'] );
		$this->assertSame( 'New banner', $change['after'] );
	}

	public function test_registered_revisioned_meta_is_tracked(): void {
		if ( version_compare( get_bloginfo( 'version' ), '6.4', '<' ) ) {
			$this->markTestSkipped( 'revisions_enabled needs WordPress 6.4.' );
		}

		register_post_meta(
			'post',
			'subtitle',
			[
				'single'            => true,
				'type'              => 'string',
				'show_in_rest'      => true,
				'revisions_enabled' => true,
			]
		);
		$post = $this->old_post();
		update_post_meta( $post->ID, 'subtitle', 'First' );
		$this->save_backdated_revision( $post->ID );

		update_post_meta( $post->ID, 'subtitle', 'Second' );
		wp_update_post( [ 'ID' => $post->ID ] );

		$change = $this->find( $this->entry_for( $post->ID )['meta_changes'], 'meta', 'subtitle' );
		$this->assertSame( 'First', $change['before'] );
		$this->assertSame( 'Second', $change['after'] );
	}

	public function test_protected_and_unregistered_meta_is_not_tracked_by_default(): void {
		if ( version_compare( get_bloginfo( 'version' ), '6.4', '<' ) ) {
			$this->markTestSkipped( 'revisions_enabled needs WordPress 6.4.' );
		}

		register_post_meta(
			'post',
			'_secret',
			[
				'single'            => true,
				'type'              => 'string',
				'show_in_rest'      => true,
				'revisions_enabled' => true,
				'auth_callback'     => '__return_true',
			]
		);

		$keys = Meta_Changes::get_tracked_meta_keys( 'post' );

		$this->assertNotContains( '_secret', $keys );
		$this->assertNotContains( 'footnotes', $keys );
		$this->assertNotContains( '_edit_lock', $keys );
	}

	public function test_meta_keys_can_be_added_with_a_filter(): void {
		$filter = static function ( array $keys, string $post_type ): array {
			return 'post' === $post_type ? array_merge( $keys, [ 'price' ] ) : $keys;
		};
		add_filter( 'revisions_digest_tracked_meta_keys', $filter, 10, 2 );

		$post = $this->old_post();
		update_post_meta( $post->ID, 'price', '10' );
		$this->save_backdated_revision( $post->ID );
		update_post_meta( $post->ID, 'price', '12' );
		wp_update_post( [ 'ID' => $post->ID ] );

		$entry = $this->entry_for( $post->ID );
		remove_filter( 'revisions_digest_tracked_meta_keys', $filter, 10 );

		$change = $this->find( $entry['meta_changes'], 'meta', 'price' );
		$this->assertSame( 'changed from "10" to "12"', Meta_Changes::describe( $change ) );
	}

	public function test_taxonomies_can_be_removed_with_a_filter(): void {
		add_filter( 'revisions_digest_tracked_taxonomies', '__return_empty_array' );

		$post = $this->old_post();
		wp_update_post(
			[
				'ID'         => $post->ID,
				'tags_input' => [ 'launch' ],
			]
		);

		$entry = $this->entry_for( $post->ID );
		remove_filter( 'revisions_digest_tracked_taxonomies', '__return_empty_array' );

		$this->assertNull( $entry, 'An untracked change saves no revision.' );
	}

	public function test_private_taxonomies_are_not_tracked(): void {
		register_taxonomy( 'internal_flag', 'post', [ 'public' => false ] );

		$this->assertNotContains( 'internal_flag', Meta_Changes::get_tracked_taxonomies( 'post' ) );
		$this->assertContains( 'category', Meta_Changes::get_tracked_taxonomies( 'post' ) );

		unregister_taxonomy( 'internal_flag' );
	}

	public function test_no_changes_reported_without_an_earlier_snapshot(): void {
		$post = $this->old_post();
		$revisions = wp_get_post_revisions( $post->ID );
		delete_metadata( 'post', reset( $revisions )->ID, Meta_Changes::SNAPSHOT_META );

		$news = self::factory()->category->create( [ 'name' => 'News' ] );
		wp_update_post(
			[
				'ID'            => $post->ID,
				'post_content'  => 'Changed.',
				'post_category' => [ $news ],
			]
		);

		$entry = $this->entry_for( $post->ID );
		$this->assertNotNull( $entry );
		$this->assertSame( [], $entry['meta_changes'], 'A revision saved before tracking started tells nothing about terms.' );
	}

	public function test_unchanged_save_does_not_add_a_revision(): void {
		$post   = $this->old_post();
		$before = count( wp_get_post_revisions( $post->ID ) );

		wp_update_post( [ 'ID' => $post->ID ] );

		$this->assertCount( $before, wp_get_post_revisions( $post->ID ) );
	}

	public function test_renamed_term_is_not_a_change(): void {
		$news = self::factory()->category->create( [ 'name' => 'News' ] );
		$post = $this->old_post( [ 'post_category' => [ $news ] ] );
		$before = count( wp_get_post_revisions( $post->ID ) );

		wp_update_term( $news, 'category', [ 'name' => 'Updates' ] );
		wp_update_post( [ 'ID' => $post->ID ] );

		$this->assertCount( $before, wp_get_post_revisions( $post->ID ) );
	}

	public function test_widget_email_and_rest_show_the_changes(): void {
		$post = $this->old_post();
		$news = self::factory()->category->create( [ 'name' => 'News & Events' ] );
		wp_update_post(
			[
				'ID'            => $post->ID,
				'post_category' => [ $news ],
			]
		);
		Digest::flush_cache();
		$changes = ( new Digest() )->get_changes();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		ob_start();
		\RevisionsDigest\render_widget_content( $changes );
		$widget = (string) ob_get_clean();

		$this->assertStringContainsString( '<h4>Terms, featured image and fields</h4>', $widget );
		$this->assertStringContainsString( '<strong>Categories:</strong> added News &amp; Events', $widget );
		$this->assertStringNotContainsString( '&amp;amp;', $widget );

		$email = \RevisionsDigest\get_email_content( $changes );
		$this->assertStringContainsString( '<h3>Terms, featured image and fields</h3>', $email );

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$data = $wp_rest_server->dispatch( new \WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();
		$item = null;
		foreach ( $data['changes'] as $candidate ) {
			if ( $post->ID === $candidate['post_id'] ) {
				$item = $candidate;
			}
		}

		$this->assertNotNull( $item );
		$this->assertSame( 'terms', $item['meta_changes'][0]['kind'] );
		$this->assertSame( 'category', $item['meta_changes'][0]['key'] );
		$this->assertStringStartsWith( 'added News & Events', $item['meta_changes'][0]['description'] );
	}

	public function test_description_mentions_other_changes(): void {
		$post = $this->old_post();
		wp_update_post(
			[
				'ID'         => $post->ID,
				'tags_input' => [ 'launch' ],
			]
		);
		Digest::flush_cache();

		$grouped     = ( new Digest() )->get_grouped_changes();
		$description = '';
		foreach ( $grouped as $group ) {
			if ( $post->ID === $group['changes'][0]['post_id'] ) {
				$description = $group['description'];
			}
		}

		$this->assertStringContainsString( 'changed terms, the featured image or custom fields', $description );
	}

	private function opt_out(): void {
		remove_filter( 'revisions_digest_revision_on_meta_change', '__return_true' );
	}

	private function keep_revisions( int $count ): void {
		add_filter(
			'wp_revisions_to_keep',
			static function () use ( $count ): int {
				return $count;
			}
		);
	}

	public function test_by_default_a_term_only_save_writes_no_revision(): void {
		$this->opt_out();
		$post   = $this->old_post();
		$before = count( wp_get_post_revisions( $post->ID ) );

		wp_update_post(
			[
				'ID'         => $post->ID,
				'tags_input' => [ 'launch' ],
			]
		);

		$this->assertCount( $before, wp_get_post_revisions( $post->ID ) );
		$this->assertNull( $this->entry_for( $post->ID ) );
	}

	public function test_by_default_a_term_change_saved_with_a_content_edit_is_reported(): void {
		$this->opt_out();
		$post = $this->old_post();
		$news = self::factory()->category->create( [ 'name' => 'News' ] );

		wp_update_post(
			[
				'ID'            => $post->ID,
				'post_content'  => 'Hello again.',
				'post_category' => [ $news ],
			]
		);

		$change = $this->find( $this->entry_for( $post->ID )['meta_changes'], 'terms', 'category' );
		$this->assertSame( [ 'News' ], $change['added'] );
	}

	public function test_by_default_a_term_change_before_a_content_edit_is_reported(): void {
		$this->opt_out();
		$post = $this->old_post();

		wp_update_post(
			[
				'ID'         => $post->ID,
				'tags_input' => [ 'launch' ],
			]
		);
		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Hello again.',
			]
		);

		$entry = $this->entry_for( $post->ID );
		$this->assertStringContainsString( 'again', $entry['rendered'] );
		$this->assertSame( [ 'launch' ], $this->find( $entry['meta_changes'], 'terms', 'post_tag' )['added'] );
	}

	/**
	 * Under a revision limit, term-only saves must not push out the content
	 * revisions the diff is built from.
	 */
	public function test_by_default_term_only_saves_keep_content_revisions_under_a_limit(): void {
		$this->opt_out();
		$this->keep_revisions( 3 );
		$post = $this->old_post();

		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Hello again.',
			]
		);
		foreach ( [ 'A', 'B', 'C' ] as $name ) {
			wp_update_post(
				[
					'ID'            => $post->ID,
					'post_category' => [ self::factory()->category->create( [ 'name' => $name ] ) ],
				]
			);
		}

		$entry = $this->entry_for( $post->ID );
		$this->assertSame( 'Hello.', $entry['earliest']->post_content );
		$this->assertStringContainsString( 'again', $entry['rendered'] );
	}

	/**
	 * Opted in, each term-only save is a revision, so a low limit drops the
	 * oldest ones. The trade-off is documented; this pins it.
	 */
	public function test_opted_in_term_only_saves_count_towards_the_revision_limit(): void {
		$this->keep_revisions( 3 );
		$post = $this->old_post();

		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Hello again.',
			]
		);
		foreach ( [ 'A', 'B', 'C' ] as $name ) {
			wp_update_post(
				[
					'ID'            => $post->ID,
					'post_category' => [ self::factory()->category->create( [ 'name' => $name ] ) ],
				]
			);
		}

		$entry = $this->entry_for( $post->ID );
		$this->assertCount( 3, wp_get_post_revisions( $post->ID ) );
		$this->assertSame( 'Hello again.', $entry['earliest']->post_content, 'The content edit was pushed out of the kept revisions.' );
		$this->assertSame( [ 'C' ], $this->find( $entry['meta_changes'], 'terms', 'category' )['added'] );
	}

	public function test_registering_a_taxonomy_does_not_make_a_no_op_save_a_change(): void {
		$post   = $this->old_post();
		$before = count( wp_get_post_revisions( $post->ID ) );

		register_taxonomy( 'genre', 'post', [ 'public' => true, 'show_ui' => true ] );
		wp_update_post( [ 'ID' => $post->ID ] );

		$this->assertCount( $before, wp_get_post_revisions( $post->ID ) );
	}

	public function test_tracking_a_new_meta_key_does_not_make_a_no_op_save_a_change(): void {
		$post = $this->old_post();
		update_post_meta( $post->ID, 'price', '10' );
		$before = count( wp_get_post_revisions( $post->ID ) );

		$filter = static function ( array $keys ): array {
			return array_merge( $keys, [ 'price' ] );
		};
		add_filter( 'revisions_digest_tracked_meta_keys', $filter );
		wp_update_post( [ 'ID' => $post->ID ] );
		remove_filter( 'revisions_digest_tracked_meta_keys', $filter );

		$this->assertCount( $before, wp_get_post_revisions( $post->ID ) );
	}

	public function test_unregistered_taxonomy_is_not_reported_as_removed(): void {
		register_taxonomy( 'genre', 'post', [ 'public' => true, 'show_ui' => true ] );
		$post = $this->old_post();
		wp_set_object_terms( $post->ID, [ 'jazz' ], 'genre' );
		$this->save_backdated_revision( $post->ID );

		unregister_taxonomy( 'genre' );
		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Hello again.',
			]
		);

		$this->assertNull( $this->find( $this->entry_for( $post->ID )['meta_changes'], 'terms', 'genre' ) );
	}

	public function test_long_values_are_shortened_for_display(): void {
		$text = Meta_Changes::describe(
			[
				'kind'   => 'meta',
				'before' => str_repeat( 'a', 500 ),
				'after'  => 'b',
			]
		);

		$this->assertSame( 'changed from "' . str_repeat( 'a', 200 ) . "\u{2026}" . '" to "b"', $text );
	}
}
