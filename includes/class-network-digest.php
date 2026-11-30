<?php
/**
 * Network-wide digest for multisite.
 *
 * @package   revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;

/**
 * Summarises content changes across the sites of a network.
 *
 * A site's digest is never built from the network admin: switch_to_blog()
 * does not load the site's own plugins and theme, so post types and filters
 * they add would be missing. Each site builds its digest itself, in a cron
 * event on that site, and records where it cached the result. The network
 * view only reads those cached digests.
 *
 * @since 1.1.0
 *
 * @phpstan-type Entry array{post_id: int, title: string, edit_url: string, type: string, authors: string[], time_html: string, lines_added: int, lines_removed: int}
 * @phpstan-type Summary array{site_id: int, name: string, url: string, dashboard_url: string, status: string, period: string, total: int, entries: list<Entry>}
 */
class Network_Digest {

	/**
	 * AJAX action that checks on one site's summary.
	 *
	 * @since 1.1.0
	 */
	const AJAX_ACTION = 'revisions_digest_network_site';

	/**
	 * Nonce action for the AJAX request.
	 *
	 * @since 1.1.0
	 */
	const NONCE_ACTION = 'revisions_digest_network';

	/**
	 * Widget ID on the network dashboard.
	 *
	 * @since 1.1.0
	 */
	const WIDGET_ID = 'revisions_digest_network_dashboard';

	/**
	 * Cron hook that builds a site's digest on that site.
	 *
	 * @since 1.1.0
	 */
	const BUILD_HOOK = 'revisions_digest_build_network_summary';

	/**
	 * Site option recording where the site's digest is cached.
	 *
	 * @since 1.1.0
	 */
	const CACHE_POINTER_OPTION = 'revisions_digest_network_cache';

	/**
	 * Prefix of the site transient holding the sites a user's widget showed.
	 *
	 * @since 1.1.0
	 */
	const SHOWN_SITES_TRANSIENT = 'revisions_digest_network_shown_';

	/**
	 * Summary status for a site whose digest is cached.
	 *
	 * @since 1.1.0
	 */
	const STATUS_READY = 'ready';

	/**
	 * Summary status for a site whose digest is still being built.
	 *
	 * @since 1.1.0
	 */
	const STATUS_PENDING = 'pending';

