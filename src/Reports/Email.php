<?php
/**
 * The emails' look.
 *
 * @package Classifence
 */

namespace Classifence\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Pieces of HTML email in the Classifence colours, with inline styles and
 * tables only, as mail programs ignore stylesheets and most modern layout.
 * Nothing is loaded from outside: no images, fonts or chart services.
 */
class Email {

	const ACCENT      = '#087d75';
	const ACCENT_SOFT = '#e8f4f2';
	const INK         = '#111827';
	const TEXT        = '#344054';
	const MUTED       = '#5b6475';
	const LINE        = '#e3e6ea';
	const CANVAS      = '#f6f7f9';
	const WARN        = '#93500a';
	const WARN_SOFT   = '#fffaeb';
	const FONT        = '-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif';

	/**
	 * A whole email: the brand band, a heading, the body and a footer.
	 *
	 * @param string $heading The heading.
	 * @param string $intro   The line under it (plain text).
	 * @param string $body    HTML, already escaped.
	 * @param string $footer  Why the email was sent (plain text).
	 * @return string
	 */
	public static function layout( $heading, $intro, $body, $footer ) {
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$html  = '<div style="margin:0;padding:24px 12px;background:' . self::CANVAS . ';font-family:' . self::FONT . ';color:' . self::TEXT . ';font-size:14px;line-height:1.5">';
		$html .= '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;margin:0 auto;border-collapse:separate;background:#ffffff;border:1px solid ' . self::LINE . ';border-radius:12px">';
		$html .= '<tr><td style="padding:16px 24px;background:' . self::ACCENT . ';border-radius:12px 12px 0 0;color:#ffffff">';
		$html .= '<span style="font-size:17px;font-weight:700;letter-spacing:.2px">Classifence</span>';
		$html .= '<span style="float:right;font-size:13px;opacity:.9">' . esc_html( $site ) . '</span></td></tr>';
		$html .= '<tr><td style="padding:24px">';
		$html .= '<h1 style="margin:0 0 4px;color:' . self::INK . ';font-size:20px;font-weight:700">' . esc_html( $heading ) . '</h1>';
		$html .= '<p style="margin:0 0 20px;color:' . self::MUTED . '">' . esc_html( $intro ) . '</p>';
		$html .= $body;
		$html .= '</td></tr>';
		$html .= '<tr><td style="padding:14px 24px;border-top:1px solid ' . self::LINE . ';color:' . self::MUTED . ';font-size:12px">' . esc_html( $footer ) . '</td></tr>';
		$html .= '</table></div>';
		return $html;
	}

	/**
	 * Number tiles side by side.
	 *
	 * @param array<int, array{0: string, 1: string, 2: string}> $tiles Label, number, note.
	 * @return string
	 */
	public static function tiles( array $tiles ) {
		$html = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:separate;border-spacing:0 0;margin:0 0 20px"><tr>';
		foreach ( $tiles as $i => $tile ) {
			$html .= '<td style="width:' . (int) floor( 100 / max( 1, count( $tiles ) ) ) . '%;padding:12px 14px;border:1px solid ' . self::LINE . ';border-radius:10px;vertical-align:top' . ( $i > 0 ? ';border-left-width:1px' : '' ) . '">';
			$html .= '<div style="color:' . self::MUTED . ';font-size:12px">' . esc_html( $tile[0] ) . '</div>';
			$html .= '<div style="color:' . self::INK . ';font-size:24px;font-weight:700;line-height:1.3">' . esc_html( $tile[1] ) . '</div>';
			$html .= '<div style="color:' . self::MUTED . ';font-size:12px">' . esc_html( $tile[2] ) . '</div></td>';
			if ( $i < count( $tiles ) - 1 ) {
				$html .= '<td style="width:8px"></td>';
			}
		}
		return $html . '</tr></table>';
	}

