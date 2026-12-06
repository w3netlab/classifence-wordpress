<?php
/**
 * Classifence in the admin menu.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * One menu entry with the Classifence logo: Dashboard (opens first),
 * Activity log and Settings. Knows the screens it added, so the stylesheet
 * and scripts load there only (and the stylesheet on WordPress's Dashboard,
 * for the Classifence box).
 */
class Menu {

	/**
	 * The screens added: page slug => hook suffix.
	 *
	 * @var array<string, string>
	 */
	private static $hooks = array();

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the menu.
	 *
	 * @param Options $options The settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Add the menu and its pages.
	 *
	 * @return void
	 */
	public function add_menu() {
		$dashboard = new DashboardPage( $this->options );
		$log       = new LogPage( $this->options );
		$settings  = new SettingsPage( $this->options );
		$hook      = add_menu_page(
			__( 'Classifence', 'classifence' ),
			__( 'Classifence', 'classifence' ),
			'manage_options',
			DashboardPage::SLUG,
			array( $dashboard, 'render' ),
			Chrome::menu_icon(),
			81
		);
		self::remember( DashboardPage::SLUG, $hook );
		self::remember( DashboardPage::SLUG, add_submenu_page( DashboardPage::SLUG, __( 'Classifence dashboard', 'classifence' ), __( 'Dashboard', 'classifence' ), 'manage_options', DashboardPage::SLUG, array( $dashboard, 'render' ) ) );
		self::remember( LogPage::SLUG, add_submenu_page( DashboardPage::SLUG, __( 'Classifence activity log', 'classifence' ), __( 'Activity log', 'classifence' ), 'manage_options', LogPage::SLUG, array( $log, 'render' ) ) );
		self::remember( SettingsPage::SLUG, add_submenu_page( DashboardPage::SLUG, __( 'Classifence settings', 'classifence' ), __( 'Settings', 'classifence' ), 'manage_options', SettingsPage::SLUG, array( $settings, 'render' ) ) );
	}

	/**
	 * Remember a screen's hook suffix.
	 *
	 * @param string       $slug The page.
	 * @param string|false $hook What WordPress returned.
	 * @return void
	 */
	private static function remember( $slug, $hook ) {
		if ( is_string( $hook ) && '' !== $hook ) {
			self::$hooks[ $slug ] = $hook;
		}
	}

	/**
	 * A screen's hook suffix, or empty when not added (yet).
	 *
	 * @param string $slug The page.
	 * @return string
	 */
	public static function hook( $slug ) {
		return isset( self::$hooks[ $slug ] ) ? self::$hooks[ $slug ] : '';
	}

	/**
	 * Whether a hook suffix is one of the Classifence screens.
	 *
	 * @param string $hook_suffix The screen's hook suffix.
	 * @return bool
	 */
	public static function is_ours( $hook_suffix ) {
		return '' !== (string) $hook_suffix && in_array( (string) $hook_suffix, self::$hooks, true );
	}

	/**
	 * The stylesheet on the Classifence screens and on WordPress's Dashboard
	 * (for the Classifence box); the settings' script on the settings screen.
	 *
	 * @param string $hook_suffix The admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		if ( ! self::is_ours( $hook_suffix ) && 'index.php' !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'classifence-admin', plugins_url( 'assets/admin.css', CLASSIFENCE_FILE ), array(), CLASSIFENCE_VERSION );
	}

	/**
	 * A body class on the Classifence screens, for the page background.
	 *
	 * @param string $classes The classes.
	 * @return string
	 */
	public function body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && self::is_ours( (string) $screen->id ) ) {
			$classes .= ' classifence-screen';
		}
		return $classes;
	}
}
