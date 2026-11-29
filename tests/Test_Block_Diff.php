<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Block_Diff;
use RevisionsDigest\Digest;

/**
 * @group block-diff
 */
class Test_Block_Diff extends TestCase {

	public function tear_down(): void {
		remove_all_filters( 'revisions_digest_block_diffs' );
		remove_all_filters( 'revisions_digest_block_diff_max_blocks' );
		parent::tear_down();
	}

	private static function paragraph( string $text, array $attrs = [] ): string {
		$json  = empty( $attrs ) ? '' : ' ' . wp_json_encode( $attrs );
		$class = isset( $attrs['align'] ) ? ' class="has-text-align-' . $attrs['align'] . '"' : '';

		return "<!-- wp:paragraph{$json} -->\n<p{$class}>{$text}</p>\n<!-- /wp:paragraph -->";
	}

	private static function image( string $src, array $attrs = [] ): string {
		$json  = empty( $attrs ) ? '' : ' ' . wp_json_encode( $attrs );
		$align = isset( $attrs['align'] ) ? ' align' . $attrs['align'] : '';

		return "<!-- wp:image{$json} -->\n<figure class=\"wp-block-image{$align}\"><img src=\"{$src}\" alt=\"\"/></figure>\n<!-- /wp:image -->";
	}

	private static function join( string ...$blocks ): string {
		return implode( "\n\n", $blocks );
	}

	public function test_content_without_blocks_is_not_handled(): void {
		$this->assertNull( Block_Diff::compare( "<p>One</p>\n<p>Two</p>", "<p>One</p>\n<p>Three</p>" ) );
		$this->assertNull( Block_Diff::render( 'Plain text', 'Other text' ) );
	}

	public function test_unchanged_blocks_give_no_changes(): void {
		$content = self::join( self::paragraph( 'One' ), self::paragraph( 'Two' ) );

		$this->assertSame( [], Block_Diff::compare( $content, $content ) );
		$this->assertSame( '', Block_Diff::render( $content, $content ) );
	}

	public function test_paragraph_edit_diffs_text_without_markup(): void {
		$before = self::join( self::paragraph( 'Intro stays.' ), self::paragraph( 'The quick brown fox.' ) );
		$after  = self::join( self::paragraph( 'Intro stays.' ), self::paragraph( 'The quick red fox.' ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'modified', $changes[0]['type'] );
		$this->assertSame( 'Paragraph', $changes[0]['label'] );
		$this->assertSame( [], $changes[0]['notes'] );
		$this->assertSame( [ 'The quick brown fox.' ], $changes[0]['before'] );
		$this->assertSame( [ 'The quick red fox.' ], $changes[0]['after'] );

		$rendered = Block_Diff::render( $before, $after );
		$this->assertStringContainsString( 'Paragraph changed', $rendered );
		$this->assertStringContainsString( 'diff-deletedline', $rendered );
		$this->assertStringContainsString( 'diff-addedline', $rendered );
		$this->assertStringNotContainsString( 'wp:paragraph', $rendered );
		$this->assertStringNotContainsString( '&lt;p&gt;', $rendered );
		$this->assertStringNotContainsString( 'Intro stays', $rendered );
	}

	public function test_attribute_change_is_described_in_words(): void {
		$before = self::image( 'https://example.org/a.jpg', [ 'align' => 'left' ] );
		$after  = self::image( 'https://example.org/a.jpg', [ 'align' => 'center' ] );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'modified', $changes[0]['type'] );
		$this->assertSame( 'Image', $changes[0]['label'] );
		$this->assertSame( [ 'Alignment changed from "left" to "center".' ], $changes[0]['notes'] );

		$rendered = Block_Diff::render( $before, $after );
		$this->assertStringContainsString( 'Image changed', $rendered );
		$this->assertStringContainsString( 'revisions-digest-block-note', $rendered );
		$this->assertStringNotContainsString( 'wp:image', $rendered );
		$this->assertStringNotContainsString( 'diff-addedline', $rendered );
	}

	public function test_attribute_set_removed_and_nested_paths(): void {
		$before = self::paragraph( 'Text', [ 'style' => [ 'color' => [ 'background' => '#fff' ] ] ] );
		$after  = self::paragraph( 'Text', [ 'textColor' => 'primary' ] );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertContains( 'Style color background removed (was "#fff").', $changes[0]['notes'] );
		$this->assertContains( 'Text color set to "primary".', $changes[0]['notes'] );
	}

