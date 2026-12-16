<?php
namespace HostingDoctor;

/**
 * Best-effort owner of an option or table name: WordPress core, a known plugin prefix, or an
 * installed plugin whose slug the name starts with. Every answer says how it was decided, so a
 * reader can discount a weak match.
 */
final class Attribution {
	/** Options created by WordPress core (wp-admin/includes/schema.php populate_options() plus runtime ones). */
	private const CORE = array(
		'siteurl', 'home', 'blogname', 'blogdescription', 'users_can_register', 'admin_email', 'start_of_week', 'use_balanceTags',
		'use_smilies', 'require_name_email', 'comments_notify', 'posts_per_rss', 'rss_use_excerpt', 'mailserver_url', 'mailserver_login',
		'mailserver_pass', 'mailserver_port', 'default_category', 'default_comment_status', 'default_ping_status', 'default_pingback_flag',
		'posts_per_page', 'date_format', 'time_format', 'links_updated_date_format', 'comment_moderation', 'moderation_notify',
		'permalink_structure', 'rewrite_rules', 'hack_file', 'blog_charset', 'moderation_keys', 'active_plugins', 'category_base',
		'ping_sites', 'comment_max_links', 'gmt_offset', 'default_email_category', 'recently_edited', 'template', 'stylesheet',
		'comment_registration', 'html_type', 'use_trackback', 'default_role', 'db_version', 'uploads_use_yearmonth_folders', 'upload_path',
		'blog_public', 'default_link_category', 'show_on_front', 'tag_base', 'show_avatars', 'avatar_rating', 'upload_url_path',
		'thumbnail_size_w', 'thumbnail_size_h', 'thumbnail_crop', 'medium_size_w', 'medium_size_h', 'avatar_default', 'large_size_w',
		'large_size_h', 'image_default_link_type', 'image_default_size', 'image_default_align', 'close_comments_for_old_posts',
		'close_comments_days_old', 'thread_comments', 'thread_comments_depth', 'page_comments', 'comments_per_page', 'default_comments_page',
		'comment_order', 'sticky_posts', 'widget_categories', 'widget_text', 'widget_rss', 'uninstall_plugins', 'timezone_string',
		'page_for_posts', 'page_on_front', 'default_post_format', 'link_manager_enabled', 'finished_splitting_shared_terms', 'site_icon',
		'medium_large_size_w', 'medium_large_size_h', 'wp_page_for_privacy_policy', 'show_comments_cookies_opt_in', 'admin_email_lifespan',
		'disallowed_keys', 'comment_previously_approved', 'auto_plugin_update_send_email', 'auto_theme_update_send_email',
		'auto_update_core_dev', 'auto_update_core_minor', 'auto_update_core_major', 'wp_force_deactivated_plugins',
		'wp_attachment_pages_enabled', 'initial_db_version', 'cron', 'sidebars_widgets', 'fresh_site', 'user_count', 'can_compress_scripts',
		'recovery_keys', 'recovery_mode_email_last_sent', 'https_detection_errors', 'db_upgraded', 'nav_menu_options', 'current_theme',
		'theme_switched', 'auto_updater.lock', 'core_updater.lock', 'site_logo', 'wp_notes_notify', 'widget_block', 'category_children',
		'WPLANG', 'new_admin_email', 'adminhash', 'dashboard_widget_options', 'active_sitewide_plugins', 'wp_calendar_block_has_published_posts',
	);

	/** Core option name prefixes: [prefix, label]. */
	private const CORE_PREFIXES = array(
		array( '_transient_', 'transients (core API)' ),
		array( '_site_transient_', 'transients (core API)' ),
		array( 'theme_mods_', 'theme customizer settings' ),
		array( 'widget_', 'widgets (core API)' ),
	);

