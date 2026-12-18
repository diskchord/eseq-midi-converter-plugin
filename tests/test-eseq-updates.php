<?php
/** Synthetic Yamaha contracts. Loaded by test-converter.php. */

function update_vlq( int $value ): string {
	$out = chr( $value & 127 );
	while ( $value >>= 7 ) {
		$out = chr( 128 | ( $value & 127 ) ) . $out;
	}
	return $out;
}

function update_midi( array $events, int $end_tick = 0, int $division = 384 ): string {
	$track = '';
	$previous = 0;
	foreach ( $events as $event ) {
		$track .= update_vlq( $event[0] - $previous ) . $event[1];
		$previous = $event[0];
	}
	$track .= update_vlq( max( $previous, $end_tick ) - $previous ) . "\xFF\x2F\x00";
	return test_midi( 0, $division, array( $track ) );
}

function update_fixture( string $kind, string $stream, int $tempo24 = 31, int $tempo33 = 0, array $meter = array( 3, 8 ) ): string {
	$size = array( 'fil' => 0x77, 'q11' => 0x200, 'mda' => 0x57 )[ $kind ];
	$header = str_repeat( "\x00", $size );
	$header[0] = "\xFE";
	$header = substr_replace( $header, pack( 'V', $size + strlen( $stream ) ), 3, 4 );
	$header = substr_replace( $header, 'COM-ESEQ', 7, 8 );
	$header = substr_replace( $header, hex2bin( '8000400050000000' ), 0x17, 8 );
	$header = substr_replace( $header, pack( 'V', strlen( $stream ) ), 0x1F, 4 );
	$header[0x24] = chr( $tempo24 );
	$header[0x33] = chr( $tempo33 );
	$header[0x34] = chr( $meter[0] );
	$header[0x35] = chr( $meter[1] );
	if ( 'mda' !== $kind ) {
		$header = substr_replace( $header, str_pad( 'Yamaha fixture', 32, ' ' ), 0x57, 32 );
	}
	if ( 'q11' === $kind ) {
		$header = substr_replace( $header, 'Q11V1.00', 0x0F, 8 );
		$header[0x19] = "\x21";
		$header = substr_replace( $header, str_repeat( "\x35", 0x189 ), 0x77, 0x189 );
	} elseif ( 'mda' === $kind ) {
		$header = substr_replace( $header, hex2bin( 'fe0000ffff0000' ), 0, 7 );
		$header = substr_replace( $header, hex2bin( '8000210030000000' ), 0x17, 8 );
		$header = substr_replace( $header, pack( 'V', $size + strlen( $stream ) ), 0x1F, 4 );
	}
	return $header . $stream;
}

/** Independent SMF reader: check absolute ticks and elapsed microseconds. */
function update_read_midi( string $data ): array {
	$division = unpack( 'n', substr( $data, 12, 2 ) )[1];
	$pos = 22;
	$end = $pos + unpack( 'N', substr( $data, 18, 4 ) )[1];
	$vlq = static function () use ( $data, &$pos ): int {
		$value = 0;
		do {
			$byte = ord( $data[ $pos++ ] );
			$value = ( $value << 7 ) | ( $byte & 127 );
		} while ( $byte & 128 );
		return $value;
	};
	$tick = 0;
	$mpqn = 500000;
	$elapsed = 0;
	$events = array();
	$tempos = array();
	$meters = array();
	while ( $pos < $end ) {
		$delta = $vlq();
		$tick += $delta;
		$elapsed += $delta * $mpqn / $division;
		$status = ord( $data[ $pos++ ] );
		if ( 0xFF === $status ) {
			$type = ord( $data[ $pos++ ] );
			$size = $vlq();
			$payload = substr( $data, $pos, $size );
			$pos += $size;
			if ( 0x51 === $type ) {
				$mpqn = unpack( 'N', "\x00" . $payload )[1];
				$tempos[] = array( $tick, $mpqn );
			} elseif ( 0x58 === $type ) {
				$meters[] = array( $tick, ord( $payload[0] ), ord( $payload[1] ) );
			} elseif ( 0x2F === $type ) {
				return array( 'tempos' => $tempos, 'meters' => $meters, 'events' => $events, 'end' => $tick, 'microseconds' => $elapsed );
			}
		} else {
			$size = ( 0xF0 === $status || 0xF7 === $status ) ? $vlq() : ( in_array( $status >> 4, array( 12, 13 ), true ) ? 1 : 2 );
			$events[] = array( $tick, chr( $status ) . substr( $data, $pos, $size ) );
			$pos += $size;
		}
	}
	throw new RuntimeException( 'Missing output MIDI end marker' );
}