	public function test_image_source_change_is_read_from_markup(): void {
		$before = self::image( 'https://example.org/a.jpg', [ 'id' => 1 ] );
		$after  = self::image( 'https://example.org/b.jpg', [ 'id' => 2 ] );

		$changes = Block_Diff::compare( $before, $after );

		// The attachment ID is left out; the source says the same thing.
		$this->assertSame(
			[ 'Source changed from "https://example.org/a.jpg" to "https://example.org/b.jpg".' ],
			$changes[0]['notes']
		);
	}

	public function test_formatting_only_change_is_noted(): void {
		$before = self::paragraph( 'Make this bold.' );
		$after  = self::paragraph( 'Make this <strong>bold</strong>.' );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( [ 'Formatting changed.' ], $changes[0]['notes'] );
	}

	public function test_attribute_key_order_and_type_are_not_changes(): void {
		$before = "<!-- wp:heading {\"level\":3,\"textAlign\":\"center\"} -->\n<h3 class=\"has-text-align-center\">Title</h3>\n<!-- /wp:heading -->";
		$after  = "<!-- wp:heading {\"textAlign\":\"center\",\"level\":\"3\"} -->\n<h3 class=\"has-text-align-center\">Title</h3>\n<!-- /wp:heading -->";

		$this->assertSame( [], Block_Diff::compare( $before, $after ) );
	}

	public function test_nested_attribute_key_order_is_not_a_change(): void {
		$before = self::paragraph( 'Text', [ 'style' => [ 'color' => [ 'text' => '#000', 'background' => '#fff' ] ] ] );
		$after  = self::paragraph( 'Text', [ 'style' => [ 'color' => [ 'background' => '#fff', 'text' => '#000' ] ] ] );

		$this->assertSame( [], Block_Diff::compare( $before, $after ) );
	}

	public function test_block_edited_across_an_unchanged_block_is_paired(): void {
		$before = self::join( self::paragraph( 'Alpha' ), self::image( 'https://example.org/a.jpg', [ 'align' => 'left' ] ), self::paragraph( 'Beta' ) );
		$after  = self::join( self::paragraph( 'Beta' ), self::image( 'https://example.org/a.jpg', [ 'align' => 'center' ] ), self::paragraph( 'Alpha' ) );

		$changes = Block_Diff::compare( $before, $after );
		$images  = array_values( wp_list_filter( $changes, [ 'label' => 'Image' ] ) );

		$this->assertCount( 1, $images );
		$this->assertSame( 'modified', $images[0]['type'] );
		$this->assertSame( [ 'Moved.', 'Alignment changed from "left" to "center".' ], $images[0]['notes'] );
		$this->assertNotContains( 'removed', wp_list_pluck( $changes, 'type' ) );
		$this->assertNotContains( 'added', wp_list_pluck( $changes, 'type' ) );
	}

