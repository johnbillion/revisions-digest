<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;

/**
 * Posts that had no revisions before their first edit, and the wording of
 * added and removed entries.
 *
 * WordPress saves no revision when a post is created published in one go
 * (WP-CLI, the REST API, importers), only on later updates.
 *
 * @group first-edit
 */
class Test_First_Edit extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
	}

	private function entry_for( array $changes, int $post_id ): ?array {
		foreach ( $changes as $change ) {
			if ( (int) ( $change['post_id'] ?? 0 ) === $post_id ) {
				return $change;
			}
		}
		return null;
	}

	private function old_page( array $args = [] ): \WP_Post {
		return self::post_factory(
			array_merge(
				[
					'post_title'   => 'Shipping Policy',
					'post_content' => 'Orders ship within a week.',
					'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-20 days' ) ),
				],
				$args
			)
		);
	}

	public function test_first_edit_of_post_without_revisions_is_in_the_digest(): void {
		$page   = $this->old_page();
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->assertSame( [], wp_get_post_revisions( $page->ID ), 'Precondition: no revision on create.' );

		wp_set_current_user( $editor );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Orders ship within two business days.',
			]
		);

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page->ID );

		$this->assertNotNull( $entry, 'An edit made in the period should be in the digest.' );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'Orders ship within a week.', $entry['earliest']->post_content );
		$this->assertSame( 'Orders ship within two business days.', $entry['latest']->post_content );
		$this->assertStringContainsString( 'business', $entry['rendered'] );
		$this->assertSame( [ $editor ], $entry['authors'] );
	}

	public function test_baseline_revision_keeps_the_original_author_and_date(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$page   = $this->old_page( [ 'post_author' => $author ] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Changed.',
			]
		);

		$revisions = array_values( wp_get_post_revisions( $page->ID, [ 'order' => 'ASC' ] ) );

		$this->assertCount( 2, $revisions );
		$this->assertSame( $author, (int) $revisions[0]->post_author );
		$this->assertSame( $page->post_modified_gmt, $revisions[0]->post_modified_gmt );
		$this->assertSame( 'Orders ship within a week.', $revisions[0]->post_content );
	}

	public function test_baseline_revision_keeps_the_revisioned_meta_from_before_the_edit(): void {
		if ( ! function_exists( 'wp_post_revision_meta_keys' ) ) {
			$this->markTestSkipped( 'Revisioned meta needs WordPress 6.4.' );
		}

		register_post_meta(
			'page',
			'subtitle',
			[
				'single'            => true,
				'type'              => 'string',
				'revisions_enabled' => true,
			]
		);
		$page = $this->old_page();
		update_post_meta( $page->ID, 'subtitle', 'OLD' );

		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Changed.',
				'meta_input'   => [ 'subtitle' => 'NEW' ],
			]
		);
		unregister_post_meta( 'page', 'subtitle' );

		$revisions = array_values( wp_get_post_revisions( $page->ID, [ 'order' => 'ASC' ] ) );

		$this->assertCount( 2, $revisions );
		$this->assertSame( 'Orders ship within a week.', $revisions[0]->post_content );
		$this->assertSame( 'OLD', get_metadata( 'post', $revisions[0]->ID, 'subtitle', true ), 'The baseline holds the meta that went with its content.' );
		$this->assertSame( 'NEW', get_metadata( 'post', $revisions[1]->ID, 'subtitle', true ) );
	}

	/**
	 * A post published in the period and edited after shows as an edit,
	 * diffed from what was published, so later edits keep their author.
	 */
	public function test_post_created_published_in_the_period_then_edited_is_an_edit(): void {
		$page   = self::post_factory(
			[
				'post_title'   => 'Holiday Hours',
				'post_content' => 'Closed on the 25th.',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
			]
		);
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Closed on the 25th and 26th.',
			]
		);

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page->ID );

		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'Closed on the 25th.', $entry['earliest']->post_content );
		$this->assertSame( [ $editor ], $entry['authors'] );
	}

	public function test_draft_published_in_the_period_then_edited_is_an_edit(): void {
		$draft = self::post_factory(
			[
				'post_status'  => 'draft',
				'post_content' => 'Draft text.',
			]
		);
		wp_update_post(
			[
				'ID'           => $draft->ID,
				'post_content' => 'Published text.',
				'post_status'  => 'publish',
			]
		);
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		wp_update_post(
			[
				'ID'           => $draft->ID,
				'post_content' => 'Edited text.',
			]
		);

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $draft->ID );

		$this->assertSame( 'modified', $entry['type'] );
		$this->assertSame( 'Published text.', $entry['earliest']->post_content, 'The diff starts at what was published, not the draft.' );
		$this->assertSame( [ $editor ], $entry['authors'] );
	}

	public function test_title_and_excerpt_only_first_edit_is_in_the_digest(): void {
		$page = $this->old_page( [ 'post_title' => 'Team Handbook' ] );

		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_excerpt' => 'How the team works.',
			]
		);

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page->ID );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertStringContainsString( 'How the team works.', $entry['excerpt_rendered'] );
	}

	public function test_only_one_baseline_revision_is_saved(): void {
		$page = $this->old_page();

		wp_update_post( [ 'ID' => $page->ID, 'post_content' => 'Second.' ] );
		wp_update_post( [ 'ID' => $page->ID, 'post_content' => 'Third.' ] );

		$this->assertCount( 3, wp_get_post_revisions( $page->ID ) );
	}

	public function test_no_baseline_when_nothing_changed(): void {
		$page = $this->old_page();

		wp_update_post( [ 'ID' => $page->ID ] );

		$this->assertNull( $this->entry_for( ( new Digest() )->get_changes(), $page->ID ) );
	}

	public function test_no_baseline_for_drafts(): void {
		$draft = self::post_factory(
			[
				'post_status'  => 'draft',
				'post_content' => 'Draft text.',
			]
		);

		wp_update_post( [ 'ID' => $draft->ID, 'post_content' => 'More draft text.' ] );

		foreach ( wp_get_post_revisions( $draft->ID ) as $revision ) {
			$this->assertNotSame( 'Draft text.', $revision->post_content, 'Unpublished content must not be stored as a baseline.' );
		}
	}

	public function test_no_baseline_for_password_protected_posts(): void {
		$page = $this->old_page( [ 'post_password' => 'secret' ] );

		wp_update_post( [ 'ID' => $page->ID, 'post_content' => 'Changed.' ] );

		foreach ( wp_get_post_revisions( $page->ID ) as $revision ) {
			$this->assertNotSame( 'Orders ship within a week.', $revision->post_content );
		}
	}

	public function test_no_baseline_for_post_types_outside_the_digest(): void {
		$post = self::post_factory(
			[
				'post_type'    => 'post',
				'post_content' => 'A post.',
			]
		);

		wp_update_post( [ 'ID' => $post->ID, 'post_content' => 'A changed post.' ] );

		$this->assertCount( 1, wp_get_post_revisions( $post->ID ) );
	}

	public function test_no_baseline_when_revisions_are_disabled(): void {
		$page = $this->old_page();
		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		wp_update_post( [ 'ID' => $page->ID, 'post_content' => 'Changed.' ] );

		remove_filter( 'wp_revisions_to_keep', '__return_zero' );
		$this->assertSame( [], wp_get_post_revisions( $page->ID ) );
	}

	public function test_added_entry_is_not_described_as_changed(): void {
		$author = self::factory()->user->create(
			[
				'role'         => 'editor',
				'display_name' => 'Grace Hopper',
			]
		);
		$page   = self::post_factory(
			[
				'post_title'  => 'Holiday Hours',
				'post_author' => $author,
			]
		);
		wp_set_current_user( $author );

		$changes = ( new Digest() )->get_changes();
		$this->assertSame( 'added', $this->entry_for( $changes, $page->ID )['type'] );

		ob_start();
		\RevisionsDigest\render_widget_content( $changes );
		$widget = (string) ob_get_clean();

		$this->assertStringContainsString( '<summary>New content by Grace Hopper <time', $widget );
		$this->assertStringNotContainsString( 'Changed by', $widget );

		$email = \RevisionsDigest\get_email_content( $changes );
		$this->assertStringContainsString( 'New content by Grace Hopper', $email );
		$this->assertStringNotContainsString( 'Changed by', $email );
	}

	public function test_removed_entry_is_not_described_as_changed(): void {
		$author = self::factory()->user->create(
			[
				'role'         => 'editor',
				'display_name' => 'Grace Hopper',
			]
		);
		$page   = $this->old_page( [ 'post_author' => $author ] );
		wp_trash_post( $page->ID );
		wp_set_current_user( $author );

		$changes = ( new Digest() )->get_changes();
		$this->assertSame( 'removed', $this->entry_for( $changes, $page->ID )['type'] );

		ob_start();
		\RevisionsDigest\render_widget_content( $changes );
		$widget = (string) ob_get_clean();

		$this->assertStringContainsString( '<summary>Removed content by Grace Hopper <time', $widget );
		$this->assertStringNotContainsString( 'Changed by', $widget );
	}
}
