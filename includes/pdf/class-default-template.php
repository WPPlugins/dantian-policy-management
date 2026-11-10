<?php
/**
 * Default PDF Template
 *
 * Default PDF template: supplies the Dompdf chrome (header, footer,
 * branded structured cover) for the Free single-document export.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Class Default_Template
 */
class Default_Template implements PDF_Template_Interface {

	/**
	 * Top page margin. The cover shell's top offset is its negation.
	 *
	 * @var string
	 */
	private const MARGIN_TOP = '30mm';

	/**
	 * Left and right page margins. The cover shell's left offset is the negation.
	 *
	 * @var string
	 */
	private const MARGIN_SIDE = '16mm';

	/**
	 * Bottom page margin.
	 *
	 * @var string
	 */
	private const MARGIN_BOTTOM = '24mm';

	/**
	 * The template's `@page` margin shorthand (top, right, bottom, left). Also the
	 * fallback PDF_Manager uses for a template that supplies no page margin.
	 *
	 * @var string
	 */
	public const PAGE_MARGIN = self::MARGIN_TOP . ' ' . self::MARGIN_SIDE . ' ' . self::MARGIN_BOTTOM . ' ' . self::MARGIN_SIDE;

	/**
	 * The default template's id.
	 *
	 * @var string
	 */
	public const ID = 'default';

	public function get_id(): string {
		return self::ID;
	}

	public function get_label(): string {
		return __( 'Dantian Policy Management Default', 'dantian-policy-management' );
	}

	public function get_description(): string {
		return __( 'Clean single-column layout — header band and cover page carrying your logo, brand colour and organisation name, with a footer showing the regulatory identifier and confidentiality level.', 'dantian-policy-management' );
	}

	/**
	 * Picker-card thumbnails, first is page 1.
	 *
	 * The bundled default.png already shows a body page, so the template lists one image.
	 *
	 * @return string[] Image URLs.
	 */
	public function get_preview_image_urls(): array {
		return array( DPMA_PLUGIN_URL . 'assets/img/pdf-templates/default.png' );
	}