	public function test_text_block_edited_and_moved_is_paired_when_similar(): void {
		$before = self::join( self::paragraph( 'The quick brown fox jumps' ), self::paragraph( 'Two' ), self::paragraph( 'Three' ) );
		$after  = self::join( self::paragraph( 'Two' ), self::paragraph( 'Three' ), self::paragraph( 'The quick brown fox leaps' ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'modified', $changes[0]['type'] );
		$this->assertSame( [ 'Moved.' ], $changes[0]['notes'] );
		$this->assertSame( [ 'The quick brown fox leaps' ], $changes[0]['after'] );
	}

	public function test_added_block_without_text_shows_its_source(): void {
		$before = self::paragraph( 'Lead' );
		$after  = self::join( self::paragraph( 'Lead' ), self::image( 'https://example.org/new.jpg' ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertSame( 'added', $changes[0]['type'] );
		$this->assertSame( [ 'Source: "https://example.org/new.jpg".' ], $changes[0]['notes'] );
	}

	public function test_moved_text_is_encoded_like_other_rows(): void {
		$before = self::join( self::paragraph( 'Show &amp;lt;b&amp;gt; here' ), self::paragraph( 'Two' ), self::paragraph( 'Three' ) );
		$after  = self::join( self::paragraph( 'Two' ), self::paragraph( 'Three' ), self::paragraph( 'Show &amp;lt;b&amp;gt; here' ) );

		$rendered = Block_Diff::render( $before, $after );

		$this->assertStringContainsString( 'Paragraph moved', $rendered );
		$this->assertStringContainsString( 'Show &amp;lt;b&amp;gt; here', $rendered );
	}

	public function test_heading_is_a_row_header(): void {
		$rendered = Block_Diff::render( self::paragraph( 'One' ), self::paragraph( 'Two' ) );

		$this->assertStringContainsString( "<th scope='row' class='revisions-digest-block-heading'>Paragraph changed</th>", $rendered );
	}

	public function test_added_block_is_reported(): void {
		$before = self::join( self::paragraph( 'One' ), self::paragraph( 'Three' ) );
		$after  = self::join( self::paragraph( 'One' ), self::paragraph( 'Two' ), self::paragraph( 'Three' ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'added', $changes[0]['type'] );
		$this->assertSame( [ 'Two' ], $changes[0]['after'] );
		$this->assertStringContainsString( 'Paragraph added', Block_Diff::render( $before, $after ) );
	}

	public function test_removed_block_is_reported_in_place(): void {
		$before = self::join( self::paragraph( 'One' ), self::image( 'https://example.org/a.jpg' ), self::paragraph( 'Three' ) );
		$after  = self::join( self::paragraph( 'One changed' ), self::paragraph( 'Three' ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertSame( [ 'modified', 'removed' ], wp_list_pluck( $changes, 'type' ) );
		$this->assertSame( 'Image', $changes[1]['label'] );
		$this->assertStringContainsString( 'Image removed', Block_Diff::render( $before, $after ) );
	}

	public function test_moved_block_is_reported_once(): void {
		$before = self::join( self::paragraph( 'Alpha' ), self::paragraph( 'Beta' ), self::paragraph( 'Gamma' ) );
		$after  = self::join( self::paragraph( 'Beta' ), self::paragraph( 'Gamma' ), self::paragraph( 'Alpha' ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'moved', $changes[0]['type'] );
		$this->assertSame( [ 'Alpha' ], $changes[0]['after'] );
		$this->assertStringContainsString( 'Paragraph moved', Block_Diff::render( $before, $after ) );
	}

	public function test_unrelated_blocks_of_same_type_are_not_paired(): void {
		$before = self::join( self::paragraph( 'Anchor' ), self::paragraph( 'Apples are red' ), self::paragraph( 'Bananas are yellow' ), self::paragraph( 'End' ) );
		$after  = self::join( self::paragraph( 'Anchor' ), self::paragraph( 'Completely new words here' ), self::paragraph( 'Bananas are yellow and ripe' ), self::paragraph( 'End' ) );

		$changes = Block_Diff::compare( $before, $after );
		$types   = wp_list_pluck( $changes, 'type' );

		sort( $types );
		$this->assertSame( [ 'added', 'modified', 'removed' ], $types );
	}

	public function test_nested_block_change_is_labelled_with_its_parents(): void {
		$columns = static function ( string $text ): string {
			return "<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\">"
				. self::paragraph( $text )
				. "</div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->";
		};

		$changes = Block_Diff::compare( $columns( 'Inside a column.' ), $columns( 'Inside a column, edited.' ) );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'modified', $changes[0]['type'] );
		$this->assertSame( 'Columns › Column › Paragraph', $changes[0]['label'] );
		$this->assertSame( [ 'Inside a column, edited.' ], $changes[0]['after'] );
	}

	public function test_added_container_folds_its_children(): void {
		$group  = "<!-- wp:group -->\n<div class=\"wp-block-group\">" . self::paragraph( 'First inner' ) . "\n\n" . self::paragraph( 'Second inner' ) . "</div>\n<!-- /wp:group -->";
		$before = self::paragraph( 'Lead' );
		$after  = self::join( self::paragraph( 'Lead' ), $group );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'added', $changes[0]['type'] );
		$this->assertSame( 'Group', $changes[0]['label'] );
		$this->assertSame( [ 'First inner', 'Second inner' ], $changes[0]['after'] );
	}

	public function test_classic_content_in_mixed_post_keeps_markup_lines(): void {
		$before = self::join( '<p>Classic <em>part</em></p>', self::paragraph( 'Block part' ) );
		$after  = self::join( '<p>Classic <em>bit</em></p>', self::paragraph( 'Block part' ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( 'Classic content', $changes[0]['label'] );
		$this->assertSame( [ '<p>Classic <em>bit</em></p>' ], $changes[0]['after'] );
	}

	public function test_text_is_escaped_in_output(): void {
		$before = self::paragraph( 'Safe text' );
		$after  = self::paragraph( 'Safe &lt;script&gt;alert(1)&lt;/script&gt; text' );

		$rendered = Block_Diff::render( $before, $after );

		$this->assertStringNotContainsString( '<script>', $rendered );
		$this->assertStringContainsString( '&lt;script&gt;', $rendered );
	}

	public function test_attribute_values_are_escaped_in_output(): void {
		$before = self::paragraph( 'Text', [ 'className' => 'one' ] );
		$after  = self::paragraph( 'Text', [ 'className' => '"><img src=x onerror=alert(1)>' ] );

		$rendered = Block_Diff::render( $before, $after );

		$this->assertStringNotContainsString( '<img', $rendered );
		$this->assertStringContainsString( 'CSS class changed', $rendered );
	}

	public function test_long_values_are_shortened(): void {
		$before = self::paragraph( 'Text', [ 'className' => 'short' ] );
		$after  = self::paragraph( 'Text', [ 'className' => str_repeat( 'x', 200 ) ] );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertStringContainsString( '…', $changes[0]['notes'][0] );
		$this->assertLessThan( 150, mb_strlen( $changes[0]['notes'][0] ) );
	}

	public function test_too_many_blocks_falls_back(): void {
		add_filter( 'revisions_digest_block_diff_max_blocks', static fn() => 2 );

		$before = self::join( self::paragraph( 'A' ), self::paragraph( 'B' ), self::paragraph( 'C' ) );
		$after  = self::join( self::paragraph( 'X' ), self::paragraph( 'Y' ), self::paragraph( 'Z' ) );

		$this->assertNull( Block_Diff::compare( $before, $after ) );
	}

	public function test_cap_ignores_unchanged_blocks_at_both_ends(): void {
		add_filter( 'revisions_digest_block_diff_max_blocks', static fn() => 1 );

		$same   = array_map( static fn( int $i ): string => self::paragraph( "Same {$i}" ), range( 1, 50 ) );
		$before = self::join( ...array_merge( $same, [ self::paragraph( 'Old' ) ], $same ) );
		$after  = self::join( ...array_merge( $same, [ self::paragraph( 'New' ) ], $same ) );

		$changes = Block_Diff::compare( $before, $after );

		$this->assertCount( 1, $changes );
		$this->assertSame( [ 'New' ], $changes[0]['after'] );
	}

	public function test_long_post_stays_fast(): void {
		$before_blocks = array_map( static fn( int $i ): string => self::paragraph( "Paragraph number {$i} with some words." ), range( 1, 300 ) );
		$after_blocks  = $before_blocks;
		shuffle( $after_blocks );

		$start   = microtime( true );
		$changes = Block_Diff::compare( self::join( ...$before_blocks ), self::join( ...$after_blocks ) );

		$this->assertIsArray( $changes );
		$this->assertLessThan( 5.0, microtime( true ) - $start );
	}

	/**
	 * Create a page edited from one content to another inside the last week.
	 */
	private function create_edited_page( string $old_content, string $new_content ): \WP_Post {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$old  = strtotime( '-10 days' );
		$new  = strtotime( '-2 days' );
		$page = self::post_factory(
			[
				'post_content'  => $old_content,
				'post_modified' => date( 'Y-m-d H:i:s', $old ),
			]
		);
		wp_save_post_revision( $page->ID );

		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => $new_content,
			]
		);
		wp_save_post_revision( $page->ID );

		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			[
				'post_date'         => date( 'Y-m-d H:i:s', $old ),
				'post_date_gmt'     => gmdate( 'Y-m-d H:i:s', $old ),
				'post_modified'     => date( 'Y-m-d H:i:s', $new ),
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $new ),
			],
			[ 'ID' => $page->ID ]
		);
		clean_post_cache( $page->ID );

		$revisions = wp_get_post_revisions( $page->ID );
		$newest    = reset( $revisions );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_modified'     => date( 'Y-m-d H:i:s', $new ),
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $new ),
				'post_date'         => date( 'Y-m-d H:i:s', $new ),
				'post_date_gmt'     => gmdate( 'Y-m-d H:i:s', $new ),
			],
			[ 'ID' => $newest->ID ]
		);
		clean_post_cache( $newest->ID );

		return get_post( $page->ID );
	}

