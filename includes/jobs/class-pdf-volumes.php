<?php
/**
 * Multi-volume PDF output for async jobs (D-4, operator decision D-10).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

use Dpma\Dompdf_Renderer;
use Dpma\Private_Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Renders one PDF volume per job step and packages the result.
 *
 * A single Dompdf render cannot be chunked, so a very large export is split
 * into volumes of a bounded row count, each rendered in its own step. One
 * volume is delivered as the PDF itself; more than one as a ZIP of
 * "Part i of n" PDFs with a README naming the parts (D-10).
 *
 * Files are written to `*.part` and renamed, so a step re-run after a crash
 * never leaves a truncated file under the final name.
 */
final class Pdf_Volumes {

	/**
	 * Render one volume into the job's work directory.
	 *
	 * @param Job_Context         $ctx  Per-tick handle (decides where the file goes).
	 * @param string              $html Volume HTML.
	 * @param string              $css  Author stylesheet.
	 * @param array<string,mixed> $opts Optional: 'title', 'renderer' (a Dompdf_Renderer).
	 * @return string|\WP_Error Absolute path of the written volume.
	 */
	public static function render_volume( Job_Context $ctx, string $html, string $css = '', array $opts = array() ) {
		$renderer = $opts['renderer'] ?? null;
		if ( ! $renderer instanceof Dompdf_Renderer ) {
			$renderer = new Dompdf_Renderer();
		}
		$bytes = $renderer->generate_pdf(
			$html,
			'volume.pdf',
			(string) ( $opts['title'] ?? '' ),
			'S',
			'portrait',
			$css,
			array()
		);
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return new \WP_Error( 'dpma_pdf_unavailable', __( 'The PDF could not be generated.', 'dantian-policy-management' ) );
		}
		$written = self::write( $ctx->output_path( 'pdf' ), $bytes );

		// Dompdf's object graph is cyclic, so it outlives the render until the collector
		// runs. A job renders one volume per step in a loop; collect it here so the next
		// volume does not start on top of this one's garbage.
		unset( $bytes, $renderer );
		gc_collect_cycles();

