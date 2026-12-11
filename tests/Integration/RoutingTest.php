<?php
/**
 * W1: profiles from Classifence, team addresses per profile, a profile per
 * form, and what happens when a profile is deleted.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Admin\Dashboard;
use Classifence\Admin\DashboardPage;
use Classifence\Admin\FormsCatalog;
use Classifence\Admin\SettingsPage;
use Classifence\Admin\SiteHealth;
use Classifence\Admin\Tester;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Reports\ProfileNotice;
use Classifence\Routing\Profiles;
use Classifence\Routing\Router;

/**
 * Profile routing on a real site, with a fake Classifence API.
 */
class RoutingTest extends TestCase {

	const SALES = '20a94128-316d-449a-857c-277aee0edb56';
	const DESK  = '30f06c89-5a6a-40a9-bca0-a804a426e31c';

	/**
	 * Mail WordPress was asked to send.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $mails = array();

	/**
	 * The fake API's profiles: what GET /v1/profiles lists.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $listed = array();

	/**
	 * Profile names /v1/analyze refuses, with the error code.
	 *
	 * @var array<string, string>
	 */
	private $refused = array();

	/**
	 * Whether GET /v1/profiles fails.
	 *
	 * @var bool
	 */
	private $down = false;

	/**
	 * Whether the plan includes Custom profiles.
	 *
	 * @var bool
	 */
	private $allowed = true;

	public function set_up() {
		parent::set_up();
		$this->mails   = array();
		$this->refused = array();
		$this->down    = false;
		$this->allowed = true;
		$this->listed  = array(
			self::profile( 'default', 'default', 0, false, array( 'billing', 'technical', 'sales', 'account' ) ),
			self::profile( self::DESK, 'support-desk', 8, false, array( 'deliveries', 'returns' ) ),
			self::profile( self::SALES, 'sales-inbox', 4, true, array( 'quotes', 'orders' ) ),
		);
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		update_option( Options::KEY_OPTION, 'clf_live_fixture_key' );
		update_option( Options::OPTION, Options::defaults() );
		Plugin::instance()->options()->flush();
		wp_clear_scheduled_hook( Profiles::REFRESH_ACTION );
		Router::forget();
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		Router::forget();
		parent::tear_down();
	}

	/**
	 * A profile as the API lists it.
	 *
	 * @param string   $id      The ID.
	 * @param string   $name    The name.
	 * @param int      $version The version.
	 * @param bool     $key     Whether it is the key's own.
	 * @param string[] $teams   Its teams.
	 * @param bool     $usable  Whether the plan covers it.
	 * @return array<string, mixed>
	 */
	private static function profile( $id, $name, $version, $key, array $teams, $usable = true ) {
		return array(
			'id'          => $id,
			'name'        => $name,
			'version'     => $version,
			'default'     => 'default' === $id,
			'key_profile' => $key,
			'usable'      => $usable,
			'teams'       => array_map(
				static function ( $team ) {
					return array(
						'name'        => $team,
						'description' => ucfirst( $team ) . ' questions.',
					);
				},
				$teams
			),
		);
	}

	/**
	 * Keep mail instead of sending it.
	 *
	 * @param null|bool            $short Short-circuit.
	 * @param array<string, mixed> $atts  to, subject, message, headers.
	 * @return bool
	 */
	public function catch_mail( $short, $atts ) {
		unset( $short );
		$this->mails[] = $atts;
		return true;
	}