$note_stream = hex2bin( 'f100903c40f40003803c00f2' );
foreach ( array(
	array( 'fil', 31, 0, 512820 ), array( 'fil', 0, 31, 1000000 ),
	array( 'fil', 31, 88, 512820 ), array( 'q11', 0, 31, 512820 ),
	array( 'q11', 31, 88, 1000000 ), array( 'mda', 0, 31, 512820 ),
	array( 'mda', 31, 88, 1000000 ),
) as $case ) {
	list( $kind, $t24, $t33, $expected ) = $case;
	$source = update_fixture( $kind, $note_stream, $t24, $t33 );
	foreach ( array( 'clean', 'archival' ) as $metadata ) {
		$export = APS_EMC_Converter::eseq_to_midi( $source, 'FIXTURE.' . $kind, 'preserve', $metadata );
		$parsed = update_read_midi( $export );
		test_same( array( array( 0, $expected ) ), $parsed['tempos'], "$kind tempo selection ($metadata)" );
		test_assert( abs( $parsed['microseconds'] - $expected ) < 0.01, "$kind exact Yamaha elapsed time" );
		$back = APS_EMC_Converter::midi_to_eseq( $export, '', 'mda' === $kind ? 'mda' : 'fil' );
		$expected_back = $parsed;
		if ( 'clean' === $metadata && 'q11' === $kind ) {
			$expected_back['meters'] = array( array( 0, 4, 2 ) ); // Normal FIL makes the implicit default explicit.
		}
		test_same( $expected_back, update_read_midi( APS_EMC_Converter::eseq_to_midi( $back, '', 'preserve', 'clean' ) ), "$kind round-trip musical timing" );
		if ( 'archival' === $metadata ) {
			test_same( $source[ 'fil' === $kind ? 0x33 : 0x24 ], $back[ 'fil' === $kind ? 0x33 : 0x24 ], "$kind retains raw tempo sentinel" );
			if ( 'q11' === $kind ) {
				test_same( substr( $source, 0x77, 0x189 ), substr( $back, 0x77, 0x189 ), 'Q11 extension bytes survive' );
			}
		}
	}
}

// Noncumulative FB ratios use the integer header clock, including at tick zero.
foreach ( array( 'fil', 'q11', 'mda' ) as $kind ) {
	$stream = hex2bin( 'f100fb4d02f360903c40' ); // Factor 333 at tick zero.
	foreach ( array( 333, 2000, 777, 1000 ) as $factor ) {
		$stream .= "\xF4\x00\x03\xFB" . chr( $factor & 127 ) . chr( $factor >> 7 );
	}
	$stream .= hex2bin( '803c00f360f2' );
	$source = update_fixture( $kind, $stream, 0, 0 );
	$export = APS_EMC_Converter::eseq_to_midi( $source, '', 'preserve' );
	$read = update_read_midi( $export );
	test_same( array( array( 0, 1540000 ), array( 480, 1540000 ), array( 864, 256410 ), array( 1248, 660000 ), array( 1632, 512820 ) ), $read['tempos'], "$kind integer relative tempos" );
	$back = APS_EMC_Converter::midi_to_eseq( $export, '', 'mda' === $kind ? 'mda' : 'fil' );
	test_same( $read, update_read_midi( APS_EMC_Converter::eseq_to_midi( $back, '', 'preserve' ) ), "$kind archival FB base consistency" );
	$edited = str_replace( "\xFF\x51\x03" . substr( pack( 'N', 1540000 ), 1 ), "\xFF\x51\x03" . substr( pack( 'N', 256410 ), 1 ), $export );
	$edited_back = APS_EMC_Converter::midi_to_eseq( $edited, '', 'mda' === $kind ? 'mda' : 'fil' );
	$edited_read = update_read_midi( APS_EMC_Converter::eseq_to_midi( $edited_back, '', 'preserve' ) );
	test_same( array( 0, 256410 ), $edited_read['tempos'][0], 'Edited MIDI tempo overrides archived effective tempo' );
}

foreach ( array(
	array( '', array( array( 0, 3, 3 ) ) ),
	array( 'f40003f90603', array( array( 0, 3, 3 ), array( 384, 6, 3 ) ) ),
	array( 'f90603', array( array( 0, 6, 3 ) ) ),
) as $case ) {
	$source = update_fixture( 'fil', "\xF1\x00" . hex2bin( $case[0] ) . "\x90\x3C\x40\xF2" );
	test_same( $case[1], update_read_midi( APS_EMC_Converter::eseq_to_midi( $source ) )['meters'], 'Header meter and F9 precedence' );
}
foreach ( array( array( 0, 4 ), array( 3, 0 ), array( 3, 3 ) ) as $meter ) {
	$source = update_fixture( 'fil', $note_stream, 88, 88, $meter );
	test_same( array(), update_read_midi( APS_EMC_Converter::eseq_to_midi( $source ) )['meters'], 'Invalid header meter uses implicit 4/4' );
}

