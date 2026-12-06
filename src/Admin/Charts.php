<?php
/**
 * Charts for the Dashboard, drawn as SVG on the server.
 *
 * @package Classifence
 */

namespace Classifence\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * No chart library and no script: SVG drawn here, coloured by
 * assets/admin.css, with a native tooltip (<title>) on each bar or cell, a
 * summary for screen readers, and the same numbers as a table under
 * "Show as a table". Every value written into the markup is escaped.
 */
class Charts {

	/**
	 * Stacked daily (or monthly) bars: stopped at the bottom, monitored, then
	 * let through.
	 *
	 * @param array<int, array{label: string, title: string, allowed: int, stopped: int, monitored: int}> $buckets The bars, in order.
	 * @param string                                                                                      $summary What the chart shows, for screen readers.
	 * @return string
	 */
	public static function stacked_bars( array $buckets, $summary ) {
		$width  = 480;
		$height = 200;
		$left   = 36;
		$bottom = 22;
		$top    = 8;
		$count  = max( 1, count( $buckets ) );
		$max    = 0;
		foreach ( $buckets as $bucket ) {
			$max = max( $max, $bucket['allowed'] + $bucket['stopped'] + $bucket['monitored'] );
		}
		$scale = self::nice_max( $max );
		$plot  = $height - $top - $bottom;
		$slot  = ( $width - $left ) / $count;
		$bar   = max( 2.0, min( 28.0, $slot * 0.68 ) );

		$svg = sprintf( '<svg class="cf-chart" viewBox="0 0 %1$d %2$d" role="img" aria-label="%3$s">', $width, $height, esc_attr( $summary ) );
		foreach ( array( 0, 0.5, 1 ) as $step ) {
			$y    = $top + $plot - $plot * $step;
			$svg .= sprintf( '<line class="cf-chart-grid" x1="%1$d" x2="%2$d" y1="%3$.1f" y2="%3$.1f"/>', $left, $width, $y );
			$svg .= sprintf( '<text class="cf-chart-label" x="%1$d" y="%2$.1f" text-anchor="end">%3$s</text>', $left - 6, $y + 4, esc_html( number_format_i18n( (int) round( $scale * $step ) ) ) );
		}
		$every = (int) max( 1, ceil( $count / 12 ) );
		foreach ( array_values( $buckets ) as $i => $bucket ) {
			$x    = $left + $slot * $i + ( $slot - $bar ) / 2;
			$base = $top + $plot;
			$svg .= '<g class="cf-chart-bar">';
			$svg .= sprintf(
				'<title>%s</title>',
				esc_html(
					sprintf(
						/* translators: 1: a day or month, 2: let through, 3: stopped, 4: monitor mode. */
						__( '%1$s: %2$s let through, %3$s stopped, %4$s in monitor mode', 'classifence' ),
						$bucket['title'],
						number_format_i18n( $bucket['allowed'] ),
						number_format_i18n( $bucket['stopped'] ),
						number_format_i18n( $bucket['monitored'] )
					)
				)
			);
			// An invisible full-height target, so the tooltip shows over empty days too.
			$svg .= sprintf( '<rect class="cf-chart-hit" x="%1$.1f" y="%2$d" width="%3$.1f" height="%4$d"/>', $left + $slot * $i, $top, $slot, $plot );
			foreach ( array( 'stopped', 'monitored', 'allowed' ) as $part ) {
				$h = $scale > 0 ? $plot * $bucket[ $part ] / $scale : 0;
				if ( $h <= 0 ) {
					continue;
				}
				$base -= $h;
				$svg  .= sprintf( '<rect class="cf-chart-%1$s" x="%2$.1f" y="%3$.1f" width="%4$.1f" height="%5$.1f" rx="1.5"/>', esc_attr( $part ), $x, $base, $bar, $h );
			}
			$svg .= '</g>';
			if ( 0 === $i % $every ) {
				$svg .= sprintf( '<text class="cf-chart-label" x="%1$.1f" y="%2$d" text-anchor="middle">%3$s</text>', $x + $bar / 2, $height - 6, esc_html( $bucket['label'] ) );
			}
		}//end foreach
		return $svg . '</svg>';
	}