	/**
	 * The fake API: /v1/profiles lists $this->listed; /v1/analyze refuses the
	 * profiles in $this->refused and otherwise finds a billing message.
	 *
	 * @param false|array<string, mixed> $pre  Short-circuit value.
	 * @param array<string, mixed>       $args Request arguments.
	 * @param string                     $url  URL.
	 * @return array<string, mixed>
	 */
	public function fake_http( $pre, $args, $url ) {
		if ( false !== strpos( $url, '/v1/profiles' ) && $this->down ) {
			$this->answer = array( 503, '{"error":{"code":"unavailable","message":"Down."}}' );
		} elseif ( false !== strpos( $url, '/v1/profiles' ) ) {
			$this->answer = array(
				200,
				(string) wp_json_encode(
					array(
						'profiles'        => $this->listed,
						'custom_profiles' => array(
							'allowed' => $this->allowed,
							'limit'   => $this->allowed ? 3 : 0,
						),
						'request_id'      => 'req_profiles',
					)
				),
			);
		} elseif ( false !== strpos( $url, '/v1/analyze' ) ) {
			$body    = json_decode( (string) $args['body'], true );
			$profile = is_array( $body ) && isset( $body['profile'] ) ? (string) $body['profile'] : '';
			if ( isset( $this->refused[ $profile ] ) ) {
				$this->answer = array(
					400,
					(string) wp_json_encode(
						array(
							'error' => array(
								'code'    => $this->refused[ $profile ],
								'message' => 'Refused.',
							),
						)
					),
				);
			} else {
				$ok           = array(
					'status' => 'ok',
					'error'  => null,
				);
				$this->answer = array(
					200,
					(string) wp_json_encode(
						array(
							'status'     => 'complete',
							'request_id' => 'req_fixture',
							'spam'       => $ok + array(
								'data' => array(
									'is_spam' => 0,
									'signals' => array(),
								),
							),
							'ticket'     => $ok + array(
								'data' => array(
									'team'   => 'billing',
									'urgent' => false,
								),
							),
							'language'   => $ok + array( 'data' => array( 'code' => 'en' ) ),
						)
					),
				);
			}
		}
		return parent::fake_http( $pre, $args, $url );
	}

	/**
	 * Save settings over the defaults.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return void
	 */
	private function settings( array $values ) {
		update_option( Options::OPTION, array_merge( Options::defaults(), $values ) );
		Plugin::instance()->options()->flush();
	}

