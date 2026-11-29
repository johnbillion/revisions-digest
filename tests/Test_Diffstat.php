<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

use function RevisionsDigest\get_change_diffstat;
use function RevisionsDigest\render_widget_content;

/**
 * Added / removed line counts for digest entries.
 *
 * @group diffstat
 */
class Test_Diffstat extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Create a page whose latest revision differs from an older one.
	 *
	 * The page is backdated so it shows up as modified, not as newly added.
	 *
	 * @param array<string, string> $old Post fields for the older revision.
	 * @param array<string, string> $new Post fields for the newer revision.
	 * @return int Page ID.
	 */
	private function create_modified_page( array $old, array $new ): int {
		$page = self::post_factory(
			array_merge(
				[
					'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
					'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
				],
				$old
			)
		);

		wp_save_post_revision( $page->ID );
		wp_update_post( array_merge( [ 'ID' => $page->ID ], $new ) );

		return $page->ID;
	}

	/**
	 * Create a page whose content went from two lines to three, one of them reworded.
	 *
	 * @return int Page ID.
	 */
	private function create_changed_page(): int {
		return $this->create_modified_page(
			[ 'post_content' => "First line\nSecond line" ],
			[ 'post_content' => "First line\nSecond line reworded\nThird line" ]
		);
	}

	/**
	 * Get the line counts for the only change in the digest.
	 *
	 * @return array{added: int, removed: int} Line counts.
	 */
	private function get_only_diffstat(): array {
		$changes = ( new Digest() )->get_changes();

		$this->assertCount( 1, $changes );

		return get_change_diffstat( $changes[0] );
	}

	/**
	 * A reworded line counts as one addition plus one deletion.
	 */
	public function test_counts_added_and_removed_lines(): void {
		$this->create_changed_page();

		$this->assertSame(
			[
				'added'   => 2,
				'removed' => 1,
			],
			$this->get_only_diffstat()
		);
	}

	/**
	 * Title and excerpt changes are part of the totals.
	 */
	public function test_counts_title_and_excerpt_changes(): void {
		$this->create_modified_page(
			[
				'post_title'   => 'Old title',
				'post_excerpt' => 'Old excerpt',
				'post_content' => 'Unchanged content',
			],
			[
				'post_title'   => 'New title',
				'post_excerpt' => 'New excerpt',
			]
		);

		$this->assertSame(
			[
				'added'   => 2,
				'removed' => 2,
			],
			$this->get_only_diffstat()
		);
	}

	/**
	 * An empty field has no lines, so filling it in removes nothing.
	 */
	public function test_filling_an_empty_excerpt_is_not_a_deletion(): void {
		$this->create_modified_page(
			[
				'post_excerpt' => '',
				'post_content' => 'Unchanged content',
			],
			[ 'post_excerpt' => 'A new excerpt' ]
		);

		$this->assertSame(
			[
				'added'   => 1,
				'removed' => 0,
			],
			$this->get_only_diffstat()
		);
	}

	/**
	 * Clearing a field adds nothing.
	 */
	public function test_clearing_an_excerpt_is_not_an_addition(): void {
		$this->create_modified_page(
			[
				'post_excerpt' => 'Old excerpt',
				'post_content' => 'Unchanged content',
			],
			[ 'post_excerpt' => '' ]
		);

		$this->assertSame(
			[
				'added'   => 0,
				'removed' => 1,
			],
			$this->get_only_diffstat()
		);
	}

	/**
	 * Whitespace-only lines render as diff rows, so they are counted.
	 */
	public function test_whitespace_only_lines_are_counted(): void {
		$this->create_modified_page(
			[ 'post_content' => 'First line' ],
			[ 'post_content' => "First line\n \nSecond line\n\t\nThird line" ]
		);

		$changes = ( new Digest() )->get_changes();
		$this->assertCount( 1, $changes );
		$this->assertSame( 4, substr_count( $changes[0]['rendered'], 'diff-addedline' ) );

		$this->assertSame(
			[
				'added'   => 4,
				'removed' => 0,
			],
			$this->get_only_diffstat()
		);
	}

	/**
	 * Post text that mentions the diff table's class names does not change the counts.
	 */
	public function test_diff_class_names_in_content_are_not_counted(): void {
		$this->create_modified_page(
			[ 'post_content' => "Use the diff-addedline class\nand diff-deletedline too\nLine three" ],
			[ 'post_content' => "Use the diff-addedline class\nand diff-deletedline too\nLine 3" ]
		);

		$this->assertSame(
			[
				'added'   => 1,
				'removed' => 1,
			],
			$this->get_only_diffstat()
		);
	}

	/**
	 * Added content has no diff, so it has no counts.
	 */
	public function test_added_entry_counts_nothing(): void {
		self::post_factory( [ 'post_content' => "Line one\nLine two" ] );

		$changes = ( new Digest() )->get_changes();

		$this->assertCount( 1, $changes );
		$this->assertSame( 'added', $changes[0]['type'] );
		$this->assertSame(
			[
				'added'   => 0,
				'removed' => 0,
			],
			get_change_diffstat( $changes[0] )
		);
	}

	/**
	 * Entries cached before the counts existed have no count keys.
	 */
	public function test_entry_without_stored_counts_counts_nothing(): void {
		$this->assertSame(
			[
				'added'   => 0,
				'removed' => 0,
			],
			get_change_diffstat( [ 'rendered' => "<td class='diff-addedline'>New</td>" ] )
		);
	}

	/**
	 * The counts are part of the cached payload.
	 *
	 * @group cache
	 */
	public function test_counts_survive_the_cache(): void {
		$this->create_changed_page();

		$digest = new Digest();
		$digest->get_changes();

		$stored = get_transient( $digest->get_cache_key() );
		$this->assertIsArray( $stored );
		$this->assertSame( 2, $stored[0]['lines_added'] );
		$this->assertSame( 1, $stored[0]['lines_removed'] );

		$this->assertSame(
			[
				'added'   => 2,
				'removed' => 1,
			],
			$this->get_only_diffstat()
		);
	}

	public function test_widget_renders_diffstat_only_when_there_are_line_changes(): void {
		$this->create_changed_page();
		self::post_factory( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ) ] );

		ob_start();
		render_widget_content( ( new Digest() )->get_changes() );
		$output = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $output, 'revisions-digest-diffstat' ) );
		$this->assertStringContainsString( '<span class="revisions-digest-added">2 lines added</span>', $output );
		$this->assertStringContainsString( '<span class="revisions-digest-removed">1 line removed</span>', $output );
	}

	/**
	 * A side with no lines is left out, so "0 lines removed" is never shown.
	 */
	public function test_widget_omits_a_side_with_no_lines(): void {
		$this->create_modified_page(
			[ 'post_content' => 'First line' ],
			[ 'post_content' => "First line\nSecond line" ]
		);

		ob_start();
		render_widget_content( ( new Digest() )->get_changes() );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<span class="revisions-digest-added">1 line added</span>', $output );
		$this->assertStringNotContainsString( 'revisions-digest-removed', $output );
	}

	/**
	 * A change that only removes lines shows no additions.
	 */
	public function test_widget_omits_additions_when_lines_are_only_removed(): void {
		$this->create_modified_page(
			[ 'post_content' => "First line\nSecond line" ],
			[ 'post_content' => 'First line' ]
		);

		ob_start();
		render_widget_content( ( new Digest() )->get_changes() );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<span class="revisions-digest-removed">1 line removed</span>', $output );
		$this->assertStringNotContainsString( 'revisions-digest-added', $output );
	}

	/**
	 * A widget rendered from entries cached before the upgrade shows no counts and raises no notice.
	 */
	public function test_widget_renders_entry_without_stored_counts(): void {
		$this->create_changed_page();

		$changes = ( new Digest() )->get_changes();
		unset( $changes[0]['lines_added'], $changes[0]['lines_removed'] );

		ob_start();
		render_widget_content( $changes );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<summary>', $output );
		$this->assertStringNotContainsString( 'revisions-digest-diffstat', $output );
	}

	public function test_rest_response_includes_line_counts(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->create_changed_page();

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();

		$this->assertSame( 2, $data['changes'][0]['lines_added'] );
		$this->assertSame( 1, $data['changes'][0]['lines_removed'] );
	}

	public function test_rest_schema_describes_line_counts(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertIsArray( $data );

		$properties = $data['schema']['properties']['changes']['items']['properties'];

		foreach ( [ 'lines_added', 'lines_removed' ] as $field ) {
			$this->assertSame( 'integer', $properties[ $field ]['type'] );
			$this->assertSame( 0, $properties[ $field ]['minimum'] );
		}
	}

	/**
	 * With several revisions in the period, the counts compare the first and last.
	 */
	public function test_counts_span_several_revisions(): void {
		$page_id = $this->create_modified_page(
			[ 'post_content' => "First line\nSecond line" ],
			[ 'post_content' => "First line\nSecond line reworded" ]
		);

		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => "First line\nSecond line reworded\nThird line",
			]
		);
		Digest::flush_cache();

		$this->assertSame(
			[
				'added'   => 2,
				'removed' => 1,
			],
			$this->get_only_diffstat()
		);
	}

	/**
	 * Grouped REST responses carry the same counts.
	 *
	 * @dataProvider data_groupings
	 *
	 * @param string $group_by Grouping to request.
	 */
	public function test_grouped_rest_response_includes_line_counts( string $group_by ): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->create_changed_page();

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_param( 'group_by', $group_by );
		$data = $wp_rest_server->dispatch( $request )->get_data();

		$this->assertCount( 1, $data['changes'] );
		$this->assertSame( 2, $data['changes'][0]['lines_added'] );
		$this->assertSame( 1, $data['changes'][0]['lines_removed'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function data_groupings(): array {
		return [
			'by date' => [ Digest::GROUP_BY_DATE ],
			'by user' => [ Digest::GROUP_BY_USER ],
		];
	}
}