	/**
	 * Dompdf chrome for the default template.
	 *
	 * Returns the running header/footer markup, CSS and page margins that
	 * PDF_Manager::build_branded_pdf_html() wraps around the document body.
	 * Presence of this method opts the template into the Dompdf branded path.
	 *
	 * @param array $meta Resolved document/branding values.
	 * @return array{page_margin:string,css:string,header:string,footer:string}
	 */
	public function get_dompdf_chrome( array $meta ): array {
		$logo = '';
		if ( '' !== $meta['logo_path'] && file_exists( $meta['logo_path'] ) ) {
			$logo = '<img src="' . esc_attr( $meta['logo_path'] ) . '">';
		}

		$footer_left = $meta['org_legal_name'];
		if ( '' !== $meta['reg_id'] ) {
			$reg         = trim( $meta['reg_id_label'] . ' ' . $meta['reg_id'] );
			$footer_left = '' !== $footer_left ? $footer_left . ' · ' . $reg : $reg;
		}

		$export = sprintf(
			/* translators: 1: export date/time, 2: site name, 3: site URL. */
			__( 'Exported %1$s from %2$s — %3$s', 'dantian-policy-management' ),
			$meta['export_datetime'],
			$meta['site_name'],
			$meta['site_url']
		);

		// BL-SBF-2 — every rule the markup needs lives here, in the stylesheet
		// Dompdf_Renderer::make_instance() registers through Dompdf's Stylesheet
		// API; the markup carries classes only, never a style attribute. Each
		// selector out-ranks the document stylesheet's element rules (`table`,
		// `th, td`) that load after it, so the cascade resolves exactly as the
		// inline declarations it replaces did.
		$css = '#dpma-rh{position:fixed;top:-22mm;left:0;right:0;height:18mm;}'
			. '#dpma-rh table{width:100%;border-collapse:collapse;}'
			. '#dpma-rh td{vertical-align:bottom;border:none;padding:0;}'
			. '#dpma-rh .logo{width:34mm;}'
			. '#dpma-rh .logo img{max-height:11mm;max-width:32mm;}'
			. '#dpma-rh .ttl{text-align:center;font-weight:bold;font-size:8.5pt;color:#333333;}'
			. '#dpma-rh .ver{text-align:right;font-size:8pt;color:#888888;width:22mm;}'
			. '#dpma-rh .rule{border-bottom:2px solid ' . $this->brand_colour( $meta ) . ';margin-top:1.5mm;}'
			. '#dpma-rf{position:fixed;bottom:-18mm;left:0;right:0;color:#888888;}'
			. '#dpma-rf .rule{border-top:1px solid #cccccc;margin-bottom:1.5mm;}'
			. '#dpma-rf table{width:100%;border-collapse:collapse;font-size:7.5pt;}'
			. '#dpma-rf td{border:none;padding:0;}'
			. '#dpma-rf .org{text-align:left;width:40%;}'
			. '#dpma-rf .cls{text-align:center;width:20%;}'
			. '#dpma-rf .pg{text-align:right;width:40%;}'
			. '#dpma-rf .exp{text-align:center;font-size:7pt;color:#999999;margin-top:0.5mm;}';

		$header = '<div id="dpma-rh"><table><tr>'
			. '<td class="logo">' . $logo . '</td>'
			. '<td class="ttl">' . esc_html( $meta['title'] ) . '</td>'
			. '<td class="ver">' . esc_html( $meta['version'] ) . '</td>'
			. '</tr></table><div class="rule"></div></div>';

		// One translated unit, so a locale can reorder the number and the total. Both
		// arguments are fixed markup/tokens: the engine fills the page number from
		// the span's counter and Dompdf_Renderer replaces {{DPMA_PAGES}}.
		$page_of = sprintf(
			/* translators: 1: current page number (filled in by the PDF engine), 2: total page count. */
			esc_html__( 'Page %1$s of %2$s', 'dantian-policy-management' ),
			'<span class="dpma-pageno"></span>',
			'{{DPMA_PAGES}}'
		);

		$footer = '<div id="dpma-rf"><div class="rule"></div><table><tr>'
			. '<td class="org">' . esc_html( $footer_left ) . '</td>'
			. '<td class="cls">' . esc_html( $meta['confidentiality'] ) . '</td>'
			. '<td class="pg">' . $page_of . '</td>'
			. '</tr></table><div class="exp">' . esc_html( $export ) . '</div></div>';

		$chrome = array(
			'page_margin' => self::PAGE_MARGIN,
			'css'         => $css,
			'header'      => $header,
			'footer'      => $footer,
		);

		if ( isset( $meta['cover'] ) && is_array( $meta['cover'] ) ) {
			$chrome['cover'] = $this->build_dompdf_cover( $meta );
			$chrome['css']  .= $this->cover_css( $meta );
		}

		return $chrome;
	}

	/**
	 * Resolve the brand colour to a value that is safe to interpolate into CSS.
	 *
	 * F2-20: the colour was spliced raw into three CSS declarations, validated
	 * only by the single caller (PDF_Manager::build_branded_pdf_html). But
	 * get_dompdf_chrome() is a PUBLIC INTERFACE method (interface-template.php)
	 * whose contract does not ask the caller to sanitise. The template's safety
	 * therefore rested on an invariant held entirely outside it — fine while the
	 * one caller happened to sanitise, and silently untrue the moment another
	 * caller of that contract did not.
	 *
	 * Validating at the point of use costs one call and makes the contract
	 * self-enforcing.
	 *
	 * @param array $meta Resolved document/branding values.
	 * @return string A #rrggbb colour, or the neutral default.
	 */
	private function brand_colour( array $meta ): string {
		$brand = isset( $meta['brand'] ) && is_string( $meta['brand'] ) ? sanitize_hex_color( $meta['brand'] ) : null;

		return ( is_string( $brand ) && '' !== $brand ) ? $brand : '#1a1a1a';
	}