	/**
	 * Hook the network digest in. Does nothing outside multisite.
	 *
	 * @since 1.1.0
	 */
	public static function init(): void {
		if ( ! is_multisite() ) {
			return;
		}

		add_action( 'wp_network_dashboard_setup', [ self::class, 'register_widget' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ self::class, 'handle_ajax' ] );
		add_action( self::BUILD_HOOK, [ self::class, 'build_site_cache' ] );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'revisions-digest network', [ self::class, 'cli_network' ] );
		}
	}

	/**
	 * Whether the network digest is turned on.
	 *
	 * By default it is on when the plugin is network activated, because only
	 * then is it tracking changes on every site.
	 *
	 * @since 1.1.0
	 */
	public static function is_enabled(): bool {
		if ( ! is_multisite() ) {
			return false;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$enabled = is_plugin_active_for_network( plugin_basename( dirname( __DIR__ ) . '/revisions-digest.php' ) );

		/**
		 * Filters whether the network-wide digest is available.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $enabled Whether the plugin is network activated.
		 */
		return (bool) apply_filters( 'revisions_digest_network_enabled', $enabled );
	}

	/**
	 * Get the capability needed to view the network digest.
	 *
	 * @since 1.1.0
	 */
	public static function get_capability(): string {
		/**
		 * Filters the capability needed to view the network-wide digest.
		 *
		 * Entries are still limited to posts the viewer can edit on each site.
		 *
		 * @since 1.1.0
		 *
		 * @param string $capability Capability name. Default 'manage_network'.
		 */
		$capability = apply_filters( 'revisions_digest_network_capability', 'manage_network' );

		return is_string( $capability ) && '' !== $capability ? $capability : 'manage_network';
	}

	/**
	 * Whether the current user can view the network digest.
	 *
	 * @since 1.1.0
	 */
	public static function current_user_can_view(): bool {
		return self::is_enabled() && current_user_can( self::get_capability() );
	}

	/**
	 * Get the most number of sites the network digest covers.
	 *
	 * @since 1.1.0
	 */
	public static function get_max_sites(): int {
		/**
		 * Filters how many sites the network-wide digest covers.
		 *
		 * The most recently updated sites are shown first.
		 *
		 * @since 1.1.0
		 *
		 * @param int $max_sites Most sites to include. Default 20.
		 */
		$max = apply_filters( 'revisions_digest_network_max_sites', 20 );

		return max( 1, is_numeric( $max ) ? (int) $max : 20 );
	}

	/**
	 * Get the most number of entries listed for each site.
	 *
	 * @since 1.1.0
	 */
	public static function get_entries_per_site(): int {
		/**
		 * Filters how many changes are listed for each site in the network digest.
		 *
		 * @since 1.1.0
		 *
		 * @param int $entries Most entries per site. Default 5.
		 */
		$entries = apply_filters( 'revisions_digest_network_entries_per_site', 5 );

		return max( 1, is_numeric( $entries ) ? (int) $entries : 5 );
	}

	/**
	 * Get the IDs of the sites the network digest covers.
	 *
	 * Only active sites updated within the last month (the longest digest
	 * period) are included, newest first. Core moves a site's `last_updated`
	 * date whenever a published post of a public post type is saved,
	 * published or unpublished, so a site with no recent change is never
	 * switched to.
	 *
	 * @since 1.1.0
	 *
	 * @return int[] Site IDs.
	 */
	public static function get_site_ids(): array {
		$args = [
			'fields'                 => 'ids',
			'network_id'             => get_current_network_id(),
			'number'                 => self::get_max_sites(),
			'orderby'                => 'last_updated',
			'order'                  => 'DESC',
			'archived'               => 0,
			'spam'                   => 0,
			'deleted'                => 0,
			'update_site_meta_cache' => false,
			'date_query'             => [
				[
					'column'    => 'last_updated',
					'after'     => gmdate( 'Y-m-d H:i:s', time() - get_period_interval( Digest::PERIOD_MONTH ) ),
					'inclusive' => true,
				],
			],
		];

		/**
		 * Filters the query that picks the sites in the network digest.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, mixed> $args Arguments for get_sites().
		 */
		$filtered = apply_filters( 'revisions_digest_network_site_query_args', $args );
		if ( is_array( $filtered ) ) {
			$args = array_merge( $filtered, [ 'fields' => 'ids' ] );
		}

		/**
		 * Arguments for get_sites(), possibly filtered.
		 *
		 * @var array{fields: string} $args
		 */
		$sites = get_sites( $args );
		$ids   = [];

		foreach ( $sites as $site ) {
			$ids[] = $site instanceof \WP_Site ? (int) $site->blog_id : (int) $site;
		}

		return $ids;
	}

	/**
	 * Build the current site's digest and record where it is cached.
	 *
	 * Runs on the site itself (as a cron event), so the site's own plugins,
	 * theme, post types and filters are loaded. Uses the site's configured
	 * period, the same digest its dashboard widget shows.
	 *
	 * @since 1.1.0
	 */
	public static function build_site_cache(): void {
		$period = get_configured_period();
		$digest = new Digest( $period );

		$digest->get_changes();

		update_option(
			self::CACHE_POINTER_OPTION,
			[
				'key'     => $digest->get_cache_key(),
				'version' => self::get_cache_version(),
				'schema'  => Digest::CACHE_SCHEMA,
				'period'  => $period,
			],
			false
		);
	}

	/**
	 * Get the current site's digest cache version.
	 *
	 * @since 1.1.0
	 */
	private static function get_cache_version(): int {
		$version = get_option( Digest::CACHE_VERSION_OPTION, 1 );

		return is_numeric( $version ) ? (int) $version : 1;
	}

	/**
	 * Read the current site's cached digest, as recorded by the site itself.
	 *
	 * @since 1.1.0
	 *
	 * @return array{changes: array<int|string, mixed>, period: string}|null
	 *         The cached changes and their period, or null when the site has
	 *         no cached digest for its current period and content.
	 */
	private static function get_cached_site_changes(): ?array {
		$pointer = get_option( self::CACHE_POINTER_OPTION );

		if (
			! is_array( $pointer )
			|| ! is_string( $pointer['key'] ?? null )
			|| ! is_string( $pointer['period'] ?? null )
			|| ( $pointer['version'] ?? null ) !== self::get_cache_version()
			|| ( $pointer['schema'] ?? null ) !== Digest::CACHE_SCHEMA
			|| get_configured_period() !== $pointer['period']
		) {
			return null;
		}

		// Cached entries hold Text_Diff objects, whose classes must be loaded
		// before the transient is unserialized.
		if ( ! class_exists( 'Text_Diff', false ) ) {
			require_once ABSPATH . WPINC . '/wp-diff.php';
		}

		$changes = get_transient( $pointer['key'] );

		if ( ! is_array( $changes ) ) {
			return null;
		}

		return [
			'changes' => $changes,
			'period'  => $pointer['period'],
		];
	}

	/**
	 * Ask the current site to build its digest.
	 *
	 * Schedules a single cron event on the site (once) and, unless WP-Cron is
	 * turned off, starts that site's cron runner.
	 *
	 * @since 1.1.0
	 */
	private static function schedule_site_build(): void {
		if ( false !== wp_next_scheduled( self::BUILD_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time(), self::BUILD_HOOK );

		/**
		 * Filters whether to start a site's cron runner right after asking it
		 * to build its digest for the network view.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $spawn Default true, unless DISABLE_WP_CRON is set.
		 */
		if ( apply_filters( 'revisions_digest_network_spawn_cron', ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) ) {
			spawn_cron();
		}
	}

	/**
	 * Summarise one site's cached digest for the current user.
	 *
	 * When the site has no current cached digest, the summary is pending and
	 * the site is asked to build one. Nothing is built here.
	 *
	 * @since 1.1.0
	 *
	 * @param int $site_id Site ID.
	 * @return array|null The summary, or null when the site does not exist.
	 * @phpstan-return Summary|null
	 */
	public static function get_site_summary( int $site_id ): ?array {
		if ( ! get_site( $site_id ) ) {
			return null;
		}

		switch_to_blog( $site_id );

		try {
			$summary = [
				'site_id'       => $site_id,
				'name'          => (string) get_bloginfo( 'name' ),
				'url'           => home_url( '/' ),
				'dashboard_url' => admin_url( 'index.php' ),
				'status'        => self::STATUS_PENDING,
				'period'        => get_configured_period(),
				'total'         => 0,
				'entries'       => [],
			];

			$cached = self::get_cached_site_changes();
			if ( null === $cached ) {
				self::schedule_site_build();
				return $summary;
			}

			$changes = Digest::filter_for_user( self::without_unknown_post_types( $cached['changes'] ) );

			foreach ( array_slice( $changes, 0, self::get_entries_per_site() ) as $change ) {
				if ( is_array( $change ) ) {
					$summary['entries'][] = self::summarise_change( $change );
				}
			}

			$summary['status'] = self::STATUS_READY;
			$summary['period'] = $cached['period'];
			$summary['total']  = count( $changes );

			return $summary;
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Drop entries whose post type is not registered in this request.
	 *
	 * A post type registered only by the site's own plugins or theme is not
	 * loaded by switch_to_blog(), so the edit capability of its posts can't be
	 * checked from the network admin. Those entries are left to the site's
	 * own dashboard.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int|string, mixed> $changes Cached digest changes.
	 * @return array<int, mixed> The entries whose post type is registered.
	 */
	private static function without_unknown_post_types( array $changes ): array {
		$known = [];

		foreach ( $changes as $change ) {
			if ( ! is_array( $change ) || ! is_numeric( $change['post_id'] ?? null ) ) {
				continue;
			}

			$post_type = get_post_type( (int) $change['post_id'] );
			if ( is_string( $post_type ) && post_type_exists( $post_type ) ) {
				$known[] = $change;
			}
		}

		return $known;
	}

	/**
	 * Reduce a digest entry to what the network summary shows.
	 *
	 * Called while switched to the entry's site, so links point there.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return array Summary of the entry.
	 * @phpstan-return Entry
	 */
	private static function summarise_change( array $change ): array {
		$post_id  = is_numeric( $change['post_id'] ?? null ) ? (int) $change['post_id'] : 0;
		$latest   = $change['latest'] ?? null;
		$title    = get_the_title( $post_id );
		$diffstat = get_change_diffstat( $change );

		if ( '' === $title && $latest instanceof WP_Post ) {
			$title = $latest->post_title;
		}

		return [
			'post_id'       => $post_id,
			'title'         => '' === $title ? __( '(no title)', 'revisions-digest' ) : $title,
			'edit_url'      => (string) get_edit_post_link( $post_id, 'raw' ),
			'type'          => is_string( $change['type'] ?? null ) ? $change['type'] : 'modified',
			'authors'       => array_values( Digest::get_author_names( (array) ( $change['authors'] ?? [] ) ) ),
			'time_html'     => get_change_time_html( $change ),
			'lines_added'   => $diffstat['added'],
			'lines_removed' => $diffstat['removed'],
		];
	}

	/**
	 * Register the network dashboard widget.
	 *
	 * @since 1.1.0
	 */
	public static function register_widget(): void {
		if ( ! self::current_user_can_view() ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Recent Changes Across the Network', 'revisions-digest' ),
			[ self::class, 'render_widget' ]
		);
	}

	/**
	 * Enqueue the widget's script and styles on the network dashboard.
	 *
	 * @since 1.1.0
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( 'index.php' !== $hook_suffix || ! is_network_admin() || ! self::current_user_can_view() ) {
			return;
		}

		$plugin_url = plugin_dir_url( dirname( __DIR__ ) . '/revisions-digest.php' );

		wp_enqueue_style( 'revisions-digest-widget', $plugin_url . 'assets/css/widget.css', [], VERSION );
		wp_enqueue_style( 'revisions-digest-network', $plugin_url . 'assets/css/network.css', [ 'revisions-digest-widget' ], VERSION );
		wp_enqueue_script( 'revisions-digest-network', $plugin_url . 'assets/js/network.js', [], VERSION, true );

		wp_localize_script(
			'revisions-digest-network',
			'revisionsDigestNetwork',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'i18n'    => [
					'error'    => __( 'Changes for this site could not be loaded.', 'revisions-digest' ),
					'notReady' => __( 'This site\'s digest is not ready yet.', 'revisions-digest' ),
				],
			]
		);
	}

	/**
	 * Render the network dashboard widget.
	 *
	 * Sites with a cached digest render straight away. The rest render as
	 * placeholders that the widget's script checks on until each site has
	 * built its digest.
	 *
	 * @since 1.1.0
	 */
	public static function render_widget(): void {
		$site_ids = self::get_site_ids();
		$shown    = 0;

		// Remember the list, so the widget's script can still check on a site
		// that drops out of it before its digest is ready.
		set_site_transient( self::SHOWN_SITES_TRANSIENT . get_current_user_id(), $site_ids, 15 * MINUTE_IN_SECONDS );

		echo '<div class="revisions-digest-widget revisions-digest-network">';

		foreach ( $site_ids as $site_id ) {
			$summary = self::get_site_summary( $site_id );
			$html    = null === $summary ? '' : self::render_site( $summary );

			if ( '' !== $html ) {
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_site().
				++$shown;
			}
		}

		printf(
			'<p class="revisions-digest-empty"%1$s>%2$s</p>',
			$shown > 0 ? ' hidden' : '',
			esc_html__( 'There have been no content changes on the network recently.', 'revisions-digest' )
		);

		if ( count( $site_ids ) >= self::get_max_sites() ) {
			printf(
				'<p class="revisions-digest-network-note">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: number of sites */
						_n(
							'Showing the %s most recently updated site.',
							'Showing the %s most recently updated sites.',
							count( $site_ids ),
							'revisions-digest'
						),
						number_format_i18n( count( $site_ids ) )
					)
				)
			);
		}

		echo '</div>';
	}

	/**
	 * Get the label for a digest period.
	 *
	 * @since 1.1.0
	 *
	 * @param string $period A Digest::PERIOD_* constant.
	 */
	private static function get_period_label( string $period ): string {
		switch ( $period ) {
			case Digest::PERIOD_DAY:
				return __( 'Today', 'revisions-digest' );
			case Digest::PERIOD_MONTH:
				return __( 'This Month', 'revisions-digest' );
			default:
				return __( 'This Week', 'revisions-digest' );
		}
	}

	/**
	 * Render one site's summary.
	 *
	 * @since 1.1.0
	 *
	 * @param array $summary Output of {@see Network_Digest::get_site_summary()}.
	 * @phpstan-param Summary $summary
	 * @return string Escaped HTML, or an empty string when the site has no changes to show.
	 */
	public static function render_site( array $summary ): string {
		$site_link = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $summary['dashboard_url'] ), esc_html( $summary['name'] ) );

		if ( self::STATUS_PENDING === $summary['status'] ) {
			return sprintf(
				'<div class="revisions-digest-network-site is-pending" data-site-id="%1$d"><h3 class="revisions-digest-network-site-title">%2$s</h3><p class="revisions-digest-network-status"><span class="spinner is-active"></span> <span class="revisions-digest-network-status-text">%3$s</span></p></div>',
				(int) $summary['site_id'],
				$site_link,
				esc_html__( 'Building this site\'s digest...', 'revisions-digest' )
			);
		}

		if ( $summary['total'] < 1 ) {
			return '';
		}

		$html  = sprintf( '<div class="revisions-digest-network-site" data-site-id="%d">', (int) $summary['site_id'] );
		$html .= '<h3 class="revisions-digest-network-site-title">' . $site_link . ' ';
		$html .= sprintf(
			'<span class="revisions-digest-network-count">%1$s &middot; %2$s</span>',
			esc_html(
				sprintf(
					/* translators: %s: number of changed items */
					_n( '%s change', '%s changes', $summary['total'], 'revisions-digest' ),
					number_format_i18n( $summary['total'] )
				)
			),
			esc_html( self::get_period_label( $summary['period'] ) )
		);
		$html .= '</h3><ul class="revisions-digest-network-entries">';

		foreach ( $summary['entries'] as $entry ) {
			$html .= '<li>' . self::render_entry( $entry ) . '</li>';
		}

		$html .= '</ul>';

		if ( $summary['total'] > count( $summary['entries'] ) ) {
			$html .= sprintf(
				'<p class="revisions-digest-network-more"><a href="%1$s">%2$s</a></p>',
				esc_url( $summary['dashboard_url'] ),
				esc_html(
					sprintf(
						/* translators: %s: number of further changes */
						_n( 'View %s more on the site dashboard', 'View %s more on the site dashboard', $summary['total'] - count( $summary['entries'] ), 'revisions-digest' ),
						number_format_i18n( $summary['total'] - count( $summary['entries'] ) )
					)
				)
			);
		}

		return $html . '</div>';
	}

	/**
	 * Render one entry of a site summary.
	 *
	 * @since 1.1.0
	 *
	 * @param array $entry An entry from {@see Network_Digest::summarise_change()}.
	 * @phpstan-param Entry $entry
	 * @return string Escaped HTML.
	 */
	private static function render_entry( array $entry ): string {
		$title    = esc_html( $entry['title'] );
		$edit_url = $entry['edit_url'];
		$html     = '' === $edit_url ? $title : sprintf( '<a href="%1$s">%2$s</a>', esc_url( $edit_url ), $title );

		$meta = [];

		if ( 'added' === $entry['type'] ) {
			$meta[] = esc_html__( 'New', 'revisions-digest' );
		} elseif ( 'removed' === $entry['type'] ) {
			$meta[] = esc_html__( 'Removed', 'revisions-digest' );
		}

		$authors = $entry['authors'];
		if ( ! empty( $authors ) ) {
			/* translators: %l: comma-separated list of author names */
			$meta[] = esc_html( wp_sprintf( __( 'by %l', 'revisions-digest' ), $authors ) );
		}

		$lines = [];
		if ( $entry['lines_added'] > 0 ) {
			$lines[] = sprintf( '<span class="revisions-digest-added">+%s</span>', esc_html( number_format_i18n( $entry['lines_added'] ) ) );
		}
		if ( $entry['lines_removed'] > 0 ) {
			$lines[] = sprintf( '<span class="revisions-digest-removed">-%s</span>', esc_html( number_format_i18n( $entry['lines_removed'] ) ) );
		}
		if ( ! empty( $lines ) ) {
			$meta[] = implode( ' ', $lines );
		}

		// The widget styles put a separator before the time.
		$html .= ' <span class="revisions-digest-network-meta">' . implode( ' &middot; ', $meta ) . $entry['time_html'] . '</span>';

		return $html;
	}

	/**
	 * Build the AJAX response for one site.
	 *
	 * The site must be one the user's network widget showed, or one the
	 * network digest covers now, so the endpoint can't be pointed at other
	 * sites. Nothing is built here: a site without a cached digest stays
	 * pending until its own cron event has run.
	 *
	 * @since 1.1.0
	 *
	 * @param int $site_id Site ID.
	 * @return array{status: string, html: string}|WP_Error Summary status and markup, or an error.
	 */
	public static function get_ajax_response( int $site_id ) {
		if ( ! self::current_user_can_view() ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to view the network digest.', 'revisions-digest' ), [ 'status' => 403 ] );
		}

		$shown = get_site_transient( self::SHOWN_SITES_TRANSIENT . get_current_user_id() );
		$shown = is_array( $shown ) ? array_map( 'absint', array_filter( $shown, 'is_numeric' ) ) : [];

		if ( ! in_array( $site_id, $shown, true ) && ! in_array( $site_id, self::get_site_ids(), true ) ) {
			return new WP_Error( 'invalid_site', __( 'That site is not part of the network digest.', 'revisions-digest' ), [ 'status' => 404 ] );
		}

		$summary = self::get_site_summary( $site_id );

		if ( null === $summary ) {
			return new WP_Error( 'invalid_site', __( 'That site is not part of the network digest.', 'revisions-digest' ), [ 'status' => 404 ] );
		}

		return [
			'status' => $summary['status'],
			'html'   => self::render_site( $summary ),
		];
	}

	/**
	 * Handle the AJAX request for one site's summary.
	 *
	 * @since 1.1.0
	 */
	public static function handle_ajax(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$site_id  = isset( $_POST['site_id'] ) && is_scalar( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$response = self::get_ajax_response( $site_id );

		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			wp_send_json_error( $response->get_error_message(), is_array( $data ) && is_numeric( $data['status'] ?? null ) ? (int) $data['status'] : 400 );
		}

		wp_send_json_success( $response );
	}

	/**
	 * List recent content changes across the network.
	 *
	 * Covers the most recently updated sites, reading the digest each site
	 * has cached for its own period. Sites without a cached digest are asked
	 * to build one and listed as warnings; run the command again later.
	 *
	 * ## OPTIONS
	 *
	 * [--max-sites=<number>]
	 * : Most sites to include. Defaults to the revisions_digest_network_max_sites filter (20).
	 *
	 * [--format=<format>]
	 * : Render output as a table, JSON, CSV, YAML, or count.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp revisions-digest network --max-sites=50 --format=json
	 *
	 * @since 1.1.0
	 *
	 * @param string[]             $args       Positional arguments (unused).
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	public static function cli_network( array $args, array $assoc_args ): void {
		if ( ! self::is_enabled() ) {
			\WP_CLI::error( 'The network digest needs the plugin to be network activated.' );
			return;
		}

		$max_sites = is_numeric( $assoc_args['max-sites'] ?? null ) ? max( 1, (int) $assoc_args['max-sites'] ) : null;
		$limit     = static function () use ( $max_sites ) {
			return $max_sites;
		};

		if ( null !== $max_sites ) {
			add_filter( 'revisions_digest_network_max_sites', $limit );
		}

		$result = self::get_cli_rows();

		if ( null !== $max_sites ) {
			remove_filter( 'revisions_digest_network_max_sites', $limit );
		}

		foreach ( $result['pending'] as $site_id ) {
			\WP_CLI::warning( sprintf( 'Site %d has no cached digest yet. It has been asked to build one.', $site_id ) );
		}

		if ( empty( $result['rows'] ) ) {
			\WP_CLI::success( 'No cached content changes on the network.' );
			return;
		}

		\WP_CLI\Utils\format_items(
			is_string( $assoc_args['format'] ?? null ) ? $assoc_args['format'] : 'table',
			$result['rows'],
			[ 'site_id', 'site', 'period', 'post_id', 'title', 'authors', 'modified' ]
		);
	}

	/**
	 * Build the rows listed by the network CLI command.
	 *
	 * @since 1.1.0
	 *
	 * @return array{rows: array<int, array{site_id: int, site: string, period: string, post_id: int, title: string, authors: int, modified: string}>, pending: int[]}
	 *         Rows from sites with a cached digest, and the IDs of sites asked to build one.
	 */
	public static function get_cli_rows(): array {
		$rows    = [];
		$pending = [];

		foreach ( self::get_site_ids() as $site_id ) {
			switch_to_blog( $site_id );

			try {
				$cached = self::get_cached_site_changes();
				if ( null === $cached ) {
					self::schedule_site_build();
					$pending[] = $site_id;
					continue;
				}

				$name = (string) get_bloginfo( 'name' );
				foreach ( CLI_Command::to_rows( $cached['changes'] ) as $row ) {
					$rows[] = array_merge(
						[
							'site_id' => $site_id,
							'site'    => $name,
							'period'  => $cached['period'],
						],
						$row
					);
				}
			} finally {
				restore_current_blog();
			}
		}

		return [
			'rows'    => $rows,
			'pending' => $pending,
		];
	}
}
