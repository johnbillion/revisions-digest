<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use const RevisionsDigest\FEED_KEY_OPTION_NAME;
use const RevisionsDigest\FEED_KEY_PARAM;

/**
 * Tests for private feed URLs.
 *
 * @group feed-key
 */
class Test_Feed_Key extends TestCase {

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	private static int $editor_id;

	/**
	 * Subscriber user ID.
	 *
	 * @var int
	 */
	private static int $subscriber_id;

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		self::$editor_id     = $factory->user->create( [ 'role' => 'editor' ] );
		self::$subscriber_id = $factory->user->create( [ 'role' => 'subscriber' ] );
	}

	public function set_up(): void {
		parent::set_up();
		update_option( 'revisions_digest_rss_enabled', true );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		unset( $_GET[ FEED_KEY_PARAM ], $_POST['revisions_digest_feed_key'], $_POST['revisions_digest_new_feed_key'], $_POST['revisions_digest_new_feed_key_signature'] );
		parent::tear_down();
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

	private function render_profile_section( int $user_id ): string {
		ob_start();
		\RevisionsDigest\render_feed_key_profile_section( new \WP_User( $user_id ) );
		return (string) ob_get_clean();
	}

	private function save_profile( int $user_id, string $action, string $key = '', string $signature = '' ): void {
		$_POST['revisions_digest_feed_key']               = $action;
		$_POST['revisions_digest_new_feed_key']           = $key;
		$_POST['revisions_digest_new_feed_key_signature'] = $signature;
		\RevisionsDigest\save_feed_key_profile_section( $user_id );
	}

	/**
	 * Get the key and signature offered in a rendered profile section.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function get_offered_key( string $html ): array {
		preg_match( '/name="revisions_digest_new_feed_key" value="([^"]*)"/', $html, $key );
		preg_match( '/name="revisions_digest_new_feed_key_signature" value="([^"]*)"/', $html, $signature );
		return [ $key[1] ?? '', $signature[1] ?? '' ];
	}

	public function test_generated_token_holds_user_id_and_alphanumeric_key_and_only_the_hash_is_stored(): void {
		$token = \RevisionsDigest\generate_feed_key( self::$editor_id );

		$this->assertMatchesRegularExpression( '/^' . self::$editor_id . '-[A-Za-z0-9]{32}$/', $token );
		$key = substr( $token, strlen( self::$editor_id . '-' ) );

		$stored = get_user_option( FEED_KEY_OPTION_NAME, self::$editor_id );
		$this->assertSame( hash( 'sha256', $key ), $stored );
		$this->assertStringNotContainsString( $key, (string) $stored );
	}

	public function test_key_lookup(): void {
		$token = \RevisionsDigest\generate_feed_key( self::$editor_id );
		$key   = substr( $token, strlen( self::$editor_id . '-' ) );

		$this->assertSame( self::$editor_id, \RevisionsDigest\get_user_id_by_feed_key( $token ) );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( '' ) );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( $key ), 'The key needs its user ID.' );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( self::$editor_id . '-' . strrev( $key ) ) );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( self::$editor_id . '-' . substr( $key, 1 ) ) );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( self::$editor_id . '-' . hash( 'sha256', $key ) ), 'The stored hash must not work as a key.' );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( '0' . $token ), 'A user ID with a leading zero is not accepted.' );
	}

	public function test_key_does_not_work_with_another_users_id(): void {
		$token = \RevisionsDigest\generate_feed_key( self::$editor_id );
		\RevisionsDigest\generate_feed_key( self::$subscriber_id );
		$key = substr( $token, strlen( self::$editor_id . '-' ) );

		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( self::$subscriber_id . '-' . $key ) );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( PHP_INT_MAX . '-' . $key ) );
	}

	public function test_unprefixed_meta_does_not_act_as_a_key(): void {
		$key = str_repeat( 'c', 32 );
		update_user_meta( self::$editor_id, FEED_KEY_OPTION_NAME, hash( 'sha256', $key ) );

		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$editor_id ) );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( self::$editor_id . '-' . $key ) );

		delete_user_meta( self::$editor_id, FEED_KEY_OPTION_NAME );
	}

	public function test_new_key_replaces_old_key(): void {
		$old = \RevisionsDigest\generate_feed_key( self::$editor_id );
		$new = \RevisionsDigest\generate_feed_key( self::$editor_id );

		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( $old ) );
		$this->assertSame( self::$editor_id, \RevisionsDigest\get_user_id_by_feed_key( $new ) );
	}

	public function test_deleted_key_stops_working(): void {
		$key = \RevisionsDigest\generate_feed_key( self::$editor_id );
		\RevisionsDigest\delete_feed_key( self::$editor_id );

		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$editor_id ) );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( $key ) );
	}

	public function test_key_is_removed_with_the_user_from_the_site(): void {
		$key = \RevisionsDigest\generate_feed_key( self::$editor_id );
		\RevisionsDigest\delete_feed_key_on_removal( self::$editor_id, get_current_blog_id() );

		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( $key ) );
	}

	public function test_uninstall_removes_the_key(): void {
		global $wpdb;

		\RevisionsDigest\generate_feed_key( self::$editor_id );

		if ( function_exists( 'RevisionsDigest\\uninstall' ) ) {
			\RevisionsDigest\uninstall();
		} else {
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'revisions-digest/revisions-digest.php' );
			}
			require dirname( __DIR__ ) . '/uninstall.php';
		}

		$this->assertSame( '', get_user_meta( self::$editor_id, $wpdb->get_blog_prefix() . FEED_KEY_OPTION_NAME, true ) );
	}

	public function test_feed_is_served_as_the_key_owner_without_login(): void {
		$key = \RevisionsDigest\generate_feed_key( self::$editor_id );
		wp_set_current_user( 0 );
		$_GET[ FEED_KEY_PARAM ] = $key;

		$output = $this->render_feed();

		$this->assertStringContainsString( '<rss', $output );
		$this->assertSame( self::$editor_id, get_current_user_id() );
		$this->assertStringContainsString( FEED_KEY_PARAM . '=' . $key, $output, 'The self link should keep the key.' );
	}

	public function test_feed_without_key_still_requires_login(): void {
		\RevisionsDigest\generate_feed_key( self::$editor_id );
		wp_set_current_user( 0 );

		$this->expectException( \WPDieException::class );
		$this->render_feed();
	}

	public function test_feed_with_wrong_key_requires_login(): void {
		\RevisionsDigest\generate_feed_key( self::$editor_id );
		wp_set_current_user( 0 );
		$_GET[ FEED_KEY_PARAM ] = self::$editor_id . '-' . str_repeat( 'a', 32 );

		$this->expectException( \WPDieException::class );
		$this->render_feed();
	}

	public function test_feed_key_still_needs_the_view_capability(): void {
		$key = \RevisionsDigest\generate_feed_key( self::$subscriber_id );
		wp_set_current_user( 0 );
		$_GET[ FEED_KEY_PARAM ] = $key;

		$this->expectException( \WPDieException::class );
		$this->expectExceptionMessage( 'permission' );
		$this->render_feed();
	}

	public function test_logged_in_user_is_not_switched_by_a_key(): void {
		$key = \RevisionsDigest\generate_feed_key( self::$editor_id );
		$other_editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $other_editor );
		$_GET[ FEED_KEY_PARAM ] = $key;

		$output = $this->render_feed();

		$this->assertSame( $other_editor, get_current_user_id() );
		$this->assertStringNotContainsString( $key, $output );
	}

	public function test_profile_offers_a_url_before_saving_and_turns_it_on_when_saved(): void {
		wp_set_current_user( self::$editor_id );

		$html = $this->render_profile_section( self::$editor_id );
		list( $key, $signature ) = $this->get_offered_key( $html );

		$token = self::$editor_id . '-' . $key;

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{32}$/', $key );
		$this->assertStringContainsString( FEED_KEY_PARAM . '=' . $token, $html );
		$this->assertStringContainsString( 'id="revisions-digest-new-feed-key" hidden', $html );
		$this->assertMatchesRegularExpression( '/class="button copy-button" data-clipboard-text="[^"]*' . FEED_KEY_PARAM . '=' . $token . '"/', $html );
		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( $token ), 'An offered key must not work until saved.' );

		$this->save_profile( self::$editor_id, 'regenerate', $key, $signature );

		$this->assertSame( self::$editor_id, \RevisionsDigest\get_user_id_by_feed_key( $token ) );

		$after = $this->render_profile_section( self::$editor_id );
		$this->assertStringContainsString( 'Your private feed URL is active.', $after );
		$this->assertStringNotContainsString( $key, $after, 'A saved key must not be shown again.' );
	}

	public function test_profile_ignores_offered_key_unless_chosen(): void {
		wp_set_current_user( self::$editor_id );
		list( $key, $signature ) = $this->get_offered_key( $this->render_profile_section( self::$editor_id ) );

		$this->save_profile( self::$editor_id, '', $key, $signature );

		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$editor_id ) );
	}

	public function test_profile_rejects_a_key_the_plugin_did_not_offer(): void {
		wp_set_current_user( self::$editor_id );
		list( , $signature ) = $this->get_offered_key( $this->render_profile_section( self::$editor_id ) );

		$chosen = str_repeat( 'a', 32 );
		$this->save_profile( self::$editor_id, 'regenerate', $chosen, $signature );
		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$editor_id ) );

		$this->save_profile( self::$editor_id, 'regenerate', $chosen, '' );
		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$editor_id ) );
	}

	public function test_profile_rejects_a_key_offered_to_another_user(): void {
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $other );
		list( $key, $signature ) = $this->get_offered_key( $this->render_profile_section( $other ) );

		wp_set_current_user( self::$editor_id );
		$this->save_profile( self::$editor_id, 'regenerate', $key, $signature );

		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$editor_id ) );
	}

	public function test_profile_replaces_an_existing_key(): void {
		$old = \RevisionsDigest\generate_feed_key( self::$editor_id );
		wp_set_current_user( self::$editor_id );
		list( $key, $signature ) = $this->get_offered_key( $this->render_profile_section( self::$editor_id ) );

		$this->save_profile( self::$editor_id, 'regenerate', $key, $signature );

		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( $old ) );
		$this->assertSame( self::$editor_id, \RevisionsDigest\get_user_id_by_feed_key( self::$editor_id . '-' . $key ) );
	}

	public function test_profile_revokes_key(): void {
		$key = \RevisionsDigest\generate_feed_key( self::$editor_id );
		wp_set_current_user( self::$editor_id );
		$this->save_profile( self::$editor_id, 'revoke' );

		$this->assertSame( 0, \RevisionsDigest\get_user_id_by_feed_key( $key ) );
	}

	public function test_profile_keeps_key_without_an_action(): void {
		$key = \RevisionsDigest\generate_feed_key( self::$editor_id );
		wp_set_current_user( self::$editor_id );
		$this->save_profile( self::$editor_id, '' );

		$this->assertSame( self::$editor_id, \RevisionsDigest\get_user_id_by_feed_key( $key ) );
	}

	public function test_profile_cannot_change_another_users_key(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$key   = \RevisionsDigest\generate_feed_key( self::$editor_id );
		wp_set_current_user( $admin );
		$this->save_profile( self::$editor_id, 'revoke' );

		$this->assertSame( self::$editor_id, \RevisionsDigest\get_user_id_by_feed_key( $key ) );
	}

	public function test_rss_setting_hides_feed_details_until_enabled(): void {
		update_option( 'revisions_digest_rss_enabled', false );
		ob_start();
		\RevisionsDigest\render_rss_setting();
		$off = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="revisions-digest-rss-details" hidden', $off );
		$this->assertStringContainsString( 'Feed URL:', $off, 'The feed URL is rendered so it can be shown without saving.' );

		update_option( 'revisions_digest_rss_enabled', true );
		ob_start();
		\RevisionsDigest\render_rss_setting();
		$on = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'id="revisions-digest-rss-details" hidden', $on );
	}

	public function test_profile_section_is_hidden_when_the_feed_is_off(): void {
		update_option( 'revisions_digest_rss_enabled', false );
		wp_set_current_user( self::$editor_id );

		$this->assertSame( '', $this->render_profile_section( self::$editor_id ) );

		$key = str_repeat( 'b', 32 );
		$this->save_profile( self::$editor_id, 'regenerate', $key, \RevisionsDigest\sign_feed_key( self::$editor_id, $key ) );
		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$editor_id ) );
	}

	public function test_profile_section_is_hidden_from_users_who_cannot_view_the_digest(): void {
		wp_set_current_user( self::$subscriber_id );

		$this->assertSame( '', $this->render_profile_section( self::$subscriber_id ) );

		$key = str_repeat( 'b', 32 );
		$this->save_profile( self::$subscriber_id, 'regenerate', $key, \RevisionsDigest\sign_feed_key( self::$subscriber_id, $key ) );
		$this->assertFalse( \RevisionsDigest\user_has_feed_key( self::$subscriber_id ) );
	}
}
