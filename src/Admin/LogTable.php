<?php
/**
 * The activity log as a WordPress list table.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Areas;
use Classifence\Log\Log;
use Classifence\Log\Reasons;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Stopped submissions, newest first, filtered by reason, place and monitor
 * mode, searchable by email, address, subject or message.
 */
class LogTable extends \WP_List_Table {

	/**
	 * The filters from the request.
	 *
	 * @var array<string, string>
	 */
	private $filters;

	/**
	 * Create the table.
	 *
	 * @param array<string, string> $filters reason, area, monitored, search.
	 */
	public function __construct( array $filters ) {
		parent::__construct(
			array(
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
			)
		);
		$this->filters = $filters;
	}

	/**
	 * The columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox">',
			'created_at' => __( 'When', 'classifence' ),
			'decision'   => __( 'Decision', 'classifence' ),
			'where'      => __( 'Where', 'classifence' ),
			'email'      => __( 'Email', 'classifence' ),
			'ip'         => __( 'IP address', 'classifence' ),
			'message'    => __( 'Message', 'classifence' ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return array( 'delete' => __( 'Delete', 'classifence' ) );
	}

	/**
	 * Load the page of entries.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page              = 20;
		$result                = Log::query( $this->filters, $per_page, $this->get_pagenum() );
		$this->items           = $result['rows'];
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'created_at' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Shown when nothing matches.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'Nothing stopped yet. Entries appear here when a submission is refused, sent to spam, or would have been in monitor mode.', 'classifence' );
	}

	/**
	 * The checkbox column.
	 *
	 * @param array<string, mixed> $item The entry.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="ids[]" value="%d">', (int) $item['id'] );
	}

	/**
	 * The time, in the site's time zone.
	 *
	 * @param array<string, mixed> $item The entry.
	 * @return string
	 */
	protected function column_created_at( $item ) {
		return esc_html( (string) get_date_from_gmt( (string) $item['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
	}

	/**
	 * The row actions, under the time (WordPress adds the toggle for small screens).
	 *
	 * @param array<string, mixed> $item        The entry.
	 * @param string               $column_name The column.
	 * @param string               $primary     The primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $column_name !== $primary ) {
			return '';
		}
		$actions            = array();
		$id                 = (int) $item['id'];
		$actions['details'] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url(
				LogPage::url(
					array_merge(
						array_filter( $this->filters ),
						array(
							'entry' => (string) $id,
							'paged' => (string) $this->get_pagenum(),
						)
					)
				)
			),
			esc_html__( 'Details', 'classifence' )
		);
		if ( '' !== (string) $item['email'] ) {
			$actions['allow_email'] = $this->action_link( 'allow_email', $id, __( 'Always allow this email', 'classifence' ) );
		}
		if ( '' !== (string) $item['ip'] ) {
			$actions['allow_ip'] = $this->action_link( 'allow_ip', $id, __( 'Always allow this address', 'classifence' ) );
		}
		if ( in_array( (string) $item['reason'], array( 'disposable_email', 'undeliverable_email' ), true ) ) {
			$actions['report'] = $this->action_link( 'report', $id, __( 'Report: not disposable', 'classifence' ) );
		}
		if ( 'comment' === (string) $item['area'] && in_array( (string) $item['action'], array( 'spam', 'block' ), true ) ) {
			$actions['spam_folder'] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'edit-comments.php?comment_status=spam' ) ), esc_html__( 'Spam comments', 'classifence' ) );
		}
		$actions['delete'] = $this->action_link( 'delete', $id, __( 'Delete', 'classifence' ) );
		return $this->row_actions( $actions );
	}

	/**
	 * The decision and its reason.
	 *
	 * @param array<string, mixed> $item The entry.
	 * @return string
	 */
	protected function column_decision( $item ) {
		$actions = array(
			'block' => __( 'Refused', 'classifence' ),
			'spam'  => __( 'Marked as spam', 'classifence' ),
			'hold'  => __( 'Held for review', 'classifence' ),
		);
		$action  = isset( $actions[ (string) $item['action'] ] ) ? $actions[ (string) $item['action'] ] : (string) $item['action'];
		$reason  = (string) $item['reason'];
		$html    = '<span class="cf-chip cf-chip-' . esc_attr( Reasons::group( $reason ) ) . '">' . esc_html( Reasons::label( $reason ) ) . '</span><br>' . esc_html( $action );
		if ( ! empty( $item['monitored'] ) ) {
			$html .= ' <span class="classifence-badge">' . esc_html__( 'monitor mode: let through', 'classifence' ) . '</span>';
		}
		return $html;
	}

	/**
	 * The form it came from.
	 *
	 * @param array<string, mixed> $item The entry.
	 * @return string
	 */
	protected function column_where( $item ) {
		$areas = Areas::all();
		$area  = isset( $areas[ (string) $item['area'] ] ) ? $areas[ (string) $item['area'] ] : (string) $item['area'];
		$form  = Areas::FORM === (string) $item['area'] ? DashboardPage::form_name( (string) $item['area'], (string) $item['integration'], (string) $item['form_id'] ) : (string) $item['integration'];
		return esc_html( $area ) . '<br><span class="description">' . esc_html( $form ) . '</span>';
	}

	/**
	 * The email.
	 *
	 * @param array<string, mixed> $item The entry.
	 * @return string
	 */
	protected function column_email( $item ) {
		return esc_html( (string) $item['email'] );
	}

	/**
	 * The address, with the country when it was the reason.
	 *
	 * @param array<string, mixed> $item The entry.
	 * @return string
	 */
	protected function column_ip( $item ) {
		$details = json_decode( (string) $item['details'], true );
		$country = is_array( $details ) && isset( $details['country'] ) ? ' (' . $details['country'] . ')' : '';
		return esc_html( (string) $item['ip'] . $country );
	}

	/**
	 * The subject and the start of the message.
	 *
	 * @param array<string, mixed> $item The entry.
	 * @return string
	 */
	protected function column_message( $item ) {
		$subject = (string) $item['subject'];
		$excerpt = wp_html_excerpt( (string) $item['excerpt'], 160, '…' );
		return ( '' !== $subject ? '<strong>' . esc_html( $subject ) . '</strong><br>' : '' ) . esc_html( $excerpt );
	}

	/**
	 * The filters above the table.
	 *
	 * @param string $which top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';
		$reasons = array( '' => __( 'All reasons', 'classifence' ) );
		foreach ( Reasons::all() as $code => $reason ) {
			$reasons[ $code ] = $reason[0];
		}
		$this->select( 'reason', $reasons );
		$this->select( 'area', array_merge( array( '' => __( 'All places', 'classifence' ) ), Areas::all() ) );
		$this->select(
			'monitored',
			array(
				''  => __( 'Applied and monitored', 'classifence' ),
				'0' => __( 'Applied only', 'classifence' ),
				'1' => __( 'Monitor mode only', 'classifence' ),
			)
		);
		submit_button( __( 'Filter', 'classifence' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * A drop-down filter.
	 *
	 * @param string                    $name    The filter.
	 * @param array<int|string, string> $choices Value => label (PHP turns '0' and '1' into int keys).
	 * @return void
	 */
	private function select( $name, array $choices ) {
		$current = isset( $this->filters[ $name ] ) ? (string) $this->filters[ $name ] : '';
		printf( '<select name="%s">', esc_attr( $name ) );
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), selected( $current, (string) $value, false ), esc_html( $label ) );
		}
		echo '</select> ';
	}

	/**
	 * A row action's link, with its nonce.
	 *
	 * @param string $action The action.
	 * @param int    $id     The entry.
	 * @param string $label  The link text.
	 * @return string
	 */
	private function action_link( $action, $id, $label ) {
		$url = LogPage::action_url( $action, $id );
		return sprintf( '<a href="%1$s">%2$s</a>', esc_url( $url ), esc_html( $label ) );
	}
}
