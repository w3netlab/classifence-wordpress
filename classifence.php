<?php
/**
 * Plugin Name:       Classifence – AI Anti-Spam & Fake Sign-up Protection
 * Plugin URI:        https://classifence.com/wordpress
 * Description:       Stops spam and fake sign-ups on comments, logins, registrations and contact forms: country rules, Turnstile and rate limits on your site, plus disposable email detection and AI spam detection from Classifence.
 * Version:           0.12.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            W3netLab Innovations
 * Author URI:        https://classifence.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       classifence
 * Domain Path:       /languages
 *
 * @package Classifence
 */

defined( 'ABSPATH' ) || exit;

define( 'CLASSIFENCE_VERSION', '0.12.0' );
define( 'CLASSIFENCE_FILE', __FILE__ );
define( 'CLASSIFENCE_DIR', plugin_dir_path( __FILE__ ) );

// Classes live in src/ by namespace: Classifence\Api\Client is src/Api/Client.php.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Classifence\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = CLASSIFENCE_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Classifence\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Classifence\\Plugin', 'deactivate' ) );

require CLASSIFENCE_DIR . 'src/functions.php';

Classifence\Plugin::instance()->boot();
