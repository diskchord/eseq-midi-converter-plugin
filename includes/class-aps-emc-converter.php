<?php
/**
 * Bounded Yamaha E-SEQ <-> Standard MIDI conversion engine.
 *
 * Derived from APS MIDI Prep Tool.
 * Copyright 2026 Alex's Piano Service LLC.
 * Ported and modified for WordPress/PHP.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * This file intentionally has no WordPress runtime dependencies so that the
 * binary conversion logic can be tested in isolation.
 *
 * @package APS_ESEQ_MIDI_Converter
 */

if ( ! class_exists( 'APS_EMC_Conversion_Exception', false ) ) {
	require_once __DIR__ . '/class-aps-emc-conversion-exception.php';
}

if ( ! class_exists( 'APS_EMC_Converter', false ) ) {
	final class APS_EMC_Converter {
		private const ESEQ_SIGNATURE            = 'COM-ESEQ';
		private const Q11_SIGNATURE             = 'Q11V1.00';
		private const ESEQ_HEADER_SIZE          = 0x77;
		private const Q11_STREAM_START          = 0x200;
		private const MDA_HEADER_SIZE           = 0x57;
		private const ESEQ_DIVISION             = 384;
		private const DEFAULT_MPQN              = 500000;
		private const ESEQ_DEFAULT_BPM          = 117;
		private const ESEQ_DELAY_MAX            = 0x3FFF;
		private const ESEQ_PADDING_BYTE         = "\xF6";
		private const CONVERSION_TEXT           = 'Converted from E-SEQ by APS MIDI Prep Tool';
		private const MDA_PREFIX                = "\xFE\x00\x00\xFF\xFF\x00\x00";
		private const MDA_CONSTANTS             = "\x80\x00\x21\x00\x30\x00\x00\x00";

		/* Conservative per-file limits for an untrusted web upload. */
		private const MAX_INPUT_BYTES           = 33554432; // 32 MiB.
		private const MAX_OUTPUT_BYTES          = 67108864; // 64 MiB.
		private const MAX_EVENTS                = 100000;
		private const MAX_OPERATIONS            = 250000;
		private const MAX_TICK                  = 100000000;
		private const MAX_SYSEX_BYTES           = 2097152;
		private const MAX_MARKERS               = 50000;
		private const MAX_TRACKS                = 256;
		private const MAX_CHUNKS                = 512;

		/**
		 * Return the absolute input ceiling used by the bounded parser.
		 *
		 * The request layer uses the same value so it can reject an oversized
		 * upload before loading the complete file into PHP memory.
		 */
		public static function max_input_bytes(): int {
			return self::MAX_INPUT_BYTES;
		}

		/**
		 * Detect the conversion direction from binary signatures.
		 *
		 * @return string `eseq_to_midi` or `midi_to_eseq`.
		 * @throws APS_EMC_Conversion_Exception When the input is unsupported.
		 */
		public static function detect_direction( string $bytes, string $filename = '' ): string {
			self::validate_input_size( $bytes );

			if ( 0 === strncmp( $bytes, 'MThd', 4 ) ) {
				return 'midi_to_eseq';
			}

			if ( strlen( $bytes ) >= 15 && self::ESEQ_SIGNATURE === substr( $bytes, 7, 8 ) ) {
				if ( 'evt' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
					throw new APS_EMC_Conversion_Exception( 'Yamaha Electone EVT files are not supported by this E-SEQ converter.' );
				}
				return 'eseq_to_midi';
			}

			if ( strlen( $bytes ) >= 15 && 'PIANODIR' === substr( $bytes, 7, 8 ) ) {
				throw new APS_EMC_Conversion_Exception( 'PIANODIR.FIL is a disk index, not an E-SEQ song file.' );
			}

			if ( strlen( $bytes ) >= 15 && 'MUSICDIR' === substr( $bytes, 7, 8 ) ) {
				throw new APS_EMC_Conversion_Exception( 'MUSIC.DIR is a disk index, not an E-SEQ song file.' );
			}

			throw new APS_EMC_Conversion_Exception( 'The file is neither a supported Standard MIDI file nor a Yamaha E-SEQ song file.' );
		}

		/**
		 * Convert a Disklavier FIL/ESQ, Q11, or Clavinova MDA song to SMF0.
		 */
		public static function eseq_to_midi( string $bytes, string $filename = '', string $cc7_policy = 'remove_startup_mutes', string $metadata_policy = 'archival' ): string {
			self::validate_input_size( $bytes );
			self::validate_cc7_policy( $cc7_policy );
			self::validate_policy( $metadata_policy, array( 'clean', 'archival' ), 'MIDI metadata' );

			if ( 'eseq_to_midi' !== self::detect_direction( $bytes, $filename ) ) {
				throw new APS_EMC_Conversion_Exception( 'Expected a Yamaha E-SEQ song file.' );
			}

			$parsed = self::parse_eseq( $bytes, $filename, true );
			$events = self::apply_cc7_policy( $parsed['events'], $cc7_policy );
			unset( $parsed['events'] );
			$track  = array();
			$seq    = 0;

			$initial_mpqn = self::DEFAULT_MPQN;
			foreach ( $parsed['tempos'] as $tempo ) {
				if ( 0 === $tempo['tick'] ) {
					$initial_mpqn = $tempo['mpqn'];
				}
			}

			self::push_track_event( $track, 0, $seq, self::midi_tempo_event( $initial_mpqn ) );
			if ( ! empty( $parsed['signatures'] ) ) {
				$first_signature = end( $parsed['signatures'] );
				self::push_track_event(
					$track,
					0,
					$seq,
					self::midi_time_signature_event( $first_signature['numerator'], $first_signature['power'] )
				);
			}
			self::push_track_event( $track, 0, $seq, "\xFF\x59\x02\x00\x00" );

			$title = $parsed['title'];
			if ( '' === trim( $title ) && 'mda' === $parsed['variant'] ) {
				$portable_name = str_replace( '\\', '/', $filename );
				$title         = self::utf8_to_latin1( trim( pathinfo( basename( $portable_name ), PATHINFO_FILENAME ) ) );
			}
			if ( '' === trim( $title ) ) {
				$title = 'Yamaha File';
			}
			self::push_track_event( $track, 0, $seq, self::midi_text_event( 0x03, $title ) );
			self::push_track_event( $track, 0, $seq, self::midi_text_event( 0x01, self::CONVERSION_TEXT ) );
			if ( 'archival' === $metadata_policy ) {
				self::push_track_event( $track, 0, $seq, self::midi_text_event( 0x01,
					'APS-ESEQ-TIMING before=' . $parsed['before_tick'] . ' after=' . $parsed['after_tick'] . ' duration=' . $parsed['end_tick']
					. ' visible_before=' . $parsed['visible_before'] . ' visible_after=' . $parsed['visible_after']
					. ' source_title_blank=' . ( '' === trim( $parsed['title'] ) ? '1' : '0' )
				) );
				$archive = 'APS-ESEQ-HEADER';
				if ( 'mda' !== $parsed['variant'] ) {
					$archive .= ' slice27_77=' . bin2hex( substr( $bytes, 0x27, 0x50 ) );
				}
				if ( 'fil' === $parsed['variant'] ) {
					// The stored note mask can be opaque. Record measured routing separately.
					$archive .= sprintf( ' source_note_mask=%04X', self::analyze_playback_flags( $events )['notes'] );
				}
				$archive .= ' prefix00_stream=' . bin2hex( substr( $bytes, 0, $parsed['stream_start'] ) );
				self::push_track_event( $track, 0, $seq, self::midi_text_event( 0x01, $archive ) );
			}

			self::check_event_count( count( $track ) + count( $events ) );
			foreach ( $events as $event ) {
				$raw = $event['raw'];
				if ( "\xF0" === $raw[0] || "\xF7" === $raw[0] ) {
					$event['raw'] = $raw[0] . self::encode_vlq( strlen( $raw ) - 1 ) . substr( $raw, 1 );
				}
				$track[] = $event;
			}
			unset( $events );

			$track_bytes = self::build_midi_track( $track, $parsed['end_tick'] );
			$output      = 'MThd' . self::pack_u32_be( 6 ) . self::pack_u16_be( 0 ) . self::pack_u16_be( 1 ) . self::pack_u16_be( self::ESEQ_DIVISION );
			$output     .= 'MTrk' . self::pack_u32_be( strlen( $track_bytes ) ) . $track_bytes;
			self::validate_output_size( $output );
			return $output;
		}

		/**
		 * Convert SMF0/SMF1 MIDI to a normal Disklavier FIL or Clavinova MDA.
		 */
		public static function midi_to_eseq( string $bytes, string $filename_hint = '', string $container = 'fil', string $cc7_policy = 'preserve', string $timing_policy = 'auto', string $pedal_policy = 'auto' ): string {
			self::validate_input_size( $bytes );
			self::validate_cc7_policy( $cc7_policy );
			$container = strtolower( trim( $container ) );
			if ( in_array( $container, array( 'disklavier', 'disklavier_fil', '.fil' ), true ) ) {
				$container = 'fil';
			} elseif ( in_array( $container, array( 'clavinova', 'clavinova_mda', '.mda' ), true ) ) {
				$container = 'mda';
			}
			if ( 'fil' !== $container && 'mda' !== $container ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ container must be FIL or MDA.' );
			}
			self::validate_policy( $timing_policy, array( 'auto', 'preserve', 'mid2eseq' ), 'E-SEQ timing' );
			self::validate_policy( $pedal_policy, array( 'auto', 'preserve', 'yamaha' ), 'E-SEQ pedal' );
			if ( 'mda' === $container && ( 'mid2eseq' === $timing_policy || 'yamaha' === $pedal_policy ) ) {
				throw new APS_EMC_Conversion_Exception( 'MID2ESEQ timing and Yamaha pedal routing require the FIL container.' );
			}

			$midi = self::parse_midi( $bytes );
			return self::write_eseq_from_midi( $midi, $filename_hint, $container, $cc7_policy, $timing_policy, $pedal_policy );
		}

		/** Inspect original header facts without treating unknown firmware bytes as flags. */
		public static function inspect_eseq( string $bytes, string $filename = '' ): array {
			self::validate_input_size( $bytes );
			if ( 'eseq_to_midi' !== self::detect_direction( $bytes, $filename ) ) {
				throw new APS_EMC_Conversion_Exception( 'Expected a Yamaha E-SEQ song file.' );
			}
			$parsed = self::parse_eseq( $bytes, $filename );
			$tempo_offset = 'fil' === $parsed['variant'] ? 0x33 : 0x24;
			$initial_mpqn = intdiv( 60000000, $parsed['base_bpm'] );
			foreach ( $parsed['tempos'] as $tempo ) {
				if ( 0 === $tempo['tick'] ) {
					$initial_mpqn = $tempo['mpqn'];
				}
			}
			$fields = array();
			if ( 'fil' === $parsed['variant'] && 0x40 === ord( $bytes[0x19] ) && 0x50 === self::read_u32_le( $bytes, 0x1B ) ) {
				$fields = array(
					'write_protect' => (bool) ( ord( $bytes[0x4F] ) & 0x80 ),
					'arrangement' => ord( $bytes[0x50] ) & 3,
					'note_channel_mask' => ord( $bytes[0x54] ) | ( ord( $bytes[0x55] ) << 8 ),
					'display_mode' => ord( $bytes[0x56] ) ? 'measure' : 'time',
					'duration_ticks' => self::read_u32_le( $bytes, 0x37 ),
					'timing_bookkeeping_hex' => bin2hex( substr( $bytes, 0x3B, 6 ) ),
					'tail_position_hex' => bin2hex( substr( $bytes, 0x41, 2 ) ),
					'raw_53_hex' => bin2hex( $bytes[0x53] ),
					'meter' => array( ord( $bytes[0x34] ), ord( $bytes[0x35] ) ),
				);
				foreach ( array( 'xg' => 0x45, 'ensemble_parts' => 0x4D, 'piano_parts' => 0x50, 'detailed_pedal' => 0x51 ) as $key => $offset ) {
					$value = ord( $bytes[ $offset ] );
					$fields[ $key ] = $value <= 1 ? (bool) $value : null;
					$fields[ $key . '_raw' ] = $value;
				}
			}
			return array(
				'variant' => $parsed['variant'], 'title' => $parsed['title'],
				'stream_offset' => $parsed['stream_start'], 'resolution' => self::ESEQ_DIVISION,
				'tempo_offset' => $tempo_offset, 'tempo_raw' => ord( $bytes[ $tempo_offset ] ),
				'tempo_mirror_raw' => empty( $fields ) ? null : ord( $bytes[0x24] ),
				'base_bpm' => $parsed['base_bpm'], 'base_mpqn' => intdiv( 60000000, $parsed['base_bpm'] ),
				'effective_initial_mpqn' => $initial_mpqn, 'tempos' => $parsed['tempos'],
				'tempo_factors' => $parsed['factors'], 'end_tick' => $parsed['end_tick'],
				'fields' => $fields, 'actual_flags' => self::analyze_playback_flags( $parsed['events'] ),
				'header_hex' => bin2hex( substr( $bytes, 0, $parsed['stream_start'] ) ),
			);
		}

		private static function validate_policy( string $policy, array $allowed, string $name ): void {
			if ( ! in_array( $policy, $allowed, true ) ) {
				throw new APS_EMC_Conversion_Exception( 'Invalid ' . $name . ' policy.' );
			}
		}

		private static function validate_input_size( string $bytes ): void {
			if ( PHP_INT_SIZE < 8 ) {
				throw new APS_EMC_Conversion_Exception( 'E-SEQ/MIDI conversion requires a 64-bit PHP build.' );
			}
			$length = strlen( $bytes );
			if ( 0 === $length ) {
				throw new APS_EMC_Conversion_Exception( 'The uploaded file is empty.' );
			}
			if ( $length > self::MAX_INPUT_BYTES ) {
				throw new APS_EMC_Conversion_Exception( 'The uploaded file exceeds the 32 MiB conversion limit.' );
			}
		}

		private static function validate_output_size( string $bytes ): void {
			if ( strlen( $bytes ) > self::MAX_OUTPUT_BYTES ) {
				throw new APS_EMC_Conversion_Exception( 'The converted file exceeds the 64 MiB output limit.' );
			}
		}

		private static function append_bounded( string &$buffer, string $part ): void {
			if ( strlen( $buffer ) + strlen( $part ) > self::MAX_OUTPUT_BYTES ) {
				throw new APS_EMC_Conversion_Exception( 'The converted file exceeds the 64 MiB output limit.' );
			}
			$buffer .= $part;
		}

		private static function validate_cc7_policy( string $policy ): void {
			if ( ! in_array( $policy, array( 'preserve', 'warn_only', 'playback_fix_100', 'playback_fix_127', 'drop_early_cc7_zero', 'remove_startup_mutes' ), true ) ) {
				throw new APS_EMC_Conversion_Exception( 'Unsupported CC7 conversion policy.' );
			}
		}

		private static function byte_at( string $data, int $offset ): int {
			if ( $offset < 0 || $offset >= strlen( $data ) ) {
				throw new APS_EMC_Conversion_Exception( 'Unexpected end of binary data.' );
			}
			return ord( $data[ $offset ] );
		}

		private static function replace_bytes( string &$data, int $offset, string $replacement ): void {
			$end = $offset + strlen( $replacement );
			if ( $offset < 0 || $end > strlen( $data ) ) {
				throw new APS_EMC_Conversion_Exception( 'Internal binary write exceeded its target buffer.' );
			}
			$data = substr_replace( $data, $replacement, $offset, strlen( $replacement ) );
		}

		private static function read_u16_be( string $data, int $offset ): int {
			return ( self::byte_at( $data, $offset ) << 8 ) | self::byte_at( $data, $offset + 1 );
		}

		private static function read_u32_be( string $data, int $offset ): int {
			if ( PHP_INT_SIZE < 8 && self::byte_at( $data, $offset ) >= 0x80 ) {
				throw new APS_EMC_Conversion_Exception( 'This file requires a 64-bit PHP build.' );
			}
			return self::byte_at( $data, $offset ) * 16777216
				+ self::byte_at( $data, $offset + 1 ) * 65536
				+ self::byte_at( $data, $offset + 2 ) * 256
				+ self::byte_at( $data, $offset + 3 );
		}

		private static function read_u32_le( string $data, int $offset ): int {
			if ( PHP_INT_SIZE < 8 && self::byte_at( $data, $offset + 3 ) >= 0x80 ) {
				throw new APS_EMC_Conversion_Exception( 'This file requires a 64-bit PHP build.' );
			}
			return self::byte_at( $data, $offset )
				+ self::byte_at( $data, $offset + 1 ) * 256
				+ self::byte_at( $data, $offset + 2 ) * 65536
				+ self::byte_at( $data, $offset + 3 ) * 16777216;
		}

		private static function pack_u16_be( int $value ): string {
			if ( $value < 0 || $value > 0xFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'A 16-bit output value is out of range.' );
			}
			return chr( ( $value >> 8 ) & 0xFF ) . chr( $value & 0xFF );
		}

		private static function pack_u16_le( int $value ): string {
			if ( $value < 0 || $value > 0xFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'A 16-bit output value is out of range.' );
			}
			return chr( $value & 0xFF ) . chr( ( $value >> 8 ) & 0xFF );
		}

		private static function pack_u32_be( int $value ): string {
			if ( $value < 0 || $value > 0xFFFFFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'A 32-bit output value is out of range.' );
			}
			return chr( ( $value >> 24 ) & 0xFF ) . chr( ( $value >> 16 ) & 0xFF ) . chr( ( $value >> 8 ) & 0xFF ) . chr( $value & 0xFF );
		}

		private static function pack_u32_le( int $value ): string {
			if ( $value < 0 || $value > 0xFFFFFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'A 32-bit output value is out of range.' );
			}
			return chr( $value & 0xFF ) . chr( ( $value >> 8 ) & 0xFF ) . chr( ( $value >> 16 ) & 0xFF ) . chr( ( $value >> 24 ) & 0xFF );
		}

		private static function round_ratio_even( int $numerator, int $denominator ): int {
			if ( $numerator < 0 || $denominator <= 0 ) {
				throw new APS_EMC_Conversion_Exception( 'Invalid nonnegative rounding ratio.' );
			}
			$quotient  = intdiv( $numerator, $denominator );
			$remainder = $numerator % $denominator;
			$twice     = $remainder * 2;
			if ( $twice > $denominator || ( $twice === $denominator && 1 === ( $quotient & 1 ) ) ) {
				++$quotient;
			}
			return $quotient;
		}

		private static function decode_eseq_14( int $lo, int $hi ): int {
			return ( ( $hi & 0x7F ) << 7 ) | ( $lo & 0x7F );
		}

		private static function encode_eseq_14( int $value ): string {
			if ( $value < 0 || $value > self::ESEQ_DELAY_MAX ) {
				throw new APS_EMC_Conversion_Exception( 'An E-SEQ 14-bit value is out of range.' );
			}
			return chr( $value & 0x7F ) . chr( ( $value >> 7 ) & 0x7F );
		}

		private static function is_q11( string $data ): bool {
			return strlen( $data ) >= self::ESEQ_HEADER_SIZE
				&& self::ESEQ_SIGNATURE === substr( $data, 7, 8 )
				&& self::Q11_SIGNATURE === substr( $data, 0x0F, 8 );
		}

		private static function is_mda( string $data, string $filename = '' ): bool {
			if ( strlen( $data ) < self::MDA_HEADER_SIZE + 1 || self::ESEQ_SIGNATURE !== substr( $data, 7, 8 ) ) {
				return false;
			}

			$strong_header = self::MDA_PREFIX === substr( $data, 0, 7 )
				&& self::MDA_CONSTANTS === substr( $data, 0x17, 8 );
			if ( $strong_header && "\xF1\x00" === substr( $data, self::MDA_HEADER_SIZE, 2 ) ) {
				return true;
			}

			return 'mda' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) )
				&& strlen( $data ) >= 0x5A
				&& "\xF1\x00\xF9" === substr( $data, self::MDA_HEADER_SIZE, 3 );
		}

		/** Return a command boundary and the padding rules for known factory layouts. */
		private static function eseq_stream_bounds( string $data, string $variant, int $start ): array {
			$length = strlen( $data );
			$declared = self::read_u32_le( $data, 0x1F );
			$used = self::read_u32_le( $data, 3 );
			if ( 'mda' === $variant ) {
				if ( $declared && ( $declared <= $start || $declared > $length ) ) {
					throw new APS_EMC_Conversion_Exception( 'The MDA used-length field is outside the uploaded file.' );
				}
				return array( $declared ?: $length, false, false );
			}

			if ( 'q11' === $variant && "\x80\x00\x00\x00\xD9\x01\x00\x00" === substr( $data, 0x17, 8 )
				&& $declared > $start && 0 === $declared % 2048 && $used === min( $declared, 0xFFFF ) ) {
				if ( $declared > $length ) {
					throw new APS_EMC_Conversion_Exception( 'The Q11 E-SEQ container is incomplete.' );
				}
				return array( $declared, true, false );
			}
			if ( 'fil' === $variant && 0x40 === ord( $data[0x19] ) && 0x50 === self::read_u32_le( $data, 0x1B ) ) {
				// Certain factory writers store two estimates, either of which can cut through a note.
				$blocks = $declared && 0 === $declared % 2048 && (
					$used === $start + $declared - 0x100 || $used === $start + $declared - 0x200
					|| ( $declared >= 0x10000 && 0xFFFF === $used )
				);
				$placeholder = 0xFFFF === $used && 0x50 === $declared
					&& "\x80\x00\x40\x00\x50\x00\x00\x00" === substr( $data, 0x17, 8 )
					&& "\x00\x77\x01\x00" === substr( $data, 0x43, 4 );
				if ( $blocks || $placeholder ) {
					return array( $length, true, $blocks );
				}
			}
			if ( 'q11' === $variant && $declared === $used && $used > $start && $used <= $length ) {
				return array( $used, false, false );
			}
			if ( $declared > $length - $start ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ event-stream length exceeds the uploaded file.' );
			}
			$end = $declared ? $start + $declared : ( $used > $start && $used <= $length ? $used : $length );
			return array( $end, false, false );
		}

		/** MIDI export retains nonzero timing changes in stream order, including after a SysEx continuation. */
		private static function parse_eseq( string $data, string $filename, bool $for_midi = false ): array {
			$length = strlen( $data );
			if ( $length < self::MDA_HEADER_SIZE + 1 ) {
				throw new APS_EMC_Conversion_Exception( 'The file is too small to be a valid Yamaha E-SEQ song.' );
			}
			if ( 0xFE !== self::byte_at( $data, 0 ) || self::ESEQ_SIGNATURE !== substr( $data, 7, 8 ) ) {
				throw new APS_EMC_Conversion_Exception( 'The Yamaha COM-ESEQ header is missing or invalid.' );
			}

			$is_q11 = self::is_q11( $data );
			$is_mda = ! $is_q11 && self::is_mda( $data, $filename );
			if ( ! $is_mda && $length < self::ESEQ_HEADER_SIZE ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ FIL header is truncated.' );
			}

			if ( $is_mda ) {
				$variant      = 'mda';
				$stream_start = self::MDA_HEADER_SIZE;
				$tempo_offset = 0x24;
				$title        = '';
			} elseif ( $is_q11 ) {
				$variant      = 'q11';
				$stream_start = self::Q11_STREAM_START;
				$tempo_offset = 0x24;
				$title        = self::decode_eseq_title( substr( $data, 0x57, 32 ) );
			} else {
				$variant      = 'fil';
				$stream_start = self::ESEQ_HEADER_SIZE;
				$tempo_offset = 0x33;
				$title        = self::decode_eseq_title( substr( $data, 0x57, 32 ) );
			}

			if ( $stream_start >= $length ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ event stream is missing.' );
			}
			list( $stream_end, $check_padding, $allow_slack ) = self::eseq_stream_bounds( $data, $variant, $stream_start );

			$tempo_byte = self::byte_at( $data, $tempo_offset );
			$base_bpm  = $tempo_byte ? $tempo_byte + 29 : self::ESEQ_DEFAULT_BPM;
			$base_mpqn = intdiv( 60000000, $base_bpm );
			$tick      = 0;
			$pos       = $stream_start;
			$events    = array();
			$tempos    = array(
				array(
					'tick' => 0,
					'mpqn' => $base_mpqn,
				),
			);
			$signatures    = array();
			$factors = array();
			$last_signature = null;
			if ( 'fil' === $variant && 0x40 === ord( $data[0x19] ) && 0x50 === self::read_u32_le( $data, 0x1B ) ) {
				$numerator = ord( $data[0x34] );
				$denominator = ord( $data[0x35] );
				if ( $numerator && $denominator && 0 === ( $denominator & ( $denominator - 1 ) ) ) {
					$power = 0;
					while ( ( 1 << $power ) < $denominator ) {
						++$power;
					}
					$signatures[] = array( 'tick' => 0, 'numerator' => $numerator, 'power' => $power );
					$last_signature = $numerator . ':' . $power;
				}
			}
			$event_seq      = 0;
			$operations     = 0;
			$found_end      = false;

			while ( $pos < $stream_end ) {
				if ( ++$operations > self::MAX_OPERATIONS ) {
					throw new APS_EMC_Conversion_Exception( 'The E-SEQ stream contains too many operations.' );
				}

				$status = self::byte_at( $data, $pos++ );
				if ( $status < 0x80 || 0xF6 === $status ) {
					continue;
				}

				if ( 0xF1 === $status ) {
					self::require_bytes( $pos, 1, $stream_end, 'The E-SEQ start marker is truncated.' );
					++$pos; // Opaque command operand, even when it has the value F2.
					continue;
				}

				if ( 0xF2 === $status ) {
					$found_end = true;
					break;
				}

				if ( 0xF3 === $status ) {
					self::require_bytes( $pos, 1, $stream_end, 'An E-SEQ short delay is truncated.' );
					$tick += self::byte_at( $data, $pos++ );
					self::validate_tick( $tick );
					continue;
				}

				if ( 0xF4 === $status ) {
					self::require_bytes( $pos, 2, $stream_end, 'An E-SEQ long delay is truncated.' );
					$tick += self::decode_eseq_14( self::byte_at( $data, $pos ), self::byte_at( $data, $pos + 1 ) );
					$pos  += 2;
					self::validate_tick( $tick );
					continue;
				}

				if ( 0xFB === $status ) {
					self::require_bytes( $pos, 2, $stream_end, 'An E-SEQ tempo factor is truncated.' );
					$raw_factor = self::decode_eseq_14( self::byte_at( $data, $pos ), self::byte_at( $data, $pos + 1 ) );
					$factors[] = array( 'tick' => $tick, 'factor' => $raw_factor );
					$factor = max( 1, $raw_factor );
					$pos   += 2;
					$mpqn   = intdiv( $base_mpqn * 1000, $factor );
					if ( $for_midi && $tick ) {
						self::push_track_event( $events, $tick, $event_seq, self::midi_tempo_event( $mpqn ) );
					} else {
						$tempos[] = array( 'tick' => $tick, 'mpqn' => $mpqn );
					}
					self::check_event_count( count( $events ) + count( $tempos ) + count( $signatures ) );
					continue;
				}

				if ( 0xF9 === $status ) {
					self::require_bytes( $pos, 2, $stream_end, 'An E-SEQ time-signature marker is truncated.' );
					$numerator = self::byte_at( $data, $pos );
					$power     = self::byte_at( $data, $pos + 1 );
					$pos      += 2;
					if ( 0 !== $numerator || 0 !== $power ) {
						$key = $numerator . ':' . $power;
						if ( $key !== $last_signature ) {
							if ( $for_midi && $tick ) {
								self::push_track_event( $events, $tick, $event_seq, self::midi_time_signature_event( $numerator, $power ) );
							} else {
								$signatures[] = array( 'tick' => $tick, 'numerator' => $numerator, 'power' => $power );
							}
							$last_signature = $key;
							self::check_event_count( count( $events ) + count( $tempos ) + count( $signatures ) );
						}
					}
					continue;
				}

				if ( 0xFF === $status ) {
					self::require_bytes( $pos, 1, $stream_end, 'An E-SEQ channel-prefix marker is truncated.' );
					$channel = self::byte_at( $data, $pos++ ) & 0x0F;
					$events[] = array(
						'tick' => $tick,
						'seq'  => $event_seq++,
						'raw'  => "\xFF\x20\x01" . chr( $channel ),
					);
					self::check_event_count( count( $events ) + count( $tempos ) + count( $signatures ) );
					continue;
				}

				if ( 0xF7 === $status ) {
					throw new APS_EMC_Conversion_Exception( 'Unexpected standalone F7 in E-SEQ.' );
				}
				if ( 0xF0 === $status ) {
					$packet = "\xF0";
					$sysex_start = $pos - 1;
					$complete = false;
					while ( $pos < $stream_end ) {
						if ( $pos - $sysex_start >= self::MAX_SYSEX_BYTES ) {
							throw new APS_EMC_Conversion_Exception( 'An E-SEQ SysEx event exceeds the 2 MiB limit.' );
						}
						$byte = ord( $data[ $pos++ ] );
						if ( 0xF3 === $byte || 0xF4 === $byte ) {
							self::require_bytes( $pos, 0xF3 === $byte ? 1 : 2, $stream_end, 'An E-SEQ SysEx delay is truncated.' );
							self::push_track_event( $events, $tick, $event_seq, $packet );
							$tick += 0xF3 === $byte ? ord( $data[ $pos ] ) : self::decode_eseq_14( ord( $data[ $pos ] ), ord( $data[ $pos + 1 ] ) );
							$pos += 0xF3 === $byte ? 1 : 2;
							self::validate_tick( $tick );
							$packet = "\xF7";
						} elseif ( 0xF7 === $byte ) {
							self::push_track_event( $events, $tick, $event_seq, $packet . "\xF7" );
							$complete = true;
							break;
						} elseif ( $byte < 0x80 ) {
							$packet .= chr( $byte );
						} else {
							throw new APS_EMC_Conversion_Exception( 'An E-SEQ SysEx event contains an unsupported embedded status.' );
						}
						self::check_event_count( count( $events ) + count( $tempos ) + count( $signatures ) );
					}
					if ( ! $complete ) {
						throw new APS_EMC_Conversion_Exception( 'An E-SEQ SysEx event is unterminated.' );
					}
					self::check_event_count( count( $events ) + count( $tempos ) + count( $signatures ) );
					continue;
				}

				$high = $status & 0xF0;
				if ( in_array( $high, array( 0x80, 0x90, 0xA0, 0xB0, 0xE0 ), true ) ) {
					self::require_bytes( $pos, 2, $stream_end, 'An E-SEQ channel event is truncated.' );
					$d1 = self::byte_at( $data, $pos );
					$d2 = self::byte_at( $data, $pos + 1 );
					if ( $d1 >= 0x80 || $d2 >= 0x80 ) {
						throw new APS_EMC_Conversion_Exception( 'An E-SEQ channel event contains an invalid data byte.' );
					}
					$pos += 2;
					$raw  = chr( $status ) . chr( $d1 ) . chr( $d2 );
				} elseif ( 0xC0 === $high || 0xD0 === $high ) {
					self::require_bytes( $pos, 1, $stream_end, 'An E-SEQ channel event is truncated.' );
					$d1 = self::byte_at( $data, $pos++ );
					if ( $d1 >= 0x80 ) {
						throw new APS_EMC_Conversion_Exception( 'An E-SEQ channel event contains an invalid data byte.' );
					}
					$raw = chr( $status ) . chr( $d1 );
				} else {
					throw new APS_EMC_Conversion_Exception( sprintf( 'Unsupported E-SEQ opcode 0x%02X.', $status ) );
				}

				$events[] = array(
					'tick' => $tick,
					'seq'  => $event_seq++,
					'raw'  => $raw,
				);
				self::check_event_count( count( $events ) + count( $tempos ) + count( $signatures ) );
			}

			if ( ! $found_end ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ stream is incomplete because its F2 end marker is missing.' );
			}
			$allocation_slack = $allow_slack && 0 === $length % 1024 && $length - $pos < 1024;
			if ( $check_padding && ! $allocation_slack && strspn( $data, "\x00\xF6", $pos, $stream_end - $pos ) !== $stream_end - $pos ) {
				throw new APS_EMC_Conversion_Exception( 'Unexpected trailing data after the legacy E-SEQ end marker.' );
			}
			$first_event = null;
			$first_note = null;
			$after_tick = 0;
			foreach ( $events as $event ) {
				$raw = $event['raw'];
				if ( "\xFF" === $raw[0] && "\x20" !== $raw[1] ) {
					continue;
				}
				$first_event = $first_event ?? $event['tick'];
				$after_tick = $tick - $event['tick'];
				if ( null === $first_note && 0x90 === ( ord( $raw[0] ) & 0xF0 ) && ord( $raw[2] ) > 0 ) {
					$first_note = $event['tick'];
				}
			}
			$before_tick = $first_note ?? $first_event ?? 0;
			$visible_before = 0;
			$visible_after = 0;
			if ( $stream_start + 4 < $pos && "\xF4" === $data[ $stream_start + 2 ] ) {
				$visible_before = self::decode_eseq_14( ord( $data[ $stream_start + 3 ] ), ord( $data[ $stream_start + 4 ] ) );
			}
			if ( $pos - 4 >= $stream_start && "\xF4" === $data[ $pos - 4 ] ) {
				$visible_after = self::decode_eseq_14( ord( $data[ $pos - 3 ] ), ord( $data[ $pos - 2 ] ) );
			}

			return array(
				'variant'   => $variant,
				'stream_start' => $stream_start,
				'base_bpm'  => $base_bpm,
				'title'     => $title,
				'events'    => $events,
				'tempos'    => $tempos,
				'factors'   => $factors,
				'before_tick' => $before_tick,
				'after_tick' => $after_tick,
				'visible_before' => $visible_before,
				'visible_after' => $visible_after,
				'signatures' => $signatures,
				'end_tick'  => $tick,
			);
		}

		private static function decode_eseq_title( string $raw ): string {
			$nul = strpos( $raw, "\x00" );
			if ( false !== $nul ) {
				$raw = substr( $raw, 0, $nul );
			}
			return rtrim( $raw, ' ' );
		}

		private static function require_bytes( int $position, int $needed, int $length, string $message ): void {
			if ( $position < 0 || $needed < 0 || $position + $needed > $length ) {
				throw new APS_EMC_Conversion_Exception( $message );
			}
		}

		private static function validate_tick( int $tick ): void {
			if ( $tick < 0 || $tick > self::MAX_TICK ) {
				throw new APS_EMC_Conversion_Exception( 'The song duration exceeds the supported tick limit.' );
			}
		}

		private static function check_event_count( int $count ): void {
			if ( $count > self::MAX_EVENTS ) {
				throw new APS_EMC_Conversion_Exception( 'The song contains more than 100,000 supported events.' );
			}
		}

		private static function validate_midi_data_byte( int $value ): void {
			if ( $value < 0 || $value >= 0x80 ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI channel event contains an invalid data byte.' );
			}
		}

		private static function encode_vlq( int $value ): string {
			if ( $value < 0 || $value > 0x0FFFFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI variable-length value is out of range.' );
			}
			$bytes = array( $value & 0x7F );
			$value = $value >> 7;
			while ( $value > 0 ) {
				$bytes[] = 0x80 | ( $value & 0x7F );
				$value   = $value >> 7;
			}
			$bytes = array_reverse( $bytes );
			$out   = '';
			foreach ( $bytes as $byte ) {
				$out .= chr( $byte );
			}
			return $out;
		}

		private static function read_vlq( string $data, int &$position, int $end ): int {
			$value = 0;
			for ( $i = 0; $i < 4; ++$i ) {
				if ( $position >= $end ) {
					throw new APS_EMC_Conversion_Exception( 'Unexpected end of data while reading a MIDI variable-length value.' );
				}
				$byte  = self::byte_at( $data, $position++ );
				$value = ( $value << 7 ) | ( $byte & 0x7F );
				if ( 0 === ( $byte & 0x80 ) ) {
					return $value;
				}
			}
			throw new APS_EMC_Conversion_Exception( 'A MIDI variable-length value uses more than four bytes.' );
		}

		private static function midi_tempo_event( int $mpqn ): string {
			if ( $mpqn < 1 || $mpqn > 0xFFFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ tempo is outside the Standard MIDI tempo range.' );
			}
			return "\xFF\x51\x03" . chr( ( $mpqn >> 16 ) & 0xFF ) . chr( ( $mpqn >> 8 ) & 0xFF ) . chr( $mpqn & 0xFF );
		}

		private static function midi_time_signature_event( int $numerator, int $power ): string {
			$numerator = max( 1, min( 255, $numerator ) );
			$power     = max( 0, min( 7, $power ) );
			return "\xFF\x58\x04" . chr( $numerator ) . chr( $power ) . "\x18\x08";
		}

		private static function midi_text_event( int $type, string $text ): string {
			return "\xFF" . chr( $type & 0x7F ) . self::encode_vlq( strlen( $text ) ) . $text;
		}

		private static function push_track_event( array &$events, int $tick, int &$sequence, string $raw ): void {
			self::validate_tick( $tick );
			$events[] = array(
				'tick' => $tick,
				'seq'  => $sequence++,
				'raw'  => $raw,
			);
			self::check_event_count( count( $events ) );
		}

		private static function compare_tick_seq( array $a, array $b ): int {
			if ( $a['tick'] !== $b['tick'] ) {
				return $a['tick'] <=> $b['tick'];
			}
			return $a['seq'] <=> $b['seq'];
		}

		private static function build_midi_track( array $events, int $end_tick ): string {
			$out           = '';
			$previous_tick = 0;
			foreach ( $events as $event ) {
				if ( $event['tick'] < $previous_tick ) {
					throw new APS_EMC_Conversion_Exception( 'MIDI output events are out of order.' );
				}
				self::append_bounded( $out, self::encode_vlq( $event['tick'] - $previous_tick ) );
				self::append_bounded( $out, $event['raw'] );
				$previous_tick = $event['tick'];
			}
			if ( $end_tick < $previous_tick ) {
				throw new APS_EMC_Conversion_Exception( 'The MIDI end tick precedes the last output event.' );
			}
			self::append_bounded( $out, self::encode_vlq( $end_tick - $previous_tick ) . "\xFF\x2F\x00" );
			return $out;
		}

		private static function apply_cc7_policy( array $events, string $policy ): array {
			if ( 'preserve' === $policy || 'warn_only' === $policy || empty( $events ) ) {
				return $events;
			}
			if ( 'remove_startup_mutes' === $policy ) {
				// A zero at the first sounding tick is initialization even if it follows the note.
				$first_notes = array();
				foreach ( $events as $event ) {
					$raw = $event['raw'];
					if ( 0x90 === ( ord( $raw[0] ) & 0xF0 ) && ord( $raw[2] ) > 0 ) {
						$channel = ord( $raw[0] ) & 0x0F;
						$first_notes[ $channel ] = $first_notes[ $channel ] ?? $event['tick'];
					}
				}
				return array_values( array_filter( $events, static function ( $event ) use ( $first_notes ) {
					$raw = $event['raw'];
					$status = ord( $raw[0] );
					return 0xB0 !== ( $status & 0xF0 ) || "\x07\x00" !== substr( $raw, 1 )
						|| $event['tick'] > ( $first_notes[ $status & 0x0F ] ?? -1 );
				} ) );
			}

			/*
			 * Scan backwards once. For each channel, remember whether its next
			 * decisive event is a note-on or a positive volume restoration.
			 * This is equivalent to the original forward lookahead without O(n^2).
			 */
			$next_decisive = array_fill( 0, 16, null );
			$adjust        = array();
			for ( $i = count( $events ) - 1; $i >= 0; --$i ) {
				$raw = $events[ $i ]['raw'];
				if ( strlen( $raw ) < 1 ) {
					continue;
				}
				$status = ord( $raw[0] );
				if ( $status < 0x80 || $status > 0xEF ) {
					continue;
				}
				$channel = $status & 0x0F;
				$high    = $status & 0xF0;
				if ( 0xB0 === $high && strlen( $raw ) >= 3 && 7 === ord( $raw[1] ) ) {
					$value = ord( $raw[2] );
					if ( 0 === $value ) {
						if ( 'note' === $next_decisive[ $channel ] ) {
							$adjust[ $i ] = true;
						}
					} else {
						$next_decisive[ $channel ] = 'restore';
					}
				} elseif ( 0x90 === $high && strlen( $raw ) >= 3 && ord( $raw[2] ) > 0 ) {
					$next_decisive[ $channel ] = 'note';
				}
			}

			if ( empty( $adjust ) ) {
				return $events;
			}

			$out = array();
			foreach ( $events as $index => $event ) {
				if ( ! isset( $adjust[ $index ] ) ) {
					$out[] = $event;
					continue;
				}
				if ( 'drop_early_cc7_zero' === $policy ) {
					continue;
				}
				$value        = 'playback_fix_127' === $policy ? 127 : 100;
				$event['raw'] = substr( $event['raw'], 0, 2 ) . chr( $value ) . substr( $event['raw'], 3 );
				$out[]        = $event;
			}
			return $out;
		}

		private static function parse_midi( string $data ): array {
			$length = strlen( $data );
			if ( $length < 14 || 'MThd' !== substr( $data, 0, 4 ) ) {
				throw new APS_EMC_Conversion_Exception( 'The Standard MIDI MThd header is missing.' );
			}

			$header_length = self::read_u32_be( $data, 4 );
			if ( $header_length < 6 || 8 + $header_length > $length ) {
				throw new APS_EMC_Conversion_Exception( 'The MIDI header length is invalid.' );
			}

			$format         = self::read_u16_be( $data, 8 );
			$declared_tracks = self::read_u16_be( $data, 10 );
			$division       = self::read_u16_be( $data, 12 );
			if ( 0 !== $format && 1 !== $format ) {
				if ( 2 === $format ) {
					throw new APS_EMC_Conversion_Exception( 'MIDI format 2 contains independent sequences and cannot be converted to one E-SEQ song.' );
				}
				throw new APS_EMC_Conversion_Exception( 'Only Standard MIDI format 0 and format 1 are supported.' );
			}
			if ( 0 !== ( $division & 0x8000 ) ) {
				throw new APS_EMC_Conversion_Exception( 'SMPTE-timed MIDI files are not supported for E-SEQ conversion.' );
			}
			if ( 0 === $division ) {
				throw new APS_EMC_Conversion_Exception( 'The MIDI PPQN division must be greater than zero.' );
			}
			if ( $declared_tracks < 1 || $declared_tracks > self::MAX_TRACKS ) {
				throw new APS_EMC_Conversion_Exception( 'The MIDI track count is invalid or exceeds the 256-track limit.' );
			}
			if ( 0 === $format && 1 !== $declared_tracks ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI format 0 file must declare exactly one track.' );
			}

			$position    = 8 + $header_length;
			$chunks      = 0;
			$track_index = 0;
			$merged      = array();
			$max_end     = 0;
			$destination = null;

			while ( $position < $length ) {
				if ( ++$chunks > self::MAX_CHUNKS ) {
					throw new APS_EMC_Conversion_Exception( 'The MIDI file contains too many chunks.' );
				}
				// Only after all declared tracks may an application append an opaque trailer.
				// Walk complete ancillary chunks, never search their payloads for music.
				$trailing = $track_index === $declared_tracks;
				$chunk_id = substr( $data, $position, 4 );
				if ( $trailing && 'MTrk' === $chunk_id ) {
					throw new APS_EMC_Conversion_Exception( 'The MIDI file contains an undeclared trailing MTrk chunk.' );
				}
				if ( $trailing && $position + 8 > $length ) {
					break;
				}
				self::require_bytes( $position, 8, $length, 'The MIDI file has a truncated chunk header.' );
				$chunk_length = self::read_u32_be( $data, $position + 4 );
				$data_start   = $position + 8;
				if ( $chunk_length > $length - $data_start ) {
					if ( $trailing ) {
						break;
					}
					throw new APS_EMC_Conversion_Exception( 'A MIDI chunk length exceeds the uploaded file.' );
				}
				$data_end = $data_start + $chunk_length;
				if ( 'MTrk' === $chunk_id ) {
					if ( $track_index >= self::MAX_TRACKS ) {
						throw new APS_EMC_Conversion_Exception( 'The MIDI file exceeds the 256-track limit.' );
					}
					$track = self::parse_midi_track( substr( $data, $data_start, $chunk_length ), $track_index, count( $merged ) );
					$max_end = max( $max_end, $track['end_tick'] );
					// Each track starts at port zero. Only transmitted messages use a port.
					$port = 0;
					foreach ( $track['events'] as $event ) {
						$raw = $event['raw'];
						if ( "\xFF" !== $raw[0] ) {
							$destination = $destination ?? $port;
							if ( $port !== $destination ) {
								throw new APS_EMC_Conversion_Exception( sprintf(
									'The song uses multiple MIDI ports (%d, %d). E-SEQ supports one MIDI destination. Export each port separately to keep independent notes and controllers apart.',
									min( $port, $destination ), max( $port, $destination )
								) );
							}
						} elseif ( "\x21" === $raw[1] ) {
							$port = ord( $raw[3] ); // Validated and length-normalized by parse_midi_track().
						}
						$merged[] = $event;
					}
					unset( $track );
					++$track_index;
				}
				$position = $data_end;
			}

			if ( 0 === $track_index ) {
				throw new APS_EMC_Conversion_Exception( 'The MIDI file contains no MTrk chunks.' );
			}
			if ( $track_index !== $declared_tracks ) {
				throw new APS_EMC_Conversion_Exception( 'The MIDI header track count does not match the number of MTrk chunks.' );
			}
			if ( 0 === $format && 1 !== $track_index ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI format 0 file must contain exactly one MTrk chunk.' );
			}

			if ( $track_index > 1 ) {
				usort( $merged, array( __CLASS__, 'compare_midi_merge' ) );
				self::validate_sysex_packets( $merged );
			}
			return array(
				'format'   => $format,
				'division' => $division,
				'events'   => $merged,
				'end_tick' => $max_end,
			);
		}

		private static function parse_midi_track( string $track, int $track_index, int $previous_events ): array {
			$length         = strlen( $track );
			$position       = 0;
			$tick           = 0;
			$running_status = null;
			$order          = 0;
			$operations     = 0;
			$events         = array();
			$found_eot      = false;

			while ( $position < $length ) {
				if ( ++$operations > self::MAX_OPERATIONS ) {
					throw new APS_EMC_Conversion_Exception( 'A MIDI track contains too many operations.' );
				}
				$delta = self::read_vlq( $track, $position, $length );
				$tick += $delta;
				self::validate_tick( $tick );
				if ( $position >= $length ) {
					throw new APS_EMC_Conversion_Exception( 'A MIDI event is missing after its delta time.' );
				}

				$first              = self::byte_at( $track, $position );
				$status_from_stream = $first >= 0x80;
				if ( $status_from_stream ) {
					$status = $first;
					++$position;
				} else {
					if ( null === $running_status ) {
						throw new APS_EMC_Conversion_Exception( 'A MIDI track uses running status without an active channel status byte.' );
					}
					$status = $running_status;
				}

				if ( 0xFF === $status ) {
					$running_status = null;
					if ( ! $status_from_stream ) {
						throw new APS_EMC_Conversion_Exception( 'MIDI meta events cannot use running status.' );
					}
					self::require_bytes( $position, 1, $length, 'A MIDI meta event is truncated.' );
					$type = self::byte_at( $track, $position++ );
					$payload_length = self::read_vlq( $track, $position, $length );
					if ( $payload_length > $length - $position ) {
						throw new APS_EMC_Conversion_Exception( 'A MIDI meta event exceeds its track bounds.' );
					}
					$payload_end = $position + $payload_length;
					if ( 0x2F === $type ) {
						if ( 0 !== $payload_length ) {
							throw new APS_EMC_Conversion_Exception( 'The MIDI end-of-track event must have an empty payload.' );
						}
						$position  = $payload_end;
						$found_eot = true;
						break;
					}

					// Validate shared metadata before selecting either timing writer.
					$payload = substr( $track, $position, $payload_length );
					if ( 0x51 === $type && ( 3 !== $payload_length || "\x00\x00\x00" === $payload ) ) {
						throw new APS_EMC_Conversion_Exception( 'Invalid MIDI tempo. Supply a three-byte, nonzero value.' );
					}
					if ( 0x58 === $type && ( 4 !== $payload_length || 0 === ord( $payload[0] ) ) ) {
						throw new APS_EMC_Conversion_Exception( 'Invalid MIDI time signature. Supply four bytes with a positive numerator.' );
					}
					if ( 0x20 === $type && ( 1 !== $payload_length || ord( $payload[0] ) > 15 ) ) {
						throw new APS_EMC_Conversion_Exception( 'Invalid MIDI channel prefix. Supply a single byte from 0 to 15.' );
					}
					if ( 0x21 === $type && 1 !== $payload_length ) {
						throw new APS_EMC_Conversion_Exception( 'Invalid MIDI port. Supply a single port byte.' );
					}
					$events[] = array(
						'tick'  => $tick,
						'track' => $track_index,
						'order' => $order++,
						'raw'   => "\xFF" . chr( $type ) . self::encode_vlq( $payload_length ) . $payload,
					);
					$position = $payload_end;
					self::check_event_count( $previous_events + count( $events ) );
					continue;
				}

				if ( 0xF0 === $status || 0xF7 === $status ) {
					if ( ! $status_from_stream ) {
						throw new APS_EMC_Conversion_Exception( 'MIDI SysEx events cannot use running status.' );
					}
					$length_start   = $position;
					$payload_length = self::read_vlq( $track, $position, $length );
					if ( $payload_length > self::MAX_SYSEX_BYTES ) {
						throw new APS_EMC_Conversion_Exception( 'A MIDI SysEx event exceeds the 2 MiB limit.' );
					}
					if ( $payload_length > $length - $position ) {
						throw new APS_EMC_Conversion_Exception( 'A MIDI SysEx event exceeds its track bounds.' );
					}
					$payload_end = $position + $payload_length;
					$events[] = array(
						'tick'  => $tick,
						'track' => $track_index,
						'order' => $order++,
						'raw'   => chr( $status ) . substr( $track, $length_start, $payload_end - $length_start ),
					);
					$position       = $payload_end;
					$running_status = null;
					self::check_event_count( $previous_events + count( $events ) );
					continue;
				}

				if ( $status >= 0x80 && $status <= 0xEF ) {
					$high        = $status & 0xF0;
					$data_length = ( 0xC0 === $high || 0xD0 === $high ) ? 1 : 2;
					self::require_bytes( $position, $data_length, $length, 'A MIDI channel event exceeds its track bounds.' );
					$raw = chr( $status );
					for ( $i = 0; $i < $data_length; ++$i ) {
						$value = self::byte_at( $track, $position++ );
						self::validate_midi_data_byte( $value );
						$raw .= chr( $value );
					}
					$events[] = array(
						'tick'  => $tick,
						'track' => $track_index,
						'order' => $order++,
						'raw'   => $raw,
					);
					$running_status = $status;
					self::check_event_count( $previous_events + count( $events ) );
					continue;
				}

				throw new APS_EMC_Conversion_Exception( sprintf( 'Unsupported MIDI system status 0x%02X.', $status ) );
			}

			if ( ! $found_eot ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI track is missing its end-of-track event.' );
			}
			self::validate_sysex_packets( $events );

			return array(
				'events'   => $events,
				'end_tick' => $tick,
			);
		}

		private static function compare_midi_merge( array $a, array $b ): int {
			if ( $a['tick'] !== $b['tick'] ) {
				return $a['tick'] <=> $b['tick'];
			}
			if ( $a['track'] !== $b['track'] ) {
				return $a['track'] <=> $b['track'];
			}
			return $a['order'] <=> $b['order'];
		}

		private static function validate_sysex_packets( array $events ): void {
			$pending = false;
			$total = 0;
			foreach ( $events as $event ) {
				$raw = $event['raw'];
				$status = ord( $raw[0] );
				if ( 0xF0 !== $status && 0xF7 !== $status ) {
					if ( $pending && ( 0xFF !== $status || in_array( ord( $raw[1] ), array( 0x20, 0x51, 0x58 ), true ) ) ) {
						throw new APS_EMC_Conversion_Exception( 'Cannot preserve intervening MIDI events during SysEx continuation packets.' );
					}
					continue;
				}
				if ( 0xF7 === $status && ! $pending ) {
					throw new APS_EMC_Conversion_Exception( 'Cannot preserve a standalone MIDI F7 escape in E-SEQ.' );
				}
				if ( 0xF0 === $status && $pending ) {
					throw new APS_EMC_Conversion_Exception( 'A MIDI SysEx message starts before the preceding message ends.' );
				}
				$payload = self::midi_event_payload( $raw, 1 );
				$complete = '' !== $payload && "\xF7" === substr( $payload, -1 );
				$body = $complete ? substr( $payload, 0, -1 ) : $payload;
				if ( preg_match( '/[\x80-\xFF]/', $body ) ) {
					throw new APS_EMC_Conversion_Exception( 'A MIDI SysEx event contains an embedded status or premature F7.' );
				}
				$total = ( $pending ? $total : 1 ) + strlen( $payload );
				if ( $total > self::MAX_SYSEX_BYTES ) {
					throw new APS_EMC_Conversion_Exception( 'A MIDI SysEx message exceeds the 2 MiB limit.' );
				}
				$pending = ! $complete;
			}
			if ( $pending ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI SysEx message is missing its terminating F7.' );
			}
		}

		private static function write_eseq_from_midi( array $midi, string $filename_hint, string $container, string $cc7_policy, string $timing_policy, string $pedal_policy ): string {
			$hints = self::eseq_midi_hints( $midi['events'], $container );
			$yamaha_pedals = 'fil' === $container && ( 'yamaha' === $pedal_policy || ( 'auto' === $pedal_policy && ! $hints['origin'] ) );
			$controllers = $yamaha_pedals ? self::yamaha_pedal_controllers( $midi['events'] ) : array();
			if ( 'fil' === $container && ( 'mid2eseq' === $timing_policy || ( 'auto' === $timing_policy && ! $hints['origin'] ) ) ) {
				return self::write_legacy_eseq( $midi, $filename_hint, $cc7_policy, $controllers, $yamaha_pedals );
			}
			if ( ! empty( $controllers ) ) {
				$midi['events'] = self::route_yamaha_pedals( $midi['events'], $controllers );
			}
			$division   = $midi['division'];
			$normalized = array();
			$tempos     = array();
			$signatures = array();
			$titles     = array();
			// Reserve 0 for F1 and 1 for generated markers. Keep explicit changes in source order.
			$sequence   = 2;

			foreach ( $midi['events'] as $event ) {
				$scaled_tick = self::rescale_tick( $event['tick'], $division );
				$raw         = $event['raw'];
				if ( strlen( $raw ) < 1 ) {
					continue;
				}

				if ( "\xFF" === $raw[0] ) {
					if ( strlen( $raw ) < 3 ) {
						throw new APS_EMC_Conversion_Exception( 'A MIDI meta event is malformed.' );
					}
					$type    = ord( $raw[1] );
					$payload = self::midi_event_payload( $raw, 2 );
					if ( 0x51 === $type ) {
						$mpqn = ord( $payload[0] ) * 65536 + ord( $payload[1] ) * 256 + ord( $payload[2] );
						// Distinct source ticks can round to the same Yamaha tick. The final setting wins.
						$tempos[ $scaled_tick ] = array(
							'tick' => $scaled_tick,
							'seq'  => $sequence++,
							'mpqn' => $mpqn,
						);
					} elseif ( 0x58 === $type ) {
						if ( ord( $payload[1] ) > 7 ) {
							throw new APS_EMC_Conversion_Exception( 'E-SEQ timing preservation requires a MIDI time signature denominator exponent from 0 to 7.' );
						}
						$signatures[ $scaled_tick ] = array(
							'tick'      => $scaled_tick,
							'seq'       => $sequence++,
							'numerator' => ord( $payload[0] ),
							'power'     => ord( $payload[1] ),
						);
					} elseif ( 0x20 === $type ) {
						$normalized[] = array(
							'tick' => $scaled_tick,
							'seq'  => $sequence++,
							'raw'  => "\xFF" . $payload,
						);
					} elseif ( 0x03 === $type && '' !== trim( $payload ) ) {
						/* The E-SEQ title field cannot retain more than 32 bytes. */
						$titles[] = substr( $payload, 0, 32 );
					}
					continue;
				}

				if ( "\xF0" === $raw[0] || "\xF7" === $raw[0] ) {
					$payload = self::midi_event_payload( $raw, 1 );
					$eseq_raw = $raw[0] . $payload;
					if ( strlen( $eseq_raw ) > self::MAX_SYSEX_BYTES ) {
						throw new APS_EMC_Conversion_Exception( 'A MIDI SysEx event exceeds the 2 MiB limit.' );
					}
					$normalized[] = array(
						'tick' => $scaled_tick,
						'seq'  => $sequence++,
						'raw'  => $eseq_raw,
					);
					continue;
				}

				$status = ord( $raw[0] );
				if ( $status < 0x80 || $status > 0xEF ) {
					throw new APS_EMC_Conversion_Exception( sprintf( 'Unsupported MIDI system status 0x%02X.', $status ) );
				}
				$normalized[] = array(
					'tick' => $scaled_tick,
					'seq'  => $sequence++,
					'raw'  => $raw,
				);
				self::check_event_count( count( $normalized ) + count( $tempos ) + count( $signatures ) );
			}
			unset( $midi['events'] );

			$tempos = array_values( $tempos );
			$signatures = array_values( $signatures );
			$normalized = self::apply_cc7_policy( $normalized, $cc7_policy );

			$initial_mpqn = self::DEFAULT_MPQN;
			foreach ( $tempos as $tempo ) {
				if ( 0 === $tempo['tick'] ) {
					$initial_mpqn = $tempo['mpqn'];
				}
			}
			// Zero is Yamaha's 117 BPM sentinel, so a newly encoded base must be >= 30.
			$base_bpm = max( 30, min( 284, self::round_ratio_even( 60000000, $initial_mpqn ) ) );
			if ( null !== $hints['header'] ) {
				$tempo_byte = ord( $hints['header'][ 'fil' === $hints['variant'] ? 0x33 : 0x24 ] );
				$base_bpm = $tempo_byte ? $tempo_byte + 29 : self::ESEQ_DEFAULT_BPM;
			}
			// A restored base may differ even when the MIDI has no explicit tempo.
			if ( empty( $tempos ) || 0 !== $tempos[0]['tick'] ) {
				array_unshift( $tempos, array( 'tick' => 0, 'seq' => 1, 'mpqn' => self::DEFAULT_MPQN ) );
			}

			if ( ! empty( $titles ) ) {
				/* MIDI text bytes are Latin-1 in the APS reference, so retain them verbatim. */
				$title = $titles[0];
			} else {
				$title = pathinfo( basename( $filename_hint ), PATHINFO_FILENAME );
				if ( '' === trim( $title ) ) {
					$title = 'Untitled';
				}
				$title = self::utf8_to_latin1( $title );
			}

			$last_tick = self::rescale_tick( $midi['end_tick'], $division );
			foreach ( array( $normalized, $tempos, $signatures ) as $group ) {
				if ( ! empty( $group ) ) {
					$last = $group[ count( $group ) - 1 ];
					$last_tick = max( $last_tick, $last['tick'] );
				}
			}
			self::validate_tick( $last_tick );

			$playback_flags = self::analyze_playback_flags( $normalized );
			$first_real_tick = null;
			$first_note_tick = null;
			$last_real_tick  = null;
			foreach ( $normalized as $event ) {
				$raw = $event['raw'];
				if ( '' === $raw ) {
					continue;
				}
				$status = ord( $raw[0] );
				$high   = $status & 0xF0;
				if ( null === $first_real_tick ) {
					$first_real_tick = $event['tick'];
				}
				$last_real_tick = $event['tick'];
				if ( 0x90 === $high && strlen( $raw ) >= 3 && ord( $raw[2] ) > 0 && null === $first_note_tick ) {
					$first_note_tick = $event['tick'];
				}
			}
			$delay_before = null !== $first_note_tick ? $first_note_tick : ( null !== $first_real_tick ? $first_real_tick : 0 );
			$delay_after  = null !== $last_real_tick ? max( 0, $last_tick - $last_real_tick ) : 0;

			$combined = $normalized;
			unset( $normalized );
			$combined[] = array(
				'tick'  => 0,
				'seq'   => 0,
				'raw'   => "\xF1\x00",
			);
			self::append_time_signature_markers( $combined, $signatures, $last_tick );

			foreach ( $tempos as $tempo ) {
				$factor = self::round_ratio_even( intdiv( 60000000, $base_bpm ) * 1000, $tempo['mpqn'] );
				if ( $factor < 1 || $factor > self::ESEQ_DELAY_MAX ) {
					$boundary = max( 1, min( self::ESEQ_DELAY_MAX, $factor ) );
					// Truncation of a valid maximum FB can round its inverse up by one.
					if ( intdiv( intdiv( 60000000, $base_bpm ) * 1000, $boundary ) !== $tempo['mpqn'] ) {
						throw new APS_EMC_Conversion_Exception( 'The MIDI tempo is outside the E-SEQ relative-tempo range for this header.' );
					}
					$factor = $boundary;
				}
				if ( 0 === $tempo['tick'] && 1000 === $factor ) {
					continue;
				}
				$combined[] = array(
					'tick'  => $tempo['tick'],
					'seq'   => $tempo['seq'],
					'raw'   => "\xFB" . self::encode_eseq_14( $factor ),
				);
			}

			self::check_event_count( count( $combined ) );
			usort( $combined, array( __CLASS__, 'compare_tick_seq' ) );

			$stream        = '';
			$previous_tick = 0;
			$first         = true;
			$sysex_open    = false;
			foreach ( $combined as $event ) {
				$raw = $event['raw'];
				if ( $sysex_open && "\xF7" !== $raw[0] ) {
					if ( 1 === $event['seq'] && "\xF9" === $raw[0] ) {
						continue; // A generated barline inside SysEx is never transmitted.
					}
					throw new APS_EMC_Conversion_Exception( 'Cannot preserve an event interleaved with MIDI SysEx continuation packets.' );
				}
				if ( $first ) {
					$first = false;
				} else {
					$delta = $event['tick'] - $previous_tick;
					if ( $delta < 0 ) {
						throw new APS_EMC_Conversion_Exception( 'E-SEQ output events are out of order.' );
					}
					self::append_bounded( $stream, self::encode_eseq_delta( $delta, false ) );
				}
				self::append_bounded( $stream, "\xF7" === $raw[0] ? substr( $raw, 1 ) : $raw );
				if ( "\xF0" === $raw[0] || "\xF7" === $raw[0] ) {
					$sysex_open = strlen( $raw ) < 2 || "\xF7" !== substr( $raw, -1 );
				}
				$previous_tick = $event['tick'];
			}

			if ( $last_tick > $previous_tick ) {
				self::append_bounded( $stream, self::encode_eseq_delta( $last_tick - $previous_tick, true ) );
				$previous_tick = $last_tick;
			}
			self::append_bounded( $stream, "\xF2" );
			unset( $combined );

			if ( 'mda' === $container ) {
				$header = self::build_mda_header( strlen( $stream ), $base_bpm, $filename_hint );
				$header = self::restore_eseq_header( $header, $hints, strlen( $stream ), $title, $titles, $filename_hint, $playback_flags, ! empty( $controllers ) );
				$output = $header . $stream;
				self::validate_output_size( $output );
				return $output;
			}

			$header = self::build_fil_header(
				strlen( $stream ),
				$base_bpm,
				$title,
				$filename_hint,
				$signatures,
				$previous_tick,
				$delay_before,
				$delay_after,
				$playback_flags
			);
			$header = self::restore_eseq_header( $header, $hints, strlen( $stream ), $title, $titles, $filename_hint, $playback_flags, ! empty( $controllers ) );
			$output = $header . $stream;
			$remainder = strlen( $output ) % 2048;
			if ( 0 !== $remainder ) {
				self::append_bounded( $output, str_repeat( self::ESEQ_PADDING_BYTE, 2048 - $remainder ) );
			}
			self::validate_output_size( $output );
			return $output;
		}

		/** Read only known, bounded APS archive records; uploaded text is untrusted. */
		private static function eseq_midi_hints( array $events, string $container ): array {
			$hint = array( 'origin' => false, 'header' => null, 'variant' => null, 'blank' => false );
			$slice = null;
			$source_variant = null;
			foreach ( $events as $event ) {
				$raw = $event['raw'];
				if ( "\xFF" !== $raw[0] || ! in_array( ord( $raw[1] ), array( 1, 3 ), true ) ) {
					continue;
				}
				$text = trim( self::midi_event_payload( $raw, 2 ) );
				if ( self::CONVERSION_TEXT === $text ) {
					$hint['origin'] = true;
				}
				if ( 0 === strpos( $text, 'APS-ESEQ-TIMING ' ) ) {
					$hint['origin'] = true;
					$hint['blank'] = 1 === preg_match( '/(?:^|\s)source_title_blank=1(?:\s|$)/', $text );
				}
				if ( 0 !== strpos( $text, 'APS-ESEQ-HEADER ' ) || strlen( $text ) > 2048 ) {
					continue;
				}
				if ( ! isset( $hint['source_note_mask'] ) && preg_match( '/(?:^|\s)source_note_mask=([a-fA-F0-9]{4})(?:\s|$)/', $text, $match ) ) {
					$hint['source_note_mask'] = hexdec( $match[1] );
				}
				if ( null === $slice && preg_match( '/(?:^|\s)slice27_77=([a-fA-F0-9]{160})(?:\s|$)/', $text, $match ) ) {
					$slice = hex2bin( $match[1] );
				}
				if ( null === $hint['header'] && preg_match( '/(?:^|\s)prefix00_stream=([a-fA-F0-9]+)(?:\s|$)/', $text, $match ) ) {
					$hex = $match[1];
					if ( ! in_array( strlen( $hex ), array( 0x57 * 2, 0x77 * 2, 0x200 * 2 ), true ) ) {
						continue;
					}
					$header = hex2bin( $hex );
					if ( "\xFE" !== $header[0] || self::ESEQ_SIGNATURE !== substr( $header, 7, 8 ) ) {
						continue;
					}
					$variant = null;
					if ( self::is_q11( $header ) && self::Q11_STREAM_START === strlen( $header ) ) {
						$variant = 'q11';
					} elseif ( self::MDA_HEADER_SIZE === strlen( $header ) ) {
						// Older MDA archives included the first 32 bytes of music in a FIL slice.
						// Never restore those as header fields, even for filename-detected MDA.
						$source_variant = 'mda';
						$hint['origin'] = true;
						if ( self::MDA_PREFIX !== substr( $header, 0, 7 ) || self::MDA_CONSTANTS !== substr( $header, 0x17, 8 ) ) {
							continue;
						}
						$variant = 'mda';
					} elseif ( self::ESEQ_HEADER_SIZE === strlen( $header ) && ! self::is_q11( $header ) && 0x40 === ord( $header[0x19] ) && 0x50 === self::read_u32_le( $header, 0x1B ) ) {
						$variant = 'fil';
					}
					if ( null !== $variant ) {
						$source_variant = $variant;
						$hint['origin'] = true;
						if ( ( 'mda' === $container ) === ( 'mda' === $variant ) ) {
							$hint['header'] = $header;
							$hint['variant'] = $variant;
						}
					}
				}
			}
			if ( null !== $slice ) {
				$hint['origin'] = true;
				if ( null === $hint['header'] && 'fil' === $container && ( null === $source_variant || 'fil' === $source_variant ) ) {
					$hint['header'] = self::fil_template();
					self::replace_bytes( $hint['header'], 0x27, $slice );
					$hint['variant'] = 'fil';
				}
			}
			return $hint;
		}

		private static function restore_eseq_header( string $generated, array $hints, int $stream_length, string $title, array $titles, string $filename, array $flags, bool $routed ): string {
			if ( null === $hints['header'] ) {
				return $generated;
			}
			$header = $hints['header'];
			$used_length = strlen( $header ) + $stream_length;
			// Retain opaque source fields, including firmware flags and factory timing
			// bookkeeping. Refresh note routing only when the performance was edited.
			if ( 'mda' === $hints['variant'] ) {
				self::replace_bytes( $header, 0x1F, self::pack_u32_le( $used_length ) );
			} else {
				self::replace_bytes( $header, 3, self::pack_u32_le( $used_length ) );
				self::replace_bytes( $header, 0x1F, self::pack_u32_le( 'q11' === $hints['variant'] ? $used_length : $stream_length ) );
				$original_title = self::decode_eseq_title( substr( $header, 0x57, 32 ) );
				if ( ! empty( $titles ) && $title !== $original_title && ! ( $hints['blank'] && 'Yamaha File' === trim( $title ) ) ) {
					self::replace_bytes( $header, 0x57, self::encode_eseq_title( $title ) );
				}
				if ( 'fil' === $hints['variant'] ) {
					if ( $routed && $flags['pedal'] && 0 === ord( $header[0x51] ) ) {
						$header[0x51] = "\x01";
					}
					$original_mask = $hints['source_note_mask'] ?? ( ord( $header[0x54] ) | ( ord( $header[0x55] ) << 8 ) );
					if ( $original_mask !== $flags['notes'] ) {
						self::replace_bytes( $header, 0x54, self::pack_u16_le( $flags['notes'] ) );
					}
				}
			}
			if ( '' !== $filename ) {
				self::replace_bytes( $header, 0x27, self::sanitize_filename_key( $filename ) );
			}
			return $header;
		}

		private static function analyze_playback_flags( array $events ): array {
			$flags = array( 'notes' => 0, 'pedal' => false, 'xg' => false );
			$prefix = null;
			foreach ( $events as $event ) {
				$raw = $event['raw'];
				if ( '' === $raw ) {
					continue;
				}
				$status = ord( $raw[0] );
				if ( 0xF0 === $status || 0xF7 === $status ) {
					if ( 0xF0 === $status ) {
						$prefix = '';
					}
					if ( null !== $prefix ) {
						$complete = strlen( $raw ) > 1 && "\xF7" === substr( $raw, -1 );
						$body = $complete ? substr( $raw, 1, -1 ) : substr( $raw, 1 );
						$prefix .= substr( $body, 0, 6 - strlen( $prefix ) );
						if ( $complete ) {
							$flags['xg'] = $flags['xg'] || ( 6 === strlen( $prefix ) && "\x43" === $prefix[0] && 0x10 === ( ord( $prefix[1] ) & 0xF0 ) && "\x4C\x00\x00\x7E" === substr( $prefix, 2 ) );
							$prefix = null;
						}
					}
				} elseif ( strlen( $raw ) === 3 ) {
					if ( $status >= 0x80 && $status <= 0x9F ) {
						$flags['notes'] |= 1 << ( $status & 0x0F );
					} elseif ( 0xB2 === $status && in_array( ord( $raw[1] ), array( 64, 67 ), true ) ) {
						$flags['pedal'] = true;
					}
				}
			}
			$flags['pedal'] = $flags['pedal'] && ! ( $flags['notes'] & 4 );
			return $flags;
		}

		private static function write_playback_flags( string &$header, array $flags ): void {
			$header[0x45] = chr( (int) $flags['xg'] );
			$header[0x51] = chr( (int) $flags['pedal'] );
			self::replace_bytes( $header, 0x54, self::pack_u16_le( $flags['notes'] ) );
		}

		private static function yamaha_pedal_controllers( array $events ): array {
			$continuous = array();
			$occupied = array();
			foreach ( $events as $event ) {
				$raw = $event['raw'];
				if ( 3 !== strlen( $raw ) ) {
					continue;
				}
				if ( "\x82" === $raw[0] || "\x92" === $raw[0] ) {
					return array();
				}
				$controller = ord( $raw[1] );
				if ( ! in_array( $controller, array( 64, 67 ), true ) ) {
					continue;
				}
				if ( "\xB0" === $raw[0] && ord( $raw[2] ) > 0 && ord( $raw[2] ) < 127 ) {
					$continuous[ $controller ] = true;
				} elseif ( "\xB2" === $raw[0] ) {
					$occupied[ $controller ] = true;
				}
			}
			return array_diff_key( $continuous, $occupied );
		}

		/** Recognize complete GM, GM2, GS and XG resets, including multi-packet SysEx. */
		private static function observe_pedal_reset( string $raw, array &$state ): void {
			$payload = self::midi_event_payload( $raw, 1 );
			// Eleven bytes suffice to distinguish an oversized dump from the longest valid reset.
			$prefix = $state['sysex'] ?? '';
			$state['sysex'] = $prefix . substr( $payload, 0, 11 - strlen( $prefix ) );
			if ( "\xF7" !== substr( $payload, -1 ) ) {
				return;
			}
			$reset = $state['sysex'];
			unset( $state['sysex'] );
			// Data bytes and the terminator have already passed SysEx validation.
			$gm = 5 === strlen( $reset ) && "\x7E" === $reset[0] && "\x09" === $reset[2]
				&& ( "\x01" === $reset[3] || "\x03" === $reset[3] );
			$gs = 10 === strlen( $reset ) && "\x41" === $reset[0] && ord( $reset[1] ) < 0x20
				&& "\x42\x12\x40\x00\x7F\x00\x41\xF7" === substr( $reset, 2 );
			$xg = 8 === strlen( $reset ) && "\x43" === $reset[0] && 0x10 === ( ord( $reset[1] ) & 0xF0 )
				&& "\x4C\x00\x00\x7E\x00\xF7" === substr( $reset, 2 );
			if ( $gm || $gs || $xg ) {
				$state = array();
			}
		}

		private static function pedal_messages( string $raw, array $controllers, array &$state ): array {
			if ( $controllers && 3 === strlen( $raw ) && "\x79" === $raw[1] ) {
				if ( "\xB0" === $raw[0] ) {
					// CC121 affects channel 1 only. Release just the active synthesized lanes on 3.
					$messages = array( $raw );
					foreach ( array( 64, 67 ) as $controller ) {
						if ( ! empty( $state['detail'][ $controller ] ) ) {
							$messages[] = "\xB2" . chr( $controller ) . "\x00";
						}
					}
					$state = array();
					return $messages;
				}
				if ( "\xB2" === $raw[0] ) {
					unset( $state['detail'] ); // Channel 1's binary layer is still active.
				}
			}
			if ( 3 !== strlen( $raw ) || "\xB0" !== $raw[0] || ! isset( $controllers[ ord( $raw[1] ) ] ) ) {
				return array( $raw );
			}
			$controller = ord( $raw[1] );
			$value = ord( $raw[2] );
			$before = $state['raw'][ $controller ] ?? 0;
			$low = 64 === $controller ? 82 : 61;
			$high = 64 === $controller ? 84 : 64;
			$messages = array();
			if ( $value >= $high && $before < $high ) {
				$messages[] = "\xB0" . $raw[1] . "\x7F";
			} elseif ( $value < $low && $before >= $low ) {
				$messages[] = "\xB0" . $raw[1] . "\x00";
			}
			if ( $value !== ( $state['detail'][ $controller ] ?? 0 ) ) {
				$messages[] = "\xB2" . substr( $raw, 1 );
			}
			$state['raw'][ $controller ] = $value;
			$state['detail'][ $controller ] = $value;
			return $messages;
		}

		private static function route_yamaha_pedals( array $events, array $controllers ): array {
			$out = array();
			$previous = array();
			foreach ( $events as $event ) {
				if ( "\xF0" === $event['raw'][0] || "\xF7" === $event['raw'][0] ) {
					self::observe_pedal_reset( $event['raw'], $previous );
				}
				foreach ( self::pedal_messages( $event['raw'], $controllers, $previous ) as $raw ) {
					$copy = $event;
					if ( $raw !== $event['raw'] ) {
						$copy['raw'] = $raw;
					}
					$out[] = $copy;
					self::check_event_count( count( $out ) );
				}
			}
			return $out;
		}

		/** MID2ESEQ 2.01 clock and scheduler, with optional Yamaha pedal companions. */
		private static function write_legacy_eseq( array $midi, string $filename, string $cc7_policy, array $controllers, bool $yamaha_flags ): string {
			$events = self::apply_cc7_policy( $midi['events'], $cc7_policy );
			$elapsed = 0;
			$previous_tick = 0;
			$mpqn = self::DEFAULT_MPQN;
			$output_tick = 0;
			$crowded = 0;
			$first_output = true;
			$first_onset = true;
			$highest_note_channel = 0;
			$title = null;
			$stream = "\xF1\x00";
			$previous_pedals = array();
			$flag_events = array();
			foreach ( $events as $event ) {
				$elapsed += ( $event['tick'] - $previous_tick ) * $mpqn;
				$previous_tick = $event['tick'];
				$raw = $event['raw'];
				$status = ord( $raw[0] );
				if ( 0xFF === $status ) {
					$type = ord( $raw[1] );
					$payload = self::midi_event_payload( $raw, 2 );
					if ( 0x51 === $type ) {
						$mpqn = ord( $payload[0] ) * 65536 + ord( $payload[1] ) * 256 + ord( $payload[2] );
						continue;
					}
					if ( 0x03 === $type && null === $title && '' !== trim( $payload ) ) {
						$title = substr( $payload, 0, 32 );
					}
					if ( 0x20 !== $type ) {
						continue;
					}
					$raw = "\xFF" . $payload;
				} elseif ( 0xF0 === $status || 0xF7 === $status ) {
					if ( $controllers ) {
						self::observe_pedal_reset( $raw, $previous_pedals );
					}
					$raw = chr( $status ) . self::midi_event_payload( $raw, 1 );
				}
				$high = $status & 0xF0;
				$note_on = 0x90 === $high && ord( $raw[2] ) > 0;
				$pedal_on = 0xB0 === $high && in_array( ord( $raw[1] ), array( 64, 67 ), true ) && ord( $raw[2] ) > 0;
				if ( $first_output ) {
					$elapsed = 0;
					$first_output = false;
				}
				if ( $first_onset && ( $note_on || $pedal_on ) ) {
					$elapsed = max( $elapsed, 1000000 * $midi['division'] );
					$first_onset = false;
				}
				if ( $note_on ) {
					$highest_note_channel = max( $highest_note_channel, $status & 0x0F );
				}
				$microseconds = intdiv( $elapsed, $midi['division'] );
				// Divide before multiplication to avoid overflowing 64-bit integers on hostile input.
				$desired = intdiv( $microseconds, 60000000 ) * 44928 + intdiv( ( $microseconds % 60000000 ) * 44928, 60000000 );
				self::validate_tick( $desired );
				$delay = $desired > $output_tick ? $desired - $output_tick : ++$crowded;
				if ( $delay >= 3 ) {
					$crowded = 0;
					$output_tick += $delay;
					self::validate_tick( $output_tick );
					self::append_bounded( $stream, self::encode_eseq_delta( $delay, false ) );
				}
				foreach ( self::pedal_messages( $raw, $controllers, $previous_pedals ) as $message ) {
					self::append_bounded( $stream, 0xF7 === $status ? substr( $message, 1 ) : $message );
					$flag_events[] = array( 'raw' => $message );
					self::check_event_count( count( $flag_events ) );
				}
			}
			$output_tick += 1498;
			self::validate_tick( $output_tick );
			self::append_bounded( $stream, "\xF4\x5A\x0B\xF2" );
			$header = self::fil_template();
			$used = strlen( $header ) + strlen( $stream );
			self::replace_bytes( $header, 3, self::pack_u32_le( $used ) );
			self::replace_bytes( $header, 0x1F, self::pack_u32_le( strlen( $stream ) ) );
			$header[0x24] = $header[0x33] = "\x58";
			self::replace_bytes( $header, 0x27, substr( self::sanitize_filename_key( $filename ), 0, 8 ) . 'FIL' );
			self::replace_bytes( $header, 0x37, self::pack_u32_le( $output_tick ) );
			self::replace_bytes( $header, 0x41, self::pack_u16_be( ( $used - 1 ) & 0x7FF ) );
			$header[0x50] = chr( min( $highest_note_channel, 2 ) );
			if ( null === $title ) {
				$title = self::utf8_to_latin1( pathinfo( basename( $filename ), PATHINFO_FILENAME ) );
				$title = '' === trim( $title ) ? 'Untitled' : $title;
			}
			self::replace_bytes( $header, 0x57, self::encode_eseq_title( $title ) );
			if ( $yamaha_flags ) {
				self::write_playback_flags( $header, self::analyze_playback_flags( $flag_events ) );
			}
			$output = $header . $stream;
			self::validate_output_size( $output );
			return $output;
		}

		private static function midi_event_payload( string $raw, int $length_offset ): string {
			$position = $length_offset;
			$length   = self::read_vlq( $raw, $position, strlen( $raw ) );
			if ( $length > strlen( $raw ) - $position || $position + $length !== strlen( $raw ) ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI event payload length is malformed.' );
			}
			return substr( $raw, $position, $length );
		}

		private static function rescale_tick( int $tick, int $source_division ): int {
			if ( $tick < 0 || $source_division <= 0 ) {
				throw new APS_EMC_Conversion_Exception( 'Cannot rescale an invalid MIDI tick.' );
			}
			if ( self::ESEQ_DIVISION === $source_division ) {
				self::validate_tick( $tick );
				return $tick;
			}
			$scaled = self::round_ratio_even( $tick * self::ESEQ_DIVISION, $source_division );
			self::validate_tick( $scaled );
			return $scaled;
		}

		/** Preflight all meter segments before expanding their non-overlapping barlines. */
		private static function append_time_signature_markers( array &$combined, array $signatures, int $last_tick ): void {
			$total = 0;
			$segments = array();
			foreach ( $signatures as $index => $signature ) {
				$stop = $signatures[ $index + 1 ]['tick'] ?? $last_tick;
				$measure = self::round_ratio_even( self::ESEQ_DIVISION * $signature['numerator'] * 4, 1 << $signature['power'] );
				$count = max( 1, intdiv( $stop - $signature['tick'] + $measure - 1, $measure ) );
				$total += $count;
				if ( $total > self::MAX_MARKERS ) {
					throw new APS_EMC_Conversion_Exception( 'The MIDI time-signature map would generate more than 50,000 E-SEQ bar markers.' );
				}
				$segments[] = array( $measure, $count );
			}
			self::check_event_count( count( $combined ) + $total );
			foreach ( $segments as $index => $segment ) {
				list( $measure, $count ) = $segment;
				$signature = $signatures[ $index ];
				$raw = "\xF9" . chr( $signature['numerator'] ) . chr( $signature['power'] );
				for ( $i = 0; $i < $count; ++$i ) {
					$combined[] = array(
						'tick' => $signature['tick'] + $i * $measure,
						'seq'  => $i ? 1 : $signature['seq'],
						'raw'  => $raw,
					);
				}
			}
		}

		private static function encode_eseq_delta( int $delta, bool $prefer_long ): string {
			if ( $delta < 0 || $delta > self::MAX_TICK ) {
				throw new APS_EMC_Conversion_Exception( 'An E-SEQ event delay is out of range.' );
			}
			if ( $prefer_long && $delta > 0 && $delta <= self::ESEQ_DELAY_MAX ) {
				return "\xF4" . self::encode_eseq_14( $delta );
			}

			$out       = '';
			$remaining = $delta;
			while ( $remaining > 0 ) {
				if ( $prefer_long && $remaining <= self::ESEQ_DELAY_MAX ) {
					self::append_bounded( $out, "\xF4" . self::encode_eseq_14( $remaining ) );
					break;
				}
				if ( $remaining <= 0x7F ) {
					self::append_bounded( $out, "\xF3" . chr( $remaining ) );
					break;
				}
				$chunk = min( $remaining, self::ESEQ_DELAY_MAX );
				if ( $prefer_long && $remaining - $chunk > 0 && $remaining - $chunk <= 0x7F ) {
					$chunk = max( 1, $remaining - 0x80 );
				}
				self::append_bounded( $out, "\xF4" . self::encode_eseq_14( $chunk ) );
				$remaining -= $chunk;
			}
			return $out;
		}

		private static function build_fil_header(
			int $stream_length,
			int $base_bpm,
			string $title,
			string $filename_hint,
			array $markers,
			int $end_tick,
			int $delay_before,
			int $delay_after,
			array $playback_flags
		): string {
			$used_length = self::ESEQ_HEADER_SIZE + $stream_length;
			if ( $used_length > 0xFFFFFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ output is too large for its 32-bit length fields.' );
			}

			$numerator = 4;
			$power = 2;
			foreach ( $markers as $marker ) {
				if ( 0 === $marker['tick'] ) {
					$numerator = $marker['numerator'];
					$power = $marker['power'];
				}
			}
			$denominator = min( 255, 1 << max( 0, min( 7, $power ) ) );

			$header = self::fil_template();
			self::replace_bytes( $header, 3, self::pack_u32_le( $used_length ) );
			self::replace_bytes( $header, 0x1F, self::pack_u32_le( $stream_length ) );
			self::replace_bytes( $header, 0x24, chr( max( 0, min( 255, $base_bpm - 29 ) ) ) );
			self::replace_bytes( $header, 0x27, self::sanitize_filename_key( '' !== $filename_hint ? $filename_hint : 'PIANO000.FIL' ) );
			self::replace_bytes( $header, 0x33, chr( max( 0, min( 255, $base_bpm - 29 ) ) ) );
			self::replace_bytes( $header, 0x34, chr( max( 1, min( 255, $numerator ) ) ) . chr( $denominator ) );
			self::replace_bytes( $header, 0x37, self::pack_u32_le( max( 0, min( 0xFFFFFFFF, $end_tick ) ) ) );
			self::replace_bytes( $header, 0x3B, self::pack_u16_le( max( 0, min( 0xFFFF, $delay_before ) ) ) );
			self::replace_bytes( $header, 0x3F, self::pack_u16_le( max( 0, min( 0xFFFF, $delay_after ) ) ) );
			self::write_playback_flags( $header, $playback_flags );
			self::replace_bytes( $header, 0x57, self::encode_eseq_title( $title ) );
			return $header;
		}

		private static function build_mda_header( int $stream_length, int $base_bpm, string $filename_hint ): string {
			$used_length = self::MDA_HEADER_SIZE + $stream_length;
			if ( $used_length > 0xFFFFFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'The MDA output is too large for its 32-bit length field.' );
			}
			$header = str_repeat( "\x00", self::MDA_HEADER_SIZE );
			self::replace_bytes( $header, 0, self::MDA_PREFIX );
			self::replace_bytes( $header, 7, self::ESEQ_SIGNATURE );
			self::replace_bytes( $header, 0x0F, str_repeat( ' ', 8 ) );
			self::replace_bytes( $header, 0x17, self::MDA_CONSTANTS );
			self::replace_bytes( $header, 0x1F, self::pack_u32_le( $used_length ) );
			self::replace_bytes( $header, 0x24, chr( max( 0, min( 255, $base_bpm - 29 ) ) ) );
			self::replace_bytes( $header, 0x27, self::sanitize_filename_key( '' !== $filename_hint ? $filename_hint : 'CLP_01.MDA' ) );
			self::replace_bytes( $header, 0x33, "\x0B" );
			self::replace_bytes( $header, 0x39, "\x03\x80" );
			return $header;
		}

		private static function fil_template(): string {
			$header = str_repeat( "\x00", self::ESEQ_HEADER_SIZE );
			self::replace_bytes( $header, 0, "\xFE" );
			self::replace_bytes( $header, 7, self::ESEQ_SIGNATURE );
			self::replace_bytes( $header, 0x17, "\x80\x00\x40\x00\x50\x00\x00\x00" );
			self::replace_bytes( $header, 0x23, "\x01" );
			self::replace_bytes( $header, 0x34, "\x04\x04" );
			self::replace_bytes( $header, 0x43, "\x00\x77\x00\x00" );
			self::replace_bytes( $header, 0x47, "\x10\x7F\x00\x00\x41\x01\x00\x00\x80\x00" );
			return $header;
		}

		private static function sanitize_filename_key( string $filename ): string {
			$filename = str_replace( '\\', '/', $filename );
			$filename = basename( $filename );
			$stem     = pathinfo( $filename, PATHINFO_FILENAME );
			$extension = pathinfo( $filename, PATHINFO_EXTENSION );
			if ( '' === $stem ) {
				$stem = 'PIANO000';
			}
			if ( '' === $extension ) {
				$extension = 'FIL';
			}

			$clean = static function ( string $value ): string {
				$value = strtoupper( $value );
				$out   = '';
				$utf8  = 1 === preg_match( '//u', $value );
				for ( $i = 0, $length = strlen( $value ); $i < $length; ++$i ) {
					$code = ord( $value[ $i ] );
					if ( $code >= 0x20 && $code <= 0x7E ) {
						$out .= $value[ $i ];
						continue;
					}

					$out .= '_';
					if ( $utf8 && $code >= 0xC2 ) {
						$i += $code <= 0xDF ? 1 : ( $code <= 0xEF ? 2 : 3 );
					}
				}
				return $out;
			};

			return str_pad( substr( $clean( $stem ), 0, 8 ), 8, ' ' )
				. str_pad( substr( $clean( $extension ), 0, 3 ), 3, ' ' );
		}

		private static function encode_eseq_title( string $title ): string {
			return str_pad( substr( $title, 0, 32 ), 32, ' ' );
		}

		/**
		 * Encode a WordPress/UTF-8 filename title like Python's
		 * encode( 'latin1', errors='replace' ). MIDI meta-event title bytes do
		 * not use this path because the reference treats those bytes as Latin-1
		 * already and therefore preserves them one-for-one.
		 */
		private static function utf8_to_latin1( string $text ): string {
			if ( 1 !== preg_match( '//u', $text ) ) {
				return $text;
			}

			$output = '';
			$length = strlen( $text );
			for ( $index = 0; $index < $length; ++$index ) {
				$first = ord( $text[ $index ] );
				if ( $first <= 0x7F ) {
					$output .= $text[ $index ];
					continue;
				}

				if ( $first >= 0xC2 && $first <= 0xDF ) {
					$second = ord( $text[ ++$index ] );
					$code   = ( ( $first & 0x1F ) << 6 ) | ( $second & 0x3F );
					$output .= $code <= 0xFF ? chr( $code ) : '?';
					continue;
				}

				if ( $first >= 0xE0 && $first <= 0xEF ) {
					$index += 2;
					$output .= '?';
					continue;
				}

				/* Valid four-byte UTF-8 sequences are always outside Latin-1. */
				$index += 3;
				$output .= '?';
			}

			return $output;
		}
	}
}
