<?php
/**
 * The HTML the plugin's own helpers build, for escaping it on output.
 *
 * @package Classifence
 */

namespace Classifence;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers such as the charts, the upgrade links, the log's action buttons,
 * the consent box and the form fields build their HTML from escaped parts.
 * They are printed through wp_kses( $html, Html::allowed() ) all the same,
 * so the output is escaped where it is printed (WordPress.org: escape late).
 * The list is what those helpers use and no more;
 * tests/Integration/EscapingTest.php checks that it keeps every one whole.
 */
class Html {

	/**
	 * Tags and attributes for wp_kses().
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed() {
		static $tags = null;
		if ( null !== $tags ) {
			return $tags;
		}
		$common = array(
			'class'        => true,
			'id'           => true,
			'title'        => true,
			'role'         => true,
			'hidden'       => true,
			'style'        => true,
			'tabindex'     => true,
			'aria-label'   => true,
			'aria-hidden'  => true,
			'aria-current' => true,
			'data-*'       => true,
		);
		$svg    = array(
			'class'       => true,
			'role'        => true,
			'aria-label'  => true,
			'aria-hidden' => true,
			'focusable'   => true,
		);
		$tags   = array(
			'a'              => $common + array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'span'           => $common,
			'div'            => $common,
			'p'              => $common,
			'strong'         => $common,
			'em'             => $common,
			'code'           => $common,
			'br'             => array(),
			'ul'             => $common,
			'li'             => $common,
			'h2'             => $common,
			'h3'             => $common,
			'details'        => $common + array( 'open' => true ),
			'summary'        => $common,
			'table'          => $common,
			'thead'          => $common,
			'tbody'          => $common,
			'tr'             => $common,
			'th'             => $common + array(
				'scope'   => true,
				'colspan' => true,
			),
			'td'             => $common + array( 'colspan' => true ),
			'label'          => $common + array( 'for' => true ),
			'input'          => $common + array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'checked'      => true,
				'autocomplete' => true,
			),
			'svg'            => $svg + array(
				'width'   => true,
				'height'  => true,
				'viewbox' => true,
			),
			'g'              => $svg,
			'title'          => array(),
			'rect'           => $svg + array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'fill'   => true,
			),
			'line'           => $svg + array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			),
			'text'           => $svg + array(
				'x'           => true,
				'y'           => true,
				'text-anchor' => true,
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
		);
		return $tags;
	}
}