$source = update_fixture( 'fil', $note_stream );
$source[0x45] = "\x81";
$source = substr_replace( $source, hex2bin( '803355a5c301' ), 0x51, 6 );
$source = substr_replace( $source, hex2bin( '123456789abc' ), 0x3B, 6 );
$export = APS_EMC_Converter::eseq_to_midi( $source, '', 'preserve' );
$back = APS_EMC_Converter::midi_to_eseq( $export );
test_same( substr( $source, 0x27, 0x50 ), substr( $back, 0x27, 0x50 ), 'Opaque flags and factory bookkeeping survive archival round trip' );
$inspection = APS_EMC_Converter::inspect_eseq( $source );
test_same( null, $inspection['fields']['xg'], 'Unknown high-bit flag stays uninterpreted' );
test_same( '123456789abc', $inspection['fields']['timing_bookkeeping_hex'], 'Inspection keeps factory timing fields raw' );
test_same( 117, $inspection['base_bpm'], 'Inspection distinguishes header base from effective tempo' );
test_assert( false === strpos( APS_EMC_Converter::eseq_to_midi( $source, '', 'preserve', 'clean' ), 'APS-ESEQ-HEADER' ), 'Clean metadata opt-out' );
$blank = substr_replace( $source, str_repeat( ' ', 32 ), 0x57, 32 );
$blank_back = APS_EMC_Converter::midi_to_eseq( APS_EMC_Converter::eseq_to_midi( $blank ) );
test_same( str_repeat( ' ', 32 ), substr( $blank_back, 0x57, 32 ), 'Blank source title remains blank' );

// Yamaha SysEx delays become timed SMF continuation packets and return safely.
$source = update_fixture( 'fil', hex2bin( 'f100f04310f403004c00007ef7903c40f360803c00f2' ), 88, 88 );
$export = APS_EMC_Converter::eseq_to_midi( $source, '', 'preserve' );
$read = update_read_midi( $export );
test_same( array( array( 0, hex2bin( 'f04310' ) ), array( 3, hex2bin( 'f74c00007ef7' ) ), array( 3, hex2bin( '903c40' ) ), array( 99, hex2bin( '803c00' ) ) ), $read['events'], 'Embedded SysEx delay is retained as packet timing' );
$back = APS_EMC_Converter::midi_to_eseq( $export );
test_same( $read, update_read_midi( APS_EMC_Converter::eseq_to_midi( $back, '', 'preserve' ) ), 'SysEx continuation wire bytes and timing round-trip' );

foreach ( array(
	array( array( 0, hex2bin( 'f7030102f7' ) ) ),
	array( array( 0, hex2bin( 'f00143' ) ) ),
	array( array( 0, hex2bin( 'f00443903cf7' ) ) ),
	array( array( 0, hex2bin( 'f00143' ) ), array( 3, hex2bin( '903c40' ) ), array( 6, hex2bin( 'f701f7' ) ) ),
) as $bad_events ) {
	$bad = update_midi( $bad_events );
	test_throws( static function () use ( $bad ): void { APS_EMC_Converter::midi_to_eseq( $bad ); }, 'MIDI', 'Unsafe MIDI SysEx rejected' );
}
$cross_track = test_midi( 1, 384, array( hex2bin( '00f0014300ff2f00' ), hex2bin( '00f701f700ff2f00' ) ) );
test_throws( static function () use ( $cross_track ): void { APS_EMC_Converter::midi_to_eseq( $cross_track ); }, 'terminating F7', 'SysEx cannot continue in another track' );
foreach ( array( 'f100f7f2', 'f100f043903cf7f2', 'f100f043f4' ) as $bad_stream ) {
	$bad = update_fixture( 'fil', hex2bin( $bad_stream ) );
	test_throws( static function () use ( $bad ): void { APS_EMC_Converter::eseq_to_midi( $bad ); }, 'E-SEQ', 'Unsafe E-SEQ SysEx rejected' );
}

$events = array( array( 0, hex2bin( 'f007431f4c00007ef7' ) ), array( 0, hex2bin( 'b04054' ) ), array( 0, hex2bin( '903c40' ) ), array( 0, hex2bin( '9f4040' ) ), array( 384, hex2bin( '803c00' ) ), array( 384, hex2bin( '8f4000' ) ), array( 384, hex2bin( 'b04000' ) ) );
foreach ( array( 'auto', 'preserve' ) as $timing ) {
	$output = APS_EMC_Converter::midi_to_eseq( update_midi( $events ), 'FLAGS.FIL', 'fil', 'preserve', $timing );
	test_same( "\x01", $output[0x45], 'XG-On device number detected' );
	test_same( "\x01", $output[0x51], 'Detailed pedal flag written' );
	test_same( "\x01\x80", substr( $output, 0x54, 2 ), 'All sixteen note channels recorded independently of pedals' );
	$read = update_read_midi( APS_EMC_Converter::eseq_to_midi( $output, '', 'preserve' ) );
	$pedals = array_values( array_filter( $read['events'], static function ( $event ) { return ( ord( $event[1][0] ) & 0xF0 ) === 0xB0; } ) );
	test_same( array( $pedals[0][0], hex2bin( 'b0407f' ) ), $pedals[0], 'Binary pedal companion first' );
	test_same( array( $pedals[0][0], hex2bin( 'b24054' ) ), $pedals[1], 'Detailed pedal shares source tick' );
	$preserved = APS_EMC_Converter::midi_to_eseq( update_midi( $events ), '', 'fil', 'preserve', $timing, 'preserve' );
	test_assert( false !== strpos( $preserved, hex2bin( 'b04054' ) ) && false === strpos( $preserved, hex2bin( 'b24054' ) ), 'Explicit pedal preservation' );
}

