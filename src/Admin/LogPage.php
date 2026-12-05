<?php
/**
 * The Activity log page.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Api\Client;
use Classifence\Log\Log;
use Classifence\Log\Reasons;
use Classifence\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Classifence → Activity log: what was stopped and why, with actions to
 * correct a mistake (always allow an email or address, report a domain that
 * is not disposable), delete entries, and export them as CSV.
 */
class LogPage {

	const SLUG = 'classifence-log';

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the page.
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
		add_action( 'admin_menu', array( $this, 'add_menu' ), 20 );
		add_action( 'admin_post_classifence_log_action', array( $this, 'handle_action' ) );
		add_action( 'admin_post_classifence_log_csv', array( $this, 'handle_csv' ) );
		add_action( 'admin_post_classifence_log_clear', array( $this, 'handle_clear' ) );
	}

	/**
	 * The page's URL.
	 *
	 * @param array<string, string> $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Add Settings and Activity log under Classifence.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_submenu_page( SettingsPage::SLUG, __( 'Classifence settings', 'classifence' ), __( 'Settings', 'classifence' ), 'manage_options', SettingsPage::SLUG );
		add_submenu_page( SettingsPage::SLUG, __( 'Classifence activity log', 'classifence' ), __( 'Activity log', 'classifence' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * The filters in the request.
	 *
	 * @return array<string, string>
	 */
	public static function filters() {
		$filters = array();
		foreach ( array( 'reason', 'area', 'monitored' ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filters only read.
			$filters[ $name ] = isset( $_REQUEST[ $name ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $name ] ) ) : '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the search only reads.
		$filters['search'] = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		return $filters;
	}

	/**
	 * Show the page; delete the checked entries first, if asked.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ) );
		}
		$table   = new LogTable( self::filters() );
		$deleted = $this->bulk_delete( $table );
		$table->prepare_items();

		echo '<div class="wrap classifence">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Activity log', 'classifence' ) . '</h1>';
		$this->render_notice( $deleted );
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: %d: days. */
					_n( 'Submissions Classifence stopped, or would have in monitor mode. Entries are kept for %d day (General tab).', 'Submissions Classifence stopped, or would have in monitor mode. Entries are kept for %d days (General tab).', (int) $this->options->get( 'log_retention_days' ), 'classifence' ),
					(int) $this->options->get( 'log_retention_days' )
				)
			)
		);
		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::SLUG ) );
		$table->search_box( __( 'Search', 'classifence' ), 'classifence-log' );
		$table->display();
		echo '</form>';

		echo '<div class="classifence-actions">';
		$csv = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'classifence_log_csv' ), array_filter( self::filters() ) ), admin_url( 'admin-post.php' ) ), 'classifence_log_csv' );
		printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $csv ), esc_html__( 'Export as CSV', 'classifence' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(this.dataset.confirm);" data-confirm="' . esc_attr__( 'Delete every entry of the activity log?', 'classifence' ) . '">';
		wp_nonce_field( 'classifence_log_clear' );
		echo '<input type="hidden" name="action" value="classifence_log_clear">';
		submit_button( __( 'Clear the log', 'classifence' ), 'delete', 'submit', false );
		echo '</form></div>';
		echo '</div>';
	}

	/**
	 * Delete the checked entries when the bulk action was chosen.
	 *
	 * @param LogTable $table The table.
	 * @return int Entries deleted.
	 */
	private function bulk_delete( LogTable $table ) {
		if ( 'delete' !== $table->current_action() ) {
			return 0;
		}
		check_admin_referer( 'bulk-entries' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked just above.
		$ids = isset( $_REQUEST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['ids'] ) ) : array();
		return Log::delete( $ids );
	}

	/**
	 * The notice after an action.
	 *
	 * @param int $deleted Entries deleted by a bulk action.
	 * @return void
	 */
	private function render_notice( $deleted ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects one of our fixed messages.
		$code     = isset( $_GET['classifence_notice'] ) ? sanitize_key( wp_unslash( $_GET['classifence_notice'] ) ) : '';
		$messages = array(
			'allowed_email' => array( 'success', __( 'The email is now always allowed (Rules tab).', 'classifence' ) ),
			'allowed_ip'    => array( 'success', __( 'The address is now always allowed (Rules tab).', 'classifence' ) ),
			'reported'      => array( 'success', __( 'Thanks: the domain was reported to Classifence as not disposable. It is checked by people before the list changes.', 'classifence' ) ),
			'report_failed' => array( 'error', __( 'The report could not be sent. Check the connection on the Connection tab.', 'classifence' ) ),
			'deleted'       => array( 'success', __( 'Entry deleted.', 'classifence' ) ),
			'cleared'       => array( 'success', __( 'The log is cleared.', 'classifence' ) ),
			'missing'       => array( 'error', __( 'That entry no longer exists.', 'classifence' ) ),
		);
		if ( $deleted > 0 ) {
			$messages['bulk'] = array(
				'success',
				sprintf(
					/* translators: %d: entries. */
					_n( '%d entry deleted.', '%d entries deleted.', $deleted, 'classifence' ),
					$deleted
				),
			);
			$code             = 'bulk';
		}
		if ( isset( $messages[ $code ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
		}
	}

	/**
	 * Apply a row action to an entry.
	 *
	 * @param string $action allow_email, allow_ip, report or delete.
	 * @param int    $id     The entry.
	 * @return string The notice code.
	 */
	public function apply( $action, $id ) {
		$row = Log::get( $id );
		if ( null === $row ) {
			return 'missing';
		}
		switch ( $action ) {
			case 'allow_email':
				$this->add_to_list( 'allowed_emails', strtolower( (string) $row['email'] ) );
				return 'allowed_email';
			case 'allow_ip':
				$this->add_to_list( 'allowed_ips', (string) $row['ip'] );
				return 'allowed_ip';
			case 'report':
				$domain   = strtolower( (string) substr( (string) strrchr( (string) $row['email'], '@' ), 1 ) );
				$response = ( new Client( $this->options->api_key() ) )->feedback( $domain, 'clean' );
				return $response->ok() ? 'reported' : 'report_failed';
			default:
				Log::delete( array( $id ) );
				return 'deleted';
		}
	}

	/**
	 * Add a line to a list setting (allowlists), keeping the other settings.
	 *
	 * @param string $name  The list setting.
	 * @param string $value The line.
	 * @return void
	 */
	private function add_to_list( $name, $value ) {
		if ( '' === $value ) {
			return;
		}
		$settings          = $this->options->all();
		$lines             = $this->options->list_of( $name );
		$lines[]           = $value;
		$settings[ $name ] = implode( "\n", array_unique( $lines ) );
		update_option( Options::OPTION, $settings );
		$this->options->flush();
	}

	/**
	 * Form handler: a row action.
	 *
	 * @return void
	 */
	public function handle_action() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is checked below, for this action and entry.
		$action = isset( $_GET['log_action'] ) ? sanitize_key( wp_unslash( $_GET['log_action'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		// phpcs:enable
		$this->guard( 'classifence_log_' . $action . '_' . $id );
		if ( ! in_array( $action, array( 'allow_email', 'allow_ip', 'report', 'delete' ), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'classifence' ), 400 );
		}
		wp_safe_redirect( self::url( array( 'classifence_notice' => $this->apply( $action, $id ) ) ) );
		exit;
	}

	/**
	 * Form handler: clear the log.
	 *
	 * @return void
	 */
	public function handle_clear() {
		$this->guard( 'classifence_log_clear' );
		Log::clear();
		wp_safe_redirect( self::url( array( 'classifence_notice' => 'cleared' ) ) );
		exit;
	}

	/**
	 * Form handler: download the (filtered) log as CSV.
	 *
	 * @return void
	 */
	public function handle_csv() {
		$this->guard( 'classifence_log_csv' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="classifence-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a download.
		if ( false === $out ) {
			exit;
		}
		self::write_csv( $out, self::filters() );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Write the log as CSV.
	 *
	 * @param resource              $out     Where to write.
	 * @param array<string, string> $filters As for Log::query().
	 * @return int Rows written.
	 */
	public static function write_csv( $out, array $filters ) {
		fputcsv( $out, array( 'Date (UTC)', 'Decision', 'Reason', 'Monitor mode', 'Where', 'Plugin', 'Form', 'Email', 'IP address', 'Subject', 'Message excerpt' ), ',', '"', '\\' );
		return Log::each(
			$filters,
			static function ( $row ) use ( $out ) {
				$cells = array(
					$row['created_at'],
					$row['action'],
					Reasons::label( (string) $row['reason'] ),
					$row['monitored'] ? 'yes' : 'no',
					$row['area'],
					$row['integration'],
					$row['form_id'],
					$row['email'],
					$row['ip'],
					$row['subject'],
					$row['excerpt'],
				);
				fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), $cells ), ',', '"', '\\' );
			}
		);
	}

	/**
	 * A cell a spreadsheet will not run as a formula.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Stop unless an administrator sent the request from this site.
	 *
	 * @param string $action The nonce action.
	 * @return void
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), 403 );
		}
		check_admin_referer( $action );
	}
}
