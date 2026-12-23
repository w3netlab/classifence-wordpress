<?php
/**
 * A polite request for a review, once the plugin has earned it.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Connection;
use Classifence\Options;
use Classifence\Protection\Turnstile;
use Classifence\Reports\Summary;
use Classifence\Stats\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Says what Classifence has stopped on this site, with the site's own
 * numbers, and asks an administrator for an honest review.
 *
 * WordPress.org's guidelines set its limits: notices are used sparingly and
 * can be dismissed (11), and nobody is pressured or paid for a review (9).
 * So it shows only on WordPress's Dashboard, the Plugins screen and
 * Classifence's own screens, only when setup is finished, monitor mode is
 * off, nothing is broken, and there are MIN_DAYS days and MIN_STOPPED stops
 * to speak of. "Leave a review" and "I already did" end it for the site;
 * "Maybe later" and the X rest it for this person, and after MAX_ASKS it
 * never comes back. It loads nothing and reports nothing: whether a review
 * was written is never checked.
 */
class ReviewNotice {

	/**
	 * Set, for the whole site, when someone reviewed or said they had.
	 */
	const DONE_OPTION = 'classifence_review_done';

	/**
	 * User meta: how often this administrator put it off, and until when.
	 */
	const LATER_META = 'classifence_review_later';

	/**
	 * The admin-post and admin-ajax action.
	 */
	const ACTION = 'classifence_review';

	/**
	 * The plugin's review form.
	 */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/classifence/reviews/#new-post';

	const MIN_DAYS    = 14;
	const MIN_STOPPED = 100;
	const REST_DAYS   = 90;
	const MAX_ASKS    = 3;

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the notice.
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
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Whether the notice may show on a screen.
	 *
	 * @param string $screen The screen's ID.
	 * @return bool
	 */
	public static function on_screen( $screen ) {
		if ( in_array( $screen, array( 'dashboard', 'plugins' ), true ) ) {
			return true;
		}
		// On Classifence's screens the setup card comes first: one request at a time.
		return Menu::is_ours( $screen ) && Setup::is_complete();
	}