	/**
	 * A column chart: one column per bucket, stopped on top of let through.
	 *
	 * @param array<int, array{label: string, allowed: int, stopped: int, monitored: int}> $buckets The buckets.
	 * @return string
	 */
	public static function columns( array $buckets ) {
		$max = 0;
		foreach ( $buckets as $bucket ) {
			$max = max( $max, $bucket['allowed'] + $bucket['stopped'] + $bucket['monitored'] );
		}
		if ( 0 === $max ) {
			return '';
		}
		$height = 90;
		$html   = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;border-collapse:collapse;margin:0 0 6px"><tr>';
		foreach ( $buckets as $bucket ) {
			$stopped = $bucket['stopped'] + $bucket['monitored'];
			$top     = (int) round( $height * $stopped / $max );
			$bottom  = (int) round( $height * $bucket['allowed'] / $max );
			$html   .= '<td style="height:' . $height . 'px;padding:0 3px;vertical-align:bottom;text-align:center">';
			if ( $top > 0 ) {
				$html .= '<div style="height:' . max( 2, $top ) . 'px;background:' . self::ACCENT . ';border-radius:3px 3px 0 0"></div>';
			}
			if ( $bottom > 0 ) {
				$html .= '<div style="height:' . max( 2, $bottom ) . 'px;background:#c8ebe3;' . ( 0 === $top ? 'border-radius:3px 3px 0 0' : '' ) . '"></div>';
			}
			$html .= '</td>';
		}
		$html .= '</tr><tr>';
		foreach ( $buckets as $bucket ) {
			$html .= '<td style="padding:4px 2px 0;color:' . self::MUTED . ';font-size:11px;text-align:center">' . esc_html( $bucket['label'] ) . '</td>';
		}
		$html .= '</tr></table>';
		$html .= '<p style="margin:0 0 20px;color:' . self::MUTED . ';font-size:12px"><span style="display:inline-block;width:10px;height:10px;background:' . self::ACCENT . ';border-radius:2px"></span> ' . esc_html__( 'Stopped', 'classifence' )
			. ' &nbsp; <span style="display:inline-block;width:10px;height:10px;background:#c8ebe3;border-radius:2px"></span> ' . esc_html__( 'Let through', 'classifence' ) . '</p>';
		return $html;
	}

	/**
	 * Horizontal bars with labels and counts.
	 *
	 * @param array<string, int> $values Label => count.
	 * @return string
	 */
	public static function bars( array $values ) {
		if ( array() === $values ) {
			return '';
		}
		$max  = max( 1, max( $values ) );
		$html = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:0 0 20px">';
		foreach ( $values as $label => $count ) {
			$html .= sprintf(
				'<tr><td style="padding:5px 10px 5px 0;width:42%%">%1$s</td><td style="padding:5px 0"><div style="background:%2$s;border-radius:999px"><div style="background:%3$s;height:10px;border-radius:999px;width:%4$d%%"></div></div></td><td style="padding:5px 0 5px 10px;width:56px;text-align:right;color:%5$s;font-weight:600">%6$s</td></tr>',
				esc_html( (string) $label ),
				self::ACCENT_SOFT,
				self::ACCENT,
				(int) Summary::percent( (int) $count, (int) $max ),
				self::INK,
				esc_html( number_format_i18n( (int) $count ) )
			);
		}
		return $html . '</table>';
	}

	/**
	 * A small heading inside the body.
	 *
	 * @param string $text The heading.
	 * @return string
	 */
	public static function heading( $text ) {
		return '<h2 style="margin:0 0 8px;color:' . self::INK . ';font-size:15px;font-weight:650">' . esc_html( $text ) . '</h2>';
	}

	/**
	 * A highlighted note.
	 *
	 * @param string $text The note (plain text).
	 * @return string
	 */
	public static function note( $text ) {
		return '<p style="margin:0 0 20px;padding:10px 14px;background:' . self::WARN_SOFT . ';border-radius:8px;color:' . self::WARN . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A button.
	 *
	 * @param string $url  Where it goes.
	 * @param string $text The text.
	 * @return string
	 */
	public static function button( $url, $text ) {
		return '<p style="margin:24px 0 4px"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:10px 18px;background:' . self::ACCENT . ';border-radius:8px;color:#ffffff;font-weight:600;text-decoration:none">' . esc_html( $text ) . '</a></p>';
	}
}