$controllers_only = APS_EMC_Converter::midi_to_eseq( update_midi( array( array( 0, hex2bin( 'b00764' ) ), array( 384, hex2bin( 'b20130' ) ) ) ), '', 'fil', 'preserve', 'preserve' );
test_same( "\x00", $controllers_only[0x51], 'Unrelated controllers do not imply detailed pedals' );
test_same( "\x00\x00", substr( $controllers_only, 0x54, 2 ), 'Controller-only channels do not occupy note bits' );
foreach ( array( hex2bin( '923c40' ), hex2bin( 'b24020' ) ) as $occupied ) {
	$output = APS_EMC_Converter::midi_to_eseq( update_midi( array( array( 0, $occupied ), array( 0, hex2bin( 'b04054' ) ) ) ) );
	test_assert( false !== strpos( $output, hex2bin( 'b04054' ) ), 'Occupied channel 3 prevents automatic pedal routing' );
}

$plain = update_midi( array( array( 0, hex2bin( '903c40' ) ), array( 384, hex2bin( '803c00' ) ) ), 768 );
$legacy = APS_EMC_Converter::midi_to_eseq( $plain, 'LEGACY.FIL' );
test_same( 88, ord( $legacy[0x33] ), 'Fresh default uses 117 BPM legacy clock' );
test_same( strlen( $legacy ), unpack( 'V', substr( $legacy, 3, 4 ) )[1], 'Legacy FIL is unpadded' );
test_same( 'f100f46c05903c40f47702803c00f45a0bf2', bin2hex( substr( $legacy, 0x77 ) ), 'Legacy onset, elapsed timing and fixed trailer' );
$preserved = APS_EMC_Converter::midi_to_eseq( $plain, '', 'fil', 'preserve', 'preserve' );
$read = update_read_midi( APS_EMC_Converter::eseq_to_midi( $preserved, '', 'preserve' ) );
test_same( 768, $read['end'], 'Preservation policy retains EOT-only silence' );
test_same( 0, $read['events'][0][0], 'Preservation policy does not add onset delay' );

$slow = update_midi( array( array( 0, "\xFF\x51\x03" . substr( pack( 'N', intdiv( 60000000, 29 ) ), 1 ) ), array( 0, hex2bin( '903c40' ) ), array( 384, hex2bin( '803c00' ) ) ) );
$slow_fil = APS_EMC_Converter::midi_to_eseq( $slow, '', 'fil', 'preserve', 'preserve' );
test_assert( ord( $slow_fil[0x33] ) > 0, '29 BPM MIDI never writes the default-tempo sentinel' );
$slow_time = update_read_midi( APS_EMC_Converter::eseq_to_midi( $slow_fil ) )['microseconds'];
test_assert( abs( $slow_time / ( 60000000 / 29 ) - 1 ) < 0.002, 'Slow MIDI tempo retained within factor quantization' );
foreach ( array( 127 => 'f37f', 128 => 'f40001', 255 => 'f47f01' ) as $delay => $hex ) {
	$output = APS_EMC_Converter::midi_to_eseq( update_midi( array( array( 0, hex2bin( '903c40' ) ), array( $delay, hex2bin( '803c00' ) ) ) ), '', 'fil', 'preserve', 'preserve' );
	test_same( 'f100903c40' . $hex . '803c00f2', bin2hex( substr( $output, 0x77, unpack( 'V', substr( $output, 0x1F, 4 ) )[1] ) ), 'F3 writes only seven-bit operands' );
}

$late_meter = update_midi( array( array( 0, hex2bin( '903c40' ) ), array( 384, hex2bin( 'ff580406031808' ) ), array( 384, hex2bin( 'ff580403021808' ) ), array( 768, hex2bin( '803c00' ) ) ) );
$late_fil = APS_EMC_Converter::midi_to_eseq( $late_meter, '', 'fil', 'preserve', 'preserve' );
test_same( "\x04\x04", substr( $late_fil, 0x34, 2 ), 'Later meter does not replace initial 4/4 header' );
test_same( array( array( 0, 4, 2 ), array( 384, 3, 2 ) ), update_read_midi( APS_EMC_Converter::eseq_to_midi( $late_fil ) )['meters'], 'Last same-tick meter wins in source order' );

