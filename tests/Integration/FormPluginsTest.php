<?php
/**
 * The contact form plugins, with stand-ins shaped like their objects.
 *
 * Each integration was also tried against the real plugin in wp-env
 * (Contact Form 7 6.2, WPForms 2.0, Fluent Forms 6.2, Forminator 1.58);
 * these tests pin the behaviour without needing the plugins installed.
 *
 * @package Classifence
 */

namespace Classifence\Tests\Integration;

use Classifence\Integrations\ContactForm7;
use Classifence\Integrations\Elementor;
use Classifence\Integrations\FluentForms;
use Classifence\Integrations\Forminator;
use Classifence\Integrations\Integration;
use Classifence\Integrations\WPForms;
use Classifence\Log\Log;
use Classifence\Options;
use Classifence\Plugin;
use Classifence\Protection\Traps;

/**
 * Fields printed where each plugin expects them, the right fields read, and
 * a stopped submission refused in each plugin's own way.
 */
class FormPluginsTest extends TestCase {

	/**
	 * Globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $saved = array();

	public function set_up() {
		parent::set_up();
		$this->saved               = array(
			'server' => $_SERVER,
			'post'   => $_POST,
		);
		$_SERVER['REMOTE_ADDR']    = '198.51.100.' . wp_rand( 1, 254 );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array();
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'blocked_domains' => 'spam.example' ) ) );
		Plugin::instance()->options()->flush();
	}

	public function tear_down() {
		$_SERVER = $this->saved['server'];
		$_POST   = $this->saved['post'];
		parent::tear_down();
	}

	/**
	 * The last log entry.
	 *
	 * @return array<string, mixed>
	 */
	private function last_log() {
		global $wpdb;
		return (array) $wpdb->get_row( 'SELECT * FROM ' . Log::table() . ' ORDER BY id DESC LIMIT 1', ARRAY_A );
	}

	public function test_the_fields_of_any_form_are_found() {
		$found = Integration::guess(
			array(
				array(
					'key'   => 'your-name',
					'type'  => 'text',
					'label' => '',
					'value' => 'Asha Rao',
				),
				array(
					'key'   => 'contact',
					'type'  => 'text',
					'label' => 'Your e-mail',
					'value' => 'asha@example.com',
				),
				array(
					'key'   => 'topic',
					'type'  => 'text',
					'label' => 'Subject',
					'value' => 'Order',
				),
				array(
					'key'   => 'body',
					'type'  => 'textarea',
					'label' => '',
					'value' => 'Where is it?',
				),
				array(
					'key'   => 'names',
					'type'  => 'name',
					'label' => '',
					'value' => array(
						'first_name' => 'Not',
						'last_name'  => 'Used',
					),
				),
			)
		);
		$this->assertSame(
			array(
				'email'   => 'asha@example.com',
				'name'    => 'Asha Rao',
				'subject' => 'Order',
				'message' => 'Where is it?',
			),
			$found
		);
		$parts = Integration::guess(
			array(
				array(
					'key'   => 'names',
					'type'  => 'name',
					'label' => '',
					'value' => array(
						'first' => 'Asha',
						'last'  => 'Rao',
					),
				),
			)
		);
		$this->assertSame( 'Asha Rao', $parts['name'] );
	}

	/**
	 * What is found when a form has these fields.
	 *
	 * @param array<int, array{0: string, 1: string, 2: string, 3: string}> $fields Each field's name, type, label and value.
	 * @return array<string, string>
	 */
	private function found( array $fields ) {
		return Integration::guess(
			array_map(
				static function ( $field ) {
					return array_combine( array( 'key', 'type', 'label', 'value' ), $field );
				},
				$fields
			)
		);
	}

