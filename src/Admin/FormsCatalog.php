<?php
/**
 * The site's forms, by name.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Areas;
use Classifence\Stats\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * The forms a profile can be chosen for, keyed as ClassifenceCheck::form_key()
 * names them: WordPress's comments and registration, each Contact Form 7,
 * WPForms and Forminator form (posts, by title), each Fluent Forms form (its
 * own table), each Elementor Pro Form widget (found in the pages' Elementor
 * data), and any other form the statistics have seen in the last 90 days
 * (custom forms, forms whose plugin was deactivated). Read on the settings
 * page only.
 */
class FormsCatalog {

	/**
	 * Most forms listed per plugin.
	 */
	const LIMIT = 100;

	/**
	 * Every form: key => label and plugin.
	 *
	 * @return array<string, array{label: string, plugin: string}>
	 */
	public static function all() {
		$forms = array(
			'area:' . Areas::COMMENT  => array(
				'label'  => __( 'Comments', 'classifence' ),
				'plugin' => 'WordPress',
			),
			'area:' . Areas::REGISTER => array(
				'label'  => __( 'Registration', 'classifence' ),
				'plugin' => 'WordPress',
			),
		);
		$posts = array(
			'cf7'        => array( 'wpcf7_contact_form', 'Contact Form 7' ),
			'wpforms'    => array( 'wpforms', 'WPForms' ),
			'forminator' => array( 'forminator_forms', 'Forminator' ),
		);
		foreach ( $posts as $integration => $type ) {
			if ( ! post_type_exists( $type[0] ) ) {
				continue;
			}
			$ids = get_posts(
				array(
					'post_type'      => $type[0],
					'post_status'    => 'any',
					'posts_per_page' => self::LIMIT,
					'orderby'        => 'title',
					'order'          => 'ASC',
					'fields'         => 'ids',
				)
			);
			foreach ( $ids as $id ) {
				$forms[ $integration . ':' . (int) $id ] = array(
					'label'  => '' !== get_the_title( $id ) ? get_the_title( $id ) : '#' . (int) $id,
					'plugin' => $type[1],
				);
			}
		}//end foreach
		$forms = array_merge( $forms, self::fluent_forms(), self::elementor_forms() );

		// Forms the statistics have seen that are not listed yet.
		$to = Stats::today();
		foreach ( Stats::by_form( Stats::today( (int) strtotime( '-90 days' ) ), $to ) as $row ) {
			if ( Areas::FORM !== $row['area'] ) {
				continue;
			}
			$key = $row['integration'] . ':' . $row['form_id'];
			if ( ! isset( $forms[ $key ] ) && preg_match( '/^[a-z0-9_]{2,20}:[A-Za-z0-9_-]{1,64}$/', $key ) ) {
				$forms[ $key ] = array(
					'label'  => DashboardPage::form_name( Areas::FORM, $row['integration'], $row['form_id'] ),
					'plugin' => __( 'Seen in the statistics', 'classifence' ),
				);
			}
		}
		return $forms;
	}

	/**
	 * A form's name, for a key that may no longer be listed.
	 *
	 * @param string $key The form's key.
	 * @return string
	 */
	public static function label( $key ) {
		if ( 'default' === $key ) {
			return __( 'Every other form', 'classifence' );
		}
		$all = self::all();
		if ( isset( $all[ $key ] ) ) {
			return 'WordPress' === $all[ $key ]['plugin'] || 0 === strpos( $all[ $key ]['label'], $all[ $key ]['plugin'] ) ? $all[ $key ]['label'] : $all[ $key ]['plugin'] . ': ' . $all[ $key ]['label'];
		}
		$parts = explode( ':', (string) $key, 2 );
		if ( 2 === count( $parts ) && 'area' === $parts[0] ) {
			return DashboardPage::form_name( $parts[1], 'core', '' );
		}
		return 2 === count( $parts ) ? DashboardPage::form_name( Areas::FORM, $parts[0], $parts[1] ) : (string) $key;
	}

	/**
	 * Fluent Forms' forms, from its own table.
	 *
	 * @return array<string, array{label: string, plugin: string}>
	 */
	private static function fluent_forms() {
		global $wpdb;
		if ( ! defined( 'FLUENTFORM' ) && ! defined( 'FLUENTFORM_VERSION' ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'fluentform_forms';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fluent Forms' own table, read on the settings page only; it has no API for listing forms.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title FROM %i ORDER BY title ASC LIMIT %d', $table, self::LIMIT ), ARRAY_A );
		// phpcs:enable
		$forms = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$forms[ 'fluentforms:' . (int) $row['id'] ] = array(
				'label'  => '' !== (string) $row['title'] ? (string) $row['title'] : '#' . (int) $row['id'],
				'plugin' => 'Fluent Forms',
			);
		}
		return $forms;
	}

	/**
	 * Elementor Pro's Form widgets, from the pages' Elementor data: each
	 * widget's element ID is the form's ID.
	 *
	 * @return array<string, array{label: string, plugin: string}>
	 */
	private static function elementor_forms() {
		global $wpdb;
		if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- read on the settings page only; Elementor has no API for finding its widgets.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND meta_value LIKE %s LIMIT %d', $wpdb->postmeta, '_elementor_data', '%' . $wpdb->esc_like( '"widgetType":"form"' ) . '%', 50 ), ARRAY_A );
		$forms = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data = json_decode( (string) $row['meta_value'], true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$page = get_the_title( (int) $row['post_id'] );
			foreach ( self::form_widgets( $data ) as $id => $name ) {
				$forms[ 'elementor:' . $id ] = array(
					/* translators: 1: the form's name, 2: the page it is on. */
					'label'  => sprintf( __( '%1$s (on %2$s)', 'classifence' ), '' !== $name ? $name : '#' . $id, '' !== $page ? $page : '#' . (int) $row['post_id'] ),
					'plugin' => 'Elementor Pro',
				);
				if ( count( $forms ) >= self::LIMIT ) {
					return $forms;
				}
			}
		}
		return $forms;
	}

	/**
	 * The Form widgets in Elementor data: element ID => form name.
	 *
	 * @param array<int|string, mixed> $elements Elementor's elements.
	 * @return array<string, string>
	 */
	public static function form_widgets( array $elements ) {
		$out = array();
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['widgetType'], $element['id'] ) && 'form' === $element['widgetType'] && preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string) $element['id'] ) ) {
				$name                           = isset( $element['settings']['form_name'] ) ? (string) $element['settings']['form_name'] : '';
				$out[ (string) $element['id'] ] = sanitize_text_field( $name );
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$out += self::form_widgets( $element['elements'] );
			}
		}
		return $out;
	}
}
