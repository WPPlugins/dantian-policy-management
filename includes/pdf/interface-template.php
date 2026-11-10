<?php
/**
 * PDF Template Interface
 *
 * Contract for swappable PDF templates. The Free plugin ships exactly one
 * implementation (Default_Template) which preserves the historical PDF
 * rendering behaviour; PDF_Manager::active_template() answers with the
 * template the render uses.
 *
 * RA-PHP-S1-04 — an extension contract: a method added here is a fatal error
 * for every template written before it, so the interface requires only what
 * 1.0.0 required. Optional, probed by the Settings card with method_exists():
 *
 * - `get_preview_image_urls(): string[]` — URLs of the card thumbnails,
 *   first is page 1 (empty or absent = no thumbnail).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Interface PDF_Template_Interface
 */
interface PDF_Template_Interface {

	/**
	 * Stable, lowercase identifier. The default template's id is "default".
	 */
	public function get_id(): string;

	/**
	 * Human-readable label shown on the Settings card.
	 */
	public function get_label(): string;

	/**
	 * Short description rendered on the Settings card (one or two sentences).
	 */
	public function get_description(): string;

	/**
	 * Build the Dompdf chrome for this template: the running header/footer
	 * (and, when a cover page is requested via $meta['cover'], the cover) as
	 * HTML/CSS, plus the optional @page margin override.
	 *
	 * @param array $meta Document + branding metadata assembled by
	 *                    PDF_Manager::build_branded_pdf_html().
	 * @return array{header?:string,footer?:string,cover?:string,css?:string,page_margin?:string} page_margin: 1–4 CSS lengths (number + mm|cm|in|pt|px), validated by PDF_Manager::page_box_css().
	 */
	public function get_dompdf_chrome( array $meta ): array;
}
