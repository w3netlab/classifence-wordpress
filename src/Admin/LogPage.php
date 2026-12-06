<?php
/**
 * The Activity log page.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Api\Client;
use Classifence\Country\Countries;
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
	 * Mail services shared by many people: never blocked in one click.
	 */
	const SHARED_MAIL_DOMAINS = array( 'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'yahoo.com', 'ymail.com', 'aol.com', 'icloud.com', 'me.com', 'mac.com', 'proton.me', 'protonmail.com', 'gmx.com', 'gmx.net', 'gmx.de', 'web.de', 'mail.com', 'yandex.com', 'yandex.ru', 'mail.ru', 'zoho.com', 'qq.com', '163.com', '126.com', 'rediffmail.com' );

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
	 * The filters in the request.
	 *
	 * @return array<string, string>
	 */
	public static function filters() {
		$filters = array();
		foreach ( array( 'reason', 'group', 'area', 'monitored' ) as $name ) {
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

		Chrome::open(
			'activity',
			__( 'Activity log', 'classifence' ),
			sprintf(
				/* translators: %d: days. */
				_n( 'Submissions Classifence stopped, or would have in monitor mode. Entries are kept for %d day (Settings, General).', 'Submissions Classifence stopped, or would have in monitor mode. Entries are kept for %d days (Settings, General).', (int) $this->options->get( 'log_retention_days' ), 'classifence' ),
				(int) $this->options->get( 'log_retention_days' )
			)
		);
		$this->render_notice( $deleted );
		$this->chips();
		echo '<div class="classifence-card cf-card cf-table-card">';
		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::SLUG ) );
		$filters = self::filters();
		if ( '' !== $filters['group'] ) {
			printf( '<input type="hidden" name="group" value="%s">', esc_attr( $filters['group'] ) );
		}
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
		$this->drawer();
		Chrome::close();
	}

	/**
	 * The reason groups as chips with their counts: one click filters the log.
	 *
	 * @return void
	 */
	private function chips() {
		$counts  = Reasons::by_group( Log::counts_since( 0 )['reasons'] );
		$current = self::filters()['group'];
		if ( array() === $counts ) {
			return;
		}
		$groups = Reasons::groups();
		echo '<nav class="cf-chips" aria-label="' . esc_attr__( 'Filter by kind', 'classifence' ) . '">';
		printf(
			'<a class="cf-chip%1$s" href="%2$s"%3$s>%4$s <span class="cf-chip-count">%5$s</span></a>',
			'' === $current ? ' is-current' : '',
			esc_url( self::url() ),
			'' === $current ? ' aria-current="page"' : '',
			esc_html__( 'All', 'classifence' ),
			esc_html( number_format_i18n( array_sum( $counts ) ) )
		);
		foreach ( $counts as $group => $count ) {
			if ( 'other' === $group ) {
				continue;
			}
			printf(
				'<a class="cf-chip cf-chip-%1$s%2$s" href="%3$s"%4$s>%5$s <span class="cf-chip-count">%6$s</span></a>',
				esc_attr( $group ),
				$group === $current ? ' is-current' : '',
				esc_url( self::url( array( 'group' => $group ) ) ),
				$group === $current ? ' aria-current="page"' : '',
				esc_html( $groups[ $group ] ),
				esc_html( number_format_i18n( $count ) )
			);
		}
		echo '</nav>';
	}

	/**
	 * The entry asked for with ?entry=, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current_entry() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opening an entry only reads.
		$id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		return $id > 0 ? Log::get( $id ) : null;
	}

	/**
	 * The open entry's details, in a drawer beside the table. A link closes
	 * it: no script.
	 *
	 * @return void
	 */
	public function drawer() {
		$row = self::current_entry();
		if ( null === $row ) {
			return;
		}
		$id = (int) $row['id'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the page number only reads.
		$paged   = isset( $_GET['paged'] ) ? (string) absint( $_GET['paged'] ) : '';
		$back    = self::url( array_filter( array_merge( self::filters(), array( 'paged' => $paged ) ) ) );
		$details = json_decode( (string) $row['details'], true );
		$details = is_array( $details ) ? $details : array();
		$reason  = (string) $row['reason'];
		$explain = Reasons::explain( $reason );
		$actions = array(
			'block' => __( 'Refused', 'classifence' ),
			'spam'  => __( 'Marked as spam', 'classifence' ),
			'hold'  => __( 'Held for review', 'classifence' ),
		);
		$when    = (int) strtotime( (string) $row['created_at'] . ' UTC' );

		printf( '<a class="cf-drawer-backdrop" href="%1$s" aria-label="%2$s"></a>', esc_url( $back ), esc_attr__( 'Close the details', 'classifence' ) );
		echo '<aside class="cf-drawer" aria-labelledby="cf-drawer-title">';
		echo '<div class="cf-drawer-head">';
		printf( '<span class="cf-chip cf-chip-%1$s">%2$s</span>', esc_attr( Reasons::group( $reason ) ), esc_html( Reasons::label( $reason ) ) );
		printf( '<a class="cf-drawer-close" href="%1$s" aria-label="%2$s">&times;</a>', esc_url( $back ), esc_attr__( 'Close the details', 'classifence' ) );
		echo '</div>';
		$decision = isset( $actions[ (string) $row['action'] ] ) ? $actions[ (string) $row['action'] ] : (string) $row['action'];
		if ( ! empty( $row['monitored'] ) ) {
			/* translators: %s: what would have happened, such as Refused. */
			$decision = sprintf( __( 'Monitor mode: let through (would have been: %s)', 'classifence' ), $decision );
		}
		echo '<h2 id="cf-drawer-title" class="cf-drawer-title">' . esc_html( $decision ) . '</h2>';
		echo '<p class="cf-drawer-when">' . esc_html( (string) get_date_from_gmt( (string) $row['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
		/* translators: %s: time, such as 5 mins. */
		echo ' · ' . esc_html( sprintf( __( '%s ago', 'classifence' ), human_time_diff( $when ) ) ) . '</p>';

		echo '<div class="cf-drawer-explain"><p>' . esc_html( $explain[0] ) . '</p><p class="cf-drawer-fix">' . esc_html( $explain[1] ) . '</p></div>';

		$fields = array(
			__( 'Form', 'classifence' )  => DashboardPage::form_name( (string) $row['area'], (string) $row['integration'], (string) $row['form_id'] ),
			__( 'Email', 'classifence' ) => (string) $row['email'],
		);
		$ip     = (string) $row['ip'];
		if ( isset( $details['country'] ) && is_string( $details['country'] ) ) {
			$names = Countries::all();
			$code  = strtoupper( $details['country'] );
			$ip   .= ' · ' . ( isset( $names[ $code ] ) ? $names[ $code ] : $code );
		}
		$fields[ __( 'IP address', 'classifence' ) ] = $ip;
		if ( isset( $details['domain'] ) && is_string( $details['domain'] ) && '' !== $details['domain'] ) {
			$fields[ __( 'Domain checked', 'classifence' ) ] = $details['domain'];
		}
		if ( isset( $details['signals'] ) && is_array( $details['signals'] ) && array() !== $details['signals'] ) {
			$fields[ __( 'AI signals', 'classifence' ) ] = self::signals_text( $details['signals'] );
		}
		$fields[ __( 'Subject', 'classifence' ) ] = (string) $row['subject'];
		if ( isset( $details['request_id'] ) && is_string( $details['request_id'] ) && '' !== $details['request_id'] ) {
			$fields[ __( 'Request ID (for support)', 'classifence' ) ] = $details['request_id'];
		}
		echo '<dl class="cf-drawer-fields">';
		foreach ( $fields as $label => $value ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( $label ), esc_html( (string) $value ) );
		}
		echo '</dl>';
		if ( '' !== trim( (string) $row['excerpt'] ) ) {
			echo '<h3 class="cf-drawer-sub">' . esc_html__( 'Message', 'classifence' ) . '</h3>';
			echo '<div class="cf-drawer-message">' . esc_html( (string) $row['excerpt'] ) . '</div>';
		}

		echo '<div class="cf-drawer-actions">';
		if ( '' !== (string) $row['email'] ) {
			echo self::action_button( 'allow_email', $id, __( 'Always allow this email', 'classifence' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
		}
		if ( '' !== (string) $row['ip'] ) {
			echo self::action_button( 'allow_ip', $id, __( 'Always allow this address', 'classifence' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
		}
		if ( in_array( $reason, array( 'disposable_email', 'undeliverable_email' ), true ) && '' !== $this->options->api_key() ) {
			echo self::action_button( 'report', $id, __( 'Report: not disposable', 'classifence' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
		}
		$domain = self::domain_of( (string) $row['email'] );
		if ( self::can_block_domain( $domain ) && 'blocked_domain' !== $reason ) {
			/* translators: %s: an email domain. */
			echo self::action_button( 'block_domain', $id, sprintf( __( 'Block %s', 'classifence' ), $domain ), true, 'cf-button-danger' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
		}
		echo self::action_button( 'delete', $id, __( 'Delete entry', 'classifence' ), false, 'cf-button-quiet' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- action_button() escapes.
		echo '</div>';
		if ( '' !== $domain && ! self::can_block_domain( $domain ) ) {
			echo '<p class="cf-card-note">' . esc_html__( 'Shared mail services such as Gmail cannot be blocked from here: it would refuse every one of their users. Block the email address on the Rules tab instead.', 'classifence' ) . '</p>';
		}
		echo '</aside>';
	}

	/**
	 * The AI's signals as one line.
	 *
	 * @param array<int|string, mixed> $signals The signals.
	 * @return string
	 */
	public static function signals_text( array $signals ) {
		$parts = array();
		foreach ( $signals as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$parts[] = is_int( $key ) ? (string) $value : $key . ': ' . ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) $value );
			}
		}
		return implode( ', ', $parts );
	}

	/**
	 * An action button for the drawer, with its nonce.
	 *
	 * @param string $action The action.
	 * @param int    $id     The entry.
	 * @param string $label  The text.
	 * @param bool   $stay   Whether to come back to the entry afterwards.
	 * @param string $extra  An extra class.
	 * @return string
	 */
	private static function action_button( $action, $id, $label, $stay, $extra = '' ) {
		return sprintf(
			'<a class="button %1$s" href="%2$s">%3$s</a>',
			esc_attr( $extra ),
			esc_url( self::action_url( $action, $id, $stay ) ),
			esc_html( $label )
		);
	}

	/**
	 * A row action's URL, with its nonce.
	 *
	 * @param string $action The action.
	 * @param int    $id     The entry.
	 * @param bool   $stay   Whether to come back to the entry afterwards.
	 * @return string
	 */
	public static function action_url( $action, $id, $stay = false ) {
		$args = array(
			'action'     => 'classifence_log_action',
			'log_action' => $action,
			'id'         => $id,
		);
		if ( $stay ) {
			$args['stay'] = 1;
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'classifence_log_' . $action . '_' . $id );
	}

	/**
	 * An email's domain, lower case.
	 *
	 * @param string $email The email.
	 * @return string
	 */
	public static function domain_of( $email ) {
		$at = strrpos( (string) $email, '@' );
		return false === $at ? '' : strtolower( trim( substr( (string) $email, $at + 1 ) ) );
	}

	/**
	 * Whether a domain may be blocked in one click: not a shared mail service
	 * (blocking Gmail would refuse every Gmail user) and not this site's own.
	 *
	 * @param string $domain The domain.
	 * @return bool
	 */
	public static function can_block_domain( $domain ) {
		$domain = strtolower( (string) $domain );
		if ( array( $domain ) !== Options::clean_domains( $domain ) ) {
			return false;
		}
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' !== $own && ( $domain === $own || 'www.' . $domain === $own ) ) {
			return false;
		}
		/**
		 * Mail services shared by many people, which the activity log never
		 * offers to block.
		 *
		 * @param string[] $domains The domains.
		 */
		$shared = (array) apply_filters( 'classifence_shared_mail_domains', self::SHARED_MAIL_DOMAINS );
		return ! in_array( $domain, $shared, true );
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
			'blocked'       => array( 'success', __( 'The domain is now blocked: emails from it are refused (Rules tab).', 'classifence' ) ),
			'not_blocked'   => array( 'error', __( 'That domain cannot be blocked from here: it is a shared mail service or this site\'s own.', 'classifence' ) ),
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
	 * @param string $action allow_email, allow_ip, block_domain, report or delete.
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
			case 'block_domain':
				$domain = self::domain_of( (string) $row['email'] );
				if ( ! self::can_block_domain( $domain ) ) {
					return 'not_blocked';
				}
				$this->add_to_list( 'blocked_domains', $domain );
				return 'blocked';
			case 'report':
				$domain   = strtolower( (string) substr( (string) strrchr( (string) $row['email'], '@' ), 1 ) );
				$response = ( new Client( $this->options->api_key() ) )->feedback( $domain, 'clean' );
				return $response->ok() ? 'reported' : 'report_failed';
			default:
				Log::delete( array( $id ) );
				return 'deleted';
		}//end switch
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
		$stay   = ! empty( $_GET['stay'] );
		// phpcs:enable
		$this->guard( 'classifence_log_' . $action . '_' . $id );
		if ( ! in_array( $action, array( 'allow_email', 'allow_ip', 'block_domain', 'report', 'delete' ), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'classifence' ), 400 );
		}
		$args = array( 'classifence_notice' => $this->apply( $action, $id ) );
		if ( $stay && 'delete' !== $action ) {
			$args['entry'] = (string) $id;
		}
		wp_safe_redirect( self::url( $args ) );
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
