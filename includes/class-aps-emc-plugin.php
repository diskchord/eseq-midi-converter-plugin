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
		wp_register_script(
			'aps-emc-disklav-package',
			APS_EMC_URL . 'assets/js/disklav-package.js',
			array(),
			APS_EMC_VERSION,
			true
		);
		wp_register_script(
			'aps-emc-converter',
			APS_EMC_URL . 'assets/js/converter.js',
			array( 'aps-emc-disklav-package' ),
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

		$direction = in_array( $attributes['default_direction'], array( 'eseq-to-midi', 'midi-to-eseq' ), true )
			? $attributes['default_direction']
			: 'eseq-to-midi';
		$handler   = APS_EMC_Request_Handler::instance();
		$max_files = max( 1, (int) apply_filters( 'aps_emc_max_batch_files', 50 ) );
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
				'disklavTooMany'         => __( 'PIANODIR.FIL supports up to 60 songs. Remove some files or create more than one set.', 'eseq-midi-converter' ),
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

				<div class="aps-emc__direction" role="group" aria-label="<?php esc_attr_e( 'Conversion direction', 'eseq-midi-converter' ); ?>">
					<button class="aps-emc__direction-button<?php echo 'eseq-to-midi' === $direction ? ' is-active' : ''; ?>" type="button" data-direction="eseq-to-midi" aria-label="<?php esc_attr_e( 'Convert E-SEQ to MIDI', 'eseq-midi-converter' ); ?>" aria-pressed="<?php echo 'eseq-to-midi' === $direction ? 'true' : 'false'; ?>">
						<span class="aps-emc__direction-format">E-SEQ</span><span aria-hidden="true">→</span><span class="aps-emc__direction-format">MIDI</span>
					</button>
					<button class="aps-emc__direction-button<?php echo 'midi-to-eseq' === $direction ? ' is-active' : ''; ?>" type="button" data-direction="midi-to-eseq" aria-label="<?php esc_attr_e( 'Convert MIDI to E-SEQ', 'eseq-midi-converter' ); ?>" aria-pressed="<?php echo 'midi-to-eseq' === $direction ? 'true' : 'false'; ?>">
						<span class="aps-emc__direction-format">MIDI</span><span aria-hidden="true">→</span><span class="aps-emc__direction-format">E-SEQ</span>
					</button>
				</div>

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
							<div class="aps-emc__pianodir-metadata" data-pianodir-metadata>
								<label for="<?php echo esc_attr( $instance_id ); ?>-disk-title">
									<span><?php esc_html_e( 'Disk/album title', 'eseq-midi-converter' ); ?></span>
									<small><?php esc_html_e( 'Optional · 64 ASCII characters', 'eseq-midi-converter' ); ?></small>
								</label>
								<input id="<?php echo esc_attr( $instance_id ); ?>-disk-title" type="text" maxlength="64" autocomplete="off" data-disk-title>
								<p id="<?php echo esc_attr( $instance_id ); ?>-pianodir-help"><?php esc_html_e( 'The download is a ZIP file set for copying to Disklavier media, not a formatted floppy-disk image.', 'eseq-midi-converter' ); ?></p>
							</div>
						</div>

						<label class="aps-emc__compatibility" data-playback-option<?php echo 'eseq-to-midi' === $direction ? '' : ' hidden'; ?>>
							<input type="checkbox" data-playback-fix checked>
							<span><strong><?php esc_html_e( 'Repair silent MIDI playback automatically', 'eseq-midi-converter' ); ?></strong><small><?php esc_html_e( 'Repairs an unrestored early channel-volume (CC7) zero when notes follow. Turn this off only to preserve the original controller data exactly.', 'eseq-midi-converter' ); ?></small></span>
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
					<div class="aps-emc__files" data-files></div>
					<div class="aps-emc__batch-actions">
						<button type="button" class="aps-emc__button aps-emc__button--primary" data-convert><?php esc_html_e( 'Convert files', 'eseq-midi-converter' ); ?></button>
						<button type="button" class="aps-emc__button aps-emc__button--secondary" data-cancel hidden><?php esc_html_e( 'Cancel remaining', 'eseq-midi-converter' ); ?></button>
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
			<p><?php esc_html_e( 'Silent-MIDI playback repair is automatic for E-SEQ-to-MIDI conversion. Visitors can open Options to disable it for exact controller preservation or to choose FIL/MDA output in the other direction. FIL output can also be downloaded as a Disklavier-ready ZIP set with PIANODIR.FIL.', 'eseq-midi-converter' ); ?></p>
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
