<?php
/**
 * Public conversion request handling.
 *
 * @package APS_Eseq_Midi_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles one stateless conversion per request.
 */
final class APS_EMC_Request_Handler {

	const ACTION = 'aps_emc_convert';

	/** @var APS_EMC_Request_Handler|null */
	private static $instance = null;

	/** @var int Seconds before the next request can be admitted. */
	private $retry_after = 0;

	/**
	 * Get the singleton instance.
	 *
	 * @return APS_EMC_Request_Handler
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register request hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Return the effective per-file upload ceiling.
	 *
	 * @return int
	 */
	public function max_file_size() {
		$plugin_limit = (int) apply_filters( 'aps_emc_max_file_size', 12 * MB_IN_BYTES );
		$wp_limit     = (int) wp_max_upload_size();
		$engine_limit = APS_EMC_Converter::max_input_bytes();

		return max( 1, min( $plugin_limit, $wp_limit, $engine_limit ) );
	}

	/**
	 * Process an upload and stream the converted result.
	 *
	 * @return void
	 */
	public function handle() {
		$this->retry_after = 0;
		$reference      = strtolower( wp_generate_password( 8, false, false ) );
		$admission_lock = null;

		try {
			$this->assert_request_is_allowed();
			$this->enforce_rate_limit();

			$direction = isset( $_POST['direction'] ) ? sanitize_key( wp_unslash( $_POST['direction'] ) ) : '';
			$container = isset( $_POST['container'] ) ? sanitize_key( wp_unslash( $_POST['container'] ) ) : 'fil';

			if ( ! in_array( $direction, array( 'eseq-to-midi', 'midi-to-eseq' ), true ) ) {
				throw new APS_EMC_Conversion_Exception( __( 'Choose a valid conversion direction.', 'eseq-midi-converter' ) );
			}
			$cc7 = $this->requested_cc7_policy( $direction );
			$metadata = $this->requested_policy( 'metadata_policy', array( 'archival', 'clean' ), 'archival' );
			$timing = $this->requested_policy( 'timing_policy', array( 'auto', 'preserve', 'mid2eseq' ), 'auto' );
			$pedal = $this->requested_policy( 'pedal_policy', array( 'auto', 'preserve', 'yamaha' ), 'auto' );

			if ( ! in_array( $container, array( 'fil', 'mda' ), true ) ) {
				throw new APS_EMC_Conversion_Exception( __( 'Choose a valid E-SEQ output format.', 'eseq-midi-converter' ) );
			}

			$upload = $this->validated_upload( $direction );
			$admission_lock = $this->acquire_admission_slot();
			$bytes  = file_get_contents( $upload['tmp_name'] );
			if ( false === $bytes || strlen( $bytes ) !== (int) $upload['size'] ) {
				throw new APS_EMC_Conversion_Exception( __( 'The uploaded file could not be read completely.', 'eseq-midi-converter' ) );
			}

			if ( 'eseq-to-midi' === $direction ) {
				$output      = APS_EMC_Converter::eseq_to_midi( $bytes, $upload['name'], $cc7, $metadata );
				$output_name = $this->output_filename( $upload['name'], 'mid' );
				$mime        = 'audio/midi';
			} else {
				$output_name = $this->output_filename( $upload['name'], $container );
				$output      = APS_EMC_Converter::midi_to_eseq( $bytes, $output_name, $container, $cc7, $timing, $pedal );
				$mime        = 'application/octet-stream';
			}

			$this->release_db_lock( $admission_lock );
			$admission_lock = null;
			$this->stream_binary( $output, $output_name, $mime );
		} catch ( APS_EMC_Conversion_Exception $error ) {
			$this->release_db_lock( $admission_lock );
			$status = (int) $error->getCode();
			if ( $status < 400 || $status > 599 ) {
				$status = 422;
			}
			$this->send_error( $error->getMessage(), $status, $reference );
		} catch ( Throwable $error ) {
			$this->release_db_lock( $admission_lock );
			error_log( sprintf( 'APS E-SEQ MIDI Converter [%s]: %s', $reference, $error->getMessage() ) );
			$this->send_error(
				sprintf(
					/* translators: %s: short support reference. */
					__( 'The file could not be converted. Please try again or contact support with reference %s.', 'eseq-midi-converter' ),
					$reference
				),
				500,
				$reference
			);
		}
	}

