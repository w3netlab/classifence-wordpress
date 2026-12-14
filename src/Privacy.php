<?php
/**
 * WordPress's privacy tools.
 *
 * @package Classifence
 */

namespace Classifence;

use Classifence\Log\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Suggested privacy policy text, and the activity log in WordPress's personal
 * data export and erasure (Tools → Export / Erase Personal Data).
 */
class Privacy {

	const PAGE_SIZE = 100;

	/**
	 * Register with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'policy_text' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
	}

	/**
	 * Suggest text for the site's privacy policy.
	 *
	 * @return void
	 */
	public function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'This site uses Classifence to protect its forms, comments, logins and registrations from spam and abuse.', 'classifence' ) . '</p>'
			. '<p>' . esc_html__( 'When you submit one of these, your IP address and what you typed may be checked on this site against its rules (for example the country your address is in). If the site uses the Classifence service, your email address, IP address and message may be sent to Classifence to check for disposable email addresses and spam, as described in Classifence\'s privacy policy. Nothing is sent until the site\'s administrator enters a Classifence key and agrees to this in the plugin\'s settings.', 'classifence' ) . '</p>'
			. '<p>' . esc_html__( 'Submissions that are stopped are recorded on this site, with the email address, IP address, an excerpt of the message and the reason, and deleted after a set number of days.', 'classifence' ) . '</p>'
			. '<p>' . esc_html__( 'The site also keeps daily counts of submissions per form and what happened to them, with the country of stopped visitors and the domain of refused temporary email addresses. These counts contain no email address, IP address or message.', 'classifence' ) . '</p>'
			. '<p>' . sprintf(
				/* translators: %s: link to Classifence's privacy policy. */
				esc_html__( 'Classifence\'s privacy policy: %s', 'classifence' ),
				'<a href="https://classifence.com/privacy">https://classifence.com/privacy</a>'
			) . '</p>';
		wp_add_privacy_policy_content( 'Classifence', wp_kses_post( $text ) );
	}

	/**
	 * Add the log to the personal data exporters.
	 *
	 * @param array<string, mixed> $exporters The exporters.
	 * @return array<string, mixed>
	 */
	public function add_exporter( $exporters ) {
		$exporters['classifence'] = array(
			'exporter_friendly_name' => __( 'Classifence activity log', 'classifence' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the log to the personal data erasers.
	 *
	 * @param array<string, mixed> $erasers The erasers.
	 * @return array<string, mixed>
	 */
	public function add_eraser( $erasers ) {
		$erasers['classifence'] = array(
			'eraser_friendly_name' => __( 'Classifence activity log', 'classifence' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export one page of an address's log entries.
	 *
	 * @param string $email The address.
	 * @param int    $page  Page number, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export( $email, $page = 1 ) {
		$page  = max( 1, (int) $page );
		$rows  = Log::for_email( (string) $email, self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => 'classifence-log',
				'group_label' => __( 'Classifence activity log', 'classifence' ),
				'item_id'     => 'classifence-log-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Date (UTC)', 'classifence' ),
						'value' => $row['created_at'],
					),
					array(
						'name'  => __( 'Where', 'classifence' ),
						'value' => $row['area'] . ' / ' . $row['integration'],
					),
					array(
						'name'  => __( 'Decision', 'classifence' ),
						'value' => $row['action'] . ( $row['monitored'] ? ' (monitor mode)' : '' ),
					),
					array(
						'name'  => __( 'Reason', 'classifence' ),
						'value' => $row['reason'],
					),
					array(
						'name'  => __( 'IP address', 'classifence' ),
						'value' => $row['ip'],
					),
					array(
						'name'  => __( 'Subject', 'classifence' ),
						'value' => $row['subject'],
					),
					array(
						'name'  => __( 'Message excerpt', 'classifence' ),
						'value' => $row['excerpt'],
					),
				),
			);
		}//end foreach
		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Erase an address's log entries.
	 *
	 * @param string $email The address.
	 * @param int    $page  Page number (all are erased at once).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email, $page = 1 ) {
		unset( $page );
		$removed = Log::erase_email( (string) $email );
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