$extra_after_eot = test_midi( 1, 384, array( hex2bin( '00903c4000ff2f0000803c00' ), hex2bin( '8300803c008300ff2f00' ) ) );
$extra_fil = APS_EMC_Converter::midi_to_eseq( $extra_after_eot, '', 'fil', 'preserve', 'preserve' );
$read = update_read_midi( APS_EMC_Converter::eseq_to_midi( $extra_fil ) );
test_same( 2, count( $read['events'] ), 'Track parsing stops at EOT while retaining other tracks' );
test_same( 768, $read['end'], 'Other track ending silence survives' );

foreach ( array( '', 'fe', str_repeat( '00', 513 ), str_repeat( 'ff', 119 ) ) as $hex ) {
	$text = 'APS-ESEQ-HEADER prefix00_stream=' . $hex;
	$bad_hint = update_midi( array( array( 0, "\xFF\x01" . update_vlq( strlen( $text ) ) . $text ), array( 0, hex2bin( '903c40' ) ) ) );
	$output = APS_EMC_Converter::midi_to_eseq( $bad_hint );
	test_same( 'COM-ESEQ', substr( $output, 7, 8 ), 'Invalid archive header cannot corrupt output structure' );
}

$too_slow = update_fixture( 'fil', hex2bin( 'f100fb0000903c40f2' ) );
test_same( array( array( 'tick' => 0, 'factor' => 0 ) ), APS_EMC_Converter::inspect_eseq( $too_slow )['tempo_factors'], 'Inspection reports raw zero FB operand' );
test_throws( static function () use ( $too_slow ): void { APS_EMC_Converter::eseq_to_midi( $too_slow ); }, 'tempo range', 'Unrepresentable MIDI tempo fails instead of silently changing speed' );

$repeated = update_fixture( 'fil', hex2bin( 'f100f360fb6807fb500ffb6807f40003903c40f2' ), 88, 88 );
$repeat_read = update_read_midi( APS_EMC_Converter::eseq_to_midi( $repeated ) );
test_same( array( array( 0, 512820 ), array( 96, 512820 ), array( 96, 256410 ), array( 96, 512820 ) ), $repeat_read['tempos'], 'A-B-A same-tick tempos retain the final command' );

// Generated barlines must not enter a SysEx body that spans a measure.
$packets = update_midi( array( array( 0, hex2bin( 'ff580404021808' ) ), array( 0, hex2bin( 'f0024310' ) ), array( 2000, hex2bin( 'f7054c00007ef7' ) ), array( 2000, hex2bin( '903c40' ) ) ) );
$packet_fil = APS_EMC_Converter::midi_to_eseq( $packets, '', 'fil', 'preserve', 'preserve' );
test_same( array( array( 0, hex2bin( 'f04310' ) ), array( 2000, hex2bin( 'f74c00007ef7' ) ), array( 2000, hex2bin( '903c40' ) ) ), update_read_midi( APS_EMC_Converter::eseq_to_midi( $packet_fil ) )['events'], 'Generated barline suppressed within SysEx' );
test_same( "\x01", $packet_fil[0x45], 'XG flag recognizes packetized messages' );

$oversized = update_midi( array( array( 0, "\xF0" . update_vlq( 1100000 ) . str_repeat( "\x01", 1100000 ) ), array( 1, "\xF7" . update_vlq( 1100001 ) . str_repeat( "\x02", 1100000 ) . "\xF7" ) ) );
test_throws( static function () use ( $oversized ): void { APS_EMC_Converter::midi_to_eseq( $oversized ); }, '2 MiB', 'Aggregate SysEx size is bounded across continuation packets' );
unset( $oversized );
$too_many_markers = update_midi( array( array( 0, hex2bin( 'ff580401071808' ) ), array( 1000000, hex2bin( '903c40' ) ) ) );
test_throws( static function () use ( $too_many_markers ): void { APS_EMC_Converter::midi_to_eseq( $too_many_markers, '', 'fil', 'preserve', 'preserve' ); }, '50,000', 'Generated barline count remains bounded' );
$huge_clock = update_midi( array( array( 0, hex2bin( 'ff5103ffffff' ) ), array( 0, hex2bin( '903c40' ) ), array( 100000000, hex2bin( '803c00' ) ) ), 100000000, 1 );
test_throws( static function () use ( $huge_clock ): void { APS_EMC_Converter::midi_to_eseq( $huge_clock ); }, 'tick', 'Legacy elapsed-time arithmetic is bounded without integer overflow' );

