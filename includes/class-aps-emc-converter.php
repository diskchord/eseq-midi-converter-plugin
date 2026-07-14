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
		public static function eseq_to_midi( string $bytes, string $filename = '', string $cc7_policy = 'playback_fix_100' ): string {
			self::validate_input_size( $bytes );
			self::validate_cc7_policy( $cc7_policy );

			if ( 'eseq_to_midi' !== self::detect_direction( $bytes, $filename ) ) {
				throw new APS_EMC_Conversion_Exception( 'Expected a Yamaha E-SEQ song file.' );
			}

			$parsed = self::parse_eseq( $bytes, $filename );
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
				$first_signature = $parsed['signatures'][0];
				self::push_track_event(
					$track,
					0,
					$seq,
					self::midi_time_signature_event( $first_signature['numerator'], $first_signature['power'] )
				);
			}
			self::push_track_event( $track, 0, $seq, "\xFF\x59\x02\x00\x00" );

			$title = trim( $parsed['title'] );
			if ( '' === $title && 'mda' === $parsed['variant'] ) {
				$portable_name = str_replace( '\\', '/', $filename );
				$title         = trim( pathinfo( basename( $portable_name ), PATHINFO_FILENAME ) );
			}
			if ( '' === $title ) {
				$title = 'Yamaha File';
			}
			self::push_track_event( $track, 0, $seq, self::midi_text_event( 0x03, $title ) );
			self::push_track_event( $track, 0, $seq, self::midi_text_event( 0x01, self::CONVERSION_TEXT ) );

			$seen_tempos = array();
			foreach ( $parsed['tempos'] as $tempo ) {
				if ( 0 === $tempo['tick'] ) {
					continue;
				}
				$key = $tempo['tick'] . ':' . $tempo['mpqn'];
				if ( isset( $seen_tempos[ $key ] ) ) {
					continue;
				}
				$seen_tempos[ $key ] = true;
				self::push_track_event( $track, $tempo['tick'], $seq, self::midi_tempo_event( $tempo['mpqn'] ) );
			}

			$seen_signatures = array();
			foreach ( $parsed['signatures'] as $signature ) {
				if ( 0 === $signature['tick'] ) {
					continue;
				}
				$key = $signature['tick'] . ':' . $signature['numerator'] . ':' . $signature['power'];
				if ( isset( $seen_signatures[ $key ] ) ) {
					continue;
				}
				$seen_signatures[ $key ] = true;
				self::push_track_event(
					$track,
					$signature['tick'],
					$seq,
					self::midi_time_signature_event( $signature['numerator'], $signature['power'] )
				);
			}

			foreach ( $events as $event ) {
				$raw = $event['raw'];
				if ( "\xF0" === $raw[0] || "\xF7" === $raw[0] ) {
					$raw = $raw[0] . self::encode_vlq( strlen( $raw ) - 1 ) . substr( $raw, 1 );
				}
				self::push_track_event( $track, $event['tick'], $seq, $raw );
			}
			unset( $events );

			usort( $track, array( __CLASS__, 'compare_tick_seq' ) );
			$track_bytes = self::build_midi_track( $track, $parsed['end_tick'] );
			$output      = 'MThd' . self::pack_u32_be( 6 ) . self::pack_u16_be( 0 ) . self::pack_u16_be( 1 ) . self::pack_u16_be( self::ESEQ_DIVISION );
			$output     .= 'MTrk' . self::pack_u32_be( strlen( $track_bytes ) ) . $track_bytes;
			self::validate_output_size( $output );
			return $output;
		}

		/**
		 * Convert SMF0/SMF1 MIDI to a normal Disklavier FIL or Clavinova MDA.
		 */
		public static function midi_to_eseq( string $bytes, string $filename_hint = '', string $container = 'fil', string $cc7_policy = 'preserve' ): string {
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

			$midi = self::parse_midi( $bytes );
			return self::write_eseq_from_midi( $midi, $filename_hint, $container, $cc7_policy );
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
			if ( ! in_array( $policy, array( 'preserve', 'warn_only', 'playback_fix_100', 'playback_fix_127', 'drop_early_cc7_zero' ), true ) ) {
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
			if ( $strong_header ) {
				return true;
			}

			return 'mda' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) )
				&& strlen( $data ) >= 0x5A
				&& "\xF1\x00\xF9" === substr( $data, self::MDA_HEADER_SIZE, 3 );
		}

		private static function parse_eseq( string $data, string $filename ): array {
			$length = strlen( $data );
			if ( $length < self::MDA_HEADER_SIZE + 1 ) {
				throw new APS_EMC_Conversion_Exception( 'The file is too small to be a valid Yamaha E-SEQ song.' );
			}
			if ( 0xFE !== self::byte_at( $data, 0 ) || self::ESEQ_SIGNATURE !== substr( $data, 7, 8 ) ) {
				throw new APS_EMC_Conversion_Exception( 'The Yamaha COM-ESEQ header is missing or invalid.' );
			}

			$is_mda = self::is_mda( $data, $filename );
			$is_q11 = ! $is_mda && self::is_q11( $data );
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
			$stream_end = $length;
			if ( $is_mda ) {
				$declared_used = self::read_u32_le( $data, 0x1F );
				if ( 0 !== $declared_used ) {
					if ( $declared_used <= $stream_start || $declared_used > $length ) {
						throw new APS_EMC_Conversion_Exception( 'The MDA used-length field is outside the uploaded file.' );
					}
					$stream_end = $declared_used;
				}
			} elseif ( ! $is_q11 ) {
				$declared_stream = self::read_u32_le( $data, 0x1F );
				if ( 0 !== $declared_stream ) {
					if ( $declared_stream > $length - $stream_start ) {
						throw new APS_EMC_Conversion_Exception( 'The FIL event-stream length exceeds the uploaded file.' );
					}
					$stream_end = $stream_start + $declared_stream;
				}
			}

			$base_bpm  = max( 29, min( 284, self::byte_at( $data, $tempo_offset ) + 29 ) );
			$tick      = 0;
			$pos       = $stream_start;
			$events    = array();
			$tempos    = array(
				array(
					'tick' => 0,
					'mpqn' => intdiv( 60000000, $base_bpm ),
				),
			);
			$signatures    = array();
			$last_signature = null;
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
					if ( self::byte_at( $data, $pos ) >= 0x80 ) {
						throw new APS_EMC_Conversion_Exception( 'The E-SEQ start marker has an invalid payload byte.' );
					}
					++$pos;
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
					$factor = max( 1, self::decode_eseq_14( self::byte_at( $data, $pos ), self::byte_at( $data, $pos + 1 ) ) );
					$pos   += 2;
					$mpqn   = intdiv( 60000000000, $base_bpm * $factor );
					$tempos[] = array(
						'tick' => $tick,
						'mpqn' => max( 1, min( 0xFFFFFF, $mpqn ) ),
					);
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
							$signatures[] = array(
								'tick'      => $tick,
								'numerator' => $numerator,
								'power'     => $power,
							);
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

				if ( 0xF0 === $status || 0xF7 === $status ) {
					$sysex_start = $pos - 1;
					$terminator  = strpos( $data, "\xF7", $pos );
					if ( false === $terminator || $terminator >= $stream_end ) {
						throw new APS_EMC_Conversion_Exception( 'An E-SEQ SysEx event is unterminated.' );
					}
					$sysex_length = $terminator + 1 - $sysex_start;
					if ( $sysex_length > self::MAX_SYSEX_BYTES ) {
						throw new APS_EMC_Conversion_Exception( 'An E-SEQ SysEx event exceeds the 2 MiB limit.' );
					}
					$events[] = array(
						'tick' => $tick,
						'seq'  => $event_seq++,
						'raw'  => substr( $data, $sysex_start, $sysex_length ),
					);
					$pos = $terminator + 1;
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

			return array(
				'variant'   => $variant,
				'base_bpm'  => $base_bpm,
				'title'     => $title,
				'events'    => $events,
				'tempos'    => $tempos,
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
			$mpqn = max( 1, min( 0xFFFFFF, $mpqn ) );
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

		private static function compare_tick_order_seq( array $a, array $b ): int {
			if ( $a['tick'] !== $b['tick'] ) {
				return $a['tick'] <=> $b['tick'];
			}
			if ( $a['order'] !== $b['order'] ) {
				return $a['order'] <=> $b['order'];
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

			while ( $position < $length ) {
				if ( ++$chunks > self::MAX_CHUNKS ) {
					throw new APS_EMC_Conversion_Exception( 'The MIDI file contains too many chunks.' );
				}
				self::require_bytes( $position, 8, $length, 'The MIDI file has a truncated chunk header.' );
				$chunk_id     = substr( $data, $position, 4 );
				$chunk_length = self::read_u32_be( $data, $position + 4 );
				$data_start   = $position + 8;
				if ( $chunk_length > $length - $data_start ) {
					throw new APS_EMC_Conversion_Exception( 'A MIDI chunk length exceeds the uploaded file.' );
				}
				$data_end = $data_start + $chunk_length;
				if ( 'MTrk' === $chunk_id ) {
					if ( $track_index >= self::MAX_TRACKS ) {
						throw new APS_EMC_Conversion_Exception( 'The MIDI file exceeds the 256-track limit.' );
					}
					$track = self::parse_midi_track( substr( $data, $data_start, $chunk_length ) );
					$max_end = max( $max_end, $track['end_tick'] );
					foreach ( $track['events'] as $event ) {
						$merged[] = array(
							'tick'  => $event['tick'],
							'track' => $track_index,
							'order' => $event['order'],
							'raw'   => $event['raw'],
						);
					}
					self::check_event_count( count( $merged ) );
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

			usort( $merged, array( __CLASS__, 'compare_midi_merge' ) );
			return array(
				'format'   => $format,
				'division' => $division,
				'events'   => $merged,
				'end_tick' => $max_end,
			);
		}

		private static function parse_midi_track( string $track ): array {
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
						throw new APS_EMC_Conversion_Exception( 'A MIDI track uses running status before any channel status byte.' );
					}
					$status = $running_status;
				}

				if ( 0xFF === $status ) {
					if ( ! $status_from_stream ) {
						throw new APS_EMC_Conversion_Exception( 'MIDI meta events cannot use running status.' );
					}
					self::require_bytes( $position, 1, $length, 'A MIDI meta event is truncated.' );
					$type = self::byte_at( $track, $position++ );
					$length_start  = $position;
					$payload_length = self::read_vlq( $track, $position, $length );
					if ( $payload_length > $length - $position ) {
						throw new APS_EMC_Conversion_Exception( 'A MIDI meta event exceeds its track bounds.' );
					}
					$payload_end = $position + $payload_length;
					if ( 0x2F === $type ) {
						if ( 0 !== $payload_length ) {
							throw new APS_EMC_Conversion_Exception( 'The MIDI end-of-track event must have an empty payload.' );
						}
						if ( $payload_end !== $length ) {
							throw new APS_EMC_Conversion_Exception( 'A MIDI track contains data after its end-of-track event.' );
						}
						$position  = $payload_end;
						$found_eot = true;
						break;
					}

					$events[] = array(
						'tick'  => $tick,
						'order' => $order++,
						'raw'   => "\xFF" . chr( $type ) . substr( $track, $length_start, $payload_end - $length_start ),
					);
					$position = $payload_end;
					self::check_event_count( count( $events ) );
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
						'order' => $order++,
						'raw'   => chr( $status ) . substr( $track, $length_start, $payload_end - $length_start ),
					);
					$position       = $payload_end;
					$running_status = null;
					self::check_event_count( count( $events ) );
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
						'order' => $order++,
						'raw'   => $raw,
					);
					$running_status = $status;
					self::check_event_count( count( $events ) );
					continue;
				}

				throw new APS_EMC_Conversion_Exception( sprintf( 'Unsupported MIDI system status 0x%02X.', $status ) );
			}

			if ( ! $found_eot ) {
				throw new APS_EMC_Conversion_Exception( 'A MIDI track is missing its end-of-track event.' );
			}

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

		private static function write_eseq_from_midi( array $midi, string $filename_hint, string $container, string $cc7_policy ): string {
			$division   = $midi['division'];
			$normalized = array();
			$tempos     = array();
			$signatures = array();
			$titles     = array();
			$sequence   = 0;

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
						if ( 3 !== strlen( $payload ) ) {
							throw new APS_EMC_Conversion_Exception( 'A MIDI tempo event must contain exactly three payload bytes.' );
						}
						$mpqn = ord( $payload[0] ) * 65536 + ord( $payload[1] ) * 256 + ord( $payload[2] );
						if ( $mpqn <= 0 ) {
							throw new APS_EMC_Conversion_Exception( 'A MIDI tempo event cannot specify zero microseconds per quarter note.' );
						}
						$tempos[] = array(
							'tick' => $scaled_tick,
							'seq'  => $sequence++,
							'mpqn' => $mpqn,
						);
					} elseif ( 0x58 === $type ) {
						if ( 4 !== strlen( $payload ) ) {
							throw new APS_EMC_Conversion_Exception( 'A MIDI time-signature event must contain exactly four payload bytes.' );
						}
						$signatures[] = array(
							'tick'      => $scaled_tick,
							'seq'       => $sequence++,
							'numerator' => max( 1, ord( $payload[0] ) ),
							'power'     => max( 0, min( 7, ord( $payload[1] ) ) ),
						);
					} elseif ( 0x20 === $type ) {
						if ( 1 !== strlen( $payload ) ) {
							throw new APS_EMC_Conversion_Exception( 'A MIDI channel-prefix event must contain exactly one payload byte.' );
						}
						$normalized[] = array(
							'tick' => $scaled_tick,
							'seq'  => $sequence++,
							'raw'  => "\xFF" . chr( ord( $payload[0] ) & 0x0F ),
						);
					} elseif ( 0x03 === $type && '' !== trim( $payload ) ) {
						/* The E-SEQ title field cannot retain more than 32 bytes. */
						$titles[] = substr( $payload, 0, 32 );
					}
					continue;
				}

				if ( "\xF0" === $raw[0] || "\xF7" === $raw[0] ) {
					$payload = self::midi_event_payload( $raw, 1 );
					if ( '' === $payload || "\xF7" !== substr( $payload, -1 ) ) {
						throw new APS_EMC_Conversion_Exception( 'MIDI SysEx events must include a terminating F7 byte for E-SEQ conversion.' );
					}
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

			usort( $normalized, array( __CLASS__, 'compare_tick_seq' ) );
			usort( $tempos, array( __CLASS__, 'compare_tick_seq' ) );
			usort( $signatures, array( __CLASS__, 'compare_tick_seq' ) );
			$normalized = self::apply_cc7_policy( $normalized, $cc7_policy );

			$initial_mpqn = self::DEFAULT_MPQN;
			foreach ( $tempos as $tempo ) {
				if ( 0 === $tempo['tick'] ) {
					$initial_mpqn = $tempo['mpqn'];
				}
			}
			$base_bpm = max( 29, min( 284, self::round_ratio_even( 60000000, $initial_mpqn ) ) );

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

			$has_notes       = false;
			$has_controllers = false;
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
				if ( 0x80 === $high || 0x90 === $high ) {
					$has_notes = true;
				}
				if ( 0x90 === $high && strlen( $raw ) >= 3 && ord( $raw[2] ) > 0 && null === $first_note_tick ) {
					$first_note_tick = $event['tick'];
				}
				if ( 0xB0 === $high ) {
					$has_controllers = true;
				}
			}
			$delay_before = null !== $first_note_tick ? $first_note_tick : ( null !== $first_real_tick ? $first_real_tick : 0 );
			$delay_after  = null !== $last_real_tick ? max( 0, $last_tick - $last_real_tick ) : 0;

			$markers = empty( $signatures ) ? array() : self::build_time_signature_markers( $signatures, $last_tick );
			$combined = array();
			$combined_seq = 0;
			$combined[] = array(
				'tick'  => 0,
				'order' => 0,
				'seq'   => $combined_seq++,
				'raw'   => "\xF1\x00",
			);
			foreach ( $markers as $marker ) {
				$combined[] = array(
					'tick'  => $marker['tick'],
					'order' => 1,
					'seq'   => $combined_seq++,
					'raw'   => "\xF9" . chr( $marker['numerator'] ) . chr( $marker['power'] ),
				);
			}

			foreach ( $tempos as $tempo ) {
				$factor = self::round_ratio_even( 60000000000, $tempo['mpqn'] * $base_bpm );
				$factor = max( 1, min( self::ESEQ_DELAY_MAX, $factor ) );
				if ( 0 === $tempo['tick'] && 1000 === $factor ) {
					continue;
				}
				$combined[] = array(
					'tick'  => $tempo['tick'],
					'order' => 2,
					'seq'   => $combined_seq++,
					'raw'   => "\xFB" . self::encode_eseq_14( $factor ),
				);
			}

			foreach ( $normalized as $event ) {
				$combined[] = array(
					'tick'  => $event['tick'],
					'order' => $event['seq'] + 10,
					'seq'   => $combined_seq++,
					'raw'   => $event['raw'],
				);
			}
			unset( $normalized );
			self::check_event_count( count( $combined ) );
			usort( $combined, array( __CLASS__, 'compare_tick_order_seq' ) );

			$stream        = '';
			$previous_tick = 0;
			$first         = true;
			foreach ( $combined as $event ) {
				if ( $first ) {
					$first = false;
				} else {
					$delta = $event['tick'] - $previous_tick;
					if ( $delta < 0 ) {
						throw new APS_EMC_Conversion_Exception( 'E-SEQ output events are out of order.' );
					}
					self::append_bounded( $stream, self::encode_eseq_delta( $delta, false ) );
				}
				self::append_bounded( $stream, $event['raw'] );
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
				$output = $header . $stream;
				self::validate_output_size( $output );
				return $output;
			}

			$header = self::build_fil_header(
				strlen( $stream ),
				$base_bpm,
				$title,
				$filename_hint,
				$markers,
				$previous_tick,
				$delay_before,
				$delay_after,
				$has_notes,
				$has_controllers
			);
			$output = $header . $stream;
			$remainder = strlen( $output ) % 2048;
			if ( 0 !== $remainder ) {
				self::append_bounded( $output, str_repeat( self::ESEQ_PADDING_BYTE, 2048 - $remainder ) );
			}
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

		private static function build_time_signature_markers( array $signatures, int $last_tick ): array {
			usort( $signatures, array( __CLASS__, 'compare_signature' ) );
			$deduped = array();
			$seen    = array();
			foreach ( $signatures as $signature ) {
				$key = $signature['tick'] . ':' . $signature['numerator'] . ':' . $signature['power'];
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$deduped[]    = $signature;
			}

			$markers = array();
			$keys    = array();
			$count   = count( $deduped );
			for ( $index = 0; $index < $count; ++$index ) {
				$signature = $deduped[ $index ];
				$next_tick = ( $index + 1 < $count ) ? $deduped[ $index + 1 ]['tick'] : $last_tick;
				$stop_tick = max( $signature['tick'], $next_tick );
				$denominator = 1 << $signature['power'];
				$measure = max(
					1,
					self::round_ratio_even( self::ESEQ_DIVISION * $signature['numerator'] * 4, $denominator )
				);

				for ( $cursor = $signature['tick']; $cursor < $stop_tick || $cursor === $signature['tick']; $cursor += $measure ) {
					$key = $cursor . ':' . $signature['numerator'] . ':' . $signature['power'];
					if ( ! isset( $keys[ $key ] ) ) {
						$keys[ $key ] = true;
						$markers[] = array(
							'tick'      => $cursor,
							'numerator' => $signature['numerator'],
							'power'     => $signature['power'],
						);
						if ( count( $markers ) > self::MAX_MARKERS ) {
							throw new APS_EMC_Conversion_Exception( 'The MIDI time-signature map would generate more than 50,000 E-SEQ bar markers.' );
						}
					}
					if ( $cursor + $measure >= $stop_tick ) {
						break;
					}
				}
			}

			usort( $markers, array( __CLASS__, 'compare_signature' ) );
			return $markers;
		}

		private static function compare_signature( array $a, array $b ): int {
			if ( $a['tick'] !== $b['tick'] ) {
				return $a['tick'] <=> $b['tick'];
			}
			if ( $a['numerator'] !== $b['numerator'] ) {
				return $a['numerator'] <=> $b['numerator'];
			}
			return $a['power'] <=> $b['power'];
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
				if ( $remaining <= 0xFF ) {
					self::append_bounded( $out, "\xF3" . chr( $remaining ) );
					break;
				}
				$chunk = min( $remaining, self::ESEQ_DELAY_MAX );
				if ( $prefer_long && $remaining - $chunk > 0 && $remaining - $chunk <= 0xFF ) {
					$chunk = max( 1, $remaining - 0x100 );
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
			bool $has_notes,
			bool $has_controllers
		): string {
			$used_length = self::ESEQ_HEADER_SIZE + $stream_length;
			if ( $used_length > 0xFFFFFFFF ) {
				throw new APS_EMC_Conversion_Exception( 'The E-SEQ output is too large for its 32-bit length fields.' );
			}

			if ( ! empty( $markers ) ) {
				$numerator = $markers[0]['numerator'];
				$power     = $markers[0]['power'];
			} else {
				$numerator = 4;
				$power     = 2;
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
			self::replace_bytes( $header, 0x51, chr( $has_controllers ? 1 : 0 ) );
			self::replace_bytes( $header, 0x54, chr( ( $has_notes ? 0x01 : 0 ) | ( $has_controllers ? 0x04 : 0 ) ) );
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
