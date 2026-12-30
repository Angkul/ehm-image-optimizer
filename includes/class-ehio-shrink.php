<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Shrink originals": replaces a freshly uploaded camera-size file with a web-size one.
 *
 * Off by default, and only for images uploaded while it is on (they carry the FLAG meta),
 * because the untouched upload cannot be brought back.
 *
 *   upload  photo.jpg (4 MB, 6000 px)
 *           WordPress makes photo-scaled.jpg itself; big_image_size_threshold makes it our limit.
 *   worker  downloads photo.jpg, sends back a lighter photo-scaled.jpg made from it
 *   finish  photo.jpg is deleted once the replacement has been verified
 *
 * When WordPress made no -scaled file (image within the limit, or the host could not
 * resize it), the uploaded file itself is replaced under the same name.
 */
class EHIO_Shrink {

	const FLAG   = '_ehio_shrink'; // Limit in px while the image waits to be shrunk.
	const RESULT = '_ehio_shrunk'; // "bytes before:bytes after".
	const LIMITS = array( 1600, 2000, 2560 );

	const QUALITY    = 82;
	const MIN_WORKER = '1.0.4';
	/** Within the limit already: only worth re-encoding above this size, and for at least this gain. */
	const HEAVY_BYTES = 512000;
	const HEAVY_RATIO = 0.8;

	public static function init() {
		add_action( 'add_attachment', array( __CLASS__, 'flag' ) );
		add_filter( 'big_image_size_threshold', array( __CLASS__, 'threshold' ), 99, 4 );
		add_filter( 'intermediate_image_sizes_advanced', array( __CLASS__, 'sizes' ), 99, 3 );
	}

	/** Marks a new upload while the option is on. */
	public static function flag( $attachment_id ) {
		$s = EHIO_Settings::get();
		if ( empty( $s['shrink'] ) || ! EHIO_Settings::has_token() ) {
			return;
		}
		if ( in_array( get_post_mime_type( $attachment_id ), EHIO_Paths::SOURCE_MIMES, true ) ) {
			update_post_meta( $attachment_id, self::FLAG, (int) $s['shrink_max'] );
		}
	}

	private static function limit( $attachment_id ) {
		return $attachment_id ? (int) get_post_meta( $attachment_id, self::FLAG, true ) : 0;
	}

	/** WordPress makes a -scaled file for large uploads anyway (2560 px): let it use our limit. */
	public static function threshold( $threshold, $imagesize = array(), $file = '', $attachment_id = 0 ) {
		$limit = self::limit( $attachment_id );
		if ( ! $limit ) {
			return $threshold;
		}
		return $threshold ? min( (int) $threshold, $limit ) : $limit;
	}

	/** No thumbnails larger than the main file is going to be. */
	public static function sizes( $sizes, $meta = array(), $attachment_id = 0 ) {
		$limit = self::limit( $attachment_id );
		$w     = (int) ( $meta['width'] ?? 0 );
		$h     = (int) ( $meta['height'] ?? 0 );
		if ( ! $limit || ! $w || ! $h ) {
			return $sizes;
		}
		foreach ( $sizes as $name => $size ) {
			$box_w = (int) ( $size['width'] ?? 0 );
			$box_h = (int) ( $size['height'] ?? 0 );
			if ( ! empty( $size['crop'] ) ) {
				$longest = max( $box_w, $box_h );
			} else {
				// Sizes are boxes, often open-ended (800 x 9999): what counts is the resulting image.
				$scale   = min( $box_w ? $box_w / $w : INF, $box_h ? $box_h / $h : INF );
				$longest = is_infinite( $scale ) ? 0 : (int) round( max( $w, $h ) * $scale );
			}
			if ( $longest > $limit ) {
				unset( $sizes[ $name ] );
			}
		}
		return $sizes;
	}