// Native pedal histories and edge thresholds, including duplicate suppression.
$pedal_events = array();
foreach ( array( 0, 84, 83, 84, 81, 81, 0 ) as $index => $value ) {
	$pedal_events[] = array( $index * 100, "\xB0\x40" . chr( $value ) );
}
$pedal_fil = APS_EMC_Converter::midi_to_eseq( update_midi( $pedal_events ), '', 'fil', 'preserve', 'preserve' );
test_same( array(
	array( 100, hex2bin( 'b0407f' ) ), array( 100, hex2bin( 'b24054' ) ), array( 200, hex2bin( 'b24053' ) ),
	array( 300, hex2bin( 'b0407f' ) ), array( 300, hex2bin( 'b24054' ) ), array( 400, hex2bin( 'b04000' ) ),
	array( 400, hex2bin( 'b24051' ) ), array( 600, hex2bin( 'b24000' ) ),
), update_read_midi( APS_EMC_Converter::eseq_to_midi( $pedal_fil ) )['events'], 'Yamaha pedal raw-value edges and suppression' );

// Extreme tempo boundaries and title spacing.
$too_fast = update_midi( array( array( 0, hex2bin( 'ff5103000001' ) ), array( 0, hex2bin( '903c40' ) ) ) );
test_throws( static function () use ( $too_fast ): void { APS_EMC_Converter::midi_to_eseq( $too_fast, '', 'fil', 'preserve', 'preserve' ); }, 'relative-tempo range', 'Unrepresentable preservation tempo is rejected rather than saturated' );
$max_factor = update_fixture( 'fil', hex2bin( 'f100fb7f7f903c40f40003803c00f2' ), 255, 255 );
$fast_export = APS_EMC_Converter::eseq_to_midi( $max_factor );
$fast_back = APS_EMC_Converter::midi_to_eseq( $fast_export );
test_same( update_read_midi( $fast_export ), update_read_midi( APS_EMC_Converter::eseq_to_midi( $fast_back ) ), 'Maximum valid FB survives inverse-rounding boundary' );
$spaced = substr_replace( update_fixture( 'fil', $note_stream ), str_pad( '  Spaced title', 32, ' ' ), 0x57, 32 );
$spaced_export = APS_EMC_Converter::eseq_to_midi( $spaced );
test_assert( false !== strpos( $spaced_export, '  Spaced title' ), 'MIDI title retains source leading spaces' );
$spaced_back = APS_EMC_Converter::midi_to_eseq( $spaced_export );
test_same( substr( $spaced, 0x57, 32 ), substr( $spaced_back, 0x57, 32 ), 'Archive retains padded title bytes' );

// Startup mutes depend on each channel's first sounding tick, even after a long prelude.
$muted = update_fixture( 'fil', hex2bin( 'f100b00700b10700b20700923d00f40060b00764903c40b00700f301b00700b10700913e40803c00813e00f2' ) );
test_same( array(
	array( 0, hex2bin( 'b20700' ) ), array( 0, hex2bin( '923d00' ) ),
	array( 12288, hex2bin( 'b00764' ) ), array( 12288, hex2bin( '903c40' ) ),
	array( 12289, hex2bin( 'b00700' ) ), array( 12289, hex2bin( '913e40' ) ),
	array( 12289, hex2bin( '803c00' ) ), array( 12289, hex2bin( '813e00' ) ),
), update_read_midi( APS_EMC_Converter::eseq_to_midi( $muted ) )['events'], 'Retain later mutes, restored volumes and channels with no sounding notes' );