	/**
	 * Validate the method and require a same-origin browser request.
	 *
	 * @return void
	 * @throws APS_EMC_Conversion_Exception When the request is invalid.
	 */
	private function assert_request_is_allowed() {
		if ( 'POST' !== strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			throw new APS_EMC_Conversion_Exception( __( 'This endpoint only accepts file uploads.', 'eseq-midi-converter' ), 405 );
		}

		$source_url = '';
		if ( ! empty( $_SERVER['HTTP_ORIGIN'] ) ) {
			$source_url = wp_unslash( $_SERVER['HTTP_ORIGIN'] );
		} elseif ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$source_url = wp_unslash( $_SERVER['HTTP_REFERER'] );
		}

		$source_origin = $this->normalized_origin( $source_url );
		$site_origin   = $this->normalized_origin( home_url( '/' ) );
		if ( ! $source_origin || ! $site_origin || ! hash_equals( $site_origin, $source_origin ) ) {
			throw new APS_EMC_Conversion_Exception( __( 'Cross-site conversion requests are not allowed.', 'eseq-midi-converter' ), 403 );
		}
	}

	/** Validate an optional conversion policy without accepting array input. */
	private function requested_policy( $name, $allowed, $default ) {
		if ( ! isset( $_POST[ $name ] ) ) {
			return $default;
		}
		$value = wp_unslash( $_POST[ $name ] );
		if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
			throw new APS_EMC_Conversion_Exception( __( 'Choose a valid conversion policy.', 'eseq-midi-converter' ) );
		}
		return $value;
	}

	/** Resolve MIDI playback repair; MIDI-to-E-SEQ always preserves CC7. */
	private function requested_cc7_policy( $direction ) {
		if ( 'eseq-to-midi' !== $direction ) {
			return 'preserve';
		}

		if ( ! isset( $_POST['playback_fix'] ) ) {
			return 'remove_startup_mutes';
		}

		$value = sanitize_text_field( wp_unslash( $_POST['playback_fix'] ) );
		if ( '1' === $value ) {
			return 'remove_startup_mutes';
		}
		if ( '0' === $value ) {
			return 'preserve';
		}

		throw new APS_EMC_Conversion_Exception( __( 'Choose a valid MIDI playback repair option.', 'eseq-midi-converter' ) );
	}

	/**
	 * Normalize a URL to its scheme, host, and effective port.
	 *
	 * @param string $url URL to inspect.
	 * @return string|false
	 */
	private function normalized_origin( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	/**
	 * Apply a best-effort per-address request limit.
	 *
	 * @return void
	 * @throws APS_EMC_Conversion_Exception When the limit is reached.
	 */
	private function enforce_rate_limit() {
		$limit = (int) apply_filters( 'aps_emc_rate_limit', 75 );
		if ( $limit < 1 ) {
			return;
		}

		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$hash    = substr( hash_hmac( 'sha256', $address, wp_salt( 'auth' ) ), 0, 32 );
		$key     = 'aps_emc_rate_' . $hash;
		$lock    = $this->acquire_db_lock( 'aps_emc_rate_' . $hash, 1 );
		if ( false === $lock ) {
			$this->retry_after = 2;
			throw new APS_EMC_Conversion_Exception( __( 'Another conversion request is starting from this connection. Please retry in a moment.', 'eseq-midi-converter' ), 429 );
		}

		try {
			$now        = time();
			$cutoff     = $now - ( 10 * MINUTE_IN_SECONDS );
			$stored     = get_transient( $key );
			$timestamps = array();

			if ( is_array( $stored ) ) {
				foreach ( $stored as $timestamp ) {
					$timestamp = (int) $timestamp;
					if ( $timestamp > $cutoff && $timestamp <= $now ) {
						$timestamps[] = $timestamp;
					}
				}
			} elseif ( is_numeric( $stored ) && (int) $stored > 0 ) {
				/* Preserve a pre-1.0 counter if this code replaces a prerelease build. */
				$timestamps = array_fill( 0, min( $limit, (int) $stored ), $now );
			}

			if ( count( $timestamps ) >= $limit ) {
				// The filter may have lowered the limit since these requests were admitted.
				sort( $timestamps, SORT_NUMERIC );
				$this->retry_after = $timestamps[ count( $timestamps ) - $limit ] - $cutoff;
				throw new APS_EMC_Conversion_Exception( __( 'Too many files have been submitted from this connection. Please wait a few minutes and try again.', 'eseq-midi-converter' ), 429 );
			}

			$timestamps[] = $now;
			set_transient( $key, $timestamps, 10 * MINUTE_IN_SECONDS );
		} finally {
			$this->release_db_lock( $lock );
		}
	}

	/**
	 * Reserve one database-backed global conversion slot.
	 *
	 * MySQL/MariaDB named locks are automatically released if a PHP worker
	 * terminates, including after an aborted client connection. When the
	 * database does not support named locks, the bounded converter still works
	 * and edge/server rate limiting remains the recommended outer control.
	 *
	 * @return string|null Acquired lock name, or null when locks are unavailable.
	 * @throws APS_EMC_Conversion_Exception When all supported slots are busy.
	 */
	private function acquire_admission_slot() {
		$slots = max( 0, min( 32, (int) apply_filters( 'aps_emc_server_concurrency', 4 ) ) );
		if ( 0 === $slots ) {
			return null;
		}

		$scope     = substr( hash( 'sha256', home_url( '/' ) ), 0, 16 );
		$supported = false;
		for ( $index = 0; $index < $slots; ++$index ) {
			$lock = $this->acquire_db_lock( 'aps_emc_' . $scope . '_slot_' . $index, 0 );
			if ( is_string( $lock ) ) {
				return $lock;
			}
			if ( false === $lock ) {
				$supported = true;
				continue;
			}

			/* A null result means this database does not expose GET_LOCK(). */
			return null;
		}

		if ( $supported ) {
			$this->retry_after = 3;
			throw new APS_EMC_Conversion_Exception( __( 'The converter is busy right now. Please retry this file in a moment.', 'eseq-midi-converter' ), 503 );
		}

		return null;
	}

	/**
	 * Attempt to acquire a named database lock.
	 *
	 * @param string $name    Lock name (64 characters or fewer).
	 * @param int    $timeout Maximum wait in seconds.
	 * @return string|false|null Lock name on success, false when busy, null when unsupported.
	 */
	private function acquire_db_lock( $name, $timeout ) {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		$name   = substr( preg_replace( '/[^a-zA-Z0-9_-]/', '_', (string) $name ), 0, 64 );
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, (int) $timeout ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( null === $result ) {
			return null;
		}

		return '1' === (string) $result ? $name : false;
	}

	/**
	 * Release a previously acquired named database lock.
	 *
	 * @param string|null $name Lock name.
	 * @return void
	 */
	private function release_db_lock( $name ) {
		global $wpdb;

		if ( ! is_string( $name ) || '' === $name || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	/**
	 * Validate the single uploaded file.
	 *
	 * @param string $direction Conversion direction.
	 * @return array<string,mixed>
	 * @throws APS_EMC_Conversion_Exception When the upload is invalid.
	 */
	private function validated_upload( $direction ) {
		if ( empty( $_FILES['source'] ) || ! is_array( $_FILES['source'] ) ) {
			throw new APS_EMC_Conversion_Exception( __( 'No file was received.', 'eseq-midi-converter' ) );
		}

		$file  = $_FILES['source']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated field by field below.
		$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $error ) {
			throw new APS_EMC_Conversion_Exception( $this->upload_error_message( $error ) );
		}

		$tmp_name = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		$size     = isset( $file['size'] ) ? (int) $file['size'] : 0;
		$name     = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';

		if ( ! $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			throw new APS_EMC_Conversion_Exception( __( 'The upload could not be verified.', 'eseq-midi-converter' ) );
		}
		if ( $size < 1 ) {
			throw new APS_EMC_Conversion_Exception( __( 'The selected file is empty.', 'eseq-midi-converter' ) );
		}
		if ( $size > $this->max_file_size() ) {
			throw new APS_EMC_Conversion_Exception(
				sprintf(
					/* translators: %s: maximum file size. */
					__( 'This file exceeds the %s upload limit.', 'eseq-midi-converter' ),
					size_format( $this->max_file_size() )
				)
			);
		}

		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$allowed   = 'eseq-to-midi' === $direction
			? array( 'fil', 'mda', 'esq', 'eseq' )
			: array( 'mid', 'midi' );
		if ( ! in_array( $extension, $allowed, true ) ) {
			throw new APS_EMC_Conversion_Exception(
				'eseq-to-midi' === $direction
					? __( 'Select a Yamaha E-SEQ file with a .FIL, .MDA, .ESQ, or .ESEQ extension.', 'eseq-midi-converter' )
					: __( 'Select a Standard MIDI file with a .MID or .MIDI extension.', 'eseq-midi-converter' )
			);
		}

		$prefix = file_get_contents( $tmp_name, false, null, 0, 32 );
		if ( false === $prefix ) {
			throw new APS_EMC_Conversion_Exception( __( 'The uploaded file could not be inspected.', 'eseq-midi-converter' ) );
		}
		if ( 'eseq-to-midi' === $direction && ( strlen( $prefix ) < 15 || 'COM-ESEQ' !== substr( $prefix, 7, 8 ) ) ) {
			throw new APS_EMC_Conversion_Exception( __( 'The file does not contain a Yamaha COM-ESEQ signature. Directory index files such as PIANODIR.FIL are not songs and cannot be converted.', 'eseq-midi-converter' ) );
		}
		if ( 'midi-to-eseq' === $direction && 'MThd' !== substr( $prefix, 0, 4 ) ) {
			throw new APS_EMC_Conversion_Exception( __( 'The file does not contain a Standard MIDI MThd header.', 'eseq-midi-converter' ) );
		}

		return array(
			'tmp_name' => $tmp_name,
			'size'     => $size,
			'name'     => $name ? $name : ( 'eseq-to-midi' === $direction ? 'song.FIL' : 'song.mid' ),
		);
	}

	/**
	 * Build a safe output filename.
	 *
	 * @param string $source_name Original upload name.
	 * @param string $extension   Output extension without a dot.
	 * @return string
	 */
	private function output_filename( $source_name, $extension ) {
		$stem = sanitize_file_name( pathinfo( $source_name, PATHINFO_FILENAME ) );
		if ( '' === $stem ) {
			$stem = 'converted-song';
		}

		return $stem . '.' . ( 'mid' === $extension ? 'mid' : strtoupper( $extension ) );
	}

	/**
	 * Stream a successful conversion without WordPress/theme output.
	 *
	 * @param string $bytes    Converted bytes.
	 * @param string $filename Download filename.
	 * @param string $mime     Response MIME type.
	 * @return void
	 */
	private function stream_binary( $bytes, $filename, $mime ) {
		$attempts = 0;
		while ( ob_get_level() > 0 && $attempts < 100 ) {
			++$attempts;
			$status = ob_get_status();
			if ( isset( $status['flags'] ) && defined( 'PHP_OUTPUT_HANDLER_REMOVABLE' ) && 0 === ( $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				throw new RuntimeException( 'A non-removable output buffer prevents a safe binary response.' );
			}
			if ( ! ob_end_clean() ) {
				throw new RuntimeException( 'An output buffer could not be closed safely.' );
			}
		}
		if ( ob_get_level() > 0 ) {
			throw new RuntimeException( 'Too many nested output buffers prevent a safe binary response.' );
		}

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		$ascii_filename = str_replace( array( '"', "\r", "\n" ), '', $filename );
		header( 'Content-Disposition: attachment; filename="' . $ascii_filename . '"; filename*=UTF-8\'\'' . rawurlencode( $filename ) );
		header( 'X-APS-EMC-Success: 1' );
		header( 'X-APS-EMC-Filename: ' . rawurlencode( $filename ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally streaming binary data.
		exit;
	}

	/**
	 * Send a structured error response.
	 *
	 * @param string $message   User-facing error.
	 * @param int    $status    HTTP status.
	 * @param string $reference Support reference.
	 * @return void
	 */
	private function send_error( $message, $status, $reference ) {
		if ( $this->retry_after > 0 && in_array( $status, array( 429, 503 ), true ) ) {
			header( 'Retry-After: ' . $this->retry_after );
		}
		wp_send_json_error(
			array(
				'message'   => wp_strip_all_tags( $message ),
				'reference' => $reference,
			),
			$status
		);
	}

	/**
	 * Translate PHP upload errors.
	 *
	 * @param int $error Upload error constant.
	 * @return string
	 */
	private function upload_error_message( $error ) {
		switch ( $error ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return __( 'The file is larger than this website allows.', 'eseq-midi-converter' );
			case UPLOAD_ERR_PARTIAL:
				return __( 'The upload was interrupted before the file finished transferring.', 'eseq-midi-converter' );
			case UPLOAD_ERR_NO_FILE:
				return __( 'No file was selected.', 'eseq-midi-converter' );
			default:
				return __( 'The server could not accept this upload.', 'eseq-midi-converter' );
		}
	}

}