	public function test_digest_uses_block_diff_for_block_content(): void {
		$this->create_edited_page(
			self::image( 'https://example.org/a.jpg', [ 'align' => 'left' ] ),
			self::image( 'https://example.org/a.jpg', [ 'align' => 'right' ] )
		);

		$changes = ( new Digest( Digest::PERIOD_WEEK ) )->get_changes();

		$this->assertCount( 1, $changes );
		$this->assertSame( 'blocks', $changes[0]['diff_format'] );
		$this->assertStringContainsString( 'Alignment changed from', $changes[0]['rendered'] );
		$this->assertStringNotContainsString( 'wp:image', $changes[0]['rendered'] );
	}

	public function test_line_counts_follow_the_block_diff(): void {
		$this->create_edited_page(
			self::join( self::paragraph( 'Alpha' ), self::image( 'https://example.org/a.jpg', [ 'align' => 'left' ] ), self::paragraph( 'Beta' ) ),
			self::join( self::paragraph( 'Beta' ), self::image( 'https://example.org/a.jpg', [ 'align' => 'center' ] ), self::paragraph( 'Alpha' ) )
		);

		$changes = ( new Digest( Digest::PERIOD_WEEK ) )->get_changes();

		// Only a move and an attribute change: no text lines shown, none counted.
		$this->assertSame( 'blocks', $changes[0]['diff_format'] );
		$this->assertSame( 0, $changes[0]['lines_added'] );
		$this->assertSame( 0, $changes[0]['lines_removed'] );
	}