// Factory lengths are estimates only for the recognized header combinations.
$late_phrase = hex2bin( '954860f330854840f42003f2' );
foreach ( array( 2048, 65536 ) as $block ) {
	$stream = str_pad( hex2bin( 'f100953c60f330853c40' ), $block - 1, "\xF6" ) . $late_phrase;
	foreach ( array( 0x100, 0x200, 0 ) as $adjustment ) {
		if ( ! $adjustment && 65536 !== $block ) {
			continue;
		}
		$factory = update_fixture( 'fil', $stream );
		$factory = substr_replace( $factory, pack( 'V', min( 0xFFFF, 0x77 + $block - $adjustment ) ), 3, 4 );
		$factory = substr_replace( $factory, pack( 'V', $block ), 0x1F, 4 );
		$performance = update_read_midi( APS_EMC_Converter::eseq_to_midi( $factory ) );
		test_same( 512, $performance['end'], 'Factory block estimates cannot clip the final phrase' );
		test_same( array( 48, hex2bin( '954860' ) ), $performance['events'][2], 'Late note crosses the estimated boundary' );
	}
}
$slack = str_pad( $factory, 1024 * (int) ceil( strlen( $factory ) / 1024 ), "\xE5" );
test_same( 512, APS_EMC_Converter::inspect_eseq( $slack )['end_tick'], 'Rounded final allocation slack is ignored' );
$operand = substr_replace( $factory, "\xF1\xF2\xF3\xF2", -strlen( $late_phrase ), 0 );
test_same( 754, APS_EMC_Converter::inspect_eseq( $operand )['end_tick'], 'Factory F2 command operands are distinct from a stop opcode' );
foreach ( array( $slack . "\xE5", $slack . str_repeat( "\xE5", 1024 ), $factory . $late_phrase ) as $damaged ) {
	test_throws( static function () use ( $damaged ): void { APS_EMC_Converter::eseq_to_midi( $damaged ); }, 'trailing data', 'No opaque slack outside the final allocation block' );
}
$placeholder = update_fixture( 'fil', str_pad( "\xF1\x00", 79, "\xF6" ) . $late_phrase );
$placeholder = substr_replace( $placeholder, pack( 'V', 0xFFFF ), 3, 4 );
$placeholder = substr_replace( $placeholder, pack( 'V', 0x50 ), 0x1F, 4 );
$placeholder = substr_replace( $placeholder, hex2bin( '00770100' ), 0x43, 4 );
test_same( 464, APS_EMC_Converter::inspect_eseq( $placeholder )['end_tick'], 'Older pedal header length is a placeholder' );
$placeholder[0x45] = "\x00";
test_throws( static function () use ( $placeholder ): void { APS_EMC_Converter::eseq_to_midi( $placeholder ); }, 'truncated', 'Similar but distinct FIL headers keep exact stream bounds' );
$padded = str_pad( update_fixture( 'q11', str_pad( "\xF1\x00", 66000, "\xF6" ) . $late_phrase ), 71680, "\xF6" );
$padded = substr_replace( $padded, hex2bin( '80000000d9010000' ), 0x17, 8 );
$padded = substr_replace( $padded, pack( 'V', 0xFFFF ), 3, 4 );
$padded = substr_replace( $padded, pack( 'V', 71680 ), 0x1F, 4 );
test_same( 464, APS_EMC_Converter::inspect_eseq( $padded . "\x95" )['end_tick'], 'Padded Q11 total includes 512-byte header and can exceed 64 KiB' );
test_throws( static function () use ( $padded ): void { APS_EMC_Converter::eseq_to_midi( substr( $padded, 0, -1 ) ); }, 'incomplete', 'Q11 total requires a complete physical container' );
$padded = substr_replace( $padded, "\xF1\x00\xF9", 0x57, 3 );
test_same( 'q11', APS_EMC_Converter::inspect_eseq( $padded, 'TRICK.MDA' )['variant'], 'Q11 takes precedence over filename-based MDA detection' );

// An old MDA archive may contain music in its legacy FIL slice. Never restore that slice.
$mda = update_fixture( 'mda', hex2bin( 'f100f90402953c40f330853c00f2' ) );
$mda = substr_replace( $mda, pack( 'V', strlen( $mda ) ), 3, 4 );
$export = APS_EMC_Converter::eseq_to_midi( $mda, 'SHORT.mda' );
test_assert( false === strpos( $export, 'slice27_77=' ), 'MDA archives omit the FIL slice entirely' );
test_same( array( 0, hex2bin( '953c40' ) ), update_read_midi( $export )['events'][0], 'Filename-detected MDA retains its early notes' );
test_assert( false !== strpos( APS_EMC_Converter::eseq_to_midi( $mda, "Caf\xC3\xA9.mda" ), "Caf\xE9" ), 'MDA filename fallback uses the same Latin-1 encoding as FIL' );
$text = 'APS-ESEQ-HEADER slice27_77=' . str_repeat( 'a5', 80 ) . ' prefix00_stream=' . bin2hex( substr( $mda, 0, 0x57 ) );
$mda_legacy = update_midi( array( array( 0, "\xFF\x01" . update_vlq( strlen( $text ) ) . $text ), array( 0, hex2bin( '953c40' ) ) ) );
$fresh = APS_EMC_Converter::midi_to_eseq( $mda_legacy, 'SONG.FIL' );
test_same( 'SONG' . str_repeat( ' ', 28 ), substr( $fresh, 0x57, 32 ), 'Legacy MDA archive cannot supply an invalid FIL title' );
test_same( "\x20\x00", substr( $fresh, 0x54, 2 ), 'Legacy MDA archive cannot supply FIL channel flags' );

// Measured source routing protects opaque factory flags until a MIDI channel edit.
$source = substr_replace( update_fixture( 'fil', $note_stream ), "\xA5\x55", 0x54, 2 );
$export = APS_EMC_Converter::eseq_to_midi( $source );
test_assert( false !== strpos( $export, 'source_note_mask=0001' ), 'Archive records the measured source mask' );
test_same( "\xA5\x55", substr( APS_EMC_Converter::midi_to_eseq( $export ), 0x54, 2 ), 'Original factory mask survives unchanged music' );
$edited = str_replace( array( "\x90\x3C", "\x80\x3C" ), array( "\x9F\x3C", "\x8F\x3C" ), $export );
test_same( "\x00\x80", substr( APS_EMC_Converter::midi_to_eseq( $edited ), 0x54, 2 ), 'Changed channel assignment updates the FIL note mask' );