	/**
	 * Build the Dompdf cover page for the default template.
	 *
	 * Neutral, centred, structured layout: logo, document-type chip, title,
	 * a short brand-colour rule, a centred governance metadata table, and the
	 * boilerplate at the foot — the page-1 equivalent of the historical
	 * cover, expressed natively for Dompdf. Wrapped in the full-bleed,
	 * z-indexed shell that paints over the running header/footer on page 1.
	 *
	 * @param array $meta Resolved document/branding values incl. $meta['cover'].
	 * @return string Full cover block HTML.
	 */
	private function build_dompdf_cover( array $meta ): string {
		$cover = $meta['cover'];

		$logo = '';
		if ( '' !== $meta['logo_path'] && file_exists( $meta['logo_path'] ) ) {
			$logo = '<div class="dpma-cover-logo"><img src="' . esc_attr( $meta['logo_path'] ) . '"></div>';
		}

		$pill = '';
		if ( '' !== (string) $cover['doc_type'] ) {
			$pill = '<div class="dpma-cover-pill">' . esc_html( $cover['doc_type'] ) . '</div>';
		}

		$rows_html = '';
		foreach ( $cover['rows'] as $row ) {
			$rows_html .= '<tr>'
				. '<td class="k">' . esc_html( (string) $row[0] ) . '</td>'
				. '<td class="v">' . esc_html( (string) $row[1] ) . '</td>'
				. '</tr>';
		}
		$meta_table = '' !== $rows_html
			? '<table class="dpma-cover-meta">' . $rows_html . '</table>'
			: '';

		$boilerplate = '';
		if ( '' !== (string) $cover['boilerplate'] ) {
			$boilerplate = '<div class="dpma-cover-boilerplate">' . esc_html( $cover['boilerplate'] ) . '</div>';
		}

		$inner = '<div class="dpma-cover-inner">'
			. $logo
			. $pill
			. '<div class="dpma-cover-title">' . esc_html( $meta['title'] ) . '</div>'
			. '<div class="dpma-cover-rule"></div>'
			. $meta_table
			. '</div>'
			. $boilerplate;

		// The full-sheet shell and the page break that follows it are styled by
		// cover_css(); see its notes on how the shell paints over the chrome.
		return '<div class="dpma-cover">' . $inner . '</div>'
			. '<div class="dpma-cover-break">&nbsp;</div>';
	}

	/**
	 * Stylesheet rules for the cover built by build_dompdf_cover().
	 *
	 * Appended to the chrome CSS only when a cover is rendered. The brand colour
	 * is interpolated after brand_colour() has validated it, the same way the
	 * running header's rule is built.
	 *
	 * Specificity is chosen against the document stylesheet that loads after
	 * this one: `.dpma-cover-meta` (a class) out-ranks its `table` rule for the
	 * margin, and `.dpma-cover-meta td.k` / `td.v` out-rank `th, td` for the
	 * border, padding, alignment and size. The cover table deliberately sets no
	 * width or background, so it keeps the document stylesheet's full width and
	 * zebra rows, as it always has.
	 *
	 * @param array $meta Resolved document/branding values.
	 * @return string CSS.
	 */
	private function cover_css( array $meta ): string {
		$brand = $this->brand_colour( $meta );

		// Absolutely-positioned, high-z-index cover shell: it fills the whole A4
		// sheet on page 1 and paints over the fixed running header/footer there,
		// while the page margins stay uniform so the chrome survives on pages 2+.
		// Anchored to the page top-left via negative offsets derived from the same
		// constants as the @page margin, so the two cannot drift; the trailing
		// zero-height break sends the body to page 2.
		return '.dpma-cover{position:absolute;top:-' . self::MARGIN_TOP . ';left:-' . self::MARGIN_SIDE . ';width:210mm;height:297mm;z-index:1000;overflow:hidden;background:#ffffff;}'
			. '.dpma-cover-break{page-break-after:always;}'
			. '.dpma-cover-inner{padding:34mm 20mm 0 20mm;text-align:center;}'
			. '.dpma-cover-logo{margin-bottom:8mm;}'
			. '.dpma-cover-logo img{max-height:24mm;max-width:70mm;}'
			. '.dpma-cover-pill{background:' . $brand . ';color:#ffffff;font-size:8pt;font-weight:bold;text-transform:uppercase;padding:1.4mm 4mm;border-radius:1mm;margin-bottom:6mm;display:inline-block;}'
			. '.dpma-cover-title{font-size:24pt;font-weight:bold;color:#1a1a1a;line-height:1.2;margin-bottom:5mm;}'
			. '.dpma-cover-rule{width:40mm;border-top:2px solid ' . $brand . ';margin:0 auto 7mm auto;}'
			. '.dpma-cover-meta{margin:0 auto;border-collapse:collapse;}'
			. '.dpma-cover-meta td.k{text-align:right;font-weight:bold;color:#555555;padding:1mm 3mm;font-size:9.5pt;border:none;white-space:nowrap;}'
			. '.dpma-cover-meta td.v{text-align:left;color:#1a1a1a;padding:1mm 3mm;font-size:9.5pt;border:none;}'
			. '.dpma-cover-boilerplate{position:absolute;left:20mm;right:20mm;bottom:24mm;text-align:center;font-style:italic;font-size:8pt;color:#666666;line-height:1.4;}';
	}
}
