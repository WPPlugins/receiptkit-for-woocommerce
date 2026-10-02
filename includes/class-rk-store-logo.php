<?php
/**
 * The store's logo for its receipt templates: the best of the logos WordPress
 * and WooCommerce already have, in a size WordPress already generated.
 *
 * Candidates: the theme's site logo (custom_logo / site_logo), WooCommerce's
 * email header image, and the site icon. Each is scored for a receipt header:
 *
 * - shape: square to about 3:1 wide; very wide banners and tall images lose;
 * - size: the smallest generated size at least PRINT_WIDTH px wide (sharp at
 *   full receipt width), never over MAX_BYTES;
 * - will it print: thermal printers print black or nothing. With GD (almost
 *   every host) the pixels are checked on white: a light logo on a
 *   transparent background prints as blank paper (rejected), an image that
 *   is mostly mid-tones (a photo, a gradient) prints muddy (rejected; some
 *   grey scores down), a logo on a dark background prints as a black block
 *   (rejected: dark border, or over 75% ink), dark artwork prints crisply.
 *
 * The image itself is never changed (no resizing, recompressing or colour
 * conversion): ReceiptKit gets the file WordPress already has.
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Store_Logo {

	/** Receipt print width (80 mm paper) in dots. */
	const PRINT_WIDTH = 576;

	/** Largest file sent. A black-and-white receipt logo is typically ~50 KB. */
	const MAX_BYTES = 512000;

	/** Formats every ReceiptKit renderer (bridges included) draws. */
	const MIMES = array( 'image/png', 'image/jpeg' );

	/**
	 * The chosen logo, or null when the store has no usable one.
	 *
	 * @return array|null { mime, data (base64), width, height, source }
	 */
	public static function pick() {
		$best = null;
		foreach ( self::candidates() as list( $source, $attachment_id ) ) {
			$file = self::rendition( $attachment_id );
			if ( ! $file ) {
				continue;
			}
			$score = self::score( $file, $source );
			if ( null === $score ) {
				continue;
			}
			if ( ! $best || $score > $best['score'] ) {
				$best = array_merge( $file, array( 'score' => $score, 'source' => $source ) );
			}
		}
		if ( ! $best ) {
			return null;
		}
		$bytes = file_get_contents( $best['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		if ( false === $bytes || strlen( $bytes ) > self::MAX_BYTES ) {
			return null;
		}
		return array(
			'mime'   => $best['mime'],
			'data'   => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- image bytes for JSON.
			'width'  => (int) $best['width'],
			'height' => (int) $best['height'],
			'source' => $best['source'],
		);
	}

	/**
	 * Logo attachments the store has, as [ source, attachment id ] pairs (an
	 * attachment found twice counts once, under its first source).
	 *
	 * Besides WordPress's own (custom_logo, the block theme's site_logo, the
	 * site icon) and WooCommerce's email header image, popular themes keep
	 * their header logo in their own settings (2026-10 survey of connected
	 * stores: 5 of 8 header logos lived outside custom_logo; Flatsome and
	 * Enfold are read here, page-builder headers can't be). All read-only;
	 * URLs must resolve to a media library attachment on this site.
	 *
	 * @return array
	 */
	private static function candidates() {
		$out  = array();
		$seen = array();
		$add  = function ( $source, $id ) use ( &$out, &$seen ) {
			if ( ! is_numeric( $id ) ) {
				$id = is_string( $id ) && '' !== $id ? attachment_url_to_postid( $id ) : 0;
			}
			$id = (int) $id;
			if ( $id > 0 && ! isset( $seen[ $id ] ) && wp_attachment_is_image( $id ) ) {
				$out[]       = array( $source, $id );
				$seen[ $id ] = true;
			}
		};
		$add( 'site_logo', get_theme_mod( 'custom_logo' ) );
		$add( 'site_logo', get_option( 'site_logo' ) ); // block themes.
		$add( 'theme_logo', get_theme_mod( 'site_logo' ) ); // Flatsome (an attachment URL).
		$enfold = get_option( 'avia_options_enfold' ); // Enfold.
		if ( is_array( $enfold ) && isset( $enfold['avia']['logo'] ) ) {
			$add( 'theme_logo', $enfold['avia']['logo'] );
		}
		$add( 'email_header', (string) get_option( 'woocommerce_email_header_image', '' ) );
		// Not the SEO plugins' "business logo" (Yoast, Rank Math): in the survey
		// it was a product-photo collage, and it would have won over "no logo".
		$add( 'site_icon', get_option( 'site_icon' ) );
		return $out;
	}

	/**
	 * The generated size to send: the smallest at least PRINT_WIDTH wide, else
	 * the largest; a PNG or JPEG under MAX_BYTES.
	 *
	 * @param int $attachment_id Attachment.
	 * @return array|null { path, mime, width, height }
	 */
	private static function rendition( $attachment_id ) {
		$full = get_attached_file( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! $full || ! is_array( $meta ) || empty( $meta['width'] ) ) {
			return null;
		}
		$dir   = trailingslashit( dirname( $full ) );
		$sizes = array(
			array(
				'path'   => $full,
				'mime'   => (string) get_post_mime_type( $attachment_id ),
				'width'  => (int) $meta['width'],
				'height' => (int) $meta['height'],
			),
		);
		foreach ( (array) ( isset( $meta['sizes'] ) ? $meta['sizes'] : array() ) as $size ) {
			if ( empty( $size['file'] ) || empty( $size['width'] ) ) {
				continue;
			}
			$sizes[] = array(
				'path'   => $dir . $size['file'],
				'mime'   => isset( $size['mime-type'] ) ? (string) $size['mime-type'] : '',
				'width'  => (int) $size['width'],
				'height' => (int) $size['height'],
			);
		}
		// Same shape as the original only: theme and WooCommerce sizes crop
		// (a 300×300 shop thumbnail of a wide logo cuts it off).
		$aspect = $sizes[0]['width'] / max( 1, $sizes[0]['height'] );
		$usable = array_filter(
			$sizes,
			function ( $s ) use ( $aspect ) {
				$same_shape = abs( ( $s['width'] / max( 1, $s['height'] ) ) / $aspect - 1 ) < 0.03;
				return $same_shape && in_array( $s['mime'], self::MIMES, true ) && is_readable( $s['path'] ) && filesize( $s['path'] ) <= self::MAX_BYTES;
			}
		);
		if ( ! $usable ) {
			return null;
		}
		usort(
			$usable,
			function ( $a, $b ) {
				return $a['width'] - $b['width'];
			}
		);
		foreach ( $usable as $s ) {
			if ( $s['width'] >= self::PRINT_WIDTH ) {
				return $s;
			}
		}
		return end( $usable );
	}

	/**
	 * How well a logo suits a receipt header (higher is better), or null when
	 * it shouldn't be used. Public for dev/store-sample/logo-survey.php.
	 *
	 * @param array  $file   { path, width, height }.
	 * @param string $source Candidate source.
	 * @return float|null
	 */
	public static function score( array $file, $source ) {
		$w = (int) $file['width'];
		$h = (int) $file['height'];
		if ( $w < 64 || $h < 32 ) {
			return null;
		}
		$aspect = $w / $h;
		if ( $aspect > 5 || $aspect < 0.4 ) {
			return null; // banners and tall images don't fit a receipt header.
		}
		$shape = ( $aspect >= 0.8 && $aspect <= 3 ) ? 1.0 : 0.5;

		$ink = self::ink( $file['path'] );
		if ( $ink && $ink['ink'] < 0.02 ) {
			return null; // prints (nearly) blank: e.g. a white logo on transparent.
		}
		if ( $ink && $ink['midtones'] > 0.5 ) {
			return null; // mostly greys: a photo or gradient, which prints muddy.
		}
		if ( $ink && ( $ink['edge'] > 0.5 || $ink['ink'] > 0.75 ) ) {
			return null; // a dark background: prints as a black block (logos on black squares).
		}
		$clarity = $ink ? 1 - $ink['midtones'] : 0.5;

		$priority = array(
			'site_logo'    => 0.3,
			'theme_logo'   => 0.3,
			'email_header' => 0.2,
			'site_icon'    => 0.0,
		);
		$size = $w >= self::PRINT_WIDTH ? 0.2 : 0.0;
		return $shape + $clarity + ( isset( $priority[ $source ] ) ? $priority[ $source ] : 0 ) + $size;
	}

	/**
	 * How the image would print, sampled on a grid over white paper: the share
	 * of dark pixels (ink) and of mid-tones (dithered grey on thermal paper).
	 * Null without GD or for an unreadable file.
	 *
	 * @param string $path Image file.
	 * @return array|null { ink, midtones, edge (share of the outer ring that is dark) }
	 */
	public static function ink( $path ) {
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			return null;
		}
		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		$img   = false !== $bytes ? @imagecreatefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable images just skip the check.
		if ( ! $img ) {
			return null;
		}
		$w     = imagesx( $img );
		$h     = imagesy( $img );
		$steps = 48;
		$dark  = 0;
		$mid   = 0;
		$n     = 0;
		for ( $yi = 0; $yi < $steps; $yi++ ) {
			for ( $xi = 0; $xi < $steps; $xi++ ) {
				$x = (int) ( ( $xi + 0.5 ) * $w / $steps );
				$y = (int) ( ( $yi + 0.5 ) * $h / $steps );
				$c = imagecolorsforindex( $img, imagecolorat( $img, $x, $y ) );
				// GD alpha: 0 opaque … 127 transparent. Blend onto white paper.
				$opacity = 1 - ( $c['alpha'] / 127 );
				$lum     = 0.299 * $c['red'] + 0.587 * $c['green'] + 0.114 * $c['blue'];
				$lum     = $lum * $opacity + 255 * ( 1 - $opacity );
				if ( $lum < 128 ) {
					$dark++;
				}
				if ( $lum >= 60 && $lum <= 200 ) {
					$mid++;
				}
				$n++;
			}
		}
		// The outer ring: a logo on a dark square has a dark edge all round.
		$edge_dark = 0;
		$edge_n    = 0;
		for ( $i = 0; $i < 64; $i++ ) {
			$t = ( $i + 0.5 ) / 64;
			foreach ( array( array( $t * $w, 1 ), array( $t * $w, $h - 2 ), array( 1, $t * $h ), array( $w - 2, $t * $h ) ) as $pt ) {
				$c       = imagecolorsforindex( $img, imagecolorat( $img, max( 0, min( $w - 1, (int) $pt[0] ) ), max( 0, min( $h - 1, (int) $pt[1] ) ) ) );
				$opacity = 1 - ( $c['alpha'] / 127 );
				$lum     = ( 0.299 * $c['red'] + 0.587 * $c['green'] + 0.114 * $c['blue'] ) * $opacity + 255 * ( 1 - $opacity );
				if ( $lum < 128 ) {
					$edge_dark++;
				}
				$edge_n++;
			}
		}
		imagedestroy( $img );
		return array(
			'ink'      => $dark / $n,
			'midtones' => $mid / $n,
			'edge'     => $edge_dark / $edge_n,
		);
	}
}