// Keep same-tick order on both sides of a continuation packet.
$boundary = hex2bin( 'f100f04301f36002f7fb7403f90302f04311f36012f7903c40f2' );
foreach ( array( 'mda', 'fil' ) as $kind ) {
	$source = update_fixture( $kind, $boundary, 91, 91 );
	$export = APS_EMC_Converter::eseq_to_midi( $source );
	test_assert( false !== strpos( $export, hex2bin( '60f70202f700ff51030f424000ff58040302180800f0024311' ) ), 'Closing SysEx packet precedes clock changes at its tick' );
	$back = APS_EMC_Converter::midi_to_eseq( $export, '', $kind );
	test_assert( false !== strpos( $back, substr( $boundary, 2 ) ), 'MIDI timing stays outside both SysEx bodies' );
	if ( 'mda' === $kind ) {
		test_same( array( array( 96, 3, 2 ) ), update_read_midi( $export )['meters'], 'MDA late meter does not invent a tick-zero meter' );
	}
}

// SMF fixed-length meta data and port routing apply before either writer runs.
$routed_notes = hex2bin( '00ff2180010700903c4050803c0000ff2f00' );
$unused = hex2bin( '00ff21010800ff01014100ff2f00' );
$single = test_midi( 1, 384, array( $routed_notes, $unused ) );
foreach ( array( 'preserve', 'mid2eseq' ) as $timing ) {
	$convert = static function ( string $bytes ) use ( $timing ): string {
		return APS_EMC_Converter::midi_to_eseq( $bytes, 'TEST.FIL', 'fil', 'preserve', $timing );
	};
	$expected = $convert( $single );
	test_assert( false !== strpos( $expected, hex2bin( '903c40' ) ), 'Metadata-only port changes are harmless' );
	foreach ( array(
		'ff5103000000' => 'tempo', 'ff510207a1' => 'tempo',
		'ff580400021808' => 'time signature', 'ff5803040218' => 'time signature',
		'ff200110' => 'channel prefix', 'ff2000' => 'channel prefix', 'ff2100' => 'port', 'ff21020001' => 'port',
	) as $hex => $message ) {
		$bad = update_midi( array( array( 0, hex2bin( '903c40' ) ), array( 1, hex2bin( $hex ) ) ) );
		test_throws( static function () use ( $bad, $convert ): void { $convert( $bad ); }, $message, 'Malformed MIDI metadata is rejected' );
	}
	foreach ( array( '00b07800', '00ff21010800f0057e7f0901f7', '00ff21010800c005' ) as $hex ) {
		$multi = test_midi( 1, 384, array( $routed_notes, hex2bin( $hex . '00ff2f00' ) ) );
		test_throws( static function () use ( $multi, $convert ): void { $convert( $multi ); }, 'multiple MIDI ports', 'Separate ports cannot share an E-SEQ stream' );
	}
	$multi = test_midi( 0, 384, array( hex2bin( '00903c4000ff21010760803c0000ff2f00' ) ) );
	test_throws( static function () use ( $multi, $convert ): void { $convert( $multi ); }, 'multiple MIDI ports (0, 7)', 'Changes of port within a track count' );
	$invalid_running = test_midi( 0, 384, array( hex2bin( '00903c4000ff010141003d4000ff2f00' ) ) );
	test_throws( static function () use ( $invalid_running, $convert ): void { $convert( $invalid_running ); }, 'running status', 'Meta events cancel MIDI running status' );
	$trailer = 'JUNK' . pack( 'N', 4 ) . 'MTrk';
	test_same( $expected, $convert( $single . $trailer . 'APPX opaque MTrk' ), 'Opaque trailers never add musical events' );
	test_throws( static function () use ( $single, $trailer, $convert ): void { $convert( $single . $trailer . 'MTrk' ); }, 'undeclared', 'Explicit trailing tracks cannot be ignored' );
}
$wide_meter = update_midi( array( array( 0, hex2bin( 'ff580404081808' ) ), array( 0, hex2bin( '903c40' ) ) ) );
test_throws( static function () use ( $wide_meter ): void { APS_EMC_Converter::midi_to_eseq( $wide_meter, '', 'mda' ); }, 'denominator', 'Unrepresentable preserved meters are rejected' );
test_assert( false !== strpos( APS_EMC_Converter::midi_to_eseq( $wide_meter ), "\x90\x3C\x40" ), 'Legacy timing intentionally discards meters' );

// Required golden cases must never silently disappear from the suite.
test_assert( is_file( __DIR__ . '/fixtures/aps-reference.json' ), 'APS reference fixtures are present' );
$fixtures = json_decode( file_get_contents( __DIR__ . '/fixtures/aps-reference.json' ), true );
test_assert( is_array( $fixtures ) && count( $fixtures['cases'] ) >= 142, 'APS reference fixtures are complete' );
foreach ( $fixtures['cases'] as $case ) {
	$bytes = base64_decode( $case['input_base64'], true );
	$output = call_user_func_array( array( 'APS_EMC_Converter', $case['method'] ), array_merge( array( $bytes ), $case['args'] ) );
	test_same( $case['sha256'], hash( 'sha256', $output ), 'APS reference: ' . $case['name'] );
}
