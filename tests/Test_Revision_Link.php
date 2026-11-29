<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

use function RevisionsDigest\enqueue_dashboard_assets;
use function RevisionsDigest\get_change_revision_url;
use function RevisionsDigest\get_email_content;
use function RevisionsDigest\render_widget_content;

/**
 * Link from a digest entry to the revisions screen.
 *
 * @group revision-link
 */
class Test_Revision_Link extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
	}

	public function tear_down(): void {
		// Reset here so a failed assertion cannot leak the server into later tests.
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Create a page edited within the last week.
	 *
	 * @return int Page ID.
	 */
	private function create_changed_page(): int {
		$page = self::post_factory(
			[
				'post_content'  => 'Original',
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
			]
		);

		wp_save_post_revision( $page->ID );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Updated',
			]
		);

		return $page->ID;
	}

	/**
	 * Render the widget content for the current user.
	 *
	 * @return string The widget markup.
	 */
	private function render_widget(): string {
		ob_start();
		render_widget_content( ( new Digest() )->get_changes() );

		return (string) ob_get_clean();
	}

	/**
	 * Create a user who can view the digest but cannot edit other people's pages.
	 *
	 * @return int User ID.
	 */
	private function create_restricted_viewer(): int {
		$user_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$user    = get_userdata( $user_id );
		$this->assertInstanceOf( \WP_User::class, $user );
		$user->add_cap( 'edit_pages' );

		return $user_id;
	}

	/**
	 * Fetch the digest changes over REST as the current user.
	 *
	 * @return array<mixed> The REST change items.
	 */
	private function get_rest_changes(): array {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$response = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertIsArray( $data['changes'] );

		return $data['changes'];
	}

	/**
	 * The revisions screen URL comparing a post's earliest and latest revisions.
	 *
	 * @param int $post_id Post ID.
	 * @return string The URL.
	 */
	private function range_url( int $post_id ): string {
		$revisions = array_keys( wp_get_post_revisions( $post_id ) );

		return admin_url( 'revision.php?from=' . end( $revisions ) . '&to=' . reset( $revisions ) );
	}

	/**
	 * Find the digest entry for a post.
	 *
	 * @param array<mixed> $changes Digest changes.
	 * @param int          $post_id Post ID.
	 * @return array<mixed> The entry.
	 */
	private function entry_for( array $changes, int $post_id ): array {
		foreach ( $changes as $change ) {
			if ( is_array( $change ) && ( $change['post_id'] ?? null ) === $post_id ) {
				return $change;
			}
		}

		$this->fail( 'No digest entry for post ' . $post_id );
	}

	/**
	 * The link compares the same two revisions the entry's diff spans.
	 */
	public function test_modified_entry_links_to_the_revision_range_of_its_diff(): void {
		$page_id = $this->create_changed_page();
		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => 'Updated again',
			]
		);

		$revisions = array_keys( wp_get_post_revisions( $page_id ) );
		$this->assertCount( 3, $revisions );

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page_id );

		$this->assertSame( $this->range_url( $page_id ), get_change_revision_url( $entry ) );
		$this->assertSame(
			admin_url( 'revision.php?from=' . end( $revisions ) . '&to=' . reset( $revisions ) ),
			get_change_revision_url( $entry )
		);
	}

	/**
	 * Revisions saved before the page went public are not in its diff, so the
	 * link must not open on them either.
	 */
	public function test_link_stays_at_or_above_the_public_revision_floor(): void {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_content' => 'Private draft',
			]
		);

		foreach ( [ 'Private draft two', 'Private draft three' ] as $content ) {
			wp_update_post(
				[
					'ID'           => $page_id,
					'post_content' => $content,
				]
			);
		}

		wp_publish_post( $page_id );

		foreach ( [ 'Public one', 'Public two' ] as $content ) {
			wp_update_post(
				[
					'ID'           => $page_id,
					'post_content' => $content,
				]
			);
		}

		$floor = get_post_meta( $page_id, Digest::PUBLIC_REVISION_META, true );
		$this->assertIsNumeric( $floor );
		$this->assertGreaterThan( 0, (int) $floor );

		$oldest = array_key_last( wp_get_post_revisions( $page_id ) );
		$this->assertLessThan( (int) $floor, $oldest, 'The draft revisions should sit below the floor.' );

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page_id );
		$url   = get_change_revision_url( $entry );
		$query = [];
		$parts = wp_parse_url( $url );
		$this->assertIsArray( $parts );
		$query_string = $parts['query'] ?? '';
		$this->assertIsString( $query_string );
		parse_str( $query_string, $query );

		$this->assertArrayHasKey( 'from', $query, $url );
		$this->assertArrayHasKey( 'to', $query, $url );
		$this->assertGreaterThanOrEqual( (int) $floor, (int) $query['from'] );
		$this->assertGreaterThan( (int) $query['from'], (int) $query['to'] );
	}

	/**
	 * Without an earlier revision to compare from, the link opens the latest revision.
	 */
	public function test_entry_without_earliest_revision_links_to_latest_revision(): void {
		$page_id = $this->create_changed_page();
		$latest  = array_key_first( wp_get_post_revisions( $page_id ) );
		$entry   = $this->entry_for( ( new Digest() )->get_changes(), $page_id );
		$single  = admin_url( 'revision.php?revision=' . $latest );

		$this->assertSame( $single, get_change_revision_url( array_merge( $entry, [ 'earliest' => null ] ) ) );
		$this->assertSame( $single, get_change_revision_url( array_merge( $entry, [ 'earliest' => $entry['latest'] ] ) ) );
		$this->assertSame( $single, get_change_revision_url( array_merge( $entry, [ 'earliest' => get_post( $page_id ) ] ) ) );
	}

	public function test_added_entry_has_no_revision_link(): void {
		$page  = self::post_factory( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ) ] );
		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page->ID );

		$this->assertSame( 'added', $entry['type'] );
		$this->assertSame( '', get_change_revision_url( $entry ) );
	}

	public function test_no_revision_link_without_edit_permission(): void {
		$page_id = $this->create_changed_page();
		$changes = ( new Digest() )->get_changes();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertSame( '', get_change_revision_url( $this->entry_for( $changes, $page_id ) ) );
	}

	public function test_widget_renders_revision_link(): void {
		$page_id = $this->create_changed_page();

		$this->assertStringContainsString(
			'<a href="' . esc_url( $this->range_url( $page_id ) ) . '" class="revisions-digest-edit-link revisions-digest-revision-link">Revisions</a>',
			$this->render_widget()
		);
	}

	public function test_rest_response_includes_revision_url(): void {
		$page_id = $this->create_changed_page();
		$entry   = $this->entry_for( $this->get_rest_changes(), $page_id );

		$this->assertSame( $this->range_url( $page_id ), $entry['revision_url'] );
	}

	public function test_widget_renders_edit_link(): void {
		$this->create_changed_page();

		$this->assertStringContainsString( 'class="revisions-digest-edit-link">Edit</a>', $this->render_widget() );
	}

	/**
	 * An entry for a page the viewer cannot edit gets no Edit link, rather
	 * than one with an empty href.
	 */
	public function test_widget_omits_edit_link_without_edit_permission(): void {
		$this->create_changed_page();

		wp_set_current_user( $this->create_restricted_viewer() );

		$output = $this->render_widget();

		$this->assertStringContainsString( 'activity-block', $output );
		$this->assertStringNotContainsString( 'revisions-digest-edit-link', $output );
		$this->assertStringNotContainsString( 'href=""', $output );
	}

	/**
	 * A user who can view the digest but cannot edit this page gets no link.
	 *
	 * The digest already drops entries the viewer cannot edit, so the helper's
	 * own check is a second line of defence: it is exercised here on the
	 * unfiltered changes.
	 */
	public function test_viewer_who_cannot_edit_the_page_gets_no_revision_link(): void {
		$page_id = $this->create_changed_page();

		wp_set_current_user( $this->create_restricted_viewer() );

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $page_id );
		$this->assertSame( '', get_change_revision_url( $entry ) );

		$output = $this->render_widget();
		$this->assertStringContainsString( 'activity-block', $output );
		$this->assertStringNotContainsString( 'revisions-digest-revision-link', $output );
		$this->assertStringNotContainsString( 'revision.php', $output );

		$this->assertStringNotContainsString( 'revision.php', (string) wp_json_encode( $this->get_rest_changes() ) );
	}

	public function test_rest_response_has_null_revision_url_for_added_entry(): void {
		$page  = self::post_factory( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ) ] );
		$entry = $this->entry_for( $this->get_rest_changes(), $page->ID );

		$this->assertNull( $entry['revision_url'] );
	}

	/**
	 * A digest cached while an editor was viewing must not hand the editor's
	 * revision URL to a user who cannot edit the post.
	 *
	 * @group cache
	 */
	public function test_cached_digest_does_not_leak_revision_url(): void {
		$page_id = $this->create_changed_page();

		// Prime the cache as the editor.
		$digest = new Digest();
		$digest->get_changes();
		$this->assertIsArray( get_transient( $digest->get_cache_key() ) );
		$this->assertNotNull( $this->entry_for( $this->get_rest_changes(), $page_id )['revision_url'] );

		wp_set_current_user( $this->create_restricted_viewer() );

		$this->assertStringNotContainsString( 'revision.php', (string) wp_json_encode( $this->get_rest_changes() ) );
		$this->assertStringNotContainsString( 'revision.php', $this->render_widget() );
	}

	/**
	 * Emails link to the public post only. They are built without a logged-in
	 * recipient, so they carry no admin links, the revisions link included.
	 */
	public function test_subscription_email_has_no_revision_link(): void {
		$page_id = $this->create_changed_page();
		$changes = ( new Digest() )->get_changes();
		$this->assertNotSame( '', get_change_revision_url( $this->entry_for( $changes, $page_id ) ) );

		$email = get_email_content( $changes );

		$this->assertStringContainsString( (string) get_permalink( $page_id ), $email );
		$this->assertStringNotContainsString( 'revision.php', $email );
	}

	/**
	 * The JS renderer translates its "Edit" and "Revisions" labels, so the
	 * widget script needs wp-i18n and its translations loaded.
	 */
	public function test_widget_script_loads_translations(): void {
		enqueue_dashboard_assets( 'index.php' );

		$script = wp_scripts()->registered['revisions-digest-widget'] ?? null;

		$this->assertInstanceOf( \_WP_Dependency::class, $script );
		$this->assertContains( 'wp-i18n', $script->deps );
		$this->assertSame( 'revisions-digest', $script->textdomain );

		wp_dequeue_script( 'revisions-digest-widget' );
		wp_deregister_script( 'revisions-digest-widget' );
	}

	/**
	 * The JS renderer's labels go through wp.i18n rather than being hardcoded English.
	 *
	 * @dataProvider data_widget_script_labels
	 *
	 * @param string $label The label.
	 */
	public function test_widget_script_translates_link_labels( string $label ): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/widget.js' );

		$this->assertMatchesRegularExpression( "/__\\(\\s*'" . $label . "',\\s*'revisions-digest'\\s*\\)/", $source );
		$this->assertStringNotContainsString( '>' . $label . '</a>', $source );
	}

	/**
	 * Data provider for the link labels the JS renderer prints.
	 *
	 * @return array<string, array{string}>
	 */
	public static function data_widget_script_labels(): array {
		return [
			'edit'      => [ 'Edit' ],
			'revisions' => [ 'Revisions' ],
		];
	}
}
