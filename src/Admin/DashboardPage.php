<?php
/**
 * The Dashboard screen.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Areas;
use Classifence\Connection;
use Classifence\Country\Countries;
use Classifence\Log\Log;
use Classifence\Log\Reasons;
use Classifence\Options;
use Classifence\Protection\Turnstile;
use Classifence\Reports\ProfileNotice;
use Classifence\Reports\Summary;
use Classifence\Stats\Stats;
use Classifence\Stats\Visitors;
use Classifence\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Where Classifence opens: what was checked and stopped over a chosen span
 * (7, 30 or 90 days, or 12 months), from the daily statistics (Stats), with
 * the change against the span before, a chart per day (per month for 12
 * months), what was stopped and why, each form's numbers, when attacks come,
 * where from, smart routing, a protection checklist, this month's use of the
 * plan with its pace, and the latest stopped entries. The statistics can be
 * downloaded as CSV.
 */
class DashboardPage {

	const SLUG = 'classifence-dashboard';

	/**
	 * The spans offered, in days (365 = 12 months, shown per month).
	 */
	const RANGES = array( 7, 30, 90, 365 );

	const DEFAULT_RANGE = 30;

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
		add_action( 'admin_post_classifence_stats_csv', array( $this, 'handle_csv' ) );
		add_action( 'admin_post_classifence_visitors_csv', array( $this, 'handle_visitors_csv' ) );
	}

	/**
	 * The page's URL.
	 *
	 * @param int $range Days.
	 * @return string
	 */
	public static function url( $range = self::DEFAULT_RANGE ) {
		return add_query_arg(
			array(
				'page'  => self::SLUG,
				'range' => (int) $range,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The span asked for, one of RANGES.
	 *
	 * @return int
	 */
	public static function range() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a span changes nothing.
		$range = isset( $_GET['range'] ) ? absint( wp_unslash( $_GET['range'] ) ) : self::DEFAULT_RANGE;
		return in_array( $range, self::RANGES, true ) ? $range : self::DEFAULT_RANGE;
	}

	/**
	 * The first and last day of a span ending today, and of the span before.
	 *
	 * @param int $days Days, today included.
	 * @param int $now  A Unix time; now when 0.
	 * @return array{from: string, to: string, previous_from: string, previous_to: string}
	 */
	public static function span( $days, $now = 0 ) {
		$now  = $now > 0 ? (int) $now : time();
		$days = max( 1, (int) $days );
		if ( 365 === $days ) {
			// 12 whole months: this one and the 11 before, against the 12 before those.
			$month = (int) strtotime( Stats::today( $now ) . ' 12:00:00' );
			return array(
				'from'          => gmdate( 'Y-m-01', (int) strtotime( 'first day of -11 months', $month ) ),
				'to'            => Stats::today( $now ),
				'previous_from' => gmdate( 'Y-m-01', (int) strtotime( 'first day of -23 months', $month ) ),
				'previous_to'   => gmdate( 'Y-m-t', (int) strtotime( 'first day of -12 months', $month ) ),
			);
		}
		return array(
			'from'          => Stats::today( (int) strtotime( '-' . ( $days - 1 ) . ' days', $now ) ),
			'to'            => Stats::today( $now ),
			'previous_from' => Stats::today( (int) strtotime( '-' . ( 2 * $days - 1 ) . ' days', $now ) ),
			'previous_to'   => Stats::today( (int) strtotime( '-' . $days . ' days', $now ) ),
		);
	}

	/**
	 * The numbers for a span of days, ending today.
	 *
	 * @param int $days Days, today included.
	 * @param int $now  A Unix time; now when 0.
	 * @return array{checked: int, stopped: int, monitored: int, local: int, rate: float, groups: array<string, int>, reasons: array<string, int>, previous_checked: int, previous_stopped: int}
	 */
	public static function overview( $days = 7, $now = 0 ) {
		$span     = self::span( $days, $now );
		$totals   = Stats::totals( $span['from'], $span['to'] );
		$previous = Stats::totals( $span['previous_from'], $span['previous_to'] );
		$reasons  = Stats::by_reason( $span['from'], $span['to'] );
		$checked  = array_sum( $totals );
		$stopped  = $totals[ Stats::BLOCKED ] + $totals[ Stats::SPAM ] + $totals[ Stats::HELD ];
		$local    = 0;
		foreach ( $reasons as $reason => $hits ) {
			// Stopped on the site, before any call to Classifence: no quota used.
			if ( ! in_array( Reasons::group( $reason ), array( 'email', 'ai' ), true ) ) {
				$local += $hits;
			}
		}
		return array(
			'checked'          => $checked,
			'stopped'          => $stopped,
			'monitored'        => $totals[ Stats::MONITORED ],
			'local'            => $local,
			'rate'             => $checked > 0 ? round( 100 * $stopped / $checked, 1 ) : 0.0,
			'groups'           => Reasons::by_group( $reasons ),
			'reasons'          => $reasons,
			'previous_checked' => array_sum( $previous ),
			'previous_stopped' => $previous[ Stats::BLOCKED ] + $previous[ Stats::SPAM ] + $previous[ Stats::HELD ],
		);
	}

	/**
	 * The chart's bars: one per day, or per month for 12 months.
	 *
	 * @param int $days Days.
	 * @param int $now  A Unix time; now when 0.
	 * @return array<int, array{label: string, title: string, allowed: int, stopped: int, monitored: int}>
	 */
	public static function buckets( $days, $now = 0 ) {
		$span    = self::span( $days, $now );
		$by_day  = Stats::by_day( $span['from'], $span['to'] );
		$monthly = $days > 90;
		$out     = array();
		foreach ( $by_day as $day => $outcomes ) {
			$time = (int) strtotime( $day . ' 12:00:00' );
			$key  = $monthly ? substr( $day, 0, 7 ) : $day;
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'label'     => $monthly ? date_i18n( 'M', $time ) : date_i18n( 'M j', $time ),
					'title'     => $monthly ? date_i18n( 'F Y', $time ) : date_i18n( get_option( 'date_format' ), $time ),
					'allowed'   => 0,
					'stopped'   => 0,
					'monitored' => 0,
				);
			}
			$out[ $key ]['allowed']   += $outcomes[ Stats::ALLOWED ];
			$out[ $key ]['stopped']   += $outcomes[ Stats::BLOCKED ] + $outcomes[ Stats::SPAM ] + $outcomes[ Stats::HELD ];
			$out[ $key ]['monitored'] += $outcomes[ Stats::MONITORED ];
		}
		return array_values( $out );
	}

	/**
	 * Each form's numbers, with a readable name; comments, logins and the
	 * other WordPress forms each as one row.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array<int, array{name: string, place: string, checked: int, stopped: int}>
	 */
	public static function forms( $from, $to ) {
		$areas = Areas::all();
		$rows  = array();
		foreach ( Stats::by_form( $from, $to ) as $row ) {
			$key = Areas::FORM === $row['area'] ? $row['integration'] . ':' . $row['form_id'] : $row['area'] . ':' . $row['integration'];
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = array(
					'name'    => self::form_name( $row['area'], $row['integration'], $row['form_id'] ),
					'place'   => isset( $areas[ $row['area'] ] ) ? $areas[ $row['area'] ] : $row['area'],
					'checked' => 0,
					'stopped' => 0,
				);
			}
			$rows[ $key ]['checked'] += $row['checked'];
			$rows[ $key ]['stopped'] += $row['stopped'];
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['checked'] - $a['checked'];
			}
		);
		return $rows;
	}

	/**
	 * A form's name as people know it.
	 *
	 * @param string $area        The area.
	 * @param string $integration The integration.
	 * @param string $form_id     The form.
	 * @return string
	 */
	public static function form_name( $area, $integration, $form_id ) {
		if ( Areas::FORM !== $area ) {
			$areas = Areas::all();
			$name  = isset( $areas[ $area ] ) ? $areas[ $area ] : $area;
			return 'woocommerce' === $integration ? $name . ' (WooCommerce)' : $name;
		}
		$plugins = array(
			'cf7'         => 'Contact Form 7',
			'wpforms'     => 'WPForms',
			'forminator'  => 'Forminator',
			'fluentforms' => 'Fluent Forms',
			'elementor'   => 'Elementor Pro',
			'custom'      => __( 'Custom form', 'classifence' ),
		);
		$plugin  = isset( $plugins[ $integration ] ) ? $plugins[ $integration ] : $integration;
		// These plugins keep their forms as posts, so their titles are known.
		if ( in_array( $integration, array( 'cf7', 'wpforms', 'forminator' ), true ) && Text::is_digits( $form_id ) ) {
			$title = get_the_title( (int) $form_id );
			if ( '' !== $title ) {
				return $plugin . ': ' . $title;
			}
		}
		return '' === $form_id ? $plugin : $plugin . ' #' . $form_id;
	}

	/**
	 * The protection checklist: what is on, what is missing.
	 *
	 * @return array<int, array{state: string, text: string, url: string}> State ok, warn, off or info.
	 */
	public function checklist() {
		$items  = array();
		$status = Connection::status();
		if ( '' === $this->options->api_key() ) {
			$items[] = array( 'off', __( 'No Classifence key: disposable email and AI spam detection are off', 'classifence' ), SettingsPage::url( 'connection' ) );
		} elseif ( empty( $status['ok'] ) ) {
			$items[] = array( 'warn', __( 'Your Classifence key is not working', 'classifence' ), SettingsPage::url( 'connection' ) );
		} else {
			$items[] = array( 'ok', __( 'Classifence key connected', 'classifence' ), SettingsPage::url( 'connection' ) );
			$ai      = $this->options->get( 'cloud_spam' ) && array() !== $this->options->strings( 'cloud_spam_areas' );
			$items[] = $ai
				? array( 'ok', __( 'AI spam detection is on', 'classifence' ), SettingsPage::url( 'cloud' ) )
				: array( 'off', __( 'AI spam detection is off', 'classifence' ), SettingsPage::url( 'cloud' ) );
		}

		$plugins   = array(
			'protect_cf7'         => defined( 'WPCF7_VERSION' ),
			'protect_wpforms'     => defined( 'WPFORMS_VERSION' ),
			'protect_elementor'   => defined( 'ELEMENTOR_PRO_VERSION' ),
			'protect_fluentforms' => defined( 'FLUENTFORM' ) || defined( 'FLUENTFORM_VERSION' ),
			'protect_forminator'  => class_exists( 'Forminator' ),
		);
		$open      = 0;
		$protected = 0;
		foreach ( $plugins as $field => $active ) {
			if ( $active ) {
				$protected += $this->options->get( $field ) ? 1 : 0;
				$open      += $this->options->get( $field ) ? 0 : 1;
			}
		}
		foreach ( array( 'protect_comments', 'protect_login', 'protect_register', 'protect_lost_password' ) as $field ) {
			$protected += $this->options->get( $field ) ? 1 : 0;
		}
		if ( 0 === $open ) {
			/* translators: %d: number of forms. */
			$items[] = array( 'ok', sprintf( _n( '%d kind of form protected', '%d kinds of form protected', $protected, 'classifence' ), $protected ), SettingsPage::url( 'forms' ) );
		} else {
			/* translators: %d: number of form plugins. */
			$items[] = array( 'warn', sprintf( _n( '%d active form plugin is not protected', '%d active form plugins are not protected', $open, 'classifence' ), $open ), SettingsPage::url( 'forms' ) );
		}

		$items[] = $this->options->get( 'traps_enabled' )
			? array( 'ok', __( 'Bot traps are on', 'classifence' ), SettingsPage::url( 'protection' ) )
			: array( 'off', __( 'Bot traps are off', 'classifence' ), SettingsPage::url( 'protection' ) );
		$items[] = $this->options->get( 'rate_limit_enabled' ) && $this->options->get( 'login_lockout_enabled' )
			? array( 'ok', __( 'Rate limit and login lockout are on', 'classifence' ), SettingsPage::url( 'protection' ) )
			: array( 'off', __( 'Rate limit or login lockout is off', 'classifence' ), SettingsPage::url( 'protection' ) );

		$turnstile = $this->options->strings( 'turnstile_areas' );
		$usable    = ( new Turnstile( $this->options ) )->configured() && array() !== $turnstile;
		if ( $usable && Turnstile::problem_since() > 0 ) {
			$items[] = array( 'warn', __( 'Turnstile is not checking: Cloudflare refuses the secret key', 'classifence' ), SettingsPage::url( 'turnstile' ) );
		} elseif ( $usable ) {
			/* translators: %d: number of places. */
			$items[] = array( 'ok', sprintf( _n( 'Turnstile on %d place', 'Turnstile on %d places', count( $turnstile ), 'classifence' ), count( $turnstile ) ), SettingsPage::url( 'turnstile' ) );
		} else {
			$items[] = array( 'info', __( 'Turnstile is not set up (optional)', 'classifence' ), SettingsPage::url( 'turnstile' ) );
		}

		if ( 'off' !== $this->options->get( 'country_mode' ) ) {
			$items[] = array( 'ok', __( 'Country rule is on', 'classifence' ), SettingsPage::url( 'countries' ) );
		}
		if ( $this->options->monitor_mode() ) {
			$items[] = array( 'warn', __( 'Monitor mode is on: nothing is stopped, only logged', 'classifence' ), SettingsPage::url( 'general' ) );
		}
		$missing = count( ( new ProfileNotice( $this->options ) )->missing() );
		if ( $missing > 0 ) {
			/* translators: %d: number of profiles. */
			$items[] = array( 'warn', sprintf( _n( '%d profile your forms use is gone: they use Default', '%d profiles your forms use are gone: they use Default', $missing, 'classifence' ), $missing ), SettingsPage::url( 'cloud' ) );
		}

		return array_map(
			static function ( $item ) {
				return array(
					'state' => $item[0],
					'text'  => $item[1],
					'url'   => $item[2],
				);
			},
			$items
		);
	}

	/**
	 * Show the page.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ) );
		}
		if ( Setup::requested() ) {
			( new Setup( $this->options ) )->render();
			return;
		}
		$range    = self::range();
		$span     = self::span( $range );
		$since    = Stats::since();
		$subtitle = __( 'What Classifence checked and stopped on this site.', 'classifence' );
		if ( '' !== $since ) {
			/* translators: %s: a date. */
			$subtitle = sprintf( __( 'What Classifence checked and stopped on this site. Counting since %s.', 'classifence' ), date_i18n( get_option( 'date_format' ), (int) strtotime( $since ) ) );
		}
		Chrome::open( 'dashboard', __( 'Dashboard', 'classifence' ), $subtitle );
		$this->render_notice();
		$this->toolbar( $range );

		$data = self::overview( $range );
		$this->tiles( $data, $range );

		echo '<div class="cf-grid">';
		$this->chart_card( $range );
		$this->stopped_card( $data );
		echo '</div>';

		echo '<div class="cf-grid">';
		$this->forms_card( $span );
		$this->checklist_card();
		echo '</div>';

		$this->heatmap_card( $span );
		$this->visitors_card( $span, $range );

		echo '<div class="cf-grid">';
		$this->latest_card();
		echo '<div class="cf-stack">';
		$this->origins_card( $span );
		$this->plan_card();
		$this->routing_card( $span );
		echo '</div>';
		echo '</div>';
		Chrome::close();
	}

	/**
	 * The notice after the setup guide, by code (never text from the address bar).
	 *
	 * @return void
	 */
	private function render_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects one of our fixed messages.
		$code     = isset( $_GET['classifence_notice'] ) ? sanitize_key( wp_unslash( $_GET['classifence_notice'] ) ) : '';
		$messages = array(
			'setup_done'        => array( 'success', __( 'Classifence is set up. Numbers appear here as visitors send your forms.', 'classifence' ) ),
			'setup_key_invalid' => array( 'warning', __( 'Your choices are saved, but the key did not look like a Classifence key. Copy it again into Settings, Connection.', 'classifence' ) ),
		);
		if ( isset( $messages[ $code ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
		}
	}

	/**
	 * The span pills and the CSV button.
	 *
	 * @param int $range The current span.
	 * @return void
	 */
	private function toolbar( $range ) {
		$labels = array(
			7   => __( '7 days', 'classifence' ),
			30  => __( '30 days', 'classifence' ),
			90  => __( '90 days', 'classifence' ),
			365 => __( '12 months', 'classifence' ),
		);
		echo '<div class="cf-toolbar"><nav class="cf-pills" aria-label="' . esc_attr__( 'Time span', 'classifence' ) . '">';
		foreach ( $labels as $days => $label ) {
			printf(
				'<a href="%1$s" class="cf-pill%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $days ) ),
				$days === $range ? ' is-current' : '',
				$days === $range ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		$csv = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'classifence_stats_csv',
					'range'  => $range,
				),
				admin_url( 'admin-post.php' )
			),
			'classifence_stats_csv'
		);
		printf( '<a class="button cf-icon-download" href="%1$s">%2$s</a>', esc_url( $csv ), esc_html__( 'Download CSV', 'classifence' ) );
		echo '</div>';
	}

	/**
	 * The number tiles.
	 *
	 * @param array<string, mixed> $data  The overview.
	 * @param int                  $range Days.
	 * @return void
	 */
	private function tiles( array $data, $range ) {
		echo '<div class="cf-tiles">';
		self::tile( __( 'Checked', 'classifence' ), number_format_i18n( $data['checked'] ), self::change( $data['checked'], $data['previous_checked'], $range ) );
		self::tile(
			__( 'Stopped', 'classifence' ),
			number_format_i18n( $data['stopped'] ),
			/* translators: %s: a percentage. */
			sprintf( __( '%s%% of submissions', 'classifence' ), number_format_i18n( $data['rate'], 1 ) ) . ' · ' . self::change( $data['stopped'], $data['previous_stopped'], $range ),
			'accent'
		);
		self::tile( __( 'Caught on your site', 'classifence' ), number_format_i18n( $data['local'] ), __( 'by traps, limits and your rules', 'classifence' ) );
		if ( $data['monitored'] > 0 || $this->options->monitor_mode() ) {
			self::tile( __( 'Monitor mode', 'classifence' ), number_format_i18n( $data['monitored'] ), __( 'would have been stopped', 'classifence' ), 'warn' );
		} else {
			$this->usage_tile();
		}
		echo '</div>';
	}

	/**
	 * The change against the span before, in words.
	 *
	 * @param int $now    This span's number.
	 * @param int $before The span before's.
	 * @param int $range  Days.
	 * @return string
	 */
	public static function change( $now, $before, $range ) {
		$span = 365 === (int) $range ? __( 'the 12 months before', 'classifence' ) : __( 'the span before', 'classifence' );
		if ( 0 === (int) $before && 0 === (int) $now ) {
			return __( 'nothing yet', 'classifence' );
		}
		if ( 0 === (int) $before ) {
			/* translators: %s: the span compared with. */
			return sprintf( __( 'none in %s', 'classifence' ), $span );
		}
		$percent = (int) round( 100 * ( $now - $before ) / $before );
		if ( 0 === $percent ) {
			/* translators: %s: the span compared with. */
			return sprintf( __( 'same as %s', 'classifence' ), $span );
		}
		if ( $percent > 0 ) {
			/* translators: 1: a percentage, 2: the span compared with. */
			return sprintf( __( '▲ %1$s%% on %2$s', 'classifence' ), number_format_i18n( $percent ), $span );
		}
		/* translators: 1: a percentage, 2: the span compared with. */
		return sprintf( __( '▼ %1$s%% on %2$s', 'classifence' ), number_format_i18n( abs( $percent ) ), $span );
	}

	/**
	 * The daily (or monthly) chart.
	 *
	 * @param int $range Days.
	 * @return void
	 */
	private function chart_card( $range ) {
		$buckets = self::buckets( $range );
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html( 365 === $range ? __( 'Submissions per month', 'classifence' ) : __( 'Submissions per day', 'classifence' ) ) . '</h2>';
		echo '<p class="cf-legend"><span class="cf-key cf-key-allowed"></span>' . esc_html__( 'Let through', 'classifence' ) . ' <span class="cf-key cf-key-stopped"></span>' . esc_html__( 'Stopped', 'classifence' ) . ' <span class="cf-key cf-key-monitored"></span>' . esc_html__( 'Monitor mode', 'classifence' ) . '</p>';
		echo Charts::stacked_bars( $buckets, __( 'Submissions let through and stopped, over time.', 'classifence' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		$rows = array();
		foreach ( $buckets as $bucket ) {
			$rows[] = array( $bucket['title'], $bucket['allowed'], $bucket['stopped'], $bucket['monitored'] );
		}
		echo Charts::table( array( __( 'When', 'classifence' ), __( 'Let through', 'classifence' ), __( 'Stopped', 'classifence' ), __( 'Monitor mode', 'classifence' ) ), $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		echo '</section>';
	}

	/**
	 * What was stopped: by kind, then the top reasons.
	 *
	 * @param array<string, mixed> $data The overview.
	 * @return void
	 */
	private function stopped_card( array $data ) {
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'What was stopped', 'classifence' ) . '</h2>';
		$groups = array_filter( $data['groups'] );
		if ( array() === $groups ) {
			echo '<p class="cf-empty">' . esc_html__( 'Nothing stopped in this span. Entries appear here as protected forms are used.', 'classifence' ) . '</p></section>';
			return;
		}
		$names  = Reasons::groups();
		$values = array();
		foreach ( $groups as $group => $hits ) {
			$values[ isset( $names[ $group ] ) ? $names[ $group ] : $group ] = $hits;
		}
		echo Charts::bar_list( $values ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		echo '<h3 class="cf-subhead">' . esc_html__( 'Top reasons', 'classifence' ) . '</h3><ul class="cf-list">';
		foreach ( array_slice( $data['reasons'], 0, 5, true ) as $reason => $hits ) {
			printf(
				'<li><a href="%1$s">%2$s</a><span>%3$s</span></li>',
				esc_url( add_query_arg( 'reason', $reason, LogPage::url() ) ),
				esc_html( Reasons::label( (string) $reason ) ),
				esc_html( number_format_i18n( $hits ) )
			);
		}
		echo '</ul></section>';
	}

	/**
	 * Each form's checked and stopped numbers.
	 *
	 * @param array<string, string> $span The span.
	 * @return void
	 */
	private function forms_card( array $span ) {
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Forms', 'classifence' ) . '</h2>';
		$forms = self::forms( $span['from'], $span['to'] );
		if ( array() === $forms ) {
			echo '<p class="cf-empty">' . esc_html__( 'No protected form has been used in this span.', 'classifence' ) . '</p></section>';
			return;
		}
		echo '<table class="cf-data"><thead><tr><th scope="col">' . esc_html__( 'Form', 'classifence' ) . '</th><th scope="col" class="num">' . esc_html__( 'Checked', 'classifence' ) . '</th><th scope="col" class="num">' . esc_html__( 'Stopped', 'classifence' ) . '</th><th scope="col">' . esc_html__( 'Stop rate', 'classifence' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $forms, 0, 10 ) as $form ) {
			$rate = $form['checked'] > 0 ? (int) round( 100 * $form['stopped'] / $form['checked'] ) : 0;
			printf(
				'<tr><td><span class="cf-form-name">%1$s</span>%2$s</td><td class="num">%3$s</td><td class="num">%4$s</td><td><span class="cf-rate"><span class="cf-bar-track"><span class="cf-bar" style="width:%5$d%%"></span></span>%5$d%%</span></td></tr>',
				esc_html( $form['name'] ),
				0 === strpos( $form['name'], $form['place'] ) ? '' : '<span class="cf-form-place">' . esc_html( $form['place'] ) . '</span>',
				esc_html( number_format_i18n( $form['checked'] ) ),
				esc_html( number_format_i18n( $form['stopped'] ) ),
				(int) $rate
			);
		}
		echo '</tbody></table></section>';
	}

	/**
	 * The protection checklist.
	 *
	 * @return void
	 */
	private function checklist_card() {
		$items = $this->checklist();
		$ok    = count(
			array_filter(
				$items,
				static function ( $item ) {
					return 'ok' === $item['state'];
				}
			)
		);
		$count = count(
			array_filter(
				$items,
				static function ( $item ) {
					return 'info' !== $item['state'];
				}
			)
		);
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Protection checklist', 'classifence' ) . '</h2>';
		printf(
			'<p class="cf-score"><span class="cf-meter-track"><span class="cf-meter-fill" style="width:%1$d%%"></span></span><span>%2$s</span></p>',
			(int) ( $count > 0 ? round( 100 * min( $ok, $count ) / $count ) : 0 ),
			/* translators: 1: items done, 2: items. */
			esc_html( sprintf( __( '%1$d of %2$d in place', 'classifence' ), min( $ok, $count ), $count ) )
		);
		echo '<ul class="cf-checklist">';
		foreach ( $items as $item ) {
			printf(
				'<li class="is-%1$s"><a href="%2$s">%3$s</a></li>',
				esc_attr( $item['state'] ),
				esc_url( $item['url'] ),
				esc_html( $item['text'] )
			);
		}
		echo '</ul></section>';
	}

	/**
	 * When attacks come: stops by weekday and hour.
	 *
	 * @param array<string, string> $span The span.
	 * @return void
	 */
	private function heatmap_card( array $span ) {
		$grid  = Stats::heatmap( $span['from'], $span['to'] );
		$total = 0;
		foreach ( $grid as $hours ) {
			$total += array_sum( $hours );
		}
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'When attacks come', 'classifence' ) . '</h2>';
		if ( 0 === $total ) {
			echo '<p class="cf-empty">' . esc_html__( 'Nothing stopped in this span yet.', 'classifence' ) . '</p></section>';
			return;
		}
		echo '<p class="cf-card-note">' . esc_html__( 'Stopped submissions by weekday and hour (this site\'s time zone). Darker is more.', 'classifence' ) . '</p>';
		echo Charts::heatmap( $grid, __( 'Stopped submissions by weekday and hour.', 'classifence' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		echo '</section>';
	}

	/**
	 * Lead locations (visitor insights): where the submissions let through came from, by
	 * country, region and city (Stats\Visitors).
	 *
	 * @param array<string, string> $span  The span.
	 * @param int                   $range The range in days, for the CSV link.
	 * @return void
	 */
	private function visitors_card( array $span, $range ) {
		$places = self::visitor_places( $span['from'], $span['to'], 8 );
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Where your leads come from', 'classifence' ) . '</h2>';
		echo '<p class="cf-card-note">' . esc_html__( 'Contact forms, registrations and comments that passed the checks, by country, region and city. No addresses are kept, only these counts.', 'classifence' ) . '</p>';
		$settings = admin_url( 'admin.php?page=classifence' );
		if ( empty( $this->options->get( 'visitor_insights' ) ) ) {
			printf(
				'<p class="cf-empty">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'Lead locations are off.', 'classifence' ),
				esc_url( $settings ),
				esc_html__( 'Turn them on in Settings.', 'classifence' )
			);
		} elseif ( '' === $this->options->api_key() ) {
			printf(
				'<p class="cf-empty">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'Lead locations need a Classifence API key; a free one is enough.', 'classifence' ),
				esc_url( $settings ),
				esc_html__( 'Add a key in Settings.', 'classifence' )
			);
		} elseif ( array() === $places['country'] ) {
			echo '<p class="cf-empty">' . esc_html__( 'Nothing counted in this period yet. Places show here after someone sends a contact form, a registration or a comment.', 'classifence' ) . '</p>';
		} else {
			echo '<div class="cf-visitors">';
			foreach ( array(
				'country' => __( 'Countries', 'classifence' ),
				'region'  => __( 'Regions', 'classifence' ),
				'city'    => __( 'Cities', 'classifence' ),
			) as $level => $title ) {
				echo '<div><h3 class="cf-subhead">' . esc_html( $title ) . '</h3>';
				if ( array() === $places[ $level ] ) {
					echo '<p class="cf-empty">' . esc_html__( 'Not known yet.', 'classifence' ) . '</p>';
				} else {
					echo Charts::bar_list( $places[ $level ], 'accent' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
				}
				echo '</div>';
			}
			echo '</div>';
			$csv = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'classifence_visitors_csv',
						'range'  => $range,
					),
					admin_url( 'admin-post.php' )
				),
				'classifence_visitors_csv'
			);
			printf( '<p><a class="cf-link" href="%1$s">%2$s</a></p>', esc_url( $csv ), esc_html__( 'Download lead locations as CSV', 'classifence' ) );
		}//end if
		$paused = Visitors::paused_until( time() );
		if ( $paused > 0 ) {
			echo '<p class="classifence-hint">' . esc_html(
				sprintf(
					/* translators: %s: a date. */
					__( 'This month\'s IP lookups are used up, so until %s leads are counted by country only, from the country database.', 'classifence' ),
					date_i18n( get_option( 'date_format' ), $paused )
				)
			) . ' ' . Upgrade::link( Upgrade::PRICING_URL, __( 'Plans with more lookups', 'classifence' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
		}
		printf(
			'<p class="description">%1$s <a href="https://www.ip2location.com" target="_blank" rel="noopener noreferrer">%2$s</a>.</p>',
			esc_html__( 'Places from the IP2Location LITE database for', 'classifence' ),
			esc_html__( 'IP geolocation', 'classifence' )
		);
		echo '</section>';
	}

	/**
	 * The most frequent visitor countries, regions and cities of a span, with
	 * readable labels ("Mumbai, Maharashtra, India").
	 *
	 * @param string $from  Y-m-d.
	 * @param string $to    Y-m-d.
	 * @param int    $limit How many of each.
	 * @return array{country: array<string, int>, region: array<string, int>, city: array<string, int>}
	 */
	public static function visitor_places( $from, $to, $limit ) {
		$names = Countries::all();
		$name  = static function ( $code ) use ( $names ) {
			return isset( $names[ $code ] ) ? $names[ $code ] : $code;
		};
		$out   = array(
			'country' => array(),
			'region'  => array(),
			'city'    => array(),
		);
		foreach ( array_keys( $out ) as $level ) {
			foreach ( Stats::top( 'visitor_' . $level, $from, $to, $limit ) as $value => $hits ) {
				$parts = explode( '|', (string) $value );
				$parts = array_merge( array_slice( array_reverse( array_slice( $parts, 1 ) ), 0, 2 ), array( $name( $parts[0] ) ) );
				$label = implode( ', ', $parts );
				// Two places may read alike; keep both counts.
				$out[ $level ][ $label ] = ( isset( $out[ $level ][ $label ] ) ? $out[ $level ][ $label ] : 0 ) + $hits;
			}
		}
		return $out;
	}

	/**
	 * Form handler: the visitor insights of a span as CSV.
	 *
	 * @return void
	 */
	public function handle_visitors_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'classifence_visitors_csv' );
		$span = self::span( self::range() );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="classifence-lead-locations-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			self::write_visitors_csv( $out, $span['from'], $span['to'] );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the response stream.
		}
		exit;
	}

	/**
	 * Write the visitor counts of a span to a stream: one row per country,
	 * region and city.
	 *
	 * @param resource $out  The stream.
	 * @param string   $from Y-m-d.
	 * @param string   $to   Y-m-d.
	 * @return int Rows written.
	 */
	public static function write_visitors_csv( $out, $from, $to ) {
		$names = Countries::all();
		fputcsv( $out, array( __( 'Level', 'classifence' ), __( 'Country code', 'classifence' ), __( 'Country', 'classifence' ), __( 'Region', 'classifence' ), __( 'City', 'classifence' ), __( 'Count', 'classifence' ) ), ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- a CSV stream.
		$count = 0;
		foreach ( array( 'country', 'region', 'city' ) as $level ) {
			foreach ( Stats::top( 'visitor_' . $level, $from, $to, 5000 ) as $value => $hits ) {
				$parts = array_pad( explode( '|', (string) $value, 3 ), 3, '' );
				fputcsv( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- a CSV stream.
					$out,
					array_map(
						array( LogPage::class, 'csv_cell' ),
						array( $level, $parts[0], isset( $names[ $parts[0] ] ) ? $names[ $parts[0] ] : $parts[0], $parts[1], $parts[2], (string) $hits )
					),
					',',
					'"',
					''
				);
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Where stopped visitors came from, and refused temporary domains.
	 *
	 * @param array<string, string> $span The span.
	 * @return void
	 */
	private function origins_card( array $span ) {
		$names     = Countries::all();
		$countries = array();
		foreach ( Stats::top( 'country', $span['from'], $span['to'], 8 ) as $code => $hits ) {
			$countries[ isset( $names[ $code ] ) ? $names[ $code ] : $code ] = $hits;
		}
		$domains = Stats::top( 'domain', $span['from'], $span['to'], 8 );
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Where stopped visitors came from', 'classifence' ) . '</h2>';
		if ( array() === $countries ) {
			echo '<p class="cf-empty">' . esc_html__( 'Countries show here once the country database is downloaded (it comes with a Classifence API key) and something is stopped.', 'classifence' ) . '</p>';
		} else {
			echo Charts::bar_list( $countries, 'mid' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		}
		if ( array() !== $domains ) {
			echo '<h3 class="cf-subhead">' . esc_html__( 'Temporary email domains refused', 'classifence' ) . '</h3>';
			echo Charts::bar_list( $domains, 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		}
		echo '</section>';
	}

	/**
	 * The latest stopped entries.
	 *
	 * @return void
	 */
	private function latest_card() {
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Latest stopped', 'classifence' ) . '</h2>';
		$rows = Log::query( array(), 6, 1 )['rows'];
		if ( array() === $rows ) {
			echo '<p class="cf-empty">' . esc_html__( 'Nothing stopped yet.', 'classifence' ) . '</p></section>';
			return;
		}
		$areas = Areas::all();
		echo '<ul class="cf-latest">';
		foreach ( $rows as $row ) {
			$when = (int) strtotime( (string) $row['created_at'] . ' UTC' );
			printf(
				'<li><span class="cf-latest-reason">%1$s%2$s</span><span class="cf-latest-meta">%3$s · %4$s</span><span class="cf-latest-when">%5$s</span></li>',
				esc_html( Reasons::label( (string) $row['reason'] ) ),
				! empty( $row['monitored'] ) ? ' <span class="classifence-badge">' . esc_html__( 'monitor mode', 'classifence' ) . '</span>' : '',
				esc_html( isset( $areas[ (string) $row['area'] ] ) ? $areas[ (string) $row['area'] ] : (string) $row['area'] ),
				esc_html( '' !== (string) $row['email'] ? (string) $row['email'] : (string) $row['ip'] ),
				/* translators: %s: time, such as 5 mins. */
				esc_html( sprintf( __( '%s ago', 'classifence' ), human_time_diff( $when ) ) )
			);
		}
		echo '</ul>';
		printf( '<p class="cf-card-foot"><a href="%1$s">%2$s</a></p>', esc_url( LogPage::url() ), esc_html__( 'Open the activity log', 'classifence' ) );
		echo '</section>';
	}

	/**
	 * This month's use of the plan, with its pace.
	 *
	 * @return void
	 */
	private function plan_card() {
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Your plan this month', 'classifence' ) . '</h2>';
		$usage = $this->usage();
		if ( array() === $usage ) {
			printf(
				'<p class="cf-empty">%1$s</p><p class="cf-plan-actions">%2$s <a class="button" href="%3$s">%4$s</a></p></section>',
				esc_html__( 'Without a key, protection runs on your site only. A free Classifence key adds country rules, disposable email and AI spam detection.', 'classifence' ),
				Upgrade::link( SettingsPage::SIGNUP_URL, __( 'Get a free key', 'classifence' ), 'button button-primary' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
				esc_url( SettingsPage::url( 'connection' ) ),
				esc_html__( 'Add your key', 'classifence' )
			);
			return;
		}
		foreach ( $usage as $product => $item ) {
			$percent = null === $item['quota'] || $item['quota'] <= 0 ? 0 : (int) min( 100, round( 100 * $item['used'] / $item['quota'] ) );
			$value   = number_format_i18n( $item['used'] );
			if ( null !== $item['quota'] ) {
				/* translators: 1: checks used this month, 2: the monthly quota. */
				$value = sprintf( __( '%1$s of %2$s', 'classifence' ), number_format_i18n( $item['used'] ), number_format_i18n( $item['quota'] ) );
			}
			printf(
				'<div class="cf-meter"><div class="cf-meter-head"><span>%1$s</span><span class="cf-meter-value">%2$s</span></div><span class="cf-meter-track"><span class="cf-meter-fill%3$s" style="width:%4$d%%"></span></span></div>',
				esc_html( Summary::product_label( $product ) ),
				esc_html( $value ),
				$percent >= 80 ? ' is-high' : '',
				(int) $percent
			);
			$pace = self::pace( $item['used'], $item['quota'], time() );
			if ( '' !== $pace ) {
				echo '<p class="cf-pace">' . esc_html( $pace ) . '</p>';
			}
		}
		if ( Upgrade::near_limit( $usage ) ) {
			echo '<p>' . Upgrade::link( Upgrade::BILLING_URL, __( 'Upgrade for more checks', 'classifence' ), 'button button-primary' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Upgrade::link().
		}
		$status = Connection::status();
		if ( isset( $status['checked_at'] ) ) {
			/* translators: %s: time, such as 3 hours. */
			echo '<p class="cf-card-note">' . esc_html( sprintf( __( 'As of %s ago; refreshed daily.', 'classifence' ), human_time_diff( (int) $status['checked_at'] ) ) ) . '</p>';
		}
		printf( '<p class="cf-card-foot"><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>', esc_url( Chrome::ACCOUNT_URL . 'usage' ), esc_html__( 'Usage and plans in your account', 'classifence' ) );
		echo '</section>';
	}

	/**
	 * When the quota runs out at this month's pace, in words; empty when it
	 * does not this month.
	 *
	 * @param int      $used  Used so far this month.
	 * @param int|null $quota The monthly quota; null for none.
	 * @param int      $now   A Unix time.
	 * @return string
	 */
	public static function pace( $used, $quota, $now ) {
		if ( null === $quota || $quota <= 0 || $used <= 0 ) {
			return '';
		}
		if ( $used >= $quota ) {
			return __( 'This month\'s checks are used up: visitors are let through without them until they renew.', 'classifence' );
		}
		$day      = (int) gmdate( 'j', $now );
		$days     = (int) gmdate( 't', $now );
		$per_day  = $used / max( 1, $day );
		$days_out = (int) ceil( ( $quota - $used ) / max( 0.0001, $per_day ) );
		if ( $day + $days_out > $days ) {
			return '';
		}
		/* translators: %s: a date. */
		return sprintf( __( 'At this pace the month\'s checks run out around %s.', 'classifence' ), date_i18n( 'F j', (int) strtotime( '+' . $days_out . ' days', $now ) ) );
	}

	/**
	 * Smart routing: teams and languages, when it has been used.
	 *
	 * @param array<string, string> $span The span.
	 * @return void
	 */
	private function routing_card( array $span ) {
		$teams = Stats::top( 'team', $span['from'], $span['to'], 8 );
		if ( array() === $teams ) {
			return;
		}
		$named = array();
		foreach ( $teams as $team => $hits ) {
			$named[ 'none' === $team ? __( 'No team', 'classifence' ) : ucwords( str_replace( '_', ' ', (string) $team ) ) ] = $hits;
		}
		echo '<section class="classifence-card cf-card"><h2 class="cf-card-title">' . esc_html__( 'Smart routing', 'classifence' ) . '</h2>';
		echo Charts::bar_list( $named, 'mid' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Charts escapes every value it writes.
		$languages = Stats::top( 'language', $span['from'], $span['to'], 6 );
		if ( array() !== $languages ) {
			$parts = array();
			foreach ( $languages as $code => $hits ) {
				$parts[] = strtoupper( (string) $code ) . ' ' . number_format_i18n( $hits );
			}
			/* translators: %s: languages and counts, such as EN 40, ES 3. */
			echo '<p class="cf-card-note">' . esc_html( sprintf( __( 'Languages: %s', 'classifence' ), implode( ', ', $parts ) ) ) . '</p>';
		}
		echo '</section>';
	}

	/**
	 * A number tile.
	 *
	 * @param string $label The label.
	 * @param string $value The number, formatted.
	 * @param string $note  A line under it.
	 * @param string $tone  accent, warn or empty.
	 * @return void
	 */
	private static function tile( $label, $value, $note, $tone = '' ) {
		printf(
			'<div class="cf-tile%1$s"><span class="cf-tile-label">%2$s</span><span class="cf-tile-value">%3$s</span><span class="cf-tile-note">%4$s</span></div>',
			'' !== $tone ? ' cf-tile-' . esc_attr( $tone ) : '',
			esc_html( $label ),
			esc_html( $value ),
			esc_html( $note )
		);
	}

	/**
	 * The AI analyses tile, from the last connection test.
	 *
	 * @return void
	 */
	private function usage_tile() {
		$usage = $this->usage();
		if ( ! isset( $usage['messages'] ) ) {
			self::tile( __( 'AI spam detection', 'classifence' ), __( 'Off', 'classifence' ), __( 'add a free key in Settings', 'classifence' ) );
			return;
		}
		$item  = $usage['messages'];
		$value = number_format_i18n( $item['used'] );
		if ( null !== $item['quota'] ) {
			/* translators: 1: analyses used, 2: monthly quota. */
			$value = sprintf( __( '%1$s / %2$s', 'classifence' ), number_format_i18n( $item['used'] ), number_format_i18n( $item['quota'] ) );
		}
		self::tile( __( 'AI analyses', 'classifence' ), $value, __( 'this month', 'classifence' ) );
	}

	/**
	 * This month's use of each product, from the last connection test.
	 *
	 * @return array<string, array{used: int, quota: int|null}>
	 */
	private function usage() {
		return Summary::usage();
	}

	/**
	 * Form handler: the statistics of a span as CSV.
	 *
	 * @return void
	 */
	public function handle_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'classifence_stats_csv' );
		$range = self::range();
		$span  = self::span( $range );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="classifence-statistics-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			self::write_csv( $out, $span['from'], $span['to'] );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the response stream.
		}
		exit;
	}

	/**
	 * Write the statistics of a span to a stream.
	 *
	 * @param resource $out  The stream.
	 * @param string   $from Y-m-d.
	 * @param string   $to   Y-m-d.
	 * @return int Rows written.
	 */
	public static function write_csv( $out, $from, $to ) {
		$areas   = Areas::all();
		$columns = array( __( 'Date', 'classifence' ), __( 'Place', 'classifence' ), __( 'Form', 'classifence' ), __( 'Outcome', 'classifence' ), __( 'Reason', 'classifence' ), __( 'Count', 'classifence' ) );
		fputcsv( $out, $columns, ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- a CSV stream.
		$count = 0;
		foreach ( Stats::rows( $from, $to ) as $row ) {
			fputcsv( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- a CSV stream.
				$out,
				array_map(
					array( LogPage::class, 'csv_cell' ),
					array(
						$row['day'],
						isset( $areas[ $row['area'] ] ) ? $areas[ $row['area'] ] : $row['area'],
						self::form_name( $row['area'], $row['integration'], $row['form_id'] ),
						$row['outcome'],
						'' === $row['reason'] ? '' : Reasons::label( $row['reason'] ),
						(string) $row['hits'],
					)
				),
				',',
				'"',
				''
			);
			++$count;
		}
		return $count;
	}
}
