<?php
/**
 * The store's logo for its receipt templates: the best of the logos WordPress
 * and WooCommerce already have, in a size WordPress already generated.
 *
 * Candidates: the theme's site logo (custom_logo / site_logo, or the theme's
 * own setting), WooCommerce's email header image, and the site icon; when none
 * of those works, the logo image the homepage header shows (page-builder
 * headers keep it nowhere else). Each is scored for a receipt header:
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
 *   The check decodes the image, so it only runs when that surely fits in
 *   PHP's memory (can_decode()); otherwise the logo is judged on shape and
 *   size alone, as on a host without GD.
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

	/**
	 * Formats ReceiptKit draws: the designer, browser print and bridges
	 * (WebP from desktop 0.3.110 / Pi 0.2.114).
	 */
	const MIMES = array( 'image/png', 'image/jpeg', 'image/webp' );

	/**
	 * Largest image decoded for the print check, in pixels (a 2000×2000
	 * logo). Real logos are far smaller, and WordPress already decoded the
	 * same file on this server when it made the image's sizes.
	 */
	const MAX_DECODE_PIXELS = 4000000;

	/** Memory GD needs per pixel while decoding, with room for the decoder's own buffer. */
	const DECODE_BYTES_PER_PIXEL = 10;

	/** Largest logo side ReceiptKit accepts (larger is refused on arrival). */
	const MAX_SIDE = 4000;

	/** The homepage fetch for the header fallback: seconds, and bytes read. */
	const HEADER_FETCH_TIMEOUT = 5;
	const HEADER_FETCH_MAX_BYTES = 300000;

	/**
	 * The chosen logo, or null when the store has no usable one.
	 *
	 * @return array|null { mime, data (base64), width, height, source }
	 */
	public static function pick() {
		$candidates = self::candidates();
		$best       = self::best( $candidates );
		if ( ! $best ) {
			$tried = array();
			foreach ( $candidates as list( , $attachment_id ) ) {
				$tried[ $attachment_id ] = true;
			}
			// In page order, the first that works: the header's logo comes
			// before its other images, so a cart icon never wins on score.
			foreach ( self::header_candidates( $tried ) as $candidate ) {
				$best = self::best( array( $candidate ) );
				if ( $best ) {
					break;
				}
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
	 * The best-scoring of these candidates, or null.
	 *
	 * @param array $candidates [ source, attachment id ] pairs.
	 * @return array|null { path, mime, width, height, score, source }
	 */
	private static function best( array $candidates ) {
		$best = null;
		foreach ( $candidates as list( $source, $attachment_id ) ) {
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
		return $best;
	}

	/**
	 * Logo attachments the store has, as [ source, attachment id ] pairs (an
	 * attachment found twice counts once, under its first source).
	 *
	 * Besides WordPress's own (custom_logo, the block theme's site_logo, the
	 * site icon) and WooCommerce's email header image, popular themes keep
	 * their header logo in their own settings (2026-10 survey of connected
	 * stores: 5 of 8 header logos lived outside custom_logo; Flatsome, Enfold
	 * and Divi are read here; page-builder headers are found by
	 * header_candidates()). All read-only; URLs must resolve to a media
	 * library attachment on this site.
	 *
	 * @return array
	 */
	private static function candidates() {
		$out  = array();
		$seen = array();
		$add  = function ( $source, $id ) use ( &$out, &$seen ) {
			if ( ! is_numeric( $id ) ) {
				$id = self::attachment_id( $id );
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
		$divi = get_option( 'et_divi' ); // Divi (an attachment URL).
		if ( is_array( $divi ) && isset( $divi['divi_logo'] ) ) {
			$add( 'theme_logo', $divi['divi_logo'] );
		}
		$add( 'email_header', (string) get_option( 'woocommerce_email_header_image', '' ) );
		// Not the SEO plugins' "business logo" (Yoast, Rank Math): in the survey
		// it was a product-photo collage, and it would have won over "no logo".
		$add( 'site_icon', get_option( 'site_icon' ) );
		return $out;
	}

	/**
	 * The logo the store's homepage header shows, as [ 'header_logo', id ]
	 * pairs: for headers built with a page builder (Elementor and the like),
	 * which keep the logo nowhere WordPress can name. Only asked when no other
	 * candidate works. One request to the store itself, short timeout; any
	 * failure (a host that blocks requests to itself, an error page) means no
	 * candidates.
	 *
	 * @param array $tried Attachment ids already scored (id => true).
	 * @return array
	 */
	private static function header_candidates( array $tried ) {
		$res = wp_remote_get(
			home_url( '/' ),
			array(
				'timeout'             => self::HEADER_FETCH_TIMEOUT,
				'redirection'         => 2,
				'limit_response_size' => self::HEADER_FETCH_MAX_BYTES,
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // a request to this site, as WordPress's own loopback checks.
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return array();
		}
		$out = array();
		foreach ( self::header_logo_refs( (string) wp_remote_retrieve_body( $res ) ) as $ref ) {
			$id = $ref['id'] > 0 ? $ref['id'] : self::attachment_id( $ref['url'] );
			if ( $id > 0 && ! isset( $tried[ $id ] ) && wp_attachment_is_image( $id ) ) {
				$out[]        = array( 'header_logo', $id );
				$tried[ $id ] = true;
			}
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Logo images in a page's header, most likely first: <img> tags inside
	 * <header> elements (else the top of the body) whose own class, id or alt
	 * says "logo", then ones just inside an element whose class or id does
	 * (Divi's logo_container, Elementor's site-logo widget). SVGs and inline
	 * data: images are skipped (lazy loaders keep the real file in data-src).
	 * Plain string work, no WordPress: dev/store-sample/logo-survey.php runs
	 * it on live stores.
	 *
	 * @param string $html Page HTML.
	 * @return array [ { url, id (attachment id from a wp-image-N class, or 0) } ]
	 */
	public static function header_logo_refs( $html ) {
		$html  = (string) $html;
		$scope = '';
		if ( preg_match_all( '/<header\b.*?<\/header>/is', $html, $m ) ) {
			$scope = implode( "\n", $m[0] );
		}
		if ( '' === $scope || false === stripos( $scope, '<img' ) ) {
			$body  = stripos( $html, '<body' );
			$scope = substr( $html, false === $body ? 0 : $body, 100000 );
		}
		if ( ! preg_match_all( '/<img\b[^>]*>/i', $scope, $imgs, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$own     = array();
		$context = array();
		$seen    = array(); // Themes repeat the logo in their mobile header.
		foreach ( $imgs[0] as list( $tag, $offset ) ) {
			$url = '';
			foreach ( array( 'data-lazy-src', 'data-src', 'data-orig-src', 'src' ) as $attr ) {
				$value = self::attr( $tag, $attr );
				if ( '' !== $value && 0 !== stripos( $value, 'data:' ) ) {
					$url = $value;
					break;
				}
			}
			if ( '' === $url || preg_match( '/\.svgz?(\?|#|$)/i', $url ) || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$ref = array(
				'url' => html_entity_decode( $url, ENT_QUOTES ),
				'id'  => preg_match( '/\bwp-image-(\d+)\b/', self::attr( $tag, 'class' ), $id ) ? (int) $id[1] : 0,
			);
			if ( preg_match( '/logo/i', self::attr( $tag, 'class' ) . ' ' . self::attr( $tag, 'id' ) . ' ' . self::attr( $tag, 'alt' ) ) ) {
				$own[] = $ref;
			} else {
				$before = substr( $scope, max( 0, $offset - 400 ), min( 400, $offset ) );
				if ( preg_match( '/\b(?:class|id)\s*=\s*["\'][^"\']*logo/i', $before ) ) {
					$context[] = $ref;
				}
			}
		}
		return array_slice( array_merge( $own, $context ), 0, 5 );
	}

	/**
	 * One attribute's value from an HTML tag, or ''.
	 *
	 * @param string $tag  The tag.
	 * @param string $name Attribute name.
	 * @return string
	 */
	private static function attr( $tag, $name ) {
		return preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ? $m[2] : '';
	}

	/**
	 * The media library attachment a URL on this site names, or 0. Also finds
	 * the attachment from one of its generated sizes (logo-300x100.webp) and
	 * from a site-relative URL.
	 *
	 * @param mixed $url URL.
	 * @return int
	 */
	private static function attachment_id( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return 0;
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = ( is_ssl() ? 'https:' : 'http:' ) . $url;
		} elseif ( 0 === strpos( $url, '/' ) ) {
			// Site-relative: the path already includes any subdirectory install.
			$home = wp_parse_url( home_url() );
			if ( empty( $home['host'] ) ) {
				return 0;
			}
			$url = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $url;
		}
		$url = preg_replace( '/[?#].*$/', '', $url );
		$id  = attachment_url_to_postid( $url );
		if ( ! $id ) {
			$full = preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $url );
			if ( $full !== $url ) {
				$id = attachment_url_to_postid( $full );
			}
		}
		return (int) $id;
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
		if ( $w < 64 || $h < 32 || $w > self::MAX_SIDE || $h > self::MAX_SIDE ) {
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
			'header_logo'  => 0.25,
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
		if ( ! function_exists( 'imagecreatefromstring' ) || ! self::can_decode( $path ) ) {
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

	/**
	 * Whether decoding this image surely fits in memory. PHP can't catch an
	 * out-of-memory error (the request just ends), so a decode that might not
	 * fit is never started: the size comes from the file header (read without
	 * decoding), then a hard pixel cap, then the memory this request has left,
	 * with double the estimate to spare. A small file can still be a huge
	 * image (a 500 KB PNG of one colour can be 10,000 px square).
	 *
	 * @param string $path Image file.
	 * @return bool
	 */
	public static function can_decode( $path ) {
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable images just skip the check.
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return false;
		}
		if ( defined( 'IMAGETYPE_WEBP' ) && IMAGETYPE_WEBP === $info[2] && ! function_exists( 'imagecreatefromwebp' ) ) {
			return false; // GD built without WebP.
		}
		$pixels = (int) $info[0] * (int) $info[1];
		if ( $pixels > self::MAX_DECODE_PIXELS ) {
			return false;
		}
		$limit = self::memory_limit();
		if ( $limit > 0 ) {
			$need = $pixels * self::DECODE_BYTES_PER_PIXEL + 2 * (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked by getimagesize above.
			// Real usage (what the limit counts), not the smaller in-use figure.
			if ( $limit - memory_get_usage( true ) < 2 * $need ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * PHP's memory limit in bytes, or 0 for none.
	 *
	 * @return int
	 */
	private static function memory_limit() {
		$value = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $value || '-1' === $value ) {
			return 0;
		}
		$bytes = (int) $value;
		switch ( strtolower( substr( $value, -1 ) ) ) {
			case 'g':
				$bytes *= 1024;
				// Fall through.
			case 'm':
				$bytes *= 1024;
				// Fall through.
			case 'k':
				$bytes *= 1024;
		}
		return $bytes;
	}
}
