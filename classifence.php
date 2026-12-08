<?php
/**
 * Plugin Name:       Classifence – AI-Powered Spam Protection & Lead Intelligence
 * Plugin URI:        https://classifence.com/wordpress
 * Description:       Stops spam, fake sign-ups and disposable email addresses on comments, logins, registrations and contact forms, shows where your real visitors are, and routes each inquiry to the right team with AI.
 * Version:           0.15.0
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

define( 'CLASSIFENCE_VERSION', '0.15.0' );
define( 'CLASSIFENCE_FILE', __FILE__ );
define( 'CLASSIFENCE_DIR', plugin_dir_path( __FILE__ ) );

require CLASSIFENCE_DIR . 'src/autoload.php';

register_activation_hook( __FILE__, array( 'Classifence\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Classifence\\Plugin', 'deactivate' ) );

require CLASSIFENCE_DIR . 'src/functions.php';

Classifence\Plugin::instance()->boot();