	/**
	 * Whether this administrator may be asked now, the numbers aside.
	 *
	 * @param int $now A Unix time.
	 * @return bool
	 */
	public function may_ask( $now ) {
		if ( ! current_user_can( 'manage_options' ) || get_option( self::DONE_OPTION ) || ! Setup::is_done() || $this->options->monitor_mode() ) {
			return false;
		}
		$later = self::later( get_current_user_id() );
		if ( $later['asks'] >= self::MAX_ASKS || $later['until'] > $now ) {
			return false;
		}
		// Not while something needs fixing.
		$status = Connection::status();
		if ( array() !== Connection::recent_issue() || Turnstile::problem_since() > 0 || ( array() !== $status && empty( $status['ok'] ) ) ) {
			return false;
		}
		$since = Stats::since();
		return '' !== $since && strtotime( $since . ' 00:00:00 UTC' ) <= $now - self::MIN_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * What the notice counts: everything stopped since counting began (or as
	 * far back as the statistics are kept), never what monitor mode let through.
	 *
	 * @param int $now A Unix time.
	 * @return array{since: string, total: int, kinds: string, routed: int}
	 */
	public function numbers( $now ) {
		$kept  = strtotime( '-' . max( 1, (int) $this->options->get( 'stats_retention_months' ) ) . ' months', $now );
		$since = max( Stats::since(), Stats::today( false === $kept ? $now : $kept ) );
		$today = Stats::today( $now );
		$areas = wp_list_pluck( Stats::by_area( $since, $today ), 'stopped' );
		$teams = $this->options->get( 'routing_enabled' ) ? Stats::top( 'team', $since, $today, 1000 ) : array();
		unset( $teams['none'] );
		return array(
			'since'  => $since,
			'total'  => (int) array_sum( $areas ),
			'kinds'  => Summary::kinds( $areas ),
			'routed' => (int) array_sum( $teams ),
		);
	}

	/**
	 * How often an administrator put the notice off, and until when it rests.
	 *
	 * @param int $user_id The user.
	 * @return array{asks: int, until: int}
	 */
	private static function later( $user_id ) {
		$stored = get_user_meta( $user_id, self::LATER_META, true );
		return array(
			'asks'  => is_array( $stored ) && isset( $stored['asks'] ) ? (int) $stored['asks'] : 0,
			'until' => is_array( $stored ) && isset( $stored['until'] ) ? (int) $stored['until'] : 0,
		);
	}

	/**
	 * Show the notice, when it is due.
	 *
	 * @return void
	 */
	public function render() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$now    = time();
		if ( null === $screen || ! self::on_screen( (string) $screen->id ) || ! $this->may_ask( $now ) ) {
			return;
		}
		$numbers = $this->numbers( $now );
		if ( $numbers['total'] < self::MIN_STOPPED ) {
			return;
		}
		wp_enqueue_script( 'classifence-review-notice', plugins_url( 'assets/review-notice.js', CLASSIFENCE_FILE ), array(), CLASSIFENCE_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			'classifence-review-notice',
			'classifenceReviewNotice',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::ACTION,
				'nonce'   => wp_create_nonce( self::ACTION ),
			)
		);
		echo '<div id="classifence-review-notice" class="notice notice-info is-dismissible"><p><strong>';
		echo esc_html(
			sprintf(
				/* translators: 1: a number, 2: a date. */
				_n( 'Classifence has stopped %1$s spam or bot submission here since %2$s.', 'Classifence has stopped %1$s spam and bot submissions here since %2$s.', $numbers['total'], 'classifence' ),
				number_format_i18n( $numbers['total'] ),
				date_i18n( (string) get_option( 'date_format' ), (int) strtotime( $numbers['since'] ) )
			)
		);
		echo '</strong><br>';
		if ( '' !== $numbers['kinds'] ) {
			/* translators: %s: a list such as "4,100 form messages, 1,300 comments, and 399 login attempts". */
			echo esc_html( sprintf( __( 'That is %s.', 'classifence' ), $numbers['kinds'] ) ) . ' ';
		}
		if ( $numbers['routed'] > 0 ) {
			/* translators: %s: a number. */
			echo esc_html( sprintf( _n( 'It also sorted %s message for your teams.', 'It also sorted %s messages for your teams.', $numbers['routed'], 'classifence' ), number_format_i18n( $numbers['routed'] ) ) );
		}
		echo '</p><p>' . esc_html__( 'If it helps your site, would you leave an honest review on WordPress.org? It takes a minute and helps other site owners.', 'classifence' ) . '</p><p>';
		printf(
			'<a class="button button-primary" href="%1$s" target="_blank" rel="noopener noreferrer" data-cf-review>%2$s<span class="screen-reader-text"> %3$s</span></a> <a class="button" href="%4$s">%5$s</a> <a class="button button-link" href="%6$s">%7$s</a></p></div>',
			esc_url( self::url( 'review' ) ),
			esc_html__( 'Leave a review', 'classifence' ),
			esc_html__( '(opens in a new tab)', 'classifence' ),
			esc_url( self::url( 'later' ) ),
			esc_html__( 'Maybe later', 'classifence' ),
			esc_url( self::url( 'done' ) ),
			esc_html__( 'I already did', 'classifence' )
		);
	}

	/**
	 * A button's address, with its nonce.
	 *
	 * @param string $choice review, later or done.
	 * @return string
	 */
	public static function url( $choice ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'choice' => $choice,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Remember a choice.
	 *
	 * @param string $choice  review, later or done.
	 * @param int    $user_id Who chose.
	 * @param int    $now     A Unix time.
	 * @return string Where to go next.
	 */
	public static function choose( $choice, $user_id, $now ) {
		if ( in_array( $choice, array( 'review', 'done' ), true ) ) {
			update_option( self::DONE_OPTION, (int) $now, false );
		} else {
			update_user_meta(
				$user_id,
				self::LATER_META,
				array(
					'asks'  => self::later( $user_id )['asks'] + 1,
					'until' => (int) $now + self::REST_DAYS * DAY_IN_SECONDS,
				)
			);
		}
		if ( 'review' === $choice ) {
			return self::REVIEW_URL;
		}
		$back = wp_get_referer();
		return is_string( $back ) && '' !== $back ? $back : admin_url();
	}

	/**
	 * Form handler: one of the three buttons.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage Classifence.', 'classifence' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_wordpress_org' ) );
		wp_safe_redirect( self::choose( $choice, get_current_user_id(), time() ) );
		exit;
	}

	/**
	 * Let this one redirect go to the plugin's page on WordPress.org.
	 *
	 * @param string[] $hosts The allowed hosts.
	 * @return string[]
	 */
	public static function allow_wordpress_org( $hosts ) {
		$hosts[] = 'wordpress.org';
		return $hosts;
	}

	/**
	 * AJAX handler: the X, the same as "Maybe later".
	 *
	 * @return void
	 */
	public function handle_dismiss() {
		check_ajax_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		self::choose( 'later', get_current_user_id(), time() );
		wp_send_json_success();
	}
}