	/**
	 * Well-known plugin prefixes for names that do not start with the plugin slug.
	 * [prefix, plugin label, plugin directory used to check whether it is installed]
	 */
	private const KNOWN = array(
		array( 'woocommerce_', 'WooCommerce', 'woocommerce' ),
		array( '_wc_', 'WooCommerce', 'woocommerce' ),
		array( 'wc_', 'WooCommerce', 'woocommerce' ),
		array( 'wcpay_', 'WooPayments', 'woocommerce-payments' ),
		array( 'action_scheduler', 'Action Scheduler', 'action-scheduler' ),
		array( 'schema-ActionScheduler', 'Action Scheduler', 'action-scheduler' ),
		array( 'actionscheduler_', 'Action Scheduler', 'action-scheduler' ),
		array( 'wpseo', 'Yoast SEO', 'wordpress-seo' ),
		array( 'yoast', 'Yoast SEO', 'wordpress-seo' ),
		array( 'rank_math', 'Rank Math SEO', 'seo-by-rank-math' ),
		array( 'aioseo', 'All in One SEO', 'all-in-one-seo-pack' ),
		array( 'elementor', 'Elementor', 'elementor' ),
		array( '_elementor', 'Elementor', 'elementor' ),
		array( 'jetpack', 'Jetpack', 'jetpack' ),
		array( 'wordfence', 'Wordfence', 'wordfence' ),
		array( 'wp_rocket', 'WP Rocket', 'wp-rocket' ),
		array( 'rocket_', 'WP Rocket', 'wp-rocket' ),
		array( 'litespeed', 'LiteSpeed Cache', 'litespeed-cache' ),
		array( 'w3tc', 'W3 Total Cache', 'w3-total-cache' ),
		array( 'redis_', 'Redis Object Cache', 'redis-cache' ),
		array( 'objectcache', 'Object Cache Pro', 'object-cache-pro' ),
		array( 'akismet', 'Akismet', 'akismet' ),
		array( 'wpforms', 'WPForms', 'wpforms-lite' ),
		array( 'gform', 'Gravity Forms', 'gravityforms' ),
		array( 'rg_form', 'Gravity Forms', 'gravityforms' ),
		array( 'wpcf7', 'Contact Form 7', 'contact-form-7' ),
		array( 'updraft', 'UpdraftPlus', 'updraftplus' ),
		array( 'wp-smush', 'Smush', 'wp-smushit' ),
		array( 'autoptimize', 'Autoptimize', 'autoptimize' ),
		array( 'googlesitekit', 'Site Kit by Google', 'google-site-kit' ),
		array( 'monsterinsights', 'MonsterInsights', 'google-analytics-for-wordpress' ),
		array( 'rlrsssl', 'Really Simple Security', 'really-simple-ssl' ),
		array( 'icl_', 'WPML', 'sitepress-multilingual-cms' ),
		array( 'wpml', 'WPML', 'sitepress-multilingual-cms' ),
		array( 'polylang', 'Polylang', 'polylang' ),
		array( 'acf_', 'Advanced Custom Fields', 'advanced-custom-fields' ),
		array( 'revslider', 'Slider Revolution', 'revslider' ),
		array( 'et_', 'Divi / Elegant Themes', 'divi-builder' ),
		array( 'itsec', 'Solid Security', 'better-wp-security' ),
		array( 'sucuriscan', 'Sucuri Security', 'sucuri-scanner' ),
		array( 'edd_', 'Easy Digital Downloads', 'easy-digital-downloads' ),
		array( 'mepr', 'MemberPress', 'memberpress' ),
		array( 'learndash', 'LearnDash', 'sfwd-lms' ),
		array( 'ai1wm', 'All-in-One WP Migration', 'all-in-one-wp-migration' ),
		array( 'duplicator', 'Duplicator', 'duplicator' ),
		array( 'wp_mail_smtp', 'WP Mail SMTP', 'wp-mail-smtp' ),
		array( 'cloudflare', 'Cloudflare', 'cloudflare' ),
	);

	/** @var array<string,array{name:string,active:bool}> plugin directory slug => info */
	private $plugins;

	/** @var array<string,bool> */
	private $core;

	/**
	 * @param array<string,array{name:string,active:bool}> $plugins Installed plugins keyed by directory slug (or file name for single-file plugins, without .php).
	 */
	public function __construct( array $plugins ) {
		$this->plugins = $plugins;
		$this->core    = array_fill_keys( self::CORE, true );
	}

	/**
	 * @param string $name  Option name, or a table name with the WordPress prefix removed.
	 * @param string $blogPrefix $wpdb->prefix, for the "{prefix}user_roles" core option.
	 * @return array{owner:string,source:string,installed:bool|null}
	 */
	public function owner( string $name, string $blogPrefix = 'wp_' ): array {
		if ( isset( $this->core[ $name ] ) || $blogPrefix . 'user_roles' === $name ) {
			return array( 'owner' => 'WordPress core', 'source' => 'core', 'installed' => true );
		}

		// A transient is named by whoever set it: attribute the name inside it when we can.
		foreach ( array( '_site_transient_timeout_', '_site_transient_', '_transient_timeout_', '_transient_' ) as $t ) {
			if ( 0 === strpos( $name, $t ) ) {
				$inner = $this->owner( substr( $name, strlen( $t ) ), $blogPrefix );
				if ( 'unknown' !== $inner['source'] && 'core' !== $inner['source'] ) {
					return $inner;
				}
				return array( 'owner' => 'transients (core API)', 'source' => 'core', 'installed' => true );
			}
		}

		// Installed plugin slug match, longest slug first so "woocommerce-payments" beats "woocommerce".
		$best = null;
		foreach ( $this->plugins as $slug => $info ) {
			foreach ( array_unique( array( $slug, str_replace( '-', '_', $slug ) ) ) as $candidate ) {
				if ( strlen( $candidate ) >= 4 && 0 === stripos( $name, $candidate ) && ( null === $best || strlen( $candidate ) > $best[0] ) ) {
					$best = array( strlen( $candidate ), $info['name'] . ( $info['active'] ? '' : ' (inactive)' ) );
				}
			}
		}
		if ( null !== $best ) {
			return array( 'owner' => $best[1], 'source' => 'installed plugin slug', 'installed' => true );
		}

		foreach ( self::KNOWN as $k ) {
			if ( 0 === stripos( $name, $k[0] ) ) {
				$installed = isset( $this->plugins[ $k[2] ] );
				return array( 'owner' => $k[1] . ( $installed ? '' : ' (not installed)' ), 'source' => 'known prefix', 'installed' => $installed );
			}
		}

		foreach ( self::CORE_PREFIXES as $p ) {
			if ( 0 === strpos( $name, $p[0] ) ) {
				return array( 'owner' => $p[1], 'source' => 'core', 'installed' => true );
			}
		}

		return array( 'owner' => 'unknown', 'source' => 'unknown', 'installed' => null );
	}
}
