<?php
/**
 * Standalone conversion-core tests. Run with: php tests/test-converter.php
 */

require_once dirname( __DIR__ ) . '/includes/class-aps-emc-converter.php';

$tests_run = 0;

function test_u16( int $value ): string {
	return chr( ( $value >> 8 ) & 0xFF ) . chr( $value & 0xFF );
}

function test_u32( int $value ): string {
	return chr( ( $value >> 24 ) & 0xFF ) . chr( ( $value >> 16 ) & 0xFF ) . chr( ( $value >> 8 ) & 0xFF ) . chr( $value & 0xFF );
}

function test_midi( int $format, int $division, array $tracks ): string {
	$out = 'MThd' . test_u32( 6 ) . test_u16( $format ) . test_u16( count( $tracks ) ) . test_u16( $division );
	foreach ( $tracks as $track ) {
		$out .= 'MTrk' . test_u32( strlen( $track ) ) . $track;
	}
	return $out;
}

function test_assert( bool $condition, string $message ): void {
	global $tests_run;
	++$tests_run;
	if ( ! $condition ) {
		throw new RuntimeException( 'Assertion failed: ' . $message );
	}
}

function test_same( $expected, $actual, string $message ): void {
	test_assert( $expected === $actual, $message . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
}

function test_throws( callable $callback, string $message_fragment, string $message ): void {
	try {
		$callback();
	} catch ( APS_EMC_Conversion_Exception $exception ) {
		test_assert( false !== stripos( $exception->getMessage(), $message_fragment ), $message . ' returned the expected error category' );
		return;
	}
	test_assert( false, $message . ' should throw' );
}

$simple_track = hex2bin(
	'00ff510307a120' .
	'00ff580404021808' .
	'00ff030454657374' .
	'00903c64' .
	'60803c00' .
	'30ff2f00'
);
$simple_midi = test_midi( 0, 96, array( $simple_track ) );

test_same( 'midi_to_eseq', APS_EMC_Converter::detect_direction( $simple_midi, 'test.mid' ), 'MIDI direction detection' );

$fil = APS_EMC_Converter::midi_to_eseq( $simple_midi, 'TEST.FIL', 'fil', 'preserve', 'preserve', 'preserve' );
test_same( 2048, strlen( $fil ), 'FIL output is padded to a 2048-byte boundary' );
test_same( 'COM-ESEQ', substr( $fil, 7, 8 ), 'FIL has the COM-ESEQ signature' );
test_same( 'eseq_to_midi', APS_EMC_Converter::detect_direction( $fil, 'TEST.FIL' ), 'E-SEQ direction detection' );
$fil_used = ord( $fil[3] ) + ord( $fil[4] ) * 256 + ord( $fil[5] ) * 65536 + ord( $fil[6] ) * 16777216;
test_same( 137, $fil_used, 'FIL used-length header is deterministic' );
test_same(
	'f100f90402903c64f40003803c00f44001f2',
	bin2hex( substr( $fil, 0x77, $fil_used - 0x77 ) ),
	'FIL event stream matches the APS reference writer'
);

$midi_back = APS_EMC_Converter::eseq_to_midi( $fil, 'TEST.FIL', 'preserve' );
test_same( 'MThd', substr( $midi_back, 0, 4 ), 'E-SEQ converts back to a MIDI header' );
test_same( 0, ord( $midi_back[9] ), 'E-SEQ output MIDI is SMF0' );
test_same( "\x01\x80", substr( $midi_back, 12, 2 ), 'E-SEQ output MIDI uses 384 PPQN' );
test_assert( false !== strpos( $midi_back, "\x90\x3C\x64" ), 'Round-trip MIDI contains note-on' );
test_assert( false !== strpos( $midi_back, "\x80\x3C\x00" ), 'Round-trip MIDI contains note-off' );
test_assert( false !== strpos( $midi_back, 'Converted from E-SEQ by APS MIDI Prep Tool' ), 'MIDI includes the short conversion marker' );

$mda = APS_EMC_Converter::midi_to_eseq( $simple_midi, 'CLP_01.MDA', 'mda', 'preserve' );
test_same( "\xFE\x00\x00\xFF\xFF\x00\x00", substr( $mda, 0, 7 ), 'MDA has the Clavinova header prefix' );
test_same( 'COM-ESEQ', substr( $mda, 7, 8 ), 'MDA has the COM-ESEQ signature' );
test_same( "\xF1\x00", substr( $mda, 0x57, 2 ), 'MDA stream starts at 0x57' );
test_assert( 0 !== strlen( $mda ) % 2048, 'MDA output is not FIL block-padded' );
$mda_midi = APS_EMC_Converter::eseq_to_midi( $mda, 'CLP_01.MDA', 'preserve' );
test_assert( false !== strpos( $mda_midi, "\x90\x3C\x64" ), 'MDA converts back to MIDI notes' );
test_assert( false !== strpos( $mda_midi, 'CLP_01' ), 'MDA uses its filename stem as the MIDI track name' );

$no_meter_track = hex2bin( '00903c6460803c0000ff2f00' );
$no_meter_midi  = test_midi( 0, 96, array( $no_meter_track ) );
$no_meter_mda   = APS_EMC_Converter::midi_to_eseq( $no_meter_midi, 'NO_METER.MDA', 'mda' );
test_same( 'eseq_to_midi', APS_EMC_Converter::detect_direction( $no_meter_mda ), 'Generated MDA is structurally detected without an F9 marker' );
test_assert( false !== strpos( APS_EMC_Converter::eseq_to_midi( $no_meter_mda, 'NO_METER.MDA' ), "\x90\x3C\x64" ), 'MDA without a time signature converts back' );

/* Filename fallbacks are encoded to the single-byte E-SEQ title field. */
$latin1_title_fil = APS_EMC_Converter::midi_to_eseq( $no_meter_midi, "Caf\xC3\xA9.FIL", 'fil' );
test_same( "Caf\xE9", substr( $latin1_title_fil, 0x57, 4 ), 'UTF-8 filename title is encoded as Latin-1' );
test_same( 'CAF_    FIL', substr( $latin1_title_fil, 0x27, 11 ), 'Unicode filename characters occupy one DOS-key replacement byte' );
$replacement_title_fil = APS_EMC_Converter::midi_to_eseq( $no_meter_midi, "\xE6\x9B\xB2.FIL", 'fil' );
test_same( '?', substr( $replacement_title_fil, 0x57, 1 ), 'Filename characters outside Latin-1 use a replacement byte' );

/* Q11 reading uses the event stream at 0x200 and tempo at 0x24. */
$q11 = str_repeat( "\x00", 0x200 );
$q11[0] = "\xFE";
$q11 = substr_replace( $q11, 'COM-ESEQ', 7, 8 );
$q11 = substr_replace( $q11, 'Q11V1.00', 0x0F, 8 );
$q11[0x24] = chr( 91 ); // 120 BPM.
$q11 = substr_replace( $q11, str_pad( 'Q11 Test', 32, ' ' ), 0x57, 32 );
$q11 .= hex2bin( 'f100903c64f360803c00f2' );
$q11_midi = APS_EMC_Converter::eseq_to_midi( $q11, 'Q11TEST.FIL', 'preserve' );
test_assert( false !== strpos( $q11_midi, "\x90\x3C\x64" ), 'Q11 stream at 0x200 is parsed' );
test_assert( false !== strpos( $q11_midi, 'Q11 Test' ), 'Q11 title is read' );

/* SMF1 merging, running status, and complete SysEx. */
$conductor = hex2bin( '00ff510307a12000ff2f00' );
$notes = hex2bin( '00903c64103e6410803c00003e0000f0047d0102f700ff2f00' );
$type_one = test_midi( 1, 96, array( $conductor, $notes ) );
$type_one_fil = APS_EMC_Converter::midi_to_eseq( $type_one, 'TYPE1.FIL' );
test_assert( false !== strpos( $type_one_fil, "\x90\x3C\x64" ), 'SMF1 first-track note is merged' );
test_assert( false !== strpos( $type_one_fil, "\x90\x3E\x64" ), 'MIDI running status is resolved' );
test_assert( false !== strpos( $type_one_fil, "\xF0\x7D\x01\x02\xF7" ), 'Complete MIDI SysEx is preserved in E-SEQ' );

/* CC7 preservation is the default; playback repair is opt-in. */
$cc7_track = hex2bin( '00b0070000903c6460803c0000ff2f00' );
$cc7_midi  = test_midi( 0, 96, array( $cc7_track ) );
$cc7_preserved = APS_EMC_Converter::midi_to_eseq( $cc7_midi, 'CC7.FIL', 'fil', 'preserve' );
$cc7_fixed     = APS_EMC_Converter::midi_to_eseq( $cc7_midi, 'CC7.FIL', 'fil', 'playback_fix_100' );
test_assert( false !== strpos( $cc7_preserved, "\xB0\x07\x00" ), 'CC7 zero is preserved when requested' );
test_assert( false !== strpos( $cc7_fixed, "\xB0\x07\x64" ), 'CC7 playback repair is opt-in' );
$cc7_back_preserved = APS_EMC_Converter::eseq_to_midi( $cc7_preserved, 'CC7.FIL', 'preserve' );
$cc7_back_default   = APS_EMC_Converter::eseq_to_midi( $cc7_preserved, 'CC7.FIL' );
$cc7_back_fixed     = APS_EMC_Converter::eseq_to_midi( $cc7_preserved, 'CC7.FIL', 'playback_fix_100' );
test_assert( false !== strpos( $cc7_back_preserved, "\xB0\x07\x00" ), 'E-SEQ-to-MIDI preserves CC7 zero when archival preservation is selected' );
test_assert( false === strpos( $cc7_back_default, "\xB0\x07" ), 'E-SEQ-to-MIDI removes startup CC7 zeros without synthesizing a volume' );
test_assert( false !== strpos( $cc7_back_fixed, "\xB0\x07\x64" ), 'E-SEQ-to-MIDI applies an explicitly requested CC7 repair' );

/* A positive CC7 restoration before the note must prevent the optional fix. */
$cc7_restored_track = hex2bin( '00b0070010b0075010903c6460803c0000ff2f00' );
$cc7_restored_midi  = test_midi( 0, 96, array( $cc7_restored_track ) );
$cc7_restored_fil   = APS_EMC_Converter::midi_to_eseq( $cc7_restored_midi, 'RESTORE.FIL', 'fil', 'playback_fix_100' );
test_assert( false !== strpos( $cc7_restored_fil, "\xB0\x07\x00" ), 'CC7 zero is not rewritten when volume is restored before a note' );

/* Long delays, later tempos, and channel prefixes survive both directions. */
$feature_track = hex2bin( '00ff510307a12000ff20010300903c64' ) . "\x82\x80\x00" . hex2bin( 'ff5103061a80' ) . "\x81\xB8\x40" . hex2bin( '803c0000ff2f00' );
$feature_midi  = test_midi( 0, 384, array( $feature_track ) );
$feature_fil   = APS_EMC_Converter::midi_to_eseq( $feature_midi, 'FEATURE.FIL', 'fil', 'preserve', 'preserve' );
test_assert( false !== strpos( $feature_fil, "\xFB" ), 'A later MIDI tempo becomes an E-SEQ tempo factor' );
test_assert( false !== strpos( $feature_fil, "\xFF\x03" ), 'A MIDI channel prefix becomes an E-SEQ channel marker' );
test_assert( substr_count( $feature_fil, "\xF4" ) >= 2, 'A delay beyond one E-SEQ long opcode is split safely' );
$feature_back = APS_EMC_Converter::eseq_to_midi( $feature_fil, 'FEATURE.FIL' );
test_assert( false !== strpos( $feature_back, "\xFF\x20\x01\x03" ), 'E-SEQ channel marker converts back to MIDI metadata' );
test_assert( false !== strpos( $feature_back, "\x80\x3C\x00" ), 'Long-delay round trip retains its note-off event' );

/* Strict malformed-input handling. */
$missing_f2 = substr_replace( $fil, "\xF6", $fil_used - 1, 1 );
test_throws(
	static function () use ( $missing_f2 ): void {
		APS_EMC_Converter::eseq_to_midi( $missing_f2, 'BROKEN.FIL' );
	},
	'end marker',
	'Missing E-SEQ F2'
);

$missing_eot_track = hex2bin( '00903c64' );
$missing_eot_midi  = test_midi( 0, 96, array( $missing_eot_track ) );
test_throws(
	static function () use ( $missing_eot_midi ): void {
		APS_EMC_Converter::midi_to_eseq( $missing_eot_midi, 'BROKEN.FIL' );
	},
	'end-of-track',
	'Missing MIDI EOT'
);

$system_track = hex2bin( '00f10000ff2f00' );
$system_midi  = test_midi( 0, 96, array( $system_track ) );
test_throws(
	static function () use ( $system_midi ): void {
		APS_EMC_Converter::midi_to_eseq( $system_midi, 'SYSTEM.FIL' );
	},
	'system status',
	'Unsupported raw MIDI system-common status'
);

$format_two = test_midi( 2, 96, array( hex2bin( '00ff2f00' ) ) );
test_throws(
	static function () use ( $format_two ): void {
		APS_EMC_Converter::midi_to_eseq( $format_two, 'FORMAT2.FIL' );
	},
	'format 2',
	'MIDI format 2'
);

$smpte_midi = test_midi( 0, 0xE728, array( hex2bin( '00ff2f00' ) ) );
test_throws(
	static function () use ( $smpte_midi ): void {
		APS_EMC_Converter::midi_to_eseq( $smpte_midi, 'SMPTE.FIL' );
	},
	'SMPTE',
	'SMPTE timebase'
);

$corrupt_chunk = substr_replace( $simple_midi, test_u32( 0x1000 ), 18, 4 );
test_throws(
	static function () use ( $corrupt_chunk ): void {
		APS_EMC_Converter::midi_to_eseq( $corrupt_chunk, 'CORRUPT.FIL' );
	},
	'chunk length',
	'Out-of-bounds MIDI chunk'
);

test_throws(
	static function (): void {
		APS_EMC_Converter::detect_direction( "\xFE\x00\x00\x00\x14\x00\x00PIANODIR\x00", 'PIANODIR.FIL' );
	},
	'disk index',
	'PIANODIR is rejected as a song'
);

require __DIR__ . '/test-eseq-updates.php';

echo 'Converter tests passed: ' . $tests_run . " assertions.\n";