	public function test_line_counts_count_block_text_lines(): void {
		$this->create_edited_page(
			self::join( self::paragraph( 'Kept' ), self::paragraph( 'Old words' ) ),
			self::join( self::paragraph( 'Kept' ), self::paragraph( 'New words' ), self::paragraph( 'Extra' ) )
		);

		$changes = ( new Digest( Digest::PERIOD_WEEK ) )->get_changes();

		$this->assertSame( 2, $changes[0]['lines_added'] );
		$this->assertSame( 1, $changes[0]['lines_removed'] );
	}

	public function test_block_diff_reaches_email_and_feed(): void {
		$this->create_edited_page(
			self::image( 'https://example.org/a.jpg', [ 'align' => 'left' ] ),
			self::image( 'https://example.org/a.jpg', [ 'align' => 'right' ] )
		);

		$changes = ( new Digest( Digest::PERIOD_WEEK ) )->get_changes();
		$email   = \RevisionsDigest\get_email_content( $changes );

		$this->assertStringContainsString( 'Alignment changed from &quot;left&quot; to &quot;right&quot;.', $email );
		$this->assertStringContainsString( 'revisions-digest-block-heading', $email );
		$this->assertStringNotContainsString( 'wp:image', $email );

		ob_start();
		try {
			\RevisionsDigest\render_feed();
		} finally {
			$feed = (string) ob_get_clean();
		}

		$this->assertStringContainsString( 'Alignment changed from &quot;left&quot; to &quot;right&quot;.', $feed );
		$this->assertStringNotContainsString( 'wp:image', $feed );
	}

	public function test_filter_turns_block_diff_off(): void {
		add_filter( 'revisions_digest_block_diffs', '__return_false' );

		$this->create_edited_page( self::paragraph( 'Before text' ), self::paragraph( 'After text' ) );

		$changes = ( new Digest( Digest::PERIOD_WEEK ) )->get_changes();

		$this->assertSame( 'lines', $changes[0]['diff_format'] );
		$this->assertStringContainsString( 'wp:paragraph', $changes[0]['rendered'] );
	}

	public function test_digest_keeps_line_diff_for_classic_content(): void {
		$this->create_edited_page( "<p>Classic one</p>\n<p>Classic two</p>", "<p>Classic one</p>\n<p>Classic three</p>" );

		$changes = ( new Digest( Digest::PERIOD_WEEK ) )->get_changes();

		$this->assertSame( 'lines', $changes[0]['diff_format'] );
		$this->assertStringContainsString( 'three', $changes[0]['rendered'] );
	}

	public function test_markup_whitespace_change_falls_back_to_line_diff(): void {
		$tight = '<!-- wp:paragraph --><p>Same</p><!-- /wp:paragraph -->';

		$this->assertSame( [], Block_Diff::compare( self::paragraph( 'Same' ), $tight ) );

		$this->create_edited_page( self::paragraph( 'Same' ), $tight );

		$changes = ( new Digest( Digest::PERIOD_WEEK ) )->get_changes();

		$this->assertCount( 1, $changes );
		$this->assertSame( 'lines', $changes[0]['diff_format'] );
		$this->assertNotSame( '', $changes[0]['rendered'] );
	}

	public function test_rest_response_includes_diff_format(): void {
		$this->create_edited_page( self::paragraph( 'Before text' ), self::paragraph( 'After text' ) );

		$request  = new \WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'blocks', $data['changes'][0]['diff_format'] );
	}
}