	public function test_a_one_line_message_is_read_when_the_form_has_no_box() {
		foreach ( array( array( 'your-message', '' ), array( '3', 'Comments' ), array( '3', 'Your question about a first order' ), array( 'field_1', 'Enquiry' ), array( 'inquiry', '' ) ) as $field ) {
			$found = $this->found(
				array(
					array( 'your-name', 'text', '', 'Asha Rao' ),
					array( $field[0], 'text', $field[1], 'Cheap pills' ),
				)
			);
			$this->assertSame( 'Cheap pills', $found['message'], implode( ' ', $field ) );
			$this->assertSame( 'Asha Rao', $found['name'] );
		}

		$box = $this->found(
			array(
				array( 'question', 'text', '', 'Blue' ),
				array( 'body', 'textarea', '', 'Where is it?' ),
			)
		);
		$this->assertSame( 'Where is it?', $box['message'], 'A box always wins, also after the one-line field.' );
		$empty = $this->found(
			array(
				array( 'body', 'textarea', '', '' ),
				array( 'message', 'text', '', 'Where is it?' ),
			)
		);
		$this->assertSame( 'Where is it?', $empty['message'], 'A box left empty does not hide it.' );

		$other = $this->found(
			array(
				array( 'subject', 'text', 'Message subject', 'Order' ),
				array( 'nick', 'text', 'Name shown with your comment', 'Asha' ),
				array( 'message', 'hidden', '', 'from-the-footer' ),
				array( 'question', 'select', '', 'Sales' ),
				array( 'questionnaire', 'text', '', 'Q-12' ),
				array( 'city', 'text', 'City', 'Pune' ),
			)
		);
		$this->assertSame(
			array(
				'email'   => '',
				'name'    => 'Asha',
				'subject' => 'Order',
				'message' => '',
			),
			$other
		);
	}

