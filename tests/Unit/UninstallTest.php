<?php
/**
 * The uninstall file on its own, as WordPress runs it.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Unit;

/**
 * WordPress includes uninstall.php without the plugin's main file, so nothing
 * of the plugin is loaded. Run it in a separate PHP process with a few
 * WordPress functions stubbed: it must load every class it needs by itself
 * (0.13.0 named a deleted file and could not be removed from the Plugins
 * screen).
 */
class UninstallTest extends TestCase {

	/**
	 * Run uninstall.php in a fresh PHP process.
	 *
	 * @param bool $delete Whether the site asked to delete its data.
	 * @return array{0: int, 1: string} Exit code and output.
	 */
	private function run_uninstall( $delete ) {
		$plugin = dirname( __DIR__, 2 );
		$script = tempnam( sys_get_temp_dir(), 'uninstall' ) . '.php';
		$code   = <<<'PHP'
<?php
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'WP_UNINSTALL_PLUGIN', 'classifence/classifence.php' );
$GLOBALS['deleted'] = array();
function is_multisite() { return false; }
function get_option( $name, $fallback = false ) {
	return 'classifence_settings' === $name ? array( 'delete_data_on_uninstall' => DELETE ) : $fallback;
}
function delete_option( $name ) { $GLOBALS['deleted'][] = $name; return true; }
function delete_transient( $name ) { return true; }
function delete_metadata( $type, $id, $key, $value = '', $all = false ) { $GLOBALS['deleted'][] = 'meta:' . $key; return true; }
function wp_clear_scheduled_hook( $hook ) { return 0; }
function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir() . '/classifence-uninstall-test' ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function wp_delete_file( $file ) {}
class Wpdb_Stub {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public function prepare( $query, ...$args ) { return $query; }
	public function query( $query ) { return 0; }
	public function esc_like( $text ) { return $text; }
}
$GLOBALS['wpdb'] = new Wpdb_Stub();
include PLUGIN . '/uninstall.php';
echo 'ran; deleted ', count( $GLOBALS['deleted'] ), ' options';
PHP;
		$code   = str_replace( array( 'DELETE', 'PLUGIN . ' ), array( $delete ? 'true' : 'false', var_export( $plugin, true ) . ' . ' ), $code );
		file_put_contents( $script, $code );
		$output = array();
		$status = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1', $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- a test runs uninstall.php in a separate PHP process.
		unlink( $script );
		return array( $status, implode( "\n", $output ) );
	}

	public function test_uninstall_runs_with_nothing_of_the_plugin_loaded() {
		list( $status, $output ) = $this->run_uninstall( false );
		$this->assertSame( 0, $status, $output );
		$this->assertSame( 'ran; deleted 0 options', $output );
	}

	public function test_uninstall_deletes_the_data_when_asked() {
		list( $status, $output ) = $this->run_uninstall( true );
		$this->assertSame( 0, $status, $output );
		$this->assertMatchesRegularExpression( '/^ran; deleted [1-9][0-9]* options$/', $output );
	}
}
