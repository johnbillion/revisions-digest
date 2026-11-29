<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use RevisionsDigest\Digest_Screen;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Tests for the Dashboard > Content Changes screen and the REST parameters it uses.
 */
class Test_Digest_Screen extends TestCase {

	/**
	 * REST server.
	 *
	 * @var WP_REST_Server
	 */
	protected $server;

	/**
	 * User IDs by role.
	 *
	 * @var array<string, int>
	 */
	protected static array $users = [];

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		foreach ( [ 'administrator', 'editor', 'author', 'subscriber' ] as $role ) {
			self::$users[ $role ] = $factory->user->create(
				[
					'role'         => $role,
					'display_name' => ucfirst( $role ) . ' Person',
				]
			);
		}
	}

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		add_filter( 'revisions_digest_post_types', [ $this, 'filter_post_types' ] );
		do_action( 'rest_api_init' );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		global $wp_rest_server, $submenu, $menu, $_wp_submenu_nopriv;
		$wp_rest_server     = null;
		$submenu            = [];
		$menu               = [];
		$_wp_submenu_nopriv = [];
		remove_all_filters( 'revisions_digest_view_capability' );
		remove_all_filters( 'revisions_digest_screen_per_page' );
		remove_all_filters( 'revisions_digest_max_posts' );
		remove_filter( 'revisions_digest_post_types', [ $this, 'filter_post_types' ] );
		parent::tear_down();
	}

	/**
	 * Include posts as well as pages in the digest.
	 *
	 * @return string[] Post types.
	 */
	public function filter_post_types(): array {
		return [ 'page', 'post' ];
	}

	/**
	 * Create content edited this week by the given user.
	 *
	 * @param string $post_type Post type.
	 * @param int    $editor_id User who makes the edit.
	 * @param string $title     Post title.
	 * @return int Post ID.
	 */
	private function create_edited_post( string $post_type, int $editor_id, string $title = 'Edited' ): int {
		wp_set_current_user( self::$users['administrator'] );

		$post = self::post_factory(
			[
				'post_type'     => $post_type,
				'post_title'    => $title,
				'post_author'   => self::$users['administrator'],
				'post_content'  => 'Original content',
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
			]
		);
		wp_save_post_revision( $post->ID );

		wp_set_current_user( $editor_id );
		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => "Original content\nA line added by user {$editor_id}",
			]
		);

		return $post->ID;
	}

	/**
	 * Dispatch a digest request as the given user.
	 *
	 * @param int                  $user_id User to make the request as.
	 * @param array<string, mixed> $params  Query parameters.
	 * @return \WP_REST_Response The response.
	 */
	private function request( int $user_id, array $params = [] ): \WP_REST_Response {
		wp_set_current_user( $user_id );
		Digest::flush_cache();

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_query_params( $params );

		return $this->server->dispatch( $request );
	}

	/**
	 * Get the post IDs in a response.
	 *
	 * @param \WP_REST_Response $response The response.
	 * @return int[] Post IDs.
	 */
	private function post_ids( \WP_REST_Response $response ): array {
		return array_map( 'intval', wp_list_pluck( $response->get_data()['changes'], 'post_id' ) );
	}

	public function test_page_is_added_under_dashboard_for_editors(): void {
		global $submenu;

		wp_set_current_user( self::$users['editor'] );
		Digest_Screen::add_page();

		$slugs = wp_list_pluck( $submenu['index.php'] ?? [], 2 );
		$this->assertContains( Digest_Screen::SLUG, $slugs );
	}

	public function test_page_is_not_added_for_subscribers(): void {
		global $submenu;

		wp_set_current_user( self::$users['subscriber'] );
		Digest_Screen::add_page();

		$slugs = wp_list_pluck( $submenu['index.php'] ?? [], 2 );
		$this->assertNotContains( Digest_Screen::SLUG, $slugs );
		$this->assertSame( '', Digest_Screen::get_page_capability() );
	}

	public function test_page_capability_follows_the_view_capability_filter(): void {
		add_filter(
			'revisions_digest_view_capability',
			static function (): string {
				return 'manage_options';
			}
		);

		wp_set_current_user( self::$users['editor'] );
		$this->assertSame( '', Digest_Screen::get_page_capability() );

		wp_set_current_user( self::$users['administrator'] );
		$this->assertSame( 'manage_options', Digest_Screen::get_page_capability() );
	}

	public function test_post_type_options_are_limited_to_types_the_user_can_edit(): void {
		add_filter(
			'revisions_digest_view_capability',
			static function (): array {
				return [ 'edit_posts', 'edit_pages' ];
			}
		);

		wp_set_current_user( self::$users['author'] );
		$this->assertSame( [ 'post' ], wp_list_pluck( Digest_Screen::get_post_type_options(), 'value' ) );

		wp_set_current_user( self::$users['editor'] );
		$this->assertSame( [ 'page', 'post' ], wp_list_pluck( Digest_Screen::get_post_type_options(), 'value' ) );
	}

	public function test_screen_url_carries_query_args(): void {
		$url = Digest_Screen::get_url( [ 'period' => 'month' ] );

		$this->assertStringContainsString( 'index.php?page=revisions-digest', $url );
		$this->assertStringContainsString( 'period=month', $url );
	}

	public function test_per_page_filter_is_clamped(): void {
		add_filter(
			'revisions_digest_screen_per_page',
			static function (): int {
				return 500;
			}
		);
		$this->assertSame( 100, Digest_Screen::get_per_page() );
	}

	public function test_widget_links_to_the_screen(): void {
		wp_set_current_user( self::$users['editor'] );

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'revisions-digest-view-all', $html );
		$this->assertStringContainsString( esc_url( Digest_Screen::get_url( [ 'period' => 'week' ] ) ), $html );
	}

	public function test_widget_link_opens_the_configured_period(): void {
		update_option( 'revisions_digest_period', 'month' );
		wp_set_current_user( self::$users['editor'] );

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( esc_url( Digest_Screen::get_url( [ 'period' => 'month' ] ) ), $html );
	}

	public function test_post_type_param_filters_changes(): void {
		$page_id = $this->create_edited_post( 'page', self::$users['editor'] );
		$post_id = $this->create_edited_post( 'post', self::$users['editor'] );

		$all = $this->post_ids( $this->request( self::$users['editor'] ) );
		$this->assertContains( $page_id, $all );
		$this->assertContains( $post_id, $all );

		$response = $this->request( self::$users['editor'], [ 'post_type' => [ 'post' ] ] );
		$this->assertSame( [ $post_id ], $this->post_ids( $response ) );
		$this->assertSame( 'post', $response->get_data()['changes'][0]['post_type'] );
		$this->assertSame( 'modified', $response->get_data()['changes'][0]['type'] );
	}

	public function test_post_type_param_rejects_types_outside_the_digest(): void {
		$response = $this->request( self::$users['editor'], [ 'post_type' => [ 'attachment' ] ] );

		$this->assertSame( 400, $response->get_status() );
	}

	public function test_author_param_filters_changes(): void {
		$by_editor = $this->create_edited_post( 'page', self::$users['editor'] );
		$by_admin  = $this->create_edited_post( 'page', self::$users['administrator'] );

		$response = $this->request( self::$users['editor'], [ 'author' => (string) self::$users['editor'] ] );
		$this->assertSame( [ $by_editor ], $this->post_ids( $response ) );

		// The author choices list everyone in the period, not only the chosen author.
		$author_ids = wp_list_pluck( $response->get_data()['authors'], 'id' );
		$this->assertContains( self::$users['editor'], $author_ids );
		$this->assertContains( self::$users['administrator'], $author_ids );

		$response = $this->request( self::$users['editor'], [ 'author' => [ self::$users['administrator'] ] ] );
		$this->assertSame( [ $by_admin ], $this->post_ids( $response ) );
	}

	public function test_author_param_rejects_invalid_ids(): void {
		$this->assertSame( 400, $this->request( self::$users['editor'], [ 'author' => 'nobody' ] )->get_status() );
		$this->assertSame( 400, $this->request( self::$users['editor'], [ 'author' => '0' ] )->get_status() );
	}

	public function test_author_choices_exclude_posts_the_user_cannot_edit(): void {
		// An administrator's edit to a page an author cannot edit.
		$this->create_edited_post( 'page', self::$users['administrator'] );
		$own = $this->create_edited_post( 'post', self::$users['author'] );
		wp_update_post(
			[
				'ID'          => $own,
				'post_author' => self::$users['author'],
			]
		);

		$response = $this->request( self::$users['author'] );

		$this->assertSame( [ $own ], $this->post_ids( $response ) );
		$this->assertNotContains( self::$users['administrator'], wp_list_pluck( $response->get_data()['authors'], 'id' ) );
	}

	public function test_filters_apply_before_pagination(): void {
		$posts = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$posts[] = $this->create_edited_post( 'post', self::$users['editor'] );
			$this->create_edited_post( 'page', self::$users['editor'] );
		}

		$response = $this->request(
			self::$users['editor'],
			[
				'post_type' => 'post',
				'per_page'  => 2,
				'page'      => 2,
			]
		);
		$headers = $response->get_headers();

		$this->assertSame( '3', $headers['X-WP-Total'] );
		$this->assertSame( '2', $headers['X-WP-TotalPages'] );
		$this->assertCount( 1, $response->get_data()['changes'] );
		$this->assertContains( $this->post_ids( $response )[0], $posts );
	}

	public function test_pagination_and_totals_follow_the_query_limit(): void {
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 2;
			}
		);

		for ( $i = 0; $i < 3; $i++ ) {
			$this->create_edited_post( 'page', self::$users['editor'] );
		}

		$response = $this->request( self::$users['editor'], [ 'per_page' => 1 ] );
		$data     = $response->get_data();
		$headers  = $response->get_headers();

		$this->assertSame( '2', $headers['X-WP-Total'] );
		$this->assertSame( '2', $headers['X-WP-TotalPages'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 1, $data['count'] );
		$this->assertGreaterThanOrEqual( 1, $data['omitted'] );

		// The total follows the filters, like X-WP-Total.
		$filtered = $this->request( self::$users['editor'], [ 'post_type' => 'post' ] );
		$this->assertSame( 0, $filtered->get_data()['total'] );
		$this->assertSame( '0', $filtered->get_headers()['X-WP-Total'] );
	}

	public function test_split_view_renders_before_and_after_columns(): void {
		$this->create_edited_post( 'page', self::$users['editor'] );

		$unified = $this->request( self::$users['editor'] )->get_data();
		$split   = $this->request( self::$users['editor'], [ 'split_view' => 'true' ] )->get_data();

		$this->assertFalse( $unified['split_view'] );
		$this->assertTrue( $split['split_view'] );

		// A split row pairs the added line with an empty "before" cell.
		$this->assertDoesNotMatchRegularExpression( '#<td>&nbsp;</td><td class=\'diff-addedline\'#', $unified['changes'][0]['rendered'] );
		$this->assertMatchesRegularExpression( '#<td>&nbsp;</td><td class=\'diff-addedline\'#', $split['changes'][0]['rendered'] );
	}

	public function test_split_view_keeps_block_diffs_in_one_column(): void {
		wp_set_current_user( self::$users['administrator'] );
		$post = self::post_factory(
			[
				'post_title'    => 'Blocks',
				'post_content'  => "<!-- wp:paragraph -->\n<p>First words here.</p>\n<!-- /wp:paragraph -->",
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
			]
		);
		wp_save_post_revision( $post->ID );
		wp_set_current_user( self::$users['editor'] );
		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_title'   => 'Blocks, edited',
				'post_content' => "<!-- wp:paragraph -->\n<p>Second words here.</p>\n<!-- /wp:paragraph -->",
			]
		);

		$unified = $this->request( self::$users['editor'] )->get_data()['changes'][0];
		$split   = $this->request( self::$users['editor'], [ 'split_view' => 'true' ] )->get_data()['changes'][0];

		$this->assertSame( 'blocks', $split['diff_format'] );
		$this->assertSame( $unified['rendered'], $split['rendered'] );
		$this->assertStringNotContainsString( 'wp:paragraph', $split['rendered'] );

		// The title has no block diff, so it is still split.
		$this->assertMatchesRegularExpression( '#<td class=\'diff-deletedline\'>.*</td><td class=\'diff-addedline\'>#s', $split['title_rendered'] );
	}

	public function test_split_view_rejects_non_boolean(): void {
		$this->assertSame( 400, $this->request( self::$users['editor'], [ 'split_view' => 'sideways' ] )->get_status() );
	}

	public function test_grouped_changes_have_readable_labels(): void {
		$this->create_edited_post( 'page', self::$users['editor'] );

		$by_user = $this->request( self::$users['editor'], [ 'group_by' => 'user' ] )->get_data();
		$this->assertSame( (string) self::$users['editor'], $by_user['changes'][0]['group'] );
		$this->assertSame( 'Editor Person', $by_user['changes'][0]['group_label'] );

		$by_date = $this->request( self::$users['editor'], [ 'group_by' => 'date' ] )->get_data();
		$this->assertSame(
			mysql2date( get_option( 'date_format' ), $by_date['changes'][0]['group'] . ' 00:00:00' ),
			$by_date['changes'][0]['group_label']
		);

		$by_terms = $this->request( self::$users['editor'], [ 'group_by' => 'taxonomy' ] )->get_data();
		$this->assertSame( 'uncategorized', $by_terms['changes'][0]['group'] );
		$this->assertSame( 'No terms', $by_terms['changes'][0]['group_label'] );

		$ungrouped = $this->request( self::$users['editor'] )->get_data();
		$this->assertArrayNotHasKey( 'group_label', $ungrouped['changes'][0] );
	}

	public function test_schema_lists_new_params_and_fields(): void {
		$request = new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' );
		$data    = $this->server->dispatch( $request )->get_data();
		$args    = $data['endpoints'][0]['args'];

		$this->assertSame( [ 'page', 'post' ], $args['post_type']['items']['enum'] );
		$this->assertSame( 'integer', $args['author']['items']['type'] );
		$this->assertSame( 'boolean', $args['split_view']['type'] );

		$item = $data['schema']['properties']['changes']['items']['properties'];
		$this->assertArrayHasKey( 'group_label', $item );
		$this->assertArrayHasKey( 'post_type', $item );
		$this->assertArrayHasKey( 'type', $item );
		$this->assertArrayHasKey( 'authors', $data['schema']['properties'] );
	}
}