	/**
	 * Stops by weekday and hour: 7 rows of 24 cells, darker for more.
	 *
	 * @param array<int, array<int, int>> $grid    Weekday (1-7) => hour (0-23) => hits.
	 * @param string                      $summary What the chart shows, for screen readers.
	 * @return string
	 */
	public static function heatmap( array $grid, $summary ) {
		$cell = 24;
		$gap  = 3;
		$left = 40;
		$top  = 18;
		$max  = 0;
		foreach ( $grid as $hours ) {
			foreach ( $hours as $hits ) {
				$max = max( $max, (int) $hits );
			}
		}
		$width  = $left + 24 * ( $cell + $gap );
		$height = $top + 7 * ( $cell + $gap );
		$svg    = sprintf( '<svg class="cf-heatmap" viewBox="0 0 %1$d %2$d" role="img" aria-label="%3$s">', $width, $height, esc_attr( $summary ) );
		foreach ( array( 0, 6, 12, 18 ) as $hour ) {
			$svg .= sprintf( '<text class="cf-chart-label" x="%1$d" y="12">%2$s</text>', $left + $hour * ( $cell + $gap ), esc_html( sprintf( '%02d:00', $hour ) ) );
		}
		foreach ( $grid as $day => $hours ) {
			$y    = $top + ( (int) $day - 1 ) * ( $cell + $gap );
			$svg .= sprintf( '<text class="cf-chart-label" x="0" y="%1$d">%2$s</text>', $y + 16, esc_html( self::weekday( (int) $day ) ) );
			foreach ( $hours as $hour => $hits ) {
				$level = 0 === $hits || 0 === $max ? 0 : (int) min( 4, ceil( 4 * $hits / $max ) );
				$svg  .= sprintf(
					'<rect class="cf-heat-%1$d" x="%2$d" y="%3$d" width="%4$d" height="%4$d" rx="4"><title>%5$s</title></rect>',
					$level,
					$left + (int) $hour * ( $cell + $gap ),
					$y,
					$cell,
					esc_html(
						sprintf(
							/* translators: 1: weekday, 2: hour such as 14:00, 3: number stopped. */
							_n( '%1$s %2$s: %3$s stopped', '%1$s %2$s: %3$s stopped', $hits, 'classifence' ),
							self::weekday( (int) $day ),
							sprintf( '%02d:00', (int) $hour ),
							number_format_i18n( $hits )
						)
					)
				);
			}
		}//end foreach
		return $svg . '</svg>';
	}

	/**
	 * Horizontal bars with labels and values, as HTML.
	 *
	 * @param array<string, int> $values Label => value, in the order to show.
	 * @param string             $tone   Bar colour: accent, mid or warn.
	 * @return string
	 */
	public static function bar_list( array $values, $tone = 'accent' ) {
		if ( array() === $values ) {
			return '';
		}
		$max = max( 1, max( $values ) );
		$out = '<div class="cf-bars">';
		foreach ( $values as $label => $value ) {
			$out .= sprintf(
				'<span class="cf-bar-label">%1$s</span><span class="cf-bar-track"><span class="cf-bar cf-bar-%2$s" style="width:%3$d%%"></span></span><span class="cf-bar-value">%4$s</span>',
				esc_html( (string) $label ),
				esc_attr( $tone ),
				(int) max( 2, min( 100, round( 100 * $value / $max ) ) ),
				esc_html( number_format_i18n( $value ) )
			);
		}
		return $out . '</div>';
	}

	/**
	 * The same numbers as a table, folded under "Show as a table".
	 *
	 * @param string[]                      $headers The column headings.
	 * @param array<int, array<int, mixed>> $rows    The rows.
	 * @return string
	 */
	public static function table( array $headers, array $rows ) {
		$out = '<details class="cf-table-view"><summary>' . esc_html__( 'Show as a table', 'classifence' ) . '</summary><table class="widefat striped"><thead><tr>';
		foreach ( $headers as $header ) {
			$out .= '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		$out .= '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$out .= '<tr>';
			foreach ( $row as $cell ) {
				$out .= '<td>' . esc_html( is_int( $cell ) ? number_format_i18n( $cell ) : (string) $cell ) . '</td>';
			}
			$out .= '</tr>';
		}
		return $out . '</tbody></table></details>';
	}

	/**
	 * A round top for the scale: 1, 2 or 5 times a power of ten.
	 *
	 * @param int $max The largest value.
	 * @return int
	 */
	public static function nice_max( $max ) {
		$max = (int) $max;
		if ( $max <= 4 ) {
			return 4;
		}
		$power = (int) pow( 10, (int) floor( log10( $max ) ) );
		foreach ( array( 1, 2, 5, 10 ) as $step ) {
			if ( $step * $power >= $max ) {
				return $step * $power;
			}
		}
		return 10 * $power;
	}

	/**
	 * A short weekday name in the site's language.
	 *
	 * @param int $day 1 = Monday … 7 = Sunday.
	 * @return string
	 */
	public static function weekday( $day ) {
		global $wp_locale;
		$index = ( (int) $day ) % 7;
		if ( $wp_locale instanceof \WP_Locale ) {
			return (string) $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $index ) );
		}
		$names = array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' );
		return isset( $names[ $index ] ) ? $names[ $index ] : '';
	}
}