		return $written;
	}

	/**
	 * Package rendered volumes as the job's output file: the PDF itself when
	 * there is one volume, otherwise a ZIP of "Part i of n" PDFs plus a README.
	 *
	 * @param Job_Context $ctx          Per-tick handle.
	 * @param string[]    $paths        Volume paths, in order.
	 * @param string      $display_base Download name without extension.
	 * @return array{path: string, display_name: string, mime: string}|\WP_Error A Step_Result::done() file.
	 */
	public static function package( Job_Context $ctx, array $paths, string $display_base ) {
		$paths = array_values( $paths );
		$base  = sanitize_file_name( $display_base );
		$base  = '' !== $base ? $base : 'export';
		$count = count( $paths );

		if ( 0 === $count ) {
			return new \WP_Error( 'dpma_pdf_no_volumes', __( 'There was nothing to export.', 'dantian-policy-management' ) );
		}
		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || ! self::inside( $ctx, $path ) || ! is_file( $path ) ) {
				return new \WP_Error( 'dpma_pdf_volume_missing', __( 'A part of the export is missing. Please start it again.', 'dantian-policy-management' ) );
			}
		}

		if ( 1 === $count ) {
			return array(
				'path'         => $paths[0],
				'display_name' => $base . '.pdf',
				'mime'         => 'application/pdf',
			);
		}

		if ( ! class_exists( '\\ZipArchive' ) ) {
			return new \WP_Error( 'dpma_zip_unavailable', __( 'This export is too large for one PDF, and the server cannot create ZIP files to split it into parts. Ask your host to enable the PHP zip extension, or narrow the export.', 'dantian-policy-management' ) );
		}

		$final = $ctx->output_path( 'zip' );
		$part  = $final . '.part';
		$zip   = new \ZipArchive();
		if ( true !== $zip->open( $part, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return new \WP_Error( 'dpma_zip_failed', __( 'The export file could not be created.', 'dantian-policy-management' ) );
		}

		$names = array();
		foreach ( $paths as $i => $path ) {
			$name = sprintf(
				/* translators: 1: export name, 2: part number, 3: number of parts. */
				__( '%1$s - Part %2$d of %3$d', 'dantian-policy-management' ),
				$base,
				$i + 1,
				$count
			);
			$name    = sanitize_file_name( $name ) . '.pdf';
			$names[] = $name;
			$zip->addFile( $path, $name );
		}
		$readme = sprintf(
			/* translators: %d: number of parts. */
			_n( 'This export is split into %d part.', 'This export is split into %d parts.', $count, 'dantian-policy-management' ),
			$count
		) . "\n\n" . implode( "\n", $names ) . "\n";
		$zip->addFromString( 'README.txt', $readme );

		if ( true !== $zip->close() ) {
			self::discard( $ctx, $part );
			return new \WP_Error( 'dpma_zip_failed', __( 'The export file could not be created.', 'dantian-policy-management' ) );
		}

		// libzip wrote the archive under the process umask. It holds the same files
		// as the volumes, so it takes the same mode; the rename keeps it (LEAD-15).
		if ( ! Private_Storage::restrict( $part ) ) {
			self::discard( $ctx, $part );
			return new \WP_Error( 'dpma_zip_failed', __( 'The export file could not be created.', 'dantian-policy-management' ) );
		}

		$moved = self::move( $part, $final );
		if ( $moved instanceof \WP_Error ) {
			self::discard( $ctx, $part );
			return $moved;
		}

		// The parts are inside the archive now. They name the people in the export,
		// so none stays beside it for the job's retention period (OOS-PHP-19).
		foreach ( $paths as $path ) {
			self::discard( $ctx, $path );
		}
		return array(
			'path'         => $final,
			'display_name' => $base . '.zip',
			'mime'         => 'application/zip',
		);
	}

	/**
	 * Write bytes to `$path.part` at the private file mode, then rename to $path.
	 * The volumes name the people in the export (LEAD-15).
	 *
	 * @param string $path  Final path.
	 * @param string $bytes Content.
	 * @return string|\WP_Error The final path.
	 */
	private static function write( string $path, string $bytes ) {
		if ( ! Private_Storage::put_private( $path, $bytes ) ) {
			return new \WP_Error( 'dpma_pdf_write_failed', __( 'The PDF could not be saved.', 'dantian-policy-management' ) );
		}
		return $path;
	}

	/**
	 * Rename a `.part` file to its final name.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return string|\WP_Error The destination.
	 */
	private static function move( string $from, string $to ) {
		$fs = Private_Storage::filesystem();
		if ( null === $fs || ! $fs->move( $from, $to, true ) ) {
			return new \WP_Error( 'dpma_pdf_write_failed', __( 'The PDF could not be saved.', 'dantian-policy-management' ) );
		}
		return $to;
	}

	/**
	 * Delete a file this class wrote, once it is proven to sit directly in the
	 * job's work directory. A path that is missing, or resolves anywhere else,
	 * is left alone.
	 *
	 * @param Job_Context $ctx  Per-tick handle.
	 * @param string      $path Path.
	 * @return void
	 */
	private static function discard( Job_Context $ctx, string $path ): void {
		if ( ! is_file( $path ) || ! self::inside( $ctx, $path ) ) {
			return;
		}
		wp_delete_file( $path );
	}

	/**
	 * Whether $path sits directly in the job's work directory.
	 *
	 * @param Job_Context $ctx  Per-tick handle.
	 * @param string      $path Path.
	 * @return bool
	 */
	private static function inside( Job_Context $ctx, string $path ): bool {
		$dir  = realpath( $ctx->work_dir() );
		$real = realpath( $path );
		return false !== $dir && false !== $real && wp_normalize_path( dirname( $real ) ) === wp_normalize_path( $dir );
	}
}
