<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_Post;
use WP_REST_Request;
use WP_REST_Server;

use function RevisionsDigest\build_webhook_payload;
use function RevisionsDigest\get_change_edit_url;
use function RevisionsDigest\get_change_post_url;
use function RevisionsDigest\get_change_revision_url;
use function RevisionsDigest\get_email_content;
use function RevisionsDigest\render_widget_content;

/**
 * Removed entries do not link to the edit screen of a trashed post.
 *
 * @group lifecycle
 */
class Test_Trashed_Links extends TestCase {

	private WP_Post $trashed;

	private WP_Post $live;

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->trashed = self::post_factory(
			[
				'post_title' => 'Old Promo',
				'post_date'  => gmdate( 'Y-m-d H:i:s', strtotime( '-3 weeks' ) ),
			]
		);
		wp_trash_post( $this->trashed->ID );

		$this->live = self::post_factory(
			[
				'post_title' => 'Holiday Hours',
				'post_date'  => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
			]
		);
	}

	/**
	 * @return array<mixed>
	 */
	private function changes(): array {
		return ( new Digest() )->get_changes();
	}

	private function edit_link_pattern( int $post_id ): string {
		return '#post=' . $post_id . '(&|&amp;|&\#038;)action=edit#';
	}

	public function test_edit_url_is_empty_for_trashed_post(): void {
		$this->assertSame( '', get_change_edit_url( $this->trashed->ID ) );
		$this->assertSame( get_edit_post_link( $this->live->ID, 'raw' ), get_change_edit_url( $this->live->ID ) );
	}

	public function test_edit_url_is_empty_for_missing_post(): void {
		$this->assertSame( '', get_change_edit_url( PHP_INT_MAX ) );
	}

	public function test_post_url_is_empty_for_trashed_or_missing_post(): void {
		$this->assertSame( '', get_change_post_url( $this->trashed->ID ) );
		$this->assertSame( '', get_change_post_url( PHP_INT_MAX ) );
		$this->assertSame( get_permalink( $this->live->ID ), get_change_post_url( $this->live->ID ) );
	}

	public function test_widget_has_no_edit_link_for_trashed_post(): void {
		ob_start();
		render_widget_content( $this->changes() );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<h3>Old Promo', $html );
		$this->assertDoesNotMatchRegularExpression( $this->edit_link_pattern( $this->trashed->ID ), $html );
		$this->assertMatchesRegularExpression( $this->edit_link_pattern( $this->live->ID ), $html );
	}

	public function test_rest_edit_url_is_null_for_trashed_post(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertIsArray( $data );

		$by_id = array_column( $data['changes'], null, 'post_id' );

		$this->assertArrayHasKey( $this->trashed->ID, $by_id );
		$this->assertSame( 'removed', $by_id[ $this->trashed->ID ]['type'] );
		$this->assertNull( $by_id[ $this->trashed->ID ]['edit_url'] );
		$this->assertNull( $by_id[ $this->trashed->ID ]['post_url'] );
		$this->assertIsString( $by_id[ $this->live->ID ]['edit_url'] );
	}

	public function test_webhook_link_is_empty_for_trashed_post(): void {
		$payload = build_webhook_payload( $this->changes() );
		$entries = array_column( $payload['changes'], null, 'post_id' );

		$this->assertSame( '', $entries[ $this->trashed->ID ]['link'] );
		$this->assertNotSame( '', $entries[ $this->live->ID ]['link'] );
	}

	public function test_webhook_link_falls_back_to_permalink_without_a_user(): void {
		$changes = $this->changes();
		wp_set_current_user( 0 );

		$entries = array_column( build_webhook_payload( $changes )['changes'], null, 'post_id' );

		$this->assertSame( get_permalink( $this->live->ID ), $entries[ $this->live->ID ]['link'] );
		$this->assertSame( '', $entries[ $this->trashed->ID ]['link'] );
	}

	public function test_feed_links_trashed_post_to_home(): void {
		ob_start();
		try {
			\RevisionsDigest\render_feed();
		} finally {
			$xml = (string) ob_get_clean();
		}

		$this->assertMatchesRegularExpression(
			'#<title>Old Promo</title>\s*<link>' . preg_quote( esc_url( home_url( '/' ) ), '#' ) . '</link>#',
			$xml
		);
		$this->assertDoesNotMatchRegularExpression( $this->edit_link_pattern( $this->trashed->ID ), $xml );
	}

	public function test_email_has_no_link_for_trashed_post(): void {
		$html = get_email_content( $this->changes() );

		$this->assertStringContainsString( 'Old Promo', $html );
		$this->assertStringNotContainsString( esc_url( (string) get_permalink( $this->trashed->ID ) ), $html );
		$this->assertStringContainsString( esc_url( (string) get_permalink( $this->live->ID ) ), $html );
	}

	public function test_revision_url_is_empty_once_an_edited_post_is_trashed(): void {
		$edited = self::post_factory(
			[
				'post_title'   => 'Pricing',
				'post_content' => 'One',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);
		wp_update_post( [ 'ID' => $edited->ID, 'post_content' => 'Two' ] );
		wp_update_post( [ 'ID' => $edited->ID, 'post_content' => 'Three' ] );

		$entry = array_column( $this->changes(), null, 'post_id' )[ $edited->ID ];
		$this->assertNotSame( '', get_change_revision_url( $entry ) );

		// The cached entry outlives the trashing.
		wp_trash_post( $edited->ID );
		$this->assertSame( '', get_change_revision_url( $entry ) );
	}
}