	/**
	 * Main file and the file to shrink it from, or null when this image is not to be shrunk.
	 *
	 * @return array{main:string,raw:string,limit:int}|null uploads-relative paths; raw === main without a -scaled file
	 */
	public static function plan( $attachment_id ) {
		$limit = self::limit( $attachment_id );
		if ( ! $limit || EHIO_Queue::is_excluded( $attachment_id ) ) {
			return null;
		}
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( empty( $meta['file'] ) || ! is_string( $meta['file'] ) || strpos( $meta['file'], '..' ) !== false ) {
			return null;
		}
		// Cropped or rotated by hand since: the upload no longer shows the same picture.
		if ( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) ) {
			return null;
		}
		$main = $meta['file'];
		$raw  = $main;
		if ( ! empty( $meta['original_image'] ) ) {
			$name = wp_basename( $meta['original_image'] );
			$ext  = pathinfo( $name, PATHINFO_EXTENSION );
			$stem = pathinfo( $name, PATHINFO_FILENAME );
			// Only the pair WordPress itself makes. Anything else (HEIC uploads...) is left alone.
			if ( ! in_array( wp_basename( $main ), array( $stem . '-scaled.' . $ext, $stem . '-rotated.' . $ext ), true ) ) {
				return null;
			}
			$raw = ( dirname( $main ) === '.' ? '' : dirname( $main ) . '/' ) . $name;
		}
		$base = EHIO_Paths::basedir() . '/';
		if ( ! EHIO_Paths::is_source_extension( $main ) || ! is_file( $base . $main ) || ! is_file( $base . $raw ) ) {
			return null;
		}
		if ( $raw === $main ) {
			$size = wp_getimagesize( $base . $main );
			if ( ! $size || ( max( $size[0], $size[1] ) <= $limit && filesize( $base . $main ) < self::HEAVY_BYTES ) ) {
				return null;
			}
		}
		return array(
			'main'  => $main,
			'raw'   => $raw,
			'limit' => $limit,
		);
	}

	/** What the worker needs to know, or null. */
	public static function job( $attachment_id, array $files ) {
		$plan = self::plan( $attachment_id );
		if ( ! $plan || ! isset( $files[ $plan['main'] ], $files[ $plan['raw'] ] ) ) {
			return null;
		}
		return array(
			'rel'     => $plan['main'],
			'raw'     => $plan['raw'],
			'url'     => $files[ $plan['raw'] ]['url'],
			'bytes'   => $files[ $plan['main'] ]['bytes'],
			'max'     => $plan['limit'],
			'quality' => self::QUALITY,
			// A file already within the limit is only replaced for a clear gain.
			'ratio'   => $plan['raw'] === $plan['main'] ? self::HEAVY_RATIO : 1,
		);
	}

	/** Puts the worker's file in place of the main file. Returns its size or WP_Error. */
	public static function store( $attachment_id, $rel, $tmp_name ) {
		$plan = self::plan( $attachment_id );
		if ( ! $plan || $plan['main'] !== $rel || get_post_meta( $attachment_id, EHIO_Queue::STATUS, true ) !== 'processing' ) {
			return new WP_Error( 'ehio_shrink_not_wanted', 'This image is not to be shrunk.', array( 'status' => 409 ) );
		}
		$dest = EHIO_Paths::basedir() . '/' . $rel;
		$size = (int) filesize( $tmp_name );
		if ( $size <= 0 || $size >= (int) filesize( $dest ) ) {
			return new WP_Error( 'ehio_not_smaller', 'The file is not smaller than the current one.', array( 'status' => 422 ) );
		}
		$new = wp_getimagesize( $tmp_name );
		$old = wp_getimagesize( $dest );
		if ( ! $new || ! $old || $new[2] !== $old[2] || max( $new[0], $new[1] ) > $plan['limit']
			|| max( $new[0], $new[1] ) < min( $plan['limit'], max( $old[0], $old[1] ) ) - 1 || ! self::same_shape( $new, $old, $dest ) ) {
			return new WP_Error( 'ehio_shrink_mismatch', 'The file does not match the image it should replace.', array( 'status' => 415 ) );
		}
		if ( ! get_post_meta( $attachment_id, self::RESULT, true ) ) {
			update_post_meta( $attachment_id, self::RESULT, self::footprint( $plan ) . ':0' );
		}
		$part  = $dest . '.ehio-part';
		$perms = fileperms( $dest ) & 0777;
		if ( ! move_uploaded_file( $tmp_name, $part ) || (int) filesize( $part ) !== $size || ! rename( $part, $dest ) ) {
			@unlink( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'ehio_write', 'Could not replace the original file.', array( 'status' => 500 ) );
		}
		@chmod( $dest, $perms ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		clearstatcache( true, $dest );
		return $size;
	}

	/** Same proportions (within rounding). The old file may still carry an EXIF rotation the new one has applied. */
	private static function same_shape( array $new, array $old, $old_path ) {
		$ratio = $new[0] / $new[1];
		$close = static function ( $w, $h ) use ( $ratio, $new ) {
			return abs( $ratio - $w / $h ) <= $ratio * ( 1.5 / min( $new[0], $new[1] ) + 0.002 );
		};
		if ( $close( $old[0], $old[1] ) ) {
			return true;
		}
		$exif = $old[2] === IMAGETYPE_JPEG && function_exists( 'exif_read_data' ) ? @exif_read_data( $old_path ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return (int) ( $exif['Orientation'] ?? 1 ) >= 5 && $close( $old[1], $old[0] );
	}

	/** Disk space of the upload and its main file. */
	private static function footprint( array $plan ) {
		$base = EHIO_Paths::basedir() . '/';
		return (int) filesize( $base . $plan['raw'] ) + ( $plan['raw'] === $plan['main'] ? 0 : (int) filesize( $base . $plan['main'] ) );
	}

	/**
	 * The job is done. With $confirmed (the worker read the upload and either sent a lighter
	 * main file or found the current one fine) the untouched upload is deleted; in every
	 * other case it stays.
	 */
	public static function finalize( $attachment_id, $confirmed ) {
		if ( ! self::limit( $attachment_id ) || get_post_meta( $attachment_id, EHIO_Queue::STATUS, true ) !== 'processing' ) {
			return;
		}
		$plan   = self::plan( $attachment_id );
		$before = (int) get_post_meta( $attachment_id, self::RESULT, true ); // Set once a file was replaced.
		$meta   = wp_get_attachment_metadata( $attachment_id );
		$base   = EHIO_Paths::basedir() . '/';
		$main   = is_array( $meta ) && ! empty( $meta['file'] ) ? $base . $meta['file'] : '';
		clearstatcache();
		$size = $main !== '' && is_file( $main ) ? wp_getimagesize( $main ) : false;
		$drop = $confirmed && $plan && $plan['raw'] !== $plan['main'] && $size && max( $size[0], $size[1] ) <= $plan['limit'];

		delete_post_meta( $attachment_id, self::FLAG );
		if ( ! $size || ( ! $before && ! $drop ) ) {
			return; // Nothing was changed.
		}
		$before = $before ? $before : self::footprint( $plan );
		if ( $drop ) {
			unset( $meta['original_image'] );
		}
		$meta = self::with_size( $meta, $size, $main );
		wp_update_attachment_metadata( $attachment_id, $meta );
		$in_use = false;
		foreach ( self::siblings( $attachment_id, $meta['file'] ) as $id ) {
			$other = wp_get_attachment_metadata( $id );
			if ( is_array( $other ) ) {
				$in_use = $in_use || ! empty( $other['original_image'] );
				wp_update_attachment_metadata( $id, self::with_size( $other, $size, $main ) );
				if ( get_post_meta( $id, EHIO_Queue::SIG, true ) !== '' ) {
					update_post_meta( $id, EHIO_Queue::SIG, EHIO_Queue::signature( $id ) ); // Same files, same copies: do not queue it again.
				}
			}
		}
		if ( $drop && ! $in_use ) {
			foreach ( EHIO_Settings::FORMATS as $format ) {
				$copy = EHIO_Paths::output_path( $plan['raw'], $format );
				if ( is_file( $copy ) ) {
					wp_delete_file( $copy );
				}
			}
			wp_delete_file( $base . $plan['raw'] );
		}
		if ( ! $plan || $plan['raw'] === $plan['main'] || ( $drop && ! $in_use ) ) {
			update_post_meta( $attachment_id, self::RESULT, $before . ':' . $meta['filesize'] );
		}
		// The files changed because of us: not a reason to queue the image again.
		update_post_meta( $attachment_id, EHIO_Queue::SIG, EHIO_Queue::signature( $attachment_id ) );
	}

	private static function with_size( array $meta, array $size, $path ) {
		$meta['width']    = $size[0];
		$meta['height']   = $size[1];
		$meta['filesize'] = (int) filesize( $path );
		if ( ! empty( $meta['image_meta']['orientation'] ) ) {
			$meta['image_meta']['orientation'] = 1; // Already applied to the pixels.
		}
		return $meta;
	}

	/** Other attachments on the same file (translation plugins duplicate them per language). */
	private static function siblings( $attachment_id, $main ) {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d", $main, $attachment_id )
			)
		);
	}

	/** @return array{0:int,1:int}|null bytes before and after */
	public static function result( $attachment_id ) {
		$parts = array_map( 'intval', explode( ':', (string) get_post_meta( $attachment_id, self::RESULT, true ) ) );
		return count( $parts ) === 2 && $parts[1] > 0 && $parts[0] > $parts[1] ? $parts : null;
	}
}
