<?php
/**
 * Location field configuration and server-side coverage checks.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** Validate service coverage and resolve approved pickup locations. */
final class Location {
	/**
	 * Parse and bound a pair of geographic coordinates.
	 *
	 * @param mixed $raw Submitted coordinates.
	 * @return array|null Valid coordinates, if present.
	 */
	public static function point( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! is_numeric( $raw['lat'] ?? null ) || ! is_numeric( $raw['lng'] ?? null ) ) {
			return null;
		}
		$lat = (float) $raw['lat'];
		$lng = (float) $raw['lng'];
		if ( ! is_finite( $lat ) || ! is_finite( $lng ) || abs( $lat ) > 90 || abs( $lng ) > 180 ) {
			return null;
		}
		return array(
			'lat' => round( $lat, 7 ),
			'lng' => round( $lng, 7 ),
		);
	}

	/**
	 * Normalize a location field's coverage and meeting points.
	 *
	 * @param array $raw Saved field configuration.
	 * @return array
	 */
	public static function normalize( array $raw ): array {
		$config = array(
			'center'   => self::point( $raw['center'] ?? null ),
			'country'  => strtoupper( substr( sanitize_key( $raw['country'] ?? '' ), 0, 2 ) ),
			'allowed'  => self::polygons( (array) ( $raw['allowed'] ?? array() ) ),
			'excluded' => self::polygons( (array) ( $raw['excluded'] ?? array() ) ),
			'meetings' => array(),
		);
		foreach ( array_slice( (array) ( $raw['meetings'] ?? array() ), 0, 50 ) as $meeting ) {
			if ( ! is_array( $meeting ) ) {
				continue;
			}
			$id    = sanitize_key( $meeting['id'] ?? '' );
			$label = self::short_text( $meeting['label'] ?? '' );
			$point = self::point( $meeting['point'] ?? null );
			if ( $id && $label && $point ) {
				$config['meetings'][ $id ] = compact( 'id', 'label', 'point' );
			}
		}
		$config['meetings'] = array_values( $config['meetings'] );
		return $config;
	}

	/**
	 * Retain valid nondegenerate coverage rings.
	 *
	 * @param array $raw Saved rings.
	 * @return array
	 */
	private static function polygons( array $raw ): array {
		$polygons = array();
		foreach ( array_slice( $raw, 0, 50 ) as $ring ) {
			if ( ! is_array( $ring ) || count( $ring ) < 3 || count( $ring ) > 500 ) {
				continue;
			}
			$points = array_map( array( self::class, 'point' ), array_values( $ring ) );
			if ( in_array( null, $points, true ) || count( array_unique( array_map( 'serialize', $points ) ) ) < 3 ) {
				continue;
			}
			$origin = $points[0];
			$area   = 0.0;
			for ( $i = 1, $last = count( $points ) - 1; $i < $last; ++$i ) {
				$a     = $points[ $i ];
				$b     = $points[ $i + 1 ];
				$area += ( $a['lng'] - $origin['lng'] ) * ( $b['lat'] - $origin['lat'] ) - ( $a['lat'] - $origin['lat'] ) * ( $b['lng'] - $origin['lng'] );
			}
			if ( abs( $area ) > 1e-14 ) {
				$polygons[] = $points;
			}
		}
		return $polygons;
	}

	/**
	 * Test inclusion using the map's straight segments in Web Mercator.
	 *
	 * @param array $ring  Polygon vertices.
	 * @param array $point Point to test.
	 * @return bool Whether the point is inside or on an edge.
	 */
	private static function contains( array $ring, array $point ): bool {
		$project = static fn( float $lat ): float => rad2deg( asinh( tan( deg2rad( max( -85.05112878, min( 85.05112878, $lat ) ) ) ) ) );
		$x       = $point['lng'];
		$y       = $project( $point['lat'] );
		$inside  = false;
		$count   = count( $ring );
		for ( $i = 0, $j = $count - 1; $i < $count; $j = $i++ ) {
			$ax     = $ring[ $j ]['lng'];
			$ay     = $project( $ring[ $j ]['lat'] );
			$bx     = $ring[ $i ]['lng'];
			$by     = $project( $ring[ $i ]['lat'] );
			$dx     = $bx - $ax;
			$dy     = $by - $ay;
			$length = hypot( $dx, $dy );
			if ( 0.0 === $length ) {
				continue;
			}
			$offset = ( ( $x - $ax ) * $dx + ( $y - $ay ) * $dy ) / $length;
			if ( $offset >= -1e-8 && $offset <= $length + 1e-8 && abs( ( $x - $ax ) * $dy - ( $y - $ay ) * $dx ) <= 1e-8 * $length ) {
				return true;
			}
			if ( ( $ay > $y ) !== ( $by > $y ) && $x < $ax + ( $y - $ay ) * $dx / $dy ) {
				$inside = ! $inside;
			}
		}
		return $inside;
	}

	/**
	 * Check coverage with exclusions taking precedence.
	 *
	 * @param array $config Normalized configuration.
	 * @param array $point  Point to check.
	 * @return bool
	 */
	public static function covers( array $config, array $point ): bool {
		if ( abs( $point['lat'] ) > 85.05112878 ) {
			return false;
		}
		foreach ( $config['excluded'] as $ring ) {
			if ( self::contains( $ring, $point ) ) {
				return false;
			}
		}
		foreach ( $config['allowed'] as $ring ) {
			if ( self::contains( $ring, $point ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * List covered meeting points, optionally nearest first.
	 *
	 * @param array      $config Normalized configuration.
	 * @param array|null $near   Point used for ordering.
	 * @return array
	 */
	public static function meetings( array $config, ?array $near = null ): array {
		$meetings = array_values( array_filter( $config['meetings'], static fn( array $meeting ): bool => self::covers( $config, $meeting['point'] ) ) );
		if ( $near ) {
			$distance = static fn( array $meeting ): float => ( $meeting['point']['lat'] - $near['lat'] ) ** 2 + ( cos( deg2rad( $near['lat'] ) ) * ( $meeting['point']['lng'] - $near['lng'] ) ) ** 2;
			usort( $meetings, static fn( array $a, array $b ): int => $distance( $a ) <=> $distance( $b ) );
		}
		return $meetings;
	}

	/**
	 * Resolve a choice against the current coverage.
	 *
	 * @param array $config Normalized configuration.
	 * @param array $choice Submitted pin or meeting point.
	 * @return array|null Location resolved from the form configuration or pin.
	 */
	public static function resolve( array $config, array $choice ): ?array {
		if ( 'meeting' === ( $choice['mode'] ?? '' ) ) {
			foreach ( self::meetings( $config ) as $meeting ) {
				if ( ( $choice['id'] ?? '' ) === $meeting['id'] ) {
					return array(
						'point' => $meeting['point'],
						'label' => $meeting['label'],
					);
				}
			}
			return null;
		}
		$point = self::point( $choice['point'] ?? null );
		if ( 'pin' !== ( $choice['mode'] ?? '' ) || ! $point || ! self::covers( $config, $point ) ) {
			return null;
		}
		return array(
			'point' => $point,
			'label' => self::short_text( $choice['label'] ?? '' ),
		);
	}

	/** Get the message displayed for an invalid location. */
	public static function error(): string {
		return __( 'Choose a pin in the service area or select an approved meeting point.', 'mrn-forms' );
	}

	/**
	 * Limit free-text labels attached to locations.
	 *
	 * @param mixed $text Proposed label.
	 * @return string
	 */
	private static function short_text( mixed $text ): string {
		return is_string( $text ) ? mb_substr( sanitize_text_field( $text ), 0, 220 ) : '';
	}
}