	public function test_a_one_line_message_is_found_by_its_label() {
		require_once __DIR__ . '/stubs/forminator-api.php';
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'blocked_keywords' => 'cheap pills' ) ) );
		Plugin::instance()->options()->flush();

		// Both plugins name the field by its kind: only the label says "Message".
		$data   = array(
			'input_text'     => 'Cheap pills here',
			Traps::HONEYPOT  => '',
			Traps::TIMESTAMP => Traps::stamp( time() - 30 ),
		);
		$fields = array(
			'input_text' => array(
				'element' => 'input_text',
				'raw'     => array( 'settings' => array( 'label' => 'Your Message' ) ),
			),
		);
		$errors = ( new FluentForms( Plugin::instance() ) )->validate( array(), $data, (object) array( 'id' => 1 ), $fields );
		$this->assertArrayHasKey( 'classifence', $errors );
		$this->assertSame( array( 'fluentforms', 'blocked_keyword', 'Cheap pills here' ), $this->logged_message() );

		$errors = ( new Forminator( Plugin::instance() ) )->validate(
			array(),
			18,
			array(
				array(
					'name'  => 'text-1',
					'value' => 'Cheap pills again',
				),
			)
		);
		$this->assertSame( array( 'text-1' ), array_keys( $errors[0] ) );
		$this->assertSame( array( 'forminator', 'blocked_keyword', 'Cheap pills again' ), $this->logged_message() );
	}

	/**
	 * The newest log entry's form plugin, reason and message.
	 *
	 * @return string[]
	 */
	private function logged_message() {
		$row = $this->last_log();
		return array( (string) $row['integration'], (string) $row['reason'], (string) $row['excerpt'] );
	}

	public function test_contact_form_7() {
		$cf7  = new ContactForm7( Plugin::instance() );
		$html = $cf7->add_fields( '<p>[fields]</p><input class="wpcf7-submit" type="submit" value="Send">' );
		$this->assertLessThan( strpos( $html, 'wpcf7-submit' ), strpos( $html, 'classifence_hp' ) );
		$this->assertStringContainsString( 'classifence_hp', $cf7->add_fields( '<p>no button</p>' ) );

		$submission = $this->cf7_submission( 'someone@mail.spam.example' );
		$this->assertTrue( $cf7->filter_spam( false, $submission ) );
		$this->assertSame(
			array(
				'agent'  => 'classifence',
				'reason' => 'blocked_domain',
			),
			$submission->log[0]
		);
		$this->assertSame( 'cf7', $this->last_log()['integration'] );
		$this->assertSame( '12', $this->last_log()['form_id'] );
		$this->assertStringStartsWith( 'Sorry, we could not accept this', $cf7->display_message( 'CF7 spam text', 'spam' ) );
		$this->assertSame( 'Thanks', $cf7->display_message( 'Thanks', 'mail_sent' ) );

		$clean = new ContactForm7( Plugin::instance() );
		$this->assertFalse( $clean->filter_spam( false, $this->cf7_submission( 'asha@example.com' ) ) );
		$this->assertTrue( $clean->filter_spam( true, $this->cf7_submission( 'asha@example.com' ) ), 'Already spam stays spam.' );
		$this->assertSame( 'CF7 spam text', $clean->display_message( 'CF7 spam text', 'spam' ) );
	}

	/**
	 * A stand-in for WPCF7_Submission with the default form's fields.
	 *
	 * @param string $email The email typed.
	 * @return object
	 */
	private function cf7_submission( $email ) {
		return new class( $email ) {
			/**
			 * Spam log.
			 *
			 * @var array<int, array<string, string>>
			 */
			public $log = array();
			/**
			 * Posted values.
			 *
			 * @var array<string, string>
			 */
			private $posted;

			public function __construct( $email ) {
				$this->posted = array(
					'your-name'    => 'Asha Rao',
					'your-email'   => $email,
					'your-subject' => 'Order',
					'your-message' => 'Where is it?',
				);
			}

			public function get_contact_form() {
				return new class() {
					public function id() {
						return 12;
					}

					public function scan_form_tags() {
						return array(
							(object) array(
								'name'     => 'your-name',
								'basetype' => 'text',
							),
							(object) array(
								'name'     => 'your-email',
								'basetype' => 'email',
							),
							(object) array(
								'name'     => 'your-subject',
								'basetype' => 'text',
							),
							(object) array(
								'name'     => 'your-message',
								'basetype' => 'textarea',
							),
							(object) array(
								'name'     => '',
								'basetype' => 'submit',
							),
						);
					}
				};
			}

			public function get_posted_data( $name = '' ) {
				return isset( $this->posted[ $name ] ) ? $this->posted[ $name ] : '';
			}

			public function add_spam_log( $data ) {
				$this->log[] = $data;
			}
		};
	}

	public function test_wpforms() {
		$process                                     = new \stdClass();
		$process->errors                             = array();
		$GLOBALS['classifence_test_wpforms_process'] = $process;
		if ( ! function_exists( 'wpforms' ) ) {
			require_once __DIR__ . '/stubs/wpforms.php';
		}
		$wpforms = new WPForms( Plugin::instance() );
		$fields  = array(
			1 => array(
				'id'    => 1,
				'type'  => 'name',
				'name'  => 'Name',
				'value' => 'Asha Rao',
			),
			2 => array(
				'id'    => 2,
				'type'  => 'email',
				'name'  => 'Email',
				'value' => 'asha@spam.example',
			),
		);
		$wpforms->process( $fields, array(), array( 'id' => 14 ) );
		$this->assertStringStartsWith( 'Sorry, we could not accept this', $process->errors[14]['header'] );

		// A form WPForms refused already gets nothing more.
		$process->errors = array( 14 => array( 2 => 'Invalid email.' ) );
		$wpforms->process( $fields, array(), array( 'id' => 14 ) );
		$this->assertSame( array( 14 => array( 2 => 'Invalid email.' ) ), $process->errors );

		ob_start();
		$wpforms->print_form_fields( array( 'settings' => array() ) );
		$this->assertStringContainsString( 'classifence_hp', (string) ob_get_clean() );
	}

	public function test_fluent_forms() {
		$fluent = new FluentForms( Plugin::instance() );
		$this->assertContains( Traps::HONEYPOT, $fluent->allow_fields( array( 'cf-turnstile-response' ) ) );

		$form   = (object) array(
			'id'          => 1,
			'form_fields' => '{"fields":[{"element":"input_email"}]}',
		);
		$fields = array(
			'names'   => array( 'element' => 'input_name' ),
			'email'   => array( 'element' => 'input_email' ),
			'message' => array( 'element' => 'textarea' ),
		);
		$data   = array(
			'names'          => array(
				'first_name' => 'Asha',
				'last_name'  => 'Rao',
			),
			'email'          => 'asha@example.com',
			'message'        => 'Where is it?',
			Traps::HONEYPOT  => 'bot',
			Traps::TIMESTAMP => Traps::stamp( time() - 30 ),
		);
		$errors = $fluent->validate( array(), $data, $form, $fields );
		$this->assertArrayHasKey( 'classifence', $errors, 'The trap fields are read from Fluent Forms\' data, not $_POST.' );
		$this->assertSame( 'honeypot', $this->last_log()['reason'] );
		$this->assertSame( 'fluentforms', $this->last_log()['integration'] );

		$data[ Traps::HONEYPOT ] = '';
		$this->assertSame( array(), $fluent->validate( array(), $data, $form, $fields ) );
		$this->assertSame( array( 'email' => array( 'Bad.' ) ), $fluent->validate( array( 'email' => array( 'Bad.' ) ), $data, $form, $fields ) );
	}

	public function test_forminator() {
		$forminator = new Forminator( Plugin::instance() );
		$this->assertStringContainsString( 'classifence_hp', $forminator->add_fields( '<input type="hidden" name="action">', 18 ) );
		$data   = array(
			array(
				'name'  => 'name-1',
				'value' => 'Asha Rao',
			),
			array(
				'name'  => 'email-1',
				'value' => 'asha@spam.example',
			),
			array(
				'name'  => 'textarea-1',
				'value' => 'Where is it?',
			),
		);
		$errors = $forminator->validate( array(), 18, $data );
		$this->assertSame( array( 'email-1' ), array_keys( $errors[0] ) );
		$this->assertSame( 'forminator', $this->last_log()['integration'] );
		$this->assertSame( array( array( 'name-1' => 'Required.' ) ), $forminator->validate( array( array( 'name-1' => 'Required.' ) ), 18, $data ) );
	}

	public function test_elementor_pro() {
		$elementor = new Elementor( Plugin::instance() );
		$widget    = new class() {
			public function get_name() {
				return 'form';
			}
		};
		$html      = $elementor->add_fields( '<form class="elementor-form"><button type="submit">Send</button></form>', $widget );
		$this->assertLessThan( strpos( $html, '</form>' ), strpos( $html, 'classifence_hp' ) );
		$other = new class() {
			public function get_name() {
				return 'heading';
			}
		};
		$this->assertSame( '<h2>x</h2>', $elementor->add_fields( '<h2>x</h2>', $other ) );

		$record  = new class() {
			public function get( $key ) {
				return 'fields' === $key ? array(
					'name'    => array(
						'type'  => 'text',
						'title' => 'Name',
						'value' => 'Asha Rao',
					),
					'email'   => array(
						'type'  => 'email',
						'title' => 'Email',
						'value' => 'asha@spam.example',
					),
					'message' => array(
						'type'  => 'textarea',
						'title' => 'Message',
						'value' => 'Where is it?',
					),
				) : null;
			}

			public function get_form_settings( $key ) {
				return 'id' === $key ? 'a1b2c3' : '';
			}
		};
		$handler = new class() {
			/**
			 * Field errors.
			 *
			 * @var array<string, string>
			 */
			public $errors = array();
			/**
			 * Messages.
			 *
			 * @var string[]
			 */
			public $messages = array();

			public function add_error( $field, $message = '' ) {
				$this->errors[ $field ] = $message;
			}

			public function add_error_message( $message ) {
				$this->messages[] = $message;
			}
		};
		$elementor->validate( $record, $handler );
		$this->assertArrayHasKey( 'name', $handler->errors );
		$this->assertStringStartsWith( 'Sorry, we could not accept this', $handler->messages[0] );
		$this->assertSame( 'a1b2c3', $this->last_log()['form_id'] );
	}

	/**
	 * Turn Turnstile on for contact forms.
	 *
	 * @return void
	 */
	private function turnstile_on() {
		update_option( Options::TURNSTILE_SECRET_OPTION, '0x4AAAAAAAsecret-fixture', false );
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'turnstile_site_key' => '0x4AAAAAAAsite-fixture' ) ) );
		Plugin::instance()->options()->flush();
	}

	public function test_turnstile_steps_aside_only_for_a_wpforms_captcha_that_works() {
		$this->turnstile_on();
		$process                                     = new \stdClass();
		$process->errors                             = array();
		$GLOBALS['classifence_test_wpforms_process'] = $process;
		if ( ! function_exists( 'wpforms' ) ) {
			require_once __DIR__ . '/stubs/wpforms.php';
		}
		$wpforms = new WPForms( Plugin::instance() );
		$form    = array(
			'id'       => 14,
			'settings' => array( 'recaptcha' => '1' ),
		);
		$ready   = array(
			'provider'   => 'recaptcha',
			'site_key'   => 'fixture',
			'secret_key' => 'fixture',
		);
		foreach ( array(
			'no provider' => array( array( 'provider' => 'none' ), true ),
			'no keys'     => array(
				array(
					'provider'   => 'recaptcha',
					'site_key'   => '',
					'secret_key' => '',
				),
				true,
			),
			'set up'      => array( $ready, false ),
		) as $name => $case ) {
			$GLOBALS['classifence_test_wpforms_captcha'] = $case[0];
			ob_start();
			$wpforms->print_form_fields( $form );
			$html = (string) ob_get_clean();
			$this->assertSame( $case[1] ? 1 : 0, substr_count( $html, 'class="classifence-turnstile"' ), $name );
			$process->errors = array();
			$wpforms->process( array(), array(), $form );
			$this->assertSame( $case[1], isset( $process->errors[14] ), $name . ': asked for on sending exactly when shown' );
		}
		unset( $GLOBALS['classifence_test_wpforms_captcha'] );
	}

	public function test_turnstile_steps_aside_for_elementors_own_captcha() {
		$this->turnstile_on();
		$elementor = new Elementor( Plugin::instance() );
		$plain     = array( array( 'field_type' => 'email' ) );
		$captcha   = array( array( 'field_type' => 'email' ), array( 'field_type' => 'recaptcha_v3' ) );
		foreach ( array(
			'plain'   => array( $plain, true ),
			'captcha' => array( $captcha, false ),
		) as $name => $case ) {
			$widget = new class( $case[0] ) {
				/**
				 * The form's fields.
				 *
				 * @var array<int, array<string, string>>
				 */
				private $fields;

				public function __construct( $fields ) {
					$this->fields = $fields;
				}

				public function get_name() {
					return 'form';
				}

				public function get_settings_for_display( $key ) {
					return 'form_fields' === $key ? $this->fields : null;
				}

				public function get( $key ) {
					return 'fields' === $key ? array() : null;
				}

				public function get_form_settings( $key ) {
					return 'id' === $key ? 'a1b2c3' : $this->get_settings_for_display( $key );
				}
			};
			$html   = $elementor->add_fields( '<form></form>', $widget );
			$this->assertSame( $case[1] ? 1 : 0, substr_count( $html, 'class="classifence-turnstile"' ), $name );

			$handler = new class() {
				/**
				 * Messages.
				 *
				 * @var string[]
				 */
				public $messages = array();

				public function add_error_message( $message ) {
					$this->messages[] = $message;
				}
			};
			$elementor->validate( $widget, $handler );
			$this->assertCount( $case[1] ? 1 : 0, $handler->messages, $name . ': asked for on sending exactly when shown' );
		}
	}

	public function test_classifence_check_for_any_form() {
		$this->assertStringContainsString( 'classifence_hp', classifence_form_fields( 'newsletter' ) );
		$refused = classifence_check(
			array(
				'email'   => 'x@spam.example',
				'message' => 'Hello',
				'form'    => 'newsletter',
			)
		);
		$this->assertFalse( $refused['allowed'] );
		$this->assertSame( 'block', $refused['action'] );
		$this->assertSame( 'blocked_domain', $refused['reason'] );
		$this->assertSame( 'custom', $this->last_log()['integration'] );
		$this->assertSame( 'newsletter', $this->last_log()['form_id'] );

		$this->assertTrue( classifence_check( array( 'email' => 'asha@example.com' ) )['allowed'] );
		$_POST[ Traps::HONEYPOT ] = 'bot';
		$this->assertSame( 'honeypot', classifence_check( array( 'email' => 'asha@example.com' ) )['reason'] );
	}

	public function test_switched_off_plugins_are_left_alone() {
		update_option( Options::OPTION, array_merge( Options::defaults(), array( 'protect_cf7' => false ) ) );
		Plugin::instance()->options()->flush();
		remove_all_filters( 'wpcf7_spam' );
		( new ContactForm7( Plugin::instance() ) )->register();
		$this->assertFalse( has_filter( 'wpcf7_spam' ) );
	}
}
