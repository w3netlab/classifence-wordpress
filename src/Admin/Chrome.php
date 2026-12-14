<?php
/**
 * The frame around every Classifence screen.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Connection;
use Classifence\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The brand header (logo, plan, connection, account links), the main
 * navigation, a section's sub-navigation and the page heading, in the
 * Classifence customer dashboard's look (assets/admin.css, scoped to
 * .cf-app so WordPress's own screens keep theirs).
 *
 * Sections group the settings tabs: Protection holds Forms, Traps and
 * limits, Countries and Turnstile; Settings holds Connection, General, Tools
 * and any tab another extension adds. Every tab keeps its own URL
 * (admin.php?page=classifence&tab=…) and form.
 */
class Chrome {

	/**
	 * The settings tabs of each section that has more than one, in order.
	 */
	const GROUPS = array(
		'protection' => array( 'forms', 'protection', 'countries', 'turnstile' ),
		'settings'   => array( 'connection', 'general', 'tools' ),
	);

	/**
	 * The customer dashboard, for the account links.
	 */
	const ACCOUNT_URL = 'https://app.classifence.com/';

	/**
	 * The main navigation: section => label, icon, URL.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function sections() {
		return array(
			'dashboard'  => array( __( 'Dashboard', 'classifence' ), 'dashboard', admin_url( 'admin.php?page=' . DashboardPage::SLUG ) ),
			'activity'   => array( __( 'Activity', 'classifence' ), 'audit', admin_url( 'admin.php?page=' . LogPage::SLUG ) ),
			'protection' => array( __( 'Protection', 'classifence' ), 'shield', SettingsPage::url( 'forms' ) ),
			'cloud'      => array( __( 'AI and email', 'classifence' ), 'messages', SettingsPage::url( 'cloud' ) ),
			'rules'      => array( __( 'Rules', 'classifence' ), 'rules', SettingsPage::url( 'rules' ) ),
			'settings'   => array( __( 'Settings', 'classifence' ), 'settings', SettingsPage::url( 'connection' ) ),
		);
	}

	/**
	 * The section a settings tab belongs to.
	 *
	 * @param string $tab The tab.
	 * @return string
	 */
	public static function section_for_tab( $tab ) {
		foreach ( self::GROUPS as $section => $tabs ) {
			if ( in_array( $tab, $tabs, true ) ) {
				return $section;
			}
		}
		if ( in_array( $tab, array( 'cloud', 'rules' ), true ) ) {
			return $tab;
		}
		// A tab added by an extension sits under Settings.
		return 'settings';
	}

	/**
	 * The tabs a section's sub-navigation shows, of those that exist.
	 *
	 * @param string                $section The section.
	 * @param array<string, string> $tabs    Every tab: slug => title.
	 * @return array<string, string>
	 */
	public static function subnav( $section, array $tabs ) {
		$out = array();
		foreach ( $tabs as $slug => $title ) {
			if ( self::section_for_tab( $slug ) === $section ) {
				$out[ $slug ] = $title;
			}
		}
		if ( isset( self::GROUPS[ $section ] ) ) {
			// The group's own order first, extensions' tabs after.
			$order = array_flip( self::GROUPS[ $section ] );
			uksort(
				$out,
				static function ( $a, $b ) use ( $order ) {
					$x = isset( $order[ $a ] ) ? $order[ $a ] : 99;
					$y = isset( $order[ $b ] ) ? $order[ $b ] : 99;
					return $x - $y;
				}
			);
		}
		return count( $out ) > 1 ? $out : array();
	}

	/**
	 * Open the frame: header, navigation and the page's heading.
	 *
	 * @param string $section  The current section.
	 * @param string $title    The page's heading.
	 * @param string $subtitle A line under it.
	 * @return void
	 */
	public static function open( $section, $title, $subtitle = '' ) {
		echo '<div class="wrap classifence cf-app">';
		echo '<header class="cf-header">';
		self::brand();
		self::nav( $section );
		echo '</header>';
		echo '<div class="cf-page-head"><h1 class="cf-title">' . esc_html( $title ) . '</h1>';
		if ( '' !== $subtitle ) {
			echo '<p class="cf-subtitle">' . esc_html( $subtitle ) . '</p>';
		}
		echo '</div>';
		// WordPress moves admin notices to just after this marker.
		echo '<hr class="wp-header-end">';
		// Until setup is done, every Classifence screen says so (not dismissible: it is the plugin's own screen).
		if ( ! Setup::is_complete() && ! Setup::requested() && current_user_can( 'manage_options' ) ) {
			Setup::card();
		}
	}

	/**
	 * A section's sub-navigation, as pills.
	 *
	 * @param array<string, string> $tabs    Slug => title.
	 * @param string                $current The current tab.
	 * @return void
	 */
	public static function pills( array $tabs, $current ) {
		if ( array() === $tabs ) {
			return;
		}
		echo '<nav class="cf-pills" aria-label="' . esc_attr__( 'Section', 'classifence' ) . '">';
		foreach ( $tabs as $slug => $title ) {
			printf(
				'<a href="%1$s" class="cf-pill%2$s"%3$s>%4$s</a>',
				esc_url( SettingsPage::url( $slug ) ),
				$slug === $current ? ' is-current' : '',
				$slug === $current ? ' aria-current="page"' : '',
				esc_html( $title )
			);
		}
		echo '</nav>';
	}

