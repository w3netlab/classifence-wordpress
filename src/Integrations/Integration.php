<?php
/**
 * What every form integration shares.
 *
 * @package Classifence
 */

namespace Classifence\Integrations;

use Classifence\Options;
use Classifence\Pipeline\Submission;
use Classifence\Pipeline\Verdict;
use Classifence\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * An integration only knows its form: where to print the protection fields,
 * which fields hold the email and message, and how to refuse. The checks
 * themselves are the pipeline's, the same for every form.
 */
abstract class Integration {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	protected $plugin;

	/**
	 * The settings.
	 *
	 * @var Options
	 */
	protected $options;

	/**
	 * Create the integration.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin  = $plugin;
		$this->options = $plugin->options();
	}

	/**
	 * Hook into the form.
	 *
	 * @return void
	 */
	abstract public function register();

	/**
	 * Run the checks on what the visitor sent.
	 *
	 * @param string               $area        An area (Areas).
	 * @param string               $integration Which form: core, woocommerce and so on.
	 * @param array<string, mixed> $fields      email, name, subject, message, form_id.
	 * @return Verdict
	 */
	protected function check( $area, $integration, array $fields ) {
		$submission = new Submission(
			array_merge(
				$fields,
				array(
					'area'        => $area,
					'integration' => $integration,
					'ip'          => $this->plugin->client_ip(),
					'user_id'     => get_current_user_id(),
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the form's own handler checks its nonce (or WordPress's forms have none); request_tokens() reads only our fields.
					'tokens'      => Plugin::request_tokens( $_POST ),
				)
			)
		);
		return $this->plugin->pipeline()->run( $submission );
	}

	/**
	 * Print the protection fields (traps, Turnstile where on) in a form.
	 *
	 * @param string $area   An area.
	 * @param string $action Turnstile's action name.
	 * @return void
	 */
	protected function print_fields( $area, $action ) {
		echo $this->plugin->form_fields( $area, $action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts (Traps::fields(), Turnstile::widget()); wp_kses would strip the trap's hiding styles.
	}

	/**
	 * Whether the request is a POST with a field.
	 *
	 * @param string $field The field.
	 * @return bool
	 */
	protected static function posted( $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only tells which form sent the request.
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST[ $field ] );
	}

	/**
	 * Whether this request is for wp-login.php.
	 *
	 * @return bool
	 */
	protected static function on_login_page() {
		return isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'];
	}
}