	/**
	 * The bodies sent to /v1/analyze.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function analyzed() {
		$out = array();
		foreach ( $this->requests as $request ) {
			if ( false !== strpos( $request['url'], '/v1/analyze' ) ) {
				$out[] = json_decode( (string) $request['args']['body'], true );
			}
		}
		return $out;
	}

	public function test_profiles_are_fetched_and_kept() {
		$this->assertFalse( Profiles::fetched() );
		$this->assertSame( array( 'billing', 'technical', 'sales', 'account' ), array_keys( Profiles::get( 'default' )['teams'] ), 'Default\'s teams before the first fetch.' );

		$this->assertTrue( ( new ProfileNotice( Plugin::instance()->options() ) )->refresh() );
		$this->assertTrue( Profiles::fetched() );
		$this->assertSame( array( 'default', self::DESK, self::SALES ), array_keys( Profiles::all() ) );
		$this->assertSame( self::SALES, Profiles::key_profile() );
		$this->assertSame( array( 'quotes', 'orders' ), array_keys( Profiles::get( self::SALES )['teams'] ) );
		$this->assertSame( 'Quotes questions.', Profiles::get( self::SALES )['teams']['quotes'] );

		// A failure keeps the last good list and says why.
		$this->down = true;
		$this->assertFalse( Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) ) );
		$this->assertCount( 3, Profiles::all() );
		$this->assertSame( 503, Profiles::stored()['http_status'] );
	}

	public function test_old_team_lines_become_default_addresses() {
		update_option(
			Options::OPTION,
			array(
				'routing_enabled' => true,
				'routing_rules'   => "billing = accounts@example.com\nsales = sales@example.com",
				'profile_default' => 'old-name',
			)
		);
		Plugin::instance()->options()->flush();
		$options = Plugin::instance()->options();
		$this->assertSame(
			array(
				'default' => array(
					'billing' => 'accounts@example.com',
					'sales'   => 'sales@example.com',
				),
			),
			$options->get( 'routing_addresses' )
		);
		$this->assertNull( $options->get( 'routing_rules' ), 'The old settings are gone.' );
		$this->assertNull( $options->get( 'profile_default' ) );
	}

	public function test_each_form_uses_its_profile_and_routes_by_its_teams() {
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		$this->settings(
			array(
				'routing_enabled'   => true,
				'form_profile_map'  => array(
					'default'      => 'default',
					'custom:quote' => self::DESK,
				),
				'routing_addresses' => array(
					'default'  => array( 'billing' => 'accounts@example.com' ),
					self::DESK => array( 'deliveries' => 'warehouse@example.com' ),
				),
			)
		);
		classifence_check(
			array(
				'message' => 'Where is my parcel?',
				'form'    => 'quote',
			)
		);
		classifence_check(
			array(
				'message' => 'Another form.',
				'form'    => 'contact',
			)
		);
		$sent = $this->analyzed();
		$this->assertSame( 'support-desk', $sent[0]['profile'], 'Sent by its current name.' );
		$this->assertSame( 'default', $sent[1]['profile'], 'Every other form.' );
		$this->assertSame( 'default', Router::current()['profile'] );
		$this->assertSame( array( 'owner@example.com', 'accounts@example.com' ), ( new Router( Plugin::instance()->options() ) )->route( array( 'owner@example.com' ) ) );

		// Renamed in the portal: the same ID, a new name, and the form follows it.
		$this->listed[1]['name'] = 'parcel-desk';
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		classifence_check(
			array(
				'message' => 'Where is my parcel?',
				'form'    => 'quote',
			)
		);
		$this->assertSame( 'parcel-desk', $this->analyzed()[2]['profile'] );
	}

	public function test_a_deleted_profile_falls_back_to_default_and_tells_the_owner() {
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		$this->settings(
			array(
				'report_email'     => 'owner@example.com',
				'form_profile_map' => array( 'custom:quote' => self::DESK ),
			)
		);

		// Deleted in the portal, before the plugin knows: the API refuses it,
		// and the same request goes again with Default.
		$this->refused = array( 'support-desk' => 'profile_not_found' );
		$result        = classifence_check(
			array(
				'message' => 'Hello',
				'form'    => 'quote',
			)
		);
		$this->assertTrue( $result['allowed'] );
		$sent = $this->analyzed();
		$this->assertCount( 2, $sent );
		$this->assertSame( 'support-desk', $sent[0]['profile'] );
		$this->assertSame( 'default', $sent[1]['profile'], 'Checked with Default: spam detection kept.' );
		$this->assertSame( 'profile_not_found', \Classifence\Connection::issue()['code'] );
		$this->assertNotFalse( wp_next_scheduled( Profiles::REFRESH_ACTION ), 'A refresh, from the scheduler.' );
		$this->assertFalse( Profiles::refresh_soon(), 'At most every 10 minutes.' );

		// The scheduled refresh finds it gone: one email, warnings everywhere.
		unset( $this->listed[1] );
		$this->listed = array_values( $this->listed );
		do_action( Profiles::REFRESH_ACTION );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'owner@example.com', $this->mails[0]['to'] );
		$this->assertStringContainsString( 'no longer available', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'support-desk', $this->mails[0]['message'], 'Named by the name it had.' );
		$this->assertStringContainsString( 'Custom form #quote', $this->mails[0]['message'] );
		( new ProfileNotice( Plugin::instance()->options() ) )->refresh();
		$this->assertCount( 1, $this->mails, 'Once per profile.' );

		$this->assertSame( array( self::DESK => array( 'custom:quote' ) ), ( new ProfileNotice( Plugin::instance()->options() ) )->missing() );
		$this->assertSame( 'recommended', ( new SiteHealth( Plugin::instance()->options() ) )->test_profiles()['status'] );
		$texts = wp_list_pluck( ( new DashboardPage( Plugin::instance()->options() ) )->checklist(), 'state', 'text' );
		$this->assertSame( 'warn', $texts['1 profile your forms use is gone: they use Default'] );
		$this->assertContains( 'A profile your forms use is gone: they use Default until you choose another', wp_list_pluck( ( new Dashboard( Plugin::instance()->options() ) )->attention(), 0 ) );

		// Now known as missing: Default is sent straight away, with no refused request.
		$this->requests = array();
		classifence_check(
			array(
				'message' => 'Hello again',
				'form'    => 'quote',
			)
		);
		$this->assertSame( array( 'default' ), wp_list_pluck( $this->analyzed(), 'profile' ) );

		// Choosing another profile clears the warnings.
		$this->settings( array( 'form_profile_map' => array( 'custom:quote' => self::SALES ) ) );
		$this->assertSame( 'good', ( new SiteHealth( Plugin::instance()->options() ) )->test_profiles()['status'] );
	}

	public function test_a_profile_left_out_of_the_plan_is_not_sent() {
		$this->listed[1]['usable'] = false;
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		$this->settings( array( 'form_profile_map' => array( 'default' => self::DESK ) ) );
		classifence_check( array( 'message' => 'Hello' ) );
		$this->assertSame( 'default', $this->analyzed()[0]['profile'] );
	}

	public function test_the_ai_and_email_tab_shows_profiles_teams_and_forms() {
		$this->as_admin();
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		unset( $this->listed[1] );
		$this->listed = array_values( $this->listed );
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		$this->settings(
			array(
				'form_profile_map'  => array( 'area:comment' => self::DESK ),
				'routing_addresses' => array( self::SALES => array( 'quotes' => 'quotes@example.com' ) ),
			)
		);
		( new \Classifence\Admin\ProtectionTabs( Plugin::instance()->options() ) )->register();
		$_GET['tab'] = 'cloud';
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		remove_all_filters( 'classifence_settings_tabs' );
		foreach ( array( 'Fetch profiles', 'sales-inbox', 'Your key&#039;s profile', 'version 4', '[routing_addresses][' . self::SALES . '][quotes]', 'value="quotes@example.com"', '[routing_addresses][default][_none]', '[routing_addresses][default][_urgent]', 'Every other form', '[form_profile_map][area:comment]', 'support-desk (deleted: using Default)', 'is no longer in your account or plan', 'cf-form-row is-default', 'cf-form-row is-missing', 'Any form not listed here' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
	}

	/**
	 * The AI and email tab's HTML.
	 *
	 * @return string
	 */
	private function cloud_tab() {
		( new \Classifence\Admin\ProtectionTabs( Plugin::instance()->options() ) )->register();
		$_GET['tab'] = 'cloud';
		ob_start();
		( new SettingsPage( Plugin::instance()->options() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		remove_all_filters( 'classifence_settings_tabs' );
		return $html;
	}

	public function test_a_contact_form_shows_its_profile_teams() {
		$this->as_admin();
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		$this->settings( array( 'form_profile_map' => array( 'default' => self::SALES ) ) );
		$html = $this->cloud_tab();
		$this->assertStringContainsString( 'Teams: Quotes, Orders', $html, 'The default row shows its profile\'s teams.' );
		$this->assertStringNotContainsString( 'Teams: Billing', $html, 'Comments and registration are not routed, so they show no teams.' );
	}

	public function test_every_plan_gets_the_same_list_of_forms() {
		$this->as_admin();
		$this->allowed = false;
		$this->listed  = array( self::profile( 'default', 'default', 0, true, array( 'billing', 'technical', 'sales', 'account' ) ) );
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		update_option(
			\Classifence\Connection::OPTION,
			array(
				'ok'         => true,
				'checked_at' => time(),
				'products'   => array(
					'messages' => array(
						'tier'  => 'free',
						'quota' => 100,
						'used'  => 1,
					),
				),
			)
		);
		$html = $this->cloud_tab();
		delete_option( \Classifence\Connection::OPTION );
		foreach ( array( '[form_profile_map][default]', '[form_profile_map][area:comment]', 'Your key&#039;s profile (Default)', 'Teams: Billing, Technical, Sales, Account', 'are made in your Classifence account' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
		$list = substr( $html, (int) strpos( $html, 'cf-form-list' ), 4000 );
		$this->assertStringNotContainsString( 'Upgrade', $list, 'No upgrade button in place of a setting.' );
		$this->assertStringNotContainsString( 'disabled', $list );

		// The same without a key.
		delete_option( Options::KEY_OPTION );
		Profiles::forget();
		Plugin::instance()->options()->flush();
		$html = $this->cloud_tab();
		$this->assertStringContainsString( '[form_profile_map][default]', $html );
		$this->assertStringContainsString( '<option value="">Default</option>', $html );
	}

	public function test_saving_the_tab_keeps_only_what_is_valid() {
		$saved = ( new Options() )->sanitize(
			array(
				'_tab'              => 'cloud',
				'form_profile_map'  => array(
					'default'      => self::SALES,
					'cf7:12'       => '',
					'area:comment' => 'default',
				),
				'routing_addresses' => array(
					self::SALES => array(
						'quotes'  => 'quotes@example.com, nope',
						'_urgent' => 'boss@example.com',
					),
				),
			)
		);
		$this->assertSame(
			array(
				'default'      => self::SALES,
				'area:comment' => 'default',
			),
			$saved['form_profile_map']
		);
		$this->assertSame(
			array(
				self::SALES => array(
					'quotes'  => 'quotes@example.com',
					'_urgent' => 'boss@example.com',
				),
			),
			$saved['routing_addresses']
		);
	}

	public function test_the_forms_list() {
		$widgets = FormsCatalog::form_widgets(
			array(
				array(
					'id'       => 'sec1',
					'elements' => array(
						array(
							'id'         => '6982f29',
							'widgetType' => 'form',
							'settings'   => array( 'form_name' => 'Quote <b>form</b>' ),
						),
						array(
							'id'         => 'abc',
							'widgetType' => 'heading',
						),
					),
				),
			)
		);
		$this->assertSame( array( '6982f29' => 'Quote form' ), $widgets );
		$forms = FormsCatalog::all();
		$this->assertArrayHasKey( 'area:comment', $forms );
		$this->assertArrayHasKey( 'area:register', $forms );
		$this->assertSame( 'Every other form', FormsCatalog::label( 'default' ) );
		$this->assertSame( 'Custom form #quote', FormsCatalog::label( 'custom:quote' ) );
	}

	public function test_elementor_notifications_are_routed() {
		$this->settings(
			array(
				'routing_enabled'   => true,
				'subject_tags'      => true,
				'routing_addresses' => array(
					'default' => array(
						'billing' => 'billing@example.com',
						'_urgent' => 'urgent@example.com',
					),
				),
			)
		);
		$elementor = new \Classifence\Integrations\Elementor( Plugin::instance() );
		$fields    = array(
			'email_to'      => 'owner@example.com',
			'email_subject' => 'New message from "My Blog"',
		);
		$this->assertSame( $fields, $elementor->route_mail( $fields ), 'Nothing analysed: unchanged.' );

		Router::remember( 'billing', true, 'en', 'asha@example.org' );
		$routed = $elementor->route_mail( $fields );
		$this->assertSame( 'owner@example.com, billing@example.com, urgent@example.com', $routed['email_to'] );
		$this->assertSame( '[Billing · Urgent · EN] New message from "My Blog"', $routed['email_subject'] );

		$copy = array(
			'email_to'      => 'Asha@Example.org',
			'email_subject' => 'Thanks for your message',
		);
		$this->assertSame( $copy, $elementor->route_mail( $copy ), 'The copy to the visitor is left alone.' );
	}

	public function test_fluent_forms_notifications_are_routed() {
		$this->settings(
			array(
				'routing_enabled'   => true,
				'subject_tags'      => true,
				'routing_addresses' => array(
					'default' => array(
						'billing' => 'billing@example.com',
						'_urgent' => 'urgent@example.com',
					),
				),
			)
		);
		$fluent = new \Classifence\Integrations\FluentForms( Plugin::instance() );
		$fluent->register();
		$this->assertSame( 20, has_filter( 'fluentform/email_to', array( $fluent, 'route_to' ) ) );
		$this->assertSame( 20, has_filter( 'fluentform/email_subject', array( $fluent, 'tag_subject' ) ) );
		$admin = array(
			'sendTo' => array(
				'type'  => 'email',
				'email' => 'owner@example.com',
			),
		);
		// As Fluent Forms 6.2 calls it: the recipients are one comma-separated text.
		$this->assertSame( 'owner@example.com', $fluent->route_to( 'owner@example.com', $admin ), 'Nothing analysed: unchanged.' );

		Router::remember( 'billing', true, 'en', 'asha@example.org' );
		$this->assertSame( 'owner@example.com, billing@example.com, urgent@example.com', $fluent->route_to( 'owner@example.com', $admin ) );
		$this->assertSame( 'owner@example.com, desk@example.com, billing@example.com, urgent@example.com', $fluent->route_to( 'owner@example.com,desk@example.com', $admin ) );
		$this->assertSame( array( 'owner@example.com', 'billing@example.com', 'urgent@example.com' ), $fluent->route_to( array( 'owner@example.com' ), $admin ), 'Another plugin made it a list: it stays one.' );
		$this->assertSame( '[Billing · Urgent · EN] New entry', $fluent->tag_subject( 'New entry', $admin ) );

		Router::remember( 'billing', false, 'en', 'asha@example.org' );
		$this->assertSame( 'owner@example.com, billing@example.com', $fluent->route_to( 'owner@example.com', $admin ), 'Not urgent.' );

		$copy = array(
			'sendTo' => array(
				'type'  => 'field',
				'field' => 'email',
			),
		);
		$this->assertSame( 'asha@example.org', $fluent->route_to( 'asha@example.org', $copy ), 'The copy to the visitor is left alone.' );
		$this->assertSame( 'Thanks', $fluent->tag_subject( 'Thanks', $copy ) );

		// A copy sent to {inputs.email}: by now Fluent Forms has put the visitor's address there.
		$typed = array(
			'sendTo' => array(
				'type'  => 'email',
				'email' => 'Asha@example.org',
			),
		);
		$this->assertSame( 'Asha@example.org', $fluent->route_to( 'Asha@example.org', $typed ) );
		$this->assertSame( 'Thanks', $fluent->tag_subject( 'Thanks', $typed ), 'The visitor never sees the tags.' );

		// Recipients chosen by conditions: an address left in the unused email box says nothing.
		$typed['sendTo']['type'] = 'routing';
		$this->assertSame( 'owner@example.com, billing@example.com', $fluent->route_to( 'owner@example.com', $typed ) );
		$this->assertSame( '[Billing · EN] New entry', $fluent->tag_subject( 'New entry', $typed ) );
	}

	public function test_a_test_submission_shows_the_profile_used() {
		Profiles::fetch( new \Classifence\Api\Client( 'clf_live_fixture_key' ) );
		$this->settings(
			array(
				'routing_enabled'   => true,
				'subject_tags'      => true,
				'form_profile_map'  => array( 'default' => self::DESK ),
				'routing_addresses' => array( 'default' => array( 'billing' => 'accounts@example.com' ) ),
			)
		);
		$this->refused = array( 'support-desk' => 'profile_not_found' );
		$result        = ( new Tester( Plugin::instance()->options() ) )->run(
			array(
				'area'    => 'form',
				'subject' => 'Invoice',
				'message' => 'I was charged twice.',
			),
			true
		);
		$this->assertStringContainsString( 'support-desk', $result['profile'] );
		$this->assertStringContainsString( 'Default', $result['profile'] );
		$this->assertSame( 'accounts@example.com', $result['routing']['to'] );
		$this->assertSame( '[Billing · EN] Invoice', $result['routing']['subject'] );
	}
}