	/**
	 * Close the frame.
	 *
	 * @return void
	 */
	public static function close() {
		echo '</div>';
	}

	/**
	 * The logo, the plan and connection, and the account links.
	 *
	 * @return void
	 */
	private static function brand() {
		echo '<div class="cf-brand">';
		echo '<a class="cf-logo" href="' . esc_url( admin_url( 'admin.php?page=' . DashboardPage::SLUG ) ) . '">' . wp_kses( self::logo_svg(), self::svg_tags() ) . '<span>Classifence</span></a>';
		self::plan_badge();
		echo '<span class="cf-brand-links">';
		printf(
			'<a class="cf-link cf-icon-external" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( self::ACCOUNT_URL ),
			esc_html__( 'Your account', 'classifence' ),
			esc_html__( '(opens in a new tab)', 'classifence' )
		);
		printf(
			'<a class="cf-link cf-icon-support" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( self::ACCOUNT_URL . 'support' ),
			esc_html__( 'Support', 'classifence' ),
			esc_html__( '(opens in a new tab)', 'classifence' )
		);
		echo '</span></div>';
	}

	/**
	 * The plan and whether the key works, from the last connection test.
	 *
	 * @return void
	 */
	private static function plan_badge() {
		$status  = Connection::status();
		$has_key = '' !== Plugin::instance()->options()->api_key();
		if ( Plugin::instance()->options()->key_waits_for_consent() ) {
			printf( '<a class="cf-badge cf-badge-warn" href="%1$s">%2$s</a>', esc_url( SettingsPage::url( 'connection' ) ), esc_html__( 'Waiting for your agreement', 'classifence' ) );
			return;
		}
		// The links come from Upgrade, whose output is escaped there.
		$link = Upgrade::header_link( $status, $has_key );
		if ( array() === $status ) {
			printf( '<a class="cf-badge cf-badge-muted" href="%1$s">%2$s</a>', esc_url( SettingsPage::url( 'connection' ) ), esc_html__( 'Local protection · no key', 'classifence' ) );
			echo $link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
			return;
		}
		if ( empty( $status['ok'] ) ) {
			printf( '<a class="cf-badge cf-badge-danger" href="%1$s">%2$s</a>', esc_url( SettingsPage::url( 'connection' ) ), esc_html__( 'Key not working', 'classifence' ) );
			return;
		}
		$tier = Upgrade::tier( $status );
		if ( '' === $tier ) {
			$label = __( 'Connected', 'classifence' );
		} else {
			/* translators: %s: plan name, such as Free or Pro. */
			$label = sprintf( __( '%s plan · connected', 'classifence' ), ucfirst( $tier ) );
		}
		printf( '<a class="cf-badge" href="%1$s">%2$s</a>', esc_url( SettingsPage::url( 'connection' ) ), esc_html( $label ) );
		echo $link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
	}

	/**
	 * The main navigation.
	 *
	 * @param string $current The current section.
	 * @return void
	 */
	private static function nav( $current ) {
		echo '<nav class="cf-nav" aria-label="' . esc_attr__( 'Classifence', 'classifence' ) . '">';
		foreach ( self::sections() as $section => $item ) {
			printf(
				'<a href="%1$s" class="cf-nav-item cf-icon-%2$s%3$s"%4$s>%5$s</a>',
				esc_url( $item[2] ),
				esc_attr( $item[1] ),
				$section === $current ? ' is-current' : '',
				$section === $current ? ' aria-current="page"' : '',
				esc_html( $item[0] )
			);
		}
		echo '</nav>';
	}

	/**
	 * The logo, as in the customer dashboard.
	 *
	 * @return string
	 */
	public static function logo_svg() {
		return '<svg class="cf-logo-mark" width="28" height="28" viewBox="0 0 32 32" aria-hidden="true" focusable="false"><defs><linearGradient id="cf-logo-bg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#12a594"/><stop offset="1" stop-color="#065b55"/></linearGradient></defs><rect width="32" height="32" rx="8" fill="url(#cf-logo-bg)"/><path d="M21.66 10.34A8 8 0 1 0 21.66 21.66" fill="none" stroke="#ffffff" stroke-width="3.2" stroke-linecap="round"/><circle cx="24.2" cy="16" r="2.2" fill="#8ff0d8"/></svg>';
	}

	/**
	 * The SVG elements and attributes the logo uses, for wp_kses().
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function svg_tags() {
		return array(
			'svg'            => array(
				'class'       => true,
				'width'       => true,
				'height'      => true,
				'viewbox'     => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'defs'           => array(),
			'lineargradient' => array(
				'id' => true,
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			),
			'stop'           => array(
				'offset'     => true,
				'stop-color' => true,
			),
			'rect'           => array(
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'fill'   => true,
			),
			'path'           => array(
				'd'               => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
			),
			'circle'         => array(
				'cx'   => true,
				'cy'   => true,
				'r'    => true,
				'fill' => true,
			),
		);
	}

	/**
	 * The admin menu's icon: the logo's mark in one colour, which WordPress
	 * recolours to match the admin colour scheme.
	 *
	 * @return string A data URI.
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M15.66 4.34A8 8 0 1 0 15.66 15.66L13.54 13.54A5 5 0 1 1 13.54 6.46Z"/><path fill="black" d="M18.8 10a1.6 1.6 0 1 1-3.2 0a1.6 1.6 0 1 1 3.2 0Z"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress's own format for menu icons (add_menu_page).
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
