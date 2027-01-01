<?php
/**
 * The settings page's protection tabs.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

use Classifence\Areas;
use Classifence\Connection;
use Classifence\Country\Countries;
use Classifence\Country\CountryDb;
use Classifence\Country\Resolver;
use Classifence\Country\Updater;
use Classifence\Html;
use Classifence\Messages;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Protection\Turnstile;

defined( 'ABSPATH' ) || exit;

/**
 * Protection (who skips checks, rate limit, login lockout, traps), Countries,
 * Rules (lists, allowlists, email rules, messages) and Turnstile. Every form
 * saves through the settings API, except the Turnstile secret key, which has
 * its own option (never autoloaded), like the API key.
 */
class ProtectionTabs {

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Create the tabs.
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
		add_filter( 'classifence_settings_tabs', array( $this, 'add_tabs' ) );
		add_filter( 'classifence_settings_notices', array( $this, 'add_notices' ) );
		foreach ( array( 'forms', 'cloud', 'protection', 'countries', 'rules', 'turnstile' ) as $tab ) {
			add_action( 'classifence_settings_tab_' . $tab, array( $this, 'render_' . $tab ) );
		}
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'update_option_' . Options::OPTION, array( $this, 'settings_saved' ), 20, 2 );
		add_action( 'add_option_' . Options::OPTION, array( $this, 'settings_added' ), 20, 2 );
		add_action( 'admin_post_classifence_country_download', array( $this, 'handle_country_download' ) );
		add_filter( 'sanitize_option_' . Options::OPTION, array( $this, 'save_posted_secret' ), 5 );
		add_action( 'admin_post_classifence_turnstile_test', array( $this, 'handle_turnstile_test' ) );
	}

	/**
	 * Add the tabs after General.
	 *
	 * @param array<string, string> $tabs The tabs.
	 * @return array<string, string>
	 */
	public function add_tabs( $tabs ) {
		return array_merge(
			$tabs,
			array(
				'forms'      => __( 'Forms', 'classifence' ),
				'cloud'      => __( 'AI and email', 'classifence' ),
				'protection' => __( 'Traps and limits', 'classifence' ),
				'countries'  => __( 'Countries', 'classifence' ),
				'rules'      => __( 'Rules', 'classifence' ),
				'turnstile'  => __( 'Turnstile', 'classifence' ),
			)
		);
	}

	/**
	 * The tabs' notices.
	 *
	 * @param array<string, array{0: string, 1: string}> $messages The notices.
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function add_notices( $messages ) {
		return array_merge(
			$messages,
			array(
				'countries_updated' => array( 'success', __( 'The country database is downloaded and up to date.', 'classifence' ) ),
				'countries_failed'  => array( 'error', __( 'The country database could not be downloaded. The reason is below; the daily job tries again.', 'classifence' ) ),
				'secret_saved'      => array( 'success', __( 'Cloudflare accepted the Turnstile secret key, and it is saved. Test both keys below.', 'classifence' ) ),
				'secret_unchecked'  => array( 'warning', __( 'The Turnstile secret key is saved, but Cloudflare could not be reached to check it. Test both keys below.', 'classifence' ) ),
				'secret_wrong'      => array( 'error', __( 'Cloudflare does not know that secret key, so it was not saved. Copy it again from the widget in Cloudflare.', 'classifence' ) ),
				'secret_invalid'    => array( 'error', __( 'That does not look like a Turnstile secret key. Copy it again from Cloudflare.', 'classifence' ) ),
				'secret_removed'    => array( 'success', __( 'The Turnstile secret key is removed; Turnstile is off.', 'classifence' ) ),
				'secret_locked'     => array( 'error', __( 'The secret key is set in your site\'s configuration, so it cannot be changed here.', 'classifence' ) ),
				'turnstile_passed'  => array( 'success', __( 'Turnstile works: Cloudflare accepted the check with these keys.', 'classifence' ) ),
				'turnstile_failed'  => array( 'error', __( 'Cloudflare refused the check. Make sure the site key and the secret key belong to the same widget, and that this site\'s domain is in the widget\'s hostnames.', 'classifence' ) ),
				'turnstile_secret'  => array( 'error', self::secret_refused_text() ),
				'turnstile_missing' => array( 'error', __( 'Complete the check above, then press Test.', 'classifence' ) ),
				'turnstile_down'    => array( 'warning', __( 'Cloudflare could not be reached from this server. Visitors are let through while that lasts.', 'classifence' ) ),
			)
		);
	}

	/**
	 * The country filter's script and, on the Turnstile tab, the widget for the test.
	 *
	 * @param string $hook_suffix The admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		if ( '' === $hook_suffix || Menu::hook( SettingsPage::SLUG ) !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( 'classifence-admin', plugins_url( 'assets/admin.js', CLASSIFENCE_FILE ), array(), CLASSIFENCE_VERSION, array( 'in_footer' => true ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a tab changes nothing.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( 'turnstile' === $tab && ( new Turnstile( $this->options ) )->configured() ) {
			Turnstile::enqueue();
		}
	}

	/**
	 * After the settings are saved: when country rules were just switched on
	 * and there is no database yet, download it in the background.
	 *
	 * @param mixed $old_value The old settings.
	 * @param mixed $new_value The new settings.
	 * @return void
	 */
	public function settings_saved( $old_value, $new_value ) {
		$mode = is_array( $new_value ) && isset( $new_value['country_mode'] ) ? $new_value['country_mode'] : 'off';
		if ( 'off' === $mode || '' === $this->options->api_key() || ( new CountryDb( CountryDb::default_dir() ) )->available() ) {
			return;
		}
		Updater::schedule_soon();
	}

	/**
	 * The first save of the settings (the option did not exist yet).
	 *
	 * @param string $option The option's name.
	 * @param mixed  $value  The settings.
	 * @return void
	 */
	public function settings_added( $option, $value ) {
		unset( $option );
		$this->settings_saved( null, $value );
	}

	/**
	 * The Forms tab: which forms are protected, and what happens to caught
	 * comments.
	 *
	 * @return void
	 */
	public function render_forms() {
		$this->form_start( 'forms' );

		$this->row_start( __( 'WordPress', 'classifence' ) );
		$this->checkbox( 'protect_comments', __( 'Comments', 'classifence' ) );
		$this->checkbox( 'protect_login', __( 'Login (wp-login.php, and login forms that send to it)', 'classifence' ) );
		$this->checkbox( 'protect_register', __( 'Registration', 'classifence' ) );
		if ( ! get_option( 'users_can_register' ) ) {
			$this->description( __( 'Registration is closed on this site (Settings → General → Anyone can register), so its form is not shown to anyone.', 'classifence' ) );
		}
		$this->checkbox( 'protect_lost_password', __( 'Lost password', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'WooCommerce', 'classifence' ) );
		$this->checkbox( 'protect_woocommerce', __( 'My Account login, registration and lost password forms', 'classifence' ) );
		$this->description(
			class_exists( 'WooCommerce' )
				? __( 'Product reviews are checked with Comments, above. Accounts created at checkout are never checked here, so a purchase is never refused.', 'classifence' )
				: __( 'WooCommerce is not active on this site.', 'classifence' )
		);
		$this->row_end();

		$this->row_start( __( 'Contact forms', 'classifence' ) );
		$plugins = array(
			'protect_cf7'         => array( 'Contact Form 7', defined( 'WPCF7_VERSION' ) ),
			'protect_wpforms'     => array( 'WPForms', defined( 'WPFORMS_VERSION' ) ),
			'protect_elementor'   => array( __( 'Elementor Pro forms', 'classifence' ), defined( 'ELEMENTOR_PRO_VERSION' ) ),
			'protect_fluentforms' => array( 'Fluent Forms', defined( 'FLUENTFORM' ) || defined( 'FLUENTFORM_VERSION' ) ),
			'protect_forminator'  => array( 'Forminator', class_exists( 'Forminator' ) ),
		);
		foreach ( $plugins as $field => $plugin ) {
			if ( $plugin[1] ) {
				/* translators: %s: a form plugin's name. */
				$label = sprintf( __( '%s (active)', 'classifence' ), $plugin[0] );
			} else {
				/* translators: %s: a form plugin's name. */
				$label = sprintf( __( '%s (not active on this site)', 'classifence' ), $plugin[0] );
			}
			$this->checkbox( $field, $label );
		}
		$this->description( __( 'A form with its plugin\'s own CAPTCHA or Turnstile keeps it, and Classifence\'s Turnstile steps aside there. Another form? Developers can protect it with classifence_check() (see the plugin\'s readme).', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Caught comments', 'classifence' ) );
		$this->radios(
			'comment_caught',
			array(
				'spam'   => __( 'Put them in the Spam folder, where you can rescue a mistake (recommended)', 'classifence' ),
				'refuse' => __( 'Refuse them, showing the visitor your message', 'classifence' ),
			)
		);
		$this->description( __( 'A comment refused by the country rule, the rate limit or Turnstile is always refused with a message, since the visitor can act on it.', 'classifence' ) );
		$this->checkbox( 'comment_remove_url', __( 'Remove the website field from the comment form (spammers fill it with links)', 'classifence' ) );
		$this->row_end();

		$this->form_end();
		echo '<p class="description">' . esc_html__( 'Each protected form gets the bot traps (Protection tab) and Turnstile where you turned it on (Turnstile tab).', 'classifence' ) . '</p>';
	}

	/**
	 * The AI and email tab: Classifence's own checks, smart routing, and the
	 * Custom profile per form.
	 *
	 * @return void
	 */
	public function render_cloud() {
		if ( 'none' === $this->options->api_key_source() ) {
			printf(
				'<p class="classifence-hint">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'These checks need a Classifence API key (free to create). Until then they are skipped and visitors are checked by the local rules only.', 'classifence' ),
				esc_url( SettingsPage::url( 'connection' ) ),
				esc_html__( 'Add a key', 'classifence' )
			);
		}
		$this->form_start( 'cloud' );

		$this->row_start( __( 'Disposable email', 'classifence' ) );
		$this->checkbox( 'cloud_disposable', __( 'Refuse temporary (disposable) email addresses', 'classifence' ) );
		$this->areas( 'cloud_disposable_areas', Areas::cloud_slugs() );
		$this->checkbox( 'cloud_check_dns', __( 'Also refuse addresses whose domain cannot receive email', 'classifence' ) );
		$this->checkbox( 'cloud_block_relays', __( 'Also refuse email relay addresses, such as Firefox Relay and Apple Hide My Email', 'classifence' ) );
		$this->description( __( 'Each checked address uses one email check of your plan (Free: 500 a month). The visitor sees the "temporary email" or "cannot receive mail" message from the Rules tab. Never used on login or lost password forms.', 'classifence' ) );
		$this->description( __( 'Relay addresses forward to a real person\'s inbox, and some customers use one for privacy. Refuse them only if they trouble you, for example to stop one person signing up many times. Apple addresses that end in @icloud.com cannot be recognised.', 'classifence' ) );
		echo wp_kses( Upgrade::relay_note( Connection::status() ), Html::allowed() );
		$this->row_end();

		$this->row_start( __( 'AI spam detection', 'classifence' ) );
		$this->checkbox( 'cloud_spam', __( 'Catch spam with Classifence\'s AI', 'classifence' ) );
		$this->description( __( 'Reads the message in comments and contact forms. A sign-up has no message to read: the other checks protect it. Spam comments go to the Spam folder; spam sent through a form is refused. Each message uses one AI analysis of your plan (Free: 100 a month), and only after every local check has passed, so bots caught by the traps cost nothing.', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Smart routing', 'classifence' ) );
		$this->checkbox( 'routing_enabled', __( 'Send each contact form message to the right team\'s inbox', 'classifence' ) );
		$this->radios(
			'routing_mode',
			array(
				'add'     => __( 'Add the team\'s addresses to the form\'s own recipients (recommended)', 'classifence' ),
				'replace' => __( 'Send to the team\'s addresses instead', 'classifence' ),
			)
		);
		$this->checkbox( 'subject_tags', __( 'Tag the notification\'s subject with the team, Urgent and the language, such as [Billing · Urgent · ES]', 'classifence' ) );
		$this->description( __( 'For Contact Form 7, WPForms, Elementor Pro, Fluent Forms and Forminator. It uses the same single analysis as spam detection, and never changes a copy sent to the visitor. Set each team\'s addresses below; a message whose team has none goes as usual.', 'classifence' ) );
		$this->description( __( 'Testing it? Send the form as a visitor would, or use Settings, Tools, Test a submission, which shows the routing without sending anything.', 'classifence' ) );
		$this->row_end();

		( new RoutingSettings( $this->options ) )->render();

		$this->form_end();
	}

	/**
	 * The Protection tab.
	 *
	 * @return void
	 */
	public function render_protection() {
		$this->form_start( 'protection' );

		$this->row_start( __( 'Who skips the checks', 'classifence' ) );
		$this->radios(
			'bypass_users',
			array(
				'none'    => __( 'Nobody: signed-in users are checked like visitors, so your own tests show what visitors get (recommended)', 'classifence' ),
				'editors' => __( 'Signed-in editors and administrators', 'classifence' ),
				'users'   => __( 'Every signed-in user', 'classifence' ),
			)
		);
		$this->description( __( 'Addresses and emails on the Rules tab\'s allowlists always skip the checks, and so do replies to comments sent from WordPress\'s admin screens. When a check stops an administrator, the form\'s message also says why; visitors never see that part.', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Rate limit', 'classifence' ) );
		$this->checkbox( 'rate_limit_enabled', __( 'Limit how often one address may send protected forms', 'classifence' ) );
		echo '<p>';
		$this->number( 'rate_limit_max', 1, 100 );
		echo ' ' . esc_html__( 'submissions in', 'classifence' ) . ' ';
		$this->number( 'rate_limit_window', 10, 3600 );
		echo ' ' . esc_html__( 'seconds, then blocked for', 'classifence' ) . ' ';
		$this->number( 'rate_limit_block_minutes', 1, 1440 );
		echo ' ' . esc_html__( 'minutes', 'classifence' ) . '</p>';
		$this->description( __( 'Applies to registration, lost password, comments and contact forms. Logins have their own lockout below. For IPv6, one address means its network (/64), as one visitor can hold many addresses in it.', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Login lockout', 'classifence' ) );
		$this->checkbox( 'login_lockout_enabled', __( 'Lock out an address after failed logins', 'classifence' ) );
		echo '<p>';
		$this->number( 'login_max_failures', 2, 50 );
		echo ' ' . esc_html__( 'failed logins in', 'classifence' ) . ' ';
		$this->number( 'login_window_minutes', 1, 1440 );
		echo ' ' . esc_html__( 'minutes lock the address out for', 'classifence' ) . ' ';
		$this->number( 'login_lockout_minutes', 1, 1440 );
		echo ' ' . esc_html__( 'minutes', 'classifence' ) . '</p>';
		$this->description( __( 'Counted per address, never per user name, so nobody can lock a real user out by failing logins in their name. The right password does not get through a lockout.', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Bot traps', 'classifence' ) );
		$this->checkbox( 'traps_enabled', __( 'Add a hidden field and a time stamp to protected forms', 'classifence' ) );
		echo '<p>' . esc_html__( 'Stop forms sent back within', 'classifence' ) . ' ';
		$this->number( 'trap_min_seconds', 0, 60 );
		echo ' ' . esc_html__( 'seconds of being shown', 'classifence' ) . '</p>';
		$this->description( __( 'People never see the hidden field; bots fill it in. No puzzles, nothing for visitors to do.', 'classifence' ) );
		$this->row_end();

		$this->form_end();
	}

	/**
	 * The Countries tab.
	 *
	 * @return void
	 */
	public function render_countries() {
		$this->form_start( 'countries' );

		$this->row_start( __( 'Country rule', 'classifence' ) );
		$this->radios(
			'country_mode',
			array(
				'off'   => __( 'Off: accept every country', 'classifence' ),
				'allow' => __( 'Accept only the countries chosen below', 'classifence' ),
				'block' => __( 'Refuse the countries chosen below', 'classifence' ),
			)
		);
		$this->description( __( 'For a business that only serves its own country: choose "Accept only" and tick that country. Visitors whose country is unknown (a private network, for example) are always accepted.', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Countries', 'classifence' ) );
		$chosen = $this->options->strings( 'countries' );
		printf( '<p><input type="search" class="regular-text classifence-country-filter" placeholder="%s" aria-label="%s"></p>', esc_attr__( 'Find a country…', 'classifence' ), esc_attr__( 'Find a country', 'classifence' ) );
		printf( '<input type="hidden" name="%s[countries][]" value="">', esc_attr( Options::OPTION ) );
		echo '<div class="classifence-countries">';
		foreach ( Countries::all() as $code => $name ) {
			printf(
				'<label><input type="checkbox" name="%1$s[countries][]" value="%2$s"%3$s> %4$s <span class="classifence-code">%2$s</span></label>',
				esc_attr( Options::OPTION ),
				esc_attr( $code ),
				checked( in_array( $code, $chosen, true ), true, false ),
				esc_html( $name )
			);
		}
		echo '</div>';
		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %d: number of countries. */
					_n( '%d country chosen.', '%d countries chosen.', count( $chosen ), 'classifence' ),
					count( $chosen )
				)
			)
		);
		$this->own_country_warning( $chosen );
		$this->row_end();

		$this->row_start( __( 'Where it applies', 'classifence' ) );
		$this->areas( 'country_areas' );
		$this->description( __( 'Leave Login unticked unless you never sign in from abroad yourself.', 'classifence' ) );
		$this->row_end();

		$this->form_end();
		$this->render_country_db();
	}

	/**
	 * A warning when the rule would refuse the administrator's own address.
	 *
	 * @param string[] $chosen The chosen countries.
	 * @return void
	 */
	private function own_country_warning( array $chosen ) {
		$mode = (string) $this->options->get( 'country_mode' );
		if ( 'off' === $mode || array() === $chosen ) {
			if ( 'off' !== $mode ) {
				echo '<p class="classifence-hint">' . esc_html__( 'No country is chosen, so the rule does nothing yet.', 'classifence' ) . '</p>';
			}
			return;
		}
		// Until the database is downloaded the API answers, as for visitors (cached a day).
		$client = '' === $this->options->api_key() ? null : Plugin::instance()->client();
		$mine   = ( new Resolver( new CountryDb( CountryDb::default_dir() ), $client ) )->country( Plugin::instance()->client_ip() );
		if ( '' === $mine ) {
			return;
		}
		$listed = in_array( $mine, $chosen, true );
		if ( ( 'allow' === $mode && ! $listed ) || ( 'block' === $mode && $listed ) ) {
			$names = Countries::all();
			echo '<p class="classifence-hint">' . esc_html(
				sprintf(
					/* translators: %s: a country name. */
					__( 'Careful: your own address is in %s, which this rule refuses. Allowlist your address on the Rules tab, or keep Login unticked below.', 'classifence' ),
					isset( $names[ $mine ] ) ? $names[ $mine ] : $mine
				)
			) . '</p>';
		}
	}

	/**
	 * The country database's state, with a button to check for a new one now.
	 *
	 * @return void
	 */
	private function render_country_db() {
		$db     = new CountryDb( CountryDb::default_dir() );
		$meta   = CountryDb::meta();
		$keyed  = '' !== $this->options->api_key();
		$exists = $db->available();
		echo '<div class="classifence-card"><h2>' . esc_html__( 'Country database', 'classifence' ) . '</h2>';
		if ( $exists && ! $keyed ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: release date (YYYY-MM-DD). */
					__( 'IP2Location LITE DB1, release %s, is in place, so country rules work. Without a Classifence key it is not kept up to date for you: replace the file yourself now and then, or add a free key.', 'classifence' ),
					$db->release()
				)
			) . '</p>';
		} elseif ( $exists ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: release date (YYYY-MM-DD), 2: IPv4 ranges, 3: IPv6 ranges, 4: how long ago. */
					__( 'IP2Location LITE DB1, release %1$s: %2$s IPv4 and %3$s IPv6 ranges, checked %4$s ago. Each month it checks for a new release with Classifence, without counting against your plan, and downloads it only when there is one.', 'classifence' ),
					$db->release(),
					number_format_i18n( isset( $meta['ipv4_rows'] ) ? (int) $meta['ipv4_rows'] : 0 ),
					number_format_i18n( isset( $meta['ipv6_rows'] ) ? (int) $meta['ipv6_rows'] : 0 ),
					human_time_diff( isset( $meta['checked_at'] ) ? (int) $meta['checked_at'] : time() )
				)
			) . '</p>';
		} elseif ( $keyed ) {
			echo '<p>' . esc_html__( 'Not downloaded yet. It downloads by itself in the background, or now with the button below (about 2 MB, then 12 MB on disk in uploads/classifence).', 'classifence' ) . '</p>';
		} else {
			echo '<p class="classifence-hint">' . esc_html__( 'Country rules and the country of stopped visitors need the country database, which comes with a Classifence API key: a free key is enough. Add one under Settings, Connection; nothing about your visitors is sent to download it.', 'classifence' ) . '</p>';
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: a file name, 2: a folder. */
					__( 'No key? Download DB1 LITE (IPv6, BIN) from IP2Location yourself, free, and put %1$s in %2$s.', 'classifence' ),
					CountryDb::FILE,
					'wp-content/uploads/classifence'
				)
			) . '</p>';
		}//end if
		if ( ! empty( $meta['error'] ) && 'no_key' !== $meta['error'] ) {
			echo '<p class="classifence-hint">' . esc_html(
				sprintf(
					/* translators: %s: why it failed. */
					__( 'The last check failed: %s It tries again within a day.', 'classifence' ),
					self::country_error( (string) $meta['error'] )
				)
			) . '</p>';
		}
		if ( $keyed ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'classifence_country_download' );
			echo '<input type="hidden" name="action" value="classifence_country_download">';
			submit_button( $exists ? __( 'Check for a new release now', 'classifence' ) : __( 'Download now', 'classifence' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		printf(
			'<p class="description">%1$s <a href="https://www.ip2location.com" target="_blank" rel="noopener noreferrer">%2$s</a>, %3$s <a href="https://creativecommons.org/licenses/by-sa/4.0/" target="_blank" rel="noopener noreferrer">CC BY-SA 4.0</a>.</p>',
			esc_html__( 'This site uses the IP2Location LITE database for', 'classifence' ),
			esc_html__( 'IP geolocation', 'classifence' ),
			esc_html__( 'licensed under', 'classifence' )
		);
		echo '</div>';
	}

	/**
	 * Why the country database could not be fetched, in words.
	 *
	 * @param string $code The Updater's error code.
	 * @return string
	 */
	public static function country_error( $code ) {
		switch ( $code ) {
			case 'unauthorized':
			case 'http_401':
				return __( 'Classifence did not accept the API key.', 'classifence' );
			case 'rate_limited':
			case 'http_429':
				return __( 'Too many downloads with this key today.', 'classifence' );
			case 'geo_unavailable':
			case 'http_503':
				return __( 'Classifence has no country database ready right now.', 'classifence' );
			case 'unavailable':
				return __( 'Classifence could not be reached.', 'classifence' );
			case 'checksum_mismatch':
			case 'incomplete_zip':
			case 'not_a_country_database':
			case 'bad_headers':
				return __( 'The download was damaged; it was not used.', 'classifence' );
			case 'cannot_write':
				return __( 'The uploads folder cannot be written to.', 'classifence' );
		}
		/* translators: %s: an error code. */
		return sprintf( __( 'Error %s.', 'classifence' ), $code );
	}

	/**
	 * The Rules tab.
	 *
	 * @return void
	 */
	public function render_rules() {
		$this->form_start( 'rules' );

		$this->row_start( __( 'Block these', 'classifence' ) );
		$this->textarea( 'blocked_ips', __( 'IP addresses or networks (203.0.113.7, 198.51.100.0/24), one per line', 'classifence' ) );
		$this->textarea( 'blocked_domains', __( 'Email domains (example.com also blocks mail.example.com), one per line', 'classifence' ) );
		$this->textarea( 'blocked_emails', __( 'Email addresses, or @domain, one per line', 'classifence' ) );
		$this->textarea( 'blocked_keywords', __( 'Words or phrases in the name, subject or message, one per line (not case-sensitive)', 'classifence' ) );
		echo '<p>' . esc_html__( 'Most links in a message:', 'classifence' ) . ' ';
		$this->number( 'max_links', 0, 100 );
		echo ' <span class="description">' . esc_html__( '(0 for no limit)', 'classifence' ) . '</span></p>';
		$this->row_end();

		$this->row_start( __( 'Email rules', 'classifence' ) );
		$this->checkbox( 'block_plus_alias', __( 'Refuse plus-addresses (name+tag@example.com)', 'classifence' ) );
		$this->checkbox( 'block_suspicious_gmail', __( 'Refuse Gmail addresses that look generated (many dots, or random-looking plus-tags)', 'classifence' ) );
		$this->description( __( 'Both refuse some real people too: turn them on only if such sign-ups trouble you. Disposable email detection comes with a Classifence key.', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Always allow', 'classifence' ) );
		$this->textarea( 'allowed_ips', __( 'IP addresses or networks, one per line: your office, your own address', 'classifence' ) );
		$this->textarea( 'allowed_emails', __( 'Email addresses, or @domain, one per line', 'classifence' ) );
		$this->row_end();

		$this->row_start( __( 'Messages for visitors', 'classifence' ) );
		$labels   = array(
			Messages::BLOCKED       => __( 'Refused (lists, traps, spam)', 'classifence' ),
			Messages::DISPOSABLE    => __( 'A temporary (disposable) email address', 'classifence' ),
			Messages::UNDELIVERABLE => __( 'An email domain that cannot receive mail', 'classifence' ),
			Messages::RELAY         => __( 'An email relay address, if you refuse those', 'classifence' ),
			Messages::COUNTRY       => __( 'Refused by the country rule', 'classifence' ),
			Messages::RATE_LIMIT    => __( 'Too many attempts', 'classifence' ),
			Messages::TURNSTILE     => __( 'Security check missing or failed', 'classifence' ),
		);
		$defaults = Messages::defaults();
		foreach ( $labels as $field => $label ) {
			printf(
				'<p><label>%1$s<br><input type="text" class="large-text" name="%2$s[%3$s]" value="%4$s" placeholder="%5$s"></label></p>',
				esc_html( $label ),
				esc_attr( Options::OPTION ),
				esc_attr( $field ),
				esc_attr( (string) $this->options->get( $field ) ),
				esc_attr( $defaults[ $field ] )
			);
		}
		$this->description( __( 'Leave a message empty to use the one shown. Messages never say which rule matched; the log does.', 'classifence' ) );
		$this->row_end();

		$this->form_end();
	}

	/**
	 * The Turnstile tab.
	 *
	 * @return void
	 */
	public function render_turnstile() {
		$turnstile = new Turnstile( $this->options );
		if ( Turnstile::switched_off() ) {
			echo '<div class="cf-alert"><p>' . esc_html__( 'Turnstile is switched off in your site\'s configuration, so no form shows it.', 'classifence' ) . '</p></div>';
		} elseif ( $turnstile->configured() && Turnstile::problem_since() > 0 ) {
			echo '<div class="cf-alert"><p>' . esc_html( self::secret_refused_text() ) . '</p></div>';
		}

		if ( ! Turnstile::switched_off() && $turnstile->configured() && array() === $this->options->strings( 'turnstile_areas' ) ) {
			echo '<div class="cf-alert"><p>' . esc_html__( 'Both keys are saved, but Turnstile is off: no form is chosen under "Show it on". Test the keys below first, then choose the forms and save.', 'classifence' ) . '</p></div>';
		}

		$this->form_start( 'turnstile' );
		echo '<tr><td colspan="2" class="cf-form-intro"><h2>' . esc_html__( 'Cloudflare Turnstile', 'classifence' ) . '</h2>';
		printf(
			'<p>%1$s <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener noreferrer">%2$s</a></p></td></tr>', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a link for the site owner, nothing is loaded from it.
			esc_html__( 'A free check that tells people from bots, usually without a puzzle. Create a widget for this site\'s domain in Cloudflare (no Cloudflare hosting needed), then paste its site key and secret key here and save once.', 'classifence' ),
			esc_html__( 'Open Turnstile in Cloudflare', 'classifence' )
		);

		$this->row_start( __( 'Site key', 'classifence' ) );
		if ( defined( 'CLASSIFENCE_TURNSTILE_SITE_KEY' ) ) {
			echo '<p>' . esc_html__( 'Set in your site\'s configuration.', 'classifence' ) . '</p>';
		} else {
			printf( '<input type="text" class="regular-text code" name="%1$s[turnstile_site_key]" value="%2$s" autocomplete="off" spellcheck="false" placeholder="0x…">', esc_attr( Options::OPTION ), esc_attr( (string) $this->options->get( 'turnstile_site_key' ) ) );
		}
		$this->row_end();

		$this->row_start( __( 'Secret key', 'classifence' ) );
		if ( defined( 'CLASSIFENCE_TURNSTILE_SECRET_KEY' ) ) {
			echo '<p>' . esc_html__( 'Set in your site\'s configuration.', 'classifence' ) . '</p>';
		} else {
			$saved = '' !== $this->options->turnstile_secret();
			printf(
				'<input type="password" class="regular-text code" name="classifence_turnstile_secret" autocomplete="off" spellcheck="false" placeholder="%s">',
				esc_attr( $saved ? __( 'Saved. Paste a new one to replace it.', 'classifence' ) : '0x…' )
			);
			$this->description( __( 'Checked with Cloudflare when you save; never shown again, and never sent anywhere else.', 'classifence' ) );
			if ( $saved ) {
				echo '<p><label><input type="checkbox" name="classifence_turnstile_secret_remove" value="1"> ' . esc_html__( 'Remove the saved secret key (turns Turnstile off)', 'classifence' ) . '</label></p>';
			}
		}
		$this->row_end();

		$this->row_start( __( 'Show it on', 'classifence' ) );
		$this->areas( 'turnstile_areas' );
		$this->description( __( 'Login is included: Turnstile lets logins through while Cloudflare cannot be reached or refuses the secret key. Using a page cache? Clear it after changing where Turnstile shows: a cached page without the widget would have every visitor refused.', 'classifence' ) );
		$this->row_end();
		$this->row_start( __( 'Look', 'classifence' ) );
		echo '<p>';
		$this->select(
			'turnstile_theme',
			array(
				'auto'  => __( 'Match the visitor\'s light or dark mode', 'classifence' ),
				'light' => __( 'Light', 'classifence' ),
				'dark'  => __( 'Dark', 'classifence' ),
			)
		);
		echo ' ';
		$this->select(
			'turnstile_size',
			array(
				'flexible' => __( 'Full width of the form', 'classifence' ),
				'normal'   => __( 'Normal (300 px)', 'classifence' ),
				'compact'  => __( 'Compact (150 px)', 'classifence' ),
			)
		);
		echo '</p>';
		$this->description( __( 'Where a form is too narrow for the size you choose, the compact widget is shown instead.', 'classifence' ) );
		$this->row_end();
		$this->form_end();

		echo '<div class="classifence-card"><h2>' . esc_html__( 'Test the keys', 'classifence' ) . '</h2>';
		if ( ! $turnstile->configured() ) {
			echo '<p>' . esc_html__( 'Save both keys first.', 'classifence' ) . '</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'classifence_turnstile_test' );
		echo '<input type="hidden" name="action" value="classifence_turnstile_test">';
		printf(
			'<div class="classifence-turnstile" data-sitekey="%1$s" data-theme="%2$s" data-size="normal" data-action="settings-test"></div>',
			esc_attr( $this->options->turnstile_site_key() ),
			esc_attr( (string) $this->options->get( 'turnstile_theme' ) )
		);
		echo '<p>';
		submit_button( __( 'Test', 'classifence' ), 'secondary', 'submit', false );
		echo '</p></form></div>';
	}

	/**
	 * Settings filter: save or remove the Turnstile secret key sent with the
	 * Turnstile tab's form. options.php has checked the nonce and the
	 * capability; the secret is kept in its own option, never in the settings.
	 *
	 * @param mixed $value The posted settings, before they are cleaned.
	 * @return mixed The same value.
	 */
	public function save_posted_secret( $value ) {
		static $done = false;
		if ( $done || ! is_array( $value ) || ! isset( $value['_tab'] ) || 'turnstile' !== $value['_tab'] ) {
			return $value;
		}
		$done = true;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- options.php checked the settings nonce before saving.
		if ( ! empty( $_POST['classifence_turnstile_secret_remove'] ) ) {
			$code = $this->remove_secret();
		} else {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save_secret() checks the key, which sanitize_text_field() could alter.
			$raw  = isset( $_POST['classifence_turnstile_secret'] ) ? (string) wp_unslash( $_POST['classifence_turnstile_secret'] ) : '';
			$code = '' === trim( $raw ) ? '' : $this->save_secret( $raw );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$notices = $this->add_notices( array() );
		if ( '' !== $code && isset( $notices[ $code ] ) ) {
			add_settings_error( 'classifence', $code, $notices[ $code ][1], $notices[ $code ][0] );
		}
		return $value;
	}

	/**
	 * Remove the saved Turnstile secret key.
	 *
	 * @return string The notice code.
	 */
	public function remove_secret() {
		if ( defined( 'CLASSIFENCE_TURNSTILE_SECRET_KEY' ) ) {
			return 'secret_locked';
		}
		delete_option( Options::TURNSTILE_SECRET_OPTION );
		Turnstile::clear_problem();
		return 'secret_removed';
	}

	/**
	 * Form handler: download the country database now.
	 *
	 * @return void
	 */
	public function handle_country_download() {
		$this->guard( 'classifence_country_download' );
		$meta = Plugin::instance()->updater()->update( time() );
		$this->back( 'countries', empty( $meta['error'] ) ? 'countries_updated' : 'countries_failed' );
	}

	/**
	 * Save a typed Turnstile secret key.
	 *
	 * @param string $raw The posted key.
	 * @return string The notice code.
	 */
	public function save_secret( $raw ) {
		if ( defined( 'CLASSIFENCE_TURNSTILE_SECRET_KEY' ) ) {
			return 'secret_locked';
		}
		$secret = trim( (string) $raw );
		if ( ! preg_match( '/^[A-Za-z0-9_.-]{10,200}$/', $secret ) ) {
			return 'secret_invalid';
		}
		// Ask Cloudflare before saving, so a wrong key never reaches the login form.
		$check = ( new Turnstile( $this->options ) )->check_secret( $secret );
		if ( 'invalid' === $check ) {
			return 'secret_wrong';
		}
		update_option( Options::TURNSTILE_SECRET_OPTION, $secret, false );
		Turnstile::clear_problem();
		return 'unreachable' === $check ? 'secret_unchecked' : 'secret_saved';
	}

	/**
	 * What a secret key Cloudflare no longer accepts means, and what to do.
	 *
	 * @return string
	 */
	public static function secret_refused_text() {
		return __( 'Cloudflare no longer accepts the saved Turnstile secret key, so visitors are let through without its check. It was probably replaced in Cloudflare, or the widget was deleted. Copy the secret key from the widget again and save it.', 'classifence' );
	}

	/**
	 * Check a test token from the Turnstile tab.
	 *
	 * @param string $token The token.
	 * @return string The notice code.
	 */
	public function test_turnstile( $token ) {
		$result = ( new Turnstile( $this->options ) )->verify( $token, Plugin::instance()->client_ip() );
		$codes  = array(
			'passed'        => 'turnstile_passed',
			'failed'        => 'turnstile_failed',
			'missing'       => 'turnstile_missing',
			'unreachable'   => 'turnstile_down',
			'misconfigured' => 'turnstile_secret',
		);
		if ( 'passed' === $result['status'] ) {
			Turnstile::clear_problem();
		} elseif ( 'misconfigured' === $result['status'] ) {
			Turnstile::record_problem( time() );
		}
		return $codes[ $result['status'] ];
	}

	/**
	 * Form handler: test the Turnstile keys.
	 *
	 * @return void
	 */
	public function handle_turnstile_test() {
		$this->guard( 'classifence_turnstile_test' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$token = isset( $_POST[ Turnstile::TOKEN ] ) ? sanitize_text_field( wp_unslash( $_POST[ Turnstile::TOKEN ] ) ) : '';
		$this->back( 'turnstile', $this->test_turnstile( $token ) );
	}

	/**
	 * Stop unless an administrator sent the form from this site.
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

	/**
	 * Back to a tab with a notice.
	 *
	 * @param string $tab    The tab.
	 * @param string $notice The notice code.
	 * @return void
	 */
	private function back( $tab, $notice ) {
		wp_safe_redirect( SettingsPage::url( $tab, array( 'classifence_notice' => $notice ) ) );
		exit;
	}

	/**
	 * Open a tab's settings form.
	 *
	 * @param string $tab The tab.
	 * @return void
	 */
	private function form_start( $tab ) {
		echo '<form method="post" action="options.php" class="classifence-card">';
		settings_fields( SettingsPage::GROUP );
		printf( '<input type="hidden" name="%1$s[_tab]" value="%2$s">', esc_attr( Options::OPTION ), esc_attr( $tab ) );
		echo '<table class="form-table" role="presentation">';
	}

	/**
	 * Close a tab's settings form.
	 *
	 * @return void
	 */
	private function form_end() {
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Open a row.
	 *
	 * @param string $label The row's title.
	 * @return void
	 */
	private function row_start( $label ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
	}

	/**
	 * Close a row.
	 *
	 * @return void
	 */
	private function row_end() {
		echo '</td></tr>';
	}

	/**
	 * A description under a field.
	 *
	 * @param string $text The text.
	 * @return void
	 */
	private function description( $text ) {
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A checkbox.
	 *
	 * @param string $field The setting.
	 * @param string $label Its label.
	 * @return void
	 */
	private function checkbox( $field, $label ) {
		printf(
			'<p class="cf-switch-row"><label><input type="checkbox" class="cf-switch" role="switch" name="%1$s[%2$s]" value="1"%3$s> <span>%4$s</span></label></p>',
			esc_attr( Options::OPTION ),
			esc_attr( $field ),
			checked( (bool) $this->options->get( $field ), true, false ),
			esc_html( $label )
		);
	}

	/**
	 * A small number field.
	 *
	 * @param string $field The setting.
	 * @param int    $min   Minimum.
	 * @param int    $max   Maximum.
	 * @return void
	 */
	private function number( $field, $min, $max ) {
		printf(
			'<input type="number" class="small-text" name="%1$s[%2$s]" value="%3$d" min="%4$d" max="%5$d">',
			esc_attr( Options::OPTION ),
			esc_attr( $field ),
			(int) $this->options->get( $field ),
			(int) $min,
			(int) $max
		);
	}

	/**
	 * Radio buttons.
	 *
	 * @param string                $field   The setting.
	 * @param array<string, string> $choices Value => label.
	 * @return void
	 */
	private function radios( $field, array $choices ) {
		echo '<fieldset>';
		foreach ( $choices as $value => $label ) {
			printf(
				'<label><input type="radio" name="%1$s[%2$s]" value="%3$s"%4$s> %5$s</label><br>',
				esc_attr( Options::OPTION ),
				esc_attr( $field ),
				esc_attr( $value ),
				checked( (string) $this->options->get( $field ), $value, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset>';
	}

	/**
	 * A drop-down.
	 *
	 * @param string                $field   The setting.
	 * @param array<string, string> $choices Value => label.
	 * @return void
	 */
	private function select( $field, array $choices ) {
		printf( '<select name="%1$s[%2$s]">', esc_attr( Options::OPTION ), esc_attr( $field ) );
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( (string) $this->options->get( $field ), $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * A list field.
	 *
	 * @param string $field The setting.
	 * @param string $label Its label.
	 * @return void
	 */
	private function textarea( $field, $label ) {
		printf(
			'<p><label>%1$s<br><textarea class="large-text code" rows="4" name="%2$s[%3$s]">%4$s</textarea></label></p>',
			esc_html( $label ),
			esc_attr( Options::OPTION ),
			esc_attr( $field ),
			esc_textarea( (string) $this->options->get( $field ) )
		);
	}

	/**
	 * A checkbox per area.
	 *
	 * @param string        $field The setting.
	 * @param string[]|null $only  The areas to offer; null for all.
	 * @return void
	 */
	private function areas( $field, $only = null ) {
		$chosen = $this->options->strings( $field );
		printf( '<input type="hidden" name="%1$s[%2$s][]" value="">', esc_attr( Options::OPTION ), esc_attr( $field ) );
		echo '<fieldset>';
		$areas = null === $only ? Areas::all() : array_intersect_key( Areas::all(), array_flip( $only ) );
		foreach ( $areas as $area => $label ) {
			printf(
				'<label class="classifence-area"><input type="checkbox" name="%1$s[%2$s][]" value="%3$s"%4$s> %5$s</label>',
				esc_attr( Options::OPTION ),
				esc_attr( $field ),
				esc_attr( $area ),
				checked( in_array( $area, $chosen, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset>';
	}
}
