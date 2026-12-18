<?php
/**
 * WordPress integration for the E-SEQ MIDI Converter.
 *
 * @package APS_Eseq_Midi_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin coordinator.
 */
final class APS_EMC_Plugin {

	/** @var APS_EMC_Plugin|null */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return APS_EMC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function boot() {
		APS_EMC_Request_Handler::instance()->register();

		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ), 10 );
		add_action( 'admin_menu', array( $this, 'register_tools_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( APS_EMC_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Register the public shortcode.
	 *
	 * @return void
	 */
	public function register_shortcode() {
		add_shortcode( 'eseq_midi_converter', array( $this, 'render_converter' ) );
	}

	/**
	 * Register, but do not enqueue, public assets.
	 *
	 * @return void
	 */
	public function register_assets() {
		wp_register_style(
			'aps-emc-converter',
			APS_EMC_URL . 'assets/css/converter.css',
			array(),
			APS_EMC_VERSION
		);
		$dependencies = array();
		foreach ( array( 'disklav-package', 'disk-images', 'performance', 'review' ) as $module ) {
			$handle = 'aps-emc-' . $module;
			wp_register_script(
				$handle,
				APS_EMC_URL . 'assets/js/' . $module . '.js',
				'review' === $module ? array( 'aps-emc-performance' ) : array(),
				APS_EMC_VERSION,
				true
			);
			$dependencies[] = $handle;
		}
		wp_register_script(
			'aps-emc-converter',
			APS_EMC_URL . 'assets/js/converter.js',
			$dependencies,
			APS_EMC_VERSION,
			true
		);
	}

	/**
	 * Enqueue assets before the document head when the main post contains the
	 * shortcode. The renderer retains a late fallback for template/widget use.
	 *
	 * @return void
	 */
	public function maybe_enqueue_assets() {
		global $post;

		if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'eseq_midi_converter' ) ) {
			wp_enqueue_style( 'aps-emc-converter' );
			wp_enqueue_script( 'aps-emc-converter' );
		}
	}

	/**
	 * Render a converter instance.
	 *
	 * @param array<string,string> $attributes Shortcode attributes.
	 * @return string
	 */
	public function render_converter( $attributes = array() ) {
		if (
			! wp_style_is( 'aps-emc-converter', 'registered' )
			|| ! wp_script_is( 'aps-emc-disklav-package', 'registered' )
			|| ! wp_script_is( 'aps-emc-converter', 'registered' )
		) {
			$this->register_assets();
		}

		$attributes = shortcode_atts(
			array(
				'title'             => __( 'E-SEQ ⇄ MIDI Converter', 'eseq-midi-converter' ),
				'description'       => __( 'Convert Yamaha E-SEQ and Standard MIDI files in either direction.', 'eseq-midi-converter' ),
				'default_direction' => 'eseq-to-midi',
			),
			$attributes,
			'eseq_midi_converter'
		);

		$direction = in_array( $attributes['default_direction'], array( 'eseq-to-midi', 'midi-to-eseq', 'rebuild' ), true )
			? $attributes['default_direction']
			: 'eseq-to-midi';
		$handler   = APS_EMC_Request_Handler::instance();
		$max_files = max( 1, (int) apply_filters( 'aps_emc_max_batch_files', 150 ) );
		$max_total = max( $handler->max_file_size(), (int) apply_filters( 'aps_emc_max_batch_bytes', 100 * MB_IN_BYTES ) );

		wp_enqueue_style( 'aps-emc-converter' );
		wp_enqueue_script( 'aps-emc-converter' );

		/*
		 * Shortcodes in widgets and templates may be rendered after wp_head. In
		 * that case WordPress has already printed queued styles, so emit this one
		 * handle at the render point. wp_print_styles() marks it done and prevents
		 * duplicates when more than one converter appears on the page.
		 */
		$late_styles = '';
		if ( did_action( 'wp_print_styles' ) && ! wp_style_is( 'aps-emc-converter', 'done' ) ) {
			ob_start();
			wp_print_styles( 'aps-emc-converter' );
			$late_styles = ob_get_clean();
		}

		$config = array(
			'endpoint'           => admin_url( 'admin-post.php' ),
			'action'             => APS_EMC_Request_Handler::ACTION,
			'direction'          => $direction,
			'archiveName'        => 'eseq-midi-conversions.zip',
			'disklavArchiveName' => 'disklavier-eseq-set.zip',
			'maxFiles'           => $max_files,
			'maxFileBytes'       => $handler->max_file_size(),
			'maxTotalBytes'      => $max_total,
			'concurrency'        => max( 1, min( 4, (int) apply_filters( 'aps_emc_browser_concurrency', 2 ) ) ),
			'timeout'            => max( 30000, (int) apply_filters( 'aps_emc_request_timeout_ms', 120000 ) ),
			'strings'            => array(
				'chooseFil'              => __( 'Choose FIL files', 'eseq-midi-converter' ),
				'dropFil'                => __( 'Drop .FIL songs and an optional PIANODIR.FIL here', 'eseq-midi-converter' ),
				'invalidTypeFil'         => __( 'Choose Disklavier .FIL songs and optionally one PIANODIR.FIL.', 'eseq-midi-converter' ),
				'badFil'                 => __( 'This file could not be read as a Disklavier FIL song. Check the original file.', 'eseq-midi-converter' ),
				'indexOnly'              => __( 'Add the .FIL songs from this disk to rebuild PIANODIR.FIL.', 'eseq-midi-converter' ),
				'indexMatched'           => __( 'Recovered the order of %1$d of %2$d songs from PIANODIR.FIL. Check the titles and order before downloading.', 'eseq-midi-converter' ),
				'indexFailed'            => __( 'The old directory could not be read. Using the selected songs instead.', 'eseq-midi-converter' ),
				'rebuild'                => __( 'Rebuild directory', 'eseq-midi-converter' ),
				'checking'               => __( 'Checking song', 'eseq-midi-converter' ),
				'checkFailed'            => __( 'Unable to read song', 'eseq-midi-converter' ),
				'readyToCheck'           => __( 'Ready to check', 'eseq-midi-converter' ),
				'convert'                => __( 'Convert files', 'eseq-midi-converter' ),
				'retrying'               => __( 'Waiting to retry', 'eseq-midi-converter' ),
				'wait'                   => __( 'The server is busy. The queue will resume automatically in %s.', 'eseq-midi-converter' ),
				'retryLimit'             => __( 'The server is still busy after six retries. Try this file again later.', 'eseq-midi-converter' ),
				'songTitle'              => __( 'Song title', 'eseq-midi-converter' ),
				'titleError'             => __( 'Use printable Latin-1 characters, such as A, é or ñ.', 'eseq-midi-converter' ),
				'catalogTitle'           => __( 'Recovered catalog title. Editing it updates the song too.', 'eseq-midi-converter' ),
				'noTitle'                => __( 'MDA has no embedded song title field.', 'eseq-midi-converter' ),
				'preview'                => __( 'Preview', 'eseq-midi-converter' ),
				'compare'                => __( 'Preview & compare', 'eseq-midi-converter' ),
				'original'               => __( 'Original', 'eseq-midi-converter' ),
				'converted'              => __( 'Converted', 'eseq-midi-converter' ),
				'play'                   => __( 'Play', 'eseq-midi-converter' ),
				'pause'                  => __( 'Pause', 'eseq-midi-converter' ),
				'stop'                   => __( 'Stop', 'eseq-midi-converter' ),
				'seek'                   => __( 'Playback position', 'eseq-midi-converter' ),
				'time'                   => __( 'Duration', 'eseq-midi-converter' ),
				'firstNote'              => __( 'First note', 'eseq-midi-converter' ),
				'notes'                  => __( 'Notes', 'eseq-midi-converter' ),
				'tempo'                  => __( 'Initial BPM', 'eseq-midi-converter' ),
				'tempos'                 => __( 'Tempo changes', 'eseq-midi-converter' ),
				'velocity'               => __( 'Velocity range', 'eseq-midi-converter' ),
				'channels'               => __( 'Channels', 'eseq-midi-converter' ),
				'pedals'                 => __( 'Sustain / sostenuto / soft', 'eseq-midi-converter' ),
				'mutes'                  => __( 'Zero-volume messages', 'eseq-midi-converter' ),
				/* translators: %d is the largest difference in note onset time, in milliseconds. */
				'notesMatch'             => __( 'Pitches, velocities and channels match in order. After aligning the first notes, the largest timing difference is %d ms.', 'eseq-midi-converter' ),
				/* translators: %d is a one-based note position. */
				'notesChanged'           => __( 'The first difference in pitch, velocity, channel or note count occurs at note %d.', 'eseq-midi-converter' ),
				'previewInfo'            => __( 'Synthesized piano preview. Instrument sounds and hardware response may differ.', 'eseq-midi-converter' ),
				'previewFailed'          => __( 'Preview unavailable for this file.', 'eseq-midi-converter' ),
				'audioFailed'            => __( 'Playback could not start. Check browser audio support and permissions.', 'eseq-midi-converter' ),
				'loading'                => __( 'Reading performance…', 'eseq-midi-converter' ),
				'disk'                   => __( 'Disk %1$d of %2$d', 'eseq-midi-converter' ),
				'diskUsage'              => __( '%1$d of %2$d KiB used', 'eseq-midi-converter' ),
				'untitled'               => __( 'Untitled', 'eseq-midi-converter' ),
				'oversize'               => __( 'This song cannot fit on a 720 KB disk. Download it individually or remove it to build the set.', 'eseq-midi-converter' ),
				'downloadImg'            => __( 'Download IMG', 'eseq-midi-converter' ),
				'downloadHfe'            => __( 'Download HFE', 'eseq-midi-converter' ),
				'downloadImages'         => __( 'Download images (.ZIP)', 'eseq-midi-converter' ),
				'downloadIndex'          => __( 'Download PIANODIR.FIL', 'eseq-midi-converter' ),
				'renamed'                => __( 'Some songs need new DOS names. Use the ZIP or a disk image so all filenames match the directory.', 'eseq-midi-converter' ),
				'chooseEseq'             => __( 'Choose E-SEQ files', 'eseq-midi-converter' ),
				'chooseMidi'             => __( 'Choose MIDI files', 'eseq-midi-converter' ),
				'dropEseq'               => __( 'Drop .FIL, .MDA, .ESQ, or .ESEQ files here', 'eseq-midi-converter' ),
				'dropMidi'               => __( 'Drop .MID or .MIDI files here', 'eseq-midi-converter' ),
				'readyToConvert'         => __( 'Ready to convert', 'eseq-midi-converter' ),
				'queued'                 => __( 'Queued', 'eseq-midi-converter' ),
				'uploading'              => __( 'Uploading', 'eseq-midi-converter' ),
				'converting'             => __( 'Converting', 'eseq-midi-converter' ),
				'ready'                  => __( 'Ready to download', 'eseq-midi-converter' ),
				'failed'                 => __( 'Conversion failed', 'eseq-midi-converter' ),
				'cancelled'              => __( 'Cancelled', 'eseq-midi-converter' ),
				'download'               => __( 'Download', 'eseq-midi-converter' ),
				'downloadAll'            => __( 'Download all as ZIP', 'eseq-midi-converter' ),
				'downloadDisklavSet'     => __( 'Download Disklavier set (.ZIP)', 'eseq-midi-converter' ),
				'retry'                  => __( 'Retry', 'eseq-midi-converter' ),
				'remove'                 => __( 'Remove', 'eseq-midi-converter' ),
				'moveUp'                 => __( 'Move up', 'eseq-midi-converter' ),
				'moveDown'               => __( 'Move down', 'eseq-midi-converter' ),
				/* translators: 1: current disk-order position, 2: total song count. */
				'movedPosition'          => __( 'Moved to position %1$d of %2$d.', 'eseq-midi-converter' ),
				'invalidTypeEseq'        => __( 'Only .FIL, .MDA, .ESQ, and .ESEQ files can be added in this direction.', 'eseq-midi-converter' ),
				'invalidTypeMidi'        => __( 'Only .MID and .MIDI files can be added in this direction.', 'eseq-midi-converter' ),
				'tooMany'                => sprintf(
					/* translators: %d: maximum batch file count. */
					__( 'You can add up to %d files in one batch.', 'eseq-midi-converter' ),
					$max_files
				),
				'fileTooLarge'           => sprintf(
					/* translators: %s: maximum file size. */
					__( 'Each file must be %s or smaller.', 'eseq-midi-converter' ),
					size_format( $handler->max_file_size() )
				),
				'batchTooLarge'          => sprintf(
					/* translators: %s: maximum selected batch size. */
					__( 'The selected batch must be %s or smaller.', 'eseq-midi-converter' ),
					size_format( $max_total )
				),
				'networkError'           => __( 'The connection was interrupted. Try this file again.', 'eseq-midi-converter' ),
				'timeoutError'           => __( 'The conversion took too long for this server. Try the file again.', 'eseq-midi-converter' ),
				'genericError'           => __( 'The server could not convert this file.', 'eseq-midi-converter' ),
				'directionConfirm'       => __( 'Changing direction will clear the files currently in this batch. Continue?', 'eseq-midi-converter' ),
				'noneSelected'           => __( 'Add at least one file before starting conversion.', 'eseq-midi-converter' ),
				'batchProgress'          => __( '%1$d of %2$d finished', 'eseq-midi-converter' ),
				'preparingZip'           => __( 'Preparing ZIP…', 'eseq-midi-converter' ),
				'preparingDisklavSet'    => __( 'Preparing Disklavier set…', 'eseq-midi-converter' ),
				'zipError'               => __( 'The completed files could not be packaged. Download them individually instead.', 'eseq-midi-converter' ),
				'disklavPackageError'    => __( 'The Disklavier set could not be prepared. Download the .FIL files individually instead.', 'eseq-midi-converter' ),
				'partialDisklavConfirm'  => __( 'Some files are not ready. Create a Disklavier set using only the successfully converted .FIL files?', 'eseq-midi-converter' ),
			),
		);

		$instance_id = 'aps-emc-' . wp_unique_id();
		ob_start();
		?>
		<section
			id="<?php echo esc_attr( $instance_id ); ?>"
			class="aps-emc"
			data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>"
			aria-labelledby="<?php echo esc_attr( $instance_id ); ?>-title"
		>
			<div class="aps-emc__shell">
				<header class="aps-emc__header">
					<div class="aps-emc__mark" aria-hidden="true">
						<svg viewBox="0 0 48 48" role="img" focusable="false"><path d="M13 9v24.3a7 7 0 1 0 4 6.3V18l18-4v14.3a7 7 0 1 0 4 6.3V7L13 13V9Z"/></svg>
					</div>
					<div>
						<h2 id="<?php echo esc_attr( $instance_id ); ?>-title" class="aps-emc__title"><?php echo esc_html( $attributes['title'] ); ?></h2>
						<p class="aps-emc__description"><?php echo esc_html( $attributes['description'] ); ?></p>
					</div>
				</header>

				<div class="aps-emc__direction" role="group" aria-label="<?php esc_attr_e( 'Conversion or disk repair', 'eseq-midi-converter' ); ?>">
					<button class="aps-emc__direction-button<?php echo 'eseq-to-midi' === $direction ? ' is-active' : ''; ?>" type="button" data-direction="eseq-to-midi" aria-label="<?php esc_attr_e( 'Convert E-SEQ to MIDI', 'eseq-midi-converter' ); ?>" aria-pressed="<?php echo 'eseq-to-midi' === $direction ? 'true' : 'false'; ?>">
						<span class="aps-emc__direction-format">E-SEQ</span><span aria-hidden="true">→</span><span class="aps-emc__direction-format">MIDI</span>
					</button>
					<button class="aps-emc__direction-button<?php echo 'midi-to-eseq' === $direction ? ' is-active' : ''; ?>" type="button" data-direction="midi-to-eseq" aria-label="<?php esc_attr_e( 'Convert MIDI to E-SEQ', 'eseq-midi-converter' ); ?>" aria-pressed="<?php echo 'midi-to-eseq' === $direction ? 'true' : 'false'; ?>">
						<span class="aps-emc__direction-format">MIDI</span><span aria-hidden="true">→</span><span class="aps-emc__direction-format">E-SEQ</span>
					</button>
					<button class="aps-emc__direction-button<?php echo 'rebuild' === $direction ? ' is-active' : ''; ?>" type="button" data-direction="rebuild" aria-pressed="<?php echo 'rebuild' === $direction ? 'true' : 'false'; ?>">
						<?php esc_html_e( 'Rebuild disk', 'eseq-midi-converter' ); ?>
					</button>
				</div>

				<p class="aps-emc__hint" data-repair-help hidden><?php esc_html_e( 'Recreate a missing or damaged PIANODIR.FIL from the songs on one disk. Include the old directory to recover readable titles and order. These files stay in your browser.', 'eseq-midi-converter' ); ?></p>
				<details class="aps-emc__options" data-options>
					<summary class="aps-emc__options-summary">
						<span><?php esc_html_e( 'Options', 'eseq-midi-converter' ); ?></span>
						<small><?php esc_html_e( 'Conversion settings', 'eseq-midi-converter' ); ?></small>
					</summary>
					<div class="aps-emc__options-panel">
						<fieldset class="aps-emc__format-options" data-format-options<?php echo 'midi-to-eseq' === $direction ? '' : ' hidden'; ?>>
							<legend><?php esc_html_e( 'E-SEQ output format', 'eseq-midi-converter' ); ?></legend>
							<label class="aps-emc__format-choice">
								<input type="radio" name="<?php echo esc_attr( $instance_id ); ?>-container" value="fil" checked>
								<span><strong><?php esc_html_e( 'Disklavier .FIL', 'eseq-midi-converter' ); ?></strong><small><?php esc_html_e( 'For classic Yamaha Disklavier systems', 'eseq-midi-converter' ); ?></small></span>
							</label>
							<label class="aps-emc__format-choice">
								<input type="radio" name="<?php echo esc_attr( $instance_id ); ?>-container" value="mda">
								<span><strong><?php esc_html_e( 'Clavinova .MDA', 'eseq-midi-converter' ); ?></strong><small><?php esc_html_e( 'For compatible Clavinova and CVP systems', 'eseq-midi-converter' ); ?></small></span>
							</label>
						</fieldset>

						<div class="aps-emc__pianodir-options" data-pianodir-options<?php echo 'midi-to-eseq' === $direction ? '' : ' hidden'; ?>>
							<label class="aps-emc__compatibility aps-emc__pianodir-choice">
								<input type="checkbox" data-include-pianodir aria-describedby="<?php echo esc_attr( $instance_id ); ?>-pianodir-help" checked>
								<span>
									<strong><?php esc_html_e( 'Prepare a Disklavier-ready set', 'eseq-midi-converter' ); ?></strong>
									<small><?php esc_html_e( 'Includes PIANODIR.FIL and hardware-safe .FIL filenames. Use the arrow buttons beside selected files to set disk order.', 'eseq-midi-converter' ); ?></small>
								</span>
							</label>
							<small id="<?php echo esc_attr( $instance_id ); ?>-pianodir-help"><?php esc_html_e( 'Choose ZIP, 720 KB IMG or HFE after conversion. Sets split automatically by capacity and at 60 songs.', 'eseq-midi-converter' ); ?></small>
						</div>

						<div class="aps-emc__conversion-options" data-disklavier-conversion-options<?php echo 'midi-to-eseq' === $direction ? '' : ' hidden'; ?>>
							<label class="aps-emc__compatibility">
								<input type="checkbox" data-preserve-timing>
								<span><strong><?php esc_html_e( 'Preserve MIDI timing', 'eseq-midi-converter' ); ?></strong><small><?php esc_html_e( 'Keep the tempo map and opening and ending silence. Otherwise, fresh MIDI uses classic Disklavier timing with a preparation delay and two-second ending. Returning E-SEQ MIDI keeps its timing automatically.', 'eseq-midi-converter' ); ?></small></span>
							</label>
							<label class="aps-emc__compatibility">
								<input type="checkbox" data-preserve-pedals>
								<span><strong><?php esc_html_e( 'Preserve pedal messages', 'eseq-midi-converter' ); ?></strong><small><?php esc_html_e( 'Keep the original pedal channels and values. Otherwise, fresh Disklavier MIDI receives Yamaha detailed and binary sustain/soft pedal layers when channel 3 is available.', 'eseq-midi-converter' ); ?></small></span>
							</label>
						</div>
						<label class="aps-emc__compatibility" data-header-option<?php echo 'eseq-to-midi' === $direction ? '' : ' hidden'; ?>>
							<input type="checkbox" data-preserve-header checked>
							<span><strong><?php esc_html_e( 'Retain original E-SEQ header', 'eseq-midi-converter' ); ?></strong><small><?php esc_html_e( 'Store the original header in MIDI text metadata so its tempo base, playback flags, and other fields can be restored when converting back. Turn off for clean MIDI metadata.', 'eseq-midi-converter' ); ?></small></span>
						</label>
						<label class="aps-emc__compatibility" data-playback-option<?php echo 'eseq-to-midi' === $direction ? '' : ' hidden'; ?>>
							<input type="checkbox" data-playback-fix checked>
							<span><strong><?php esc_html_e( 'Repair silent MIDI playback automatically', 'eseq-midi-converter' ); ?></strong><small><?php esc_html_e( 'Removes zero channel-volume (CC7) messages up to the first sounding note on each channel. Turn off to keep the original controller data.', 'eseq-midi-converter' ); ?></small></span>
						</label>
					</div>
				</details>

				<div class="aps-emc__dropzone" data-dropzone>
					<input class="aps-emc__file-input" type="file" multiple tabindex="-1" aria-label="<?php esc_attr_e( 'Select files to convert', 'eseq-midi-converter' ); ?>" data-file-input>
					<svg class="aps-emc__upload-icon" viewBox="0 0 48 48" aria-hidden="true" focusable="false"><path d="M24 5 13 16l3 3 6-6v21h4V13l6 6 3-3L24 5ZM9 29v10h30V29h4v14H5V29h4Z"/></svg>
					<p class="aps-emc__drop-title" data-drop-title></p>
					<p class="aps-emc__drop-or"><?php esc_html_e( 'or', 'eseq-midi-converter' ); ?></p>
					<button type="button" class="aps-emc__button aps-emc__button--primary" data-choose><?php esc_html_e( 'Choose files', 'eseq-midi-converter' ); ?></button>
					<p class="aps-emc__limits">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: file count, 2: per-file size, 3: total batch size. */
								__( 'Up to %1$d files · %2$s each · %3$s per batch', 'eseq-midi-converter' ),
								$max_files,
								size_format( $handler->max_file_size() ),
								size_format( $max_total )
							)
						);
						?>
					</p>
				</div>

				<div class="aps-emc__notice" data-notice role="alert" hidden></div>

				<div class="aps-emc__batch" data-batch hidden>
					<div class="aps-emc__batch-heading">
						<div>
							<h3><?php esc_html_e( 'Your files', 'eseq-midi-converter' ); ?></h3>
							<p data-batch-status aria-live="polite"></p>
						</div>
						<button type="button" class="aps-emc__text-button" data-clear><?php esc_html_e( 'Clear all', 'eseq-midi-converter' ); ?></button>
					</div>
					<progress class="aps-emc__overall-progress" max="100" value="0" aria-label="<?php esc_attr_e( 'Overall batch progress', 'eseq-midi-converter' ); ?>" data-overall-progress><span>0%</span></progress>
					<div class="aps-emc__wait" data-wait hidden></div>
					<div class="aps-emc__files" data-files></div>
					<section class="aps-emc__disks" data-disks hidden>
						<h3><?php esc_html_e( 'Controller preview', 'eseq-midi-converter' ); ?></h3>
						<p class="aps-emc__hint" data-disk-info></p>
						<div data-disk-content>
							<div class="aps-emc__pianodir-metadata" data-pianodir-metadata>
								<label for="<?php echo esc_attr( $instance_id ); ?>-disk-title">
									<span><?php esc_html_e( 'Disk/album title', 'eseq-midi-converter' ); ?></span>
									<small><?php esc_html_e( 'Optional · 64 ASCII characters', 'eseq-midi-converter' ); ?></small>
								</label>
								<input id="<?php echo esc_attr( $instance_id ); ?>-disk-title" type="text" maxlength="64" autocomplete="off" data-disk-title>
							</div>
							<div class="aps-emc__selector">
								<select data-disk-number aria-label="<?php esc_attr_e( 'Disk number', 'eseq-midi-converter' ); ?>"></select>
								<span data-disk-usage></span>
							</div>
							<div class="aps-emc__display">
								<div data-screen-label></div>
								<div data-screen-song aria-live="polite"></div>
								<div data-screen-name></div>
							</div>
							<div class="aps-emc__selector">
								<button type="button" class="aps-emc__item-button" data-previous aria-label="<?php esc_attr_e( 'Previous song', 'eseq-midi-converter' ); ?>">◀</button>
								<select data-track-number aria-label="<?php esc_attr_e( 'Song number and title', 'eseq-midi-converter' ); ?>"></select>
								<button type="button" class="aps-emc__item-button" data-next aria-label="<?php esc_attr_e( 'Next song', 'eseq-midi-converter' ); ?>">▶</button>
							</div>
							<p class="aps-emc__hint"><?php esc_html_e( 'Each 720 KB disk holds up to 60 songs. Multiple disks download together in a ZIP.', 'eseq-midi-converter' ); ?></p>
						</div>
					</section>
					<div class="aps-emc__batch-actions">
						<button type="button" class="aps-emc__button aps-emc__button--primary" data-convert><?php esc_html_e( 'Convert files', 'eseq-midi-converter' ); ?></button>
						<button type="button" class="aps-emc__button aps-emc__button--secondary" data-cancel hidden><?php esc_html_e( 'Cancel remaining', 'eseq-midi-converter' ); ?></button>
						<select data-export aria-label="<?php esc_attr_e( 'Download format', 'eseq-midi-converter' ); ?>" hidden>
							<option value="zip"><?php esc_html_e( 'ZIP · songs + directory', 'eseq-midi-converter' ); ?></option>
							<option value="img"><?php esc_html_e( 'IMG · 720 KB floppy', 'eseq-midi-converter' ); ?></option>
							<option value="hfe"><?php esc_html_e( 'HFE · floppy emulator', 'eseq-midi-converter' ); ?></option>
							<option value="index"><?php esc_html_e( 'PIANODIR.FIL only', 'eseq-midi-converter' ); ?></option>
						</select>
						<button type="button" class="aps-emc__button aps-emc__button--download" data-download-all hidden><?php esc_html_e( 'Download all as ZIP', 'eseq-midi-converter' ); ?></button>
					</div>
				</div>

				<p class="aps-emc__privacy">
					<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 2a5 5 0 0 0-5 5v3H5v12h14V10h-2V7a5 5 0 0 0-5-5Zm-3 8V7a3 3 0 1 1 6 0v3H9Zm3 3a2 2 0 0 1 1 3.73V19h-2v-2.27A2 2 0 0 1 12 13Z"/></svg>
					<span><?php esc_html_e( 'Files are used only for this conversion and are not kept by this website.', 'eseq-midi-converter' ); ?></span>
				</p>
				<noscript><p class="aps-emc__notice"><?php esc_html_e( 'JavaScript is required to use the batch converter.', 'eseq-midi-converter' ); ?></p></noscript>
			</div>
		</section>
		<?php
		return $late_styles . ob_get_clean();
	}

	/**
	 * Add the plugin's Tools page.
	 *
	 * @return void
	 */
	public function register_tools_page() {
		add_management_page(
			__( 'E-SEQ MIDI Converter', 'eseq-midi-converter' ),
			__( 'E-SEQ MIDI Converter', 'eseq-midi-converter' ),
			'manage_options',
			'eseq-midi-converter',
			array( $this, 'render_tools_page' )
		);
	}

	/**
	 * Render setup instructions for administrators.
	 *
	 * @return void
	 */
	public function render_tools_page() {
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'E-SEQ MIDI Converter', 'eseq-midi-converter' ); ?></h1>
			<p><?php esc_html_e( 'Add the converter to any page or post with this shortcode:', 'eseq-midi-converter' ); ?></p>
			<p><code>[eseq_midi_converter]</code></p>
			<h2><?php esc_html_e( 'Optional shortcode settings', 'eseq-midi-converter' ); ?></h2>
			<p><code>[eseq_midi_converter title="Convert piano files" default_direction="midi-to-eseq"]</code></p>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: server upload limit. */
						__( 'Current per-file upload limit: %s.', 'eseq-midi-converter' ),
						size_format( APS_EMC_Request_Handler::instance()->max_file_size() )
					)
				);
				?>
			</p>
			<p><?php esc_html_e( 'Supported input: Yamaha E-SEQ .FIL/.MDA/.ESQ/.ESEQ and Standard MIDI format 0 or 1. MIDI format 2 and SMPTE-timed files are not supported.', 'eseq-midi-converter' ); ?></p>
			<p><?php esc_html_e( 'Silent-MIDI playback repair is automatic for E-SEQ-to-MIDI conversion. Visitors can open Options to disable it for exact controller preservation or to choose FIL/MDA output in the other direction. Download Disklavier sets as ZIP, IMG or HFE. Choose Rebuild disk to recreate PIANODIR.FIL locally from existing songs.', 'eseq-midi-converter' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Add a setup link on the Plugins page.
	 *
	 * @param string[] $links Existing plugin links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'tools.php?page=eseq-midi-converter' ) ) . '">' . esc_html__( 'Setup', 'eseq-midi-converter' ) . '</a>'
		);

		return $links;
	}
}
