<?php
/**
 * Full-page digest screen under Dashboard.
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the Dashboard > Content Changes screen.
 *
 * The screen is a shell: its script reads the digest from the
 * `revisions-digest/v1/digest` REST endpoint.
 *
 * @since 1.1.0
 */
class Digest_Screen {

	/**
	 * Menu slug of the screen.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	const SLUG = 'revisions-digest';

	/**
	 * Hook suffix returned by add_dashboard_page(), set once the page is registered.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	private static $hook_suffix = '';

	/**
	 * Hook the screen into the admin.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_page' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
	}

	/**
	 * Get the capability the menu item is registered with.
	 *
	 * Any one of {@see get_view_capabilities()} grants access, but a menu item
	 * takes a single capability, so this is the first one the user has.
	 *
	 * @since 1.1.0
	 *
	 * @return string The capability, or an empty string when the user cannot view the digest.
	 */
	public static function get_page_capability(): string {
		foreach ( get_view_capabilities() as $capability ) {
			if ( current_user_can( $capability ) ) {
				return $capability;
			}
		}

		return '';
	}

	/**
	 * Add the screen to the Dashboard menu, for users who can view the digest.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function add_page(): void {
		$capability = self::get_page_capability();
		if ( '' === $capability ) {
			return;
		}

		$hook_suffix = add_dashboard_page(
			__( 'Content Changes', 'revisions-digest' ),
			__( 'Content Changes', 'revisions-digest' ),
			$capability,
			self::SLUG,
			[ self::class, 'render' ]
		);

		self::$hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
	}

	/**
	 * Get the URL of the screen.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, string|int> $args Query arguments to add, eg. `period`.
	 * @return string The screen URL.
	 */
	public static function get_url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => self::SLUG ], $args ),
			admin_url( 'index.php' )
		);
	}

	/**
	 * Get the post types the current user can filter the screen by.
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, array{value: string, label: string}> Post types in the digest that the user can edit.
	 */
	public static function get_post_type_options(): array {
		$options = [];

		foreach ( Digest::get_post_types() as $post_type ) {
			$post_type_object = get_post_type_object( $post_type );
			$capability       = $post_type_object->cap->edit_posts ?? null;
			if ( ! is_string( $capability ) || ! current_user_can( $capability ) ) {
				continue;
			}

			$label     = $post_type_object->labels->name ?? null;
			$options[] = [
				'value' => $post_type,
				'label' => is_string( $label ) ? $label : $post_type,
			];
		}

		return $options;
	}

	/**
	 * Enqueue the screen's script and styles on the screen only.
	 *
	 * @since 1.1.0
	 *
	 * @param string $hook_suffix The current admin page.
	 * @return void
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( '' === self::$hook_suffix || self::$hook_suffix !== $hook_suffix ) {
			return;
		}

		$plugin_url = plugin_dir_url( dirname( __DIR__ ) . '/revisions-digest.php' );

		// Core's diff table styles, as used on the revisions screen.
		wp_enqueue_style( 'revisions' );

		wp_enqueue_style(
			'revisions-digest-screen',
			$plugin_url . 'assets/css/screen.css',
			[ 'wp-components', 'revisions' ],
			VERSION
		);

		wp_enqueue_script(
			'revisions-digest-screen',
			$plugin_url . 'assets/js/screen.js',
			[ 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n', 'wp-a11y', 'wp-url', 'wp-html-entities' ],
			VERSION,
			true
		);

		wp_set_script_translations( 'revisions-digest-screen', 'revisions-digest' );

		wp_localize_script(
			'revisions-digest-screen',
			'revisionsDigestScreen',
			[
				'perPage'   => self::get_per_page(),
				'periods'   => [
					[
						'value' => Digest::PERIOD_DAY,
						'label' => __( 'Today', 'revisions-digest' ),
					],
					[
						'value' => Digest::PERIOD_WEEK,
						'label' => __( 'This week', 'revisions-digest' ),
					],
					[
						'value' => Digest::PERIOD_MONTH,
						'label' => __( 'This month', 'revisions-digest' ),
					],
				],
				'groupings' => [
					[
						'value' => Digest::GROUP_BY_POST,
						'label' => __( 'No grouping', 'revisions-digest' ),
					],
					[
						'value' => Digest::GROUP_BY_DATE,
						'label' => __( 'Date', 'revisions-digest' ),
					],
					[
						'value' => Digest::GROUP_BY_USER,
						'label' => __( 'Author', 'revisions-digest' ),
					],
					[
						'value' => Digest::GROUP_BY_TAXONOMY,
						'label' => __( 'Terms', 'revisions-digest' ),
					],
				],
				'postTypes' => self::get_post_type_options(),
				'defaults'  => [
					'period' => get_configured_period(),
				],
			]
		);
	}

	/**
	 * Get the number of changes shown per page.
	 *
	 * @since 1.1.0
	 *
	 * @return int Changes per page, between 1 and 100.
	 */
	public static function get_per_page(): int {
		/**
		 * Filters the number of changes per page on the Content Changes screen.
		 *
		 * @since 1.1.0
		 *
		 * @param int $per_page Changes per page. Default 10, at most 100.
		 */
		$per_page = apply_filters( 'revisions_digest_screen_per_page', 10 );
		$per_page = is_numeric( $per_page ) ? (int) $per_page : 10;

		return max( 1, min( 100, $per_page ) );
	}

	/**
	 * Render the screen.
	 *
	 * The filters and results are drawn by the screen's script.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can_view_digest() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view this page.', 'revisions-digest' ), 403 );
		}
		?>
		<div class="wrap revisions-digest-screen">
			<h1><?php esc_html_e( 'Content Changes', 'revisions-digest' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Changes to the content you can edit, built from revisions.', 'revisions-digest' ); ?>
			</p>
			<div id="revisions-digest-screen-root">
				<p class="revisions-digest-screen-loading">
					<span class="spinner is-active"></span>
					<?php esc_html_e( 'Loading...', 'revisions-digest' ); ?>
				</p>
			</div>
			<noscript>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'This screen needs JavaScript. The Recent Changes widget on the Dashboard works without it.', 'revisions-digest' ); ?></p>
				</div>
			</noscript>
		</div>
		<?php
	}
}
