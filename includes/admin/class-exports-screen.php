<?php
/**
 * Evidence & Exports — the one screen where a person goes to get a file.
 *
 * A rail of plain links, one section per kind of file, and one section built
 * per request. Every section enters through the `dpma_export_sections` filter,
 * Free's own included, so an extension adds beside Free's sections the same
 * way and no section is special-cased here.
 *
 * Without JavaScript nothing changes: the rail is links, the server picks the
 * open section from `?section=`, and every section's form is the native POST
 * or GET it already was. A script only ever enhances a form in the open section.
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Feature_Flags;
use Dpma\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Exports_Screen
 */
final class Exports_Screen {

	/**
	 * Admin page slug.
	 */
	public const PAGE_SLUG = 'dpma-exports';

	/**
	 * Singleton instance
	 *
	 * @var Exports_Screen|null
	 */
	private static ?Exports_Screen $instance = null;

	/**
	 * Get singleton instance
	 *
	 * @return Exports_Screen
	 */
	public static function instance(): Exports_Screen {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — Free's own sections join through the same filter an
	 * extension uses, ahead of the default priority so they list first.
	 */
	private function __construct() {
		add_filter( 'dpma_export_sections', array( self::class, 'add_own_sections' ), 5 );
		add_action( 'admin_init', array( self::class, 'redirect_moved_tab' ) );
	}

	/**
	 * Send the retired Attestation Export tab address to its section.
	 *
	 * Runs on admin_init: the Acknowledgements page is registered, so core has
	 * not denied the request yet. A viewer without the section is not redirected
	 * and stays on the Acknowledgements screen.
	 *
	 * @return void
	 */
	public static function redirect_moved_tab(): void {
		if ( 'dpma-acknowledgements' !== Request::get_key( 'page' ) || 'attestation' !== Request::get_key( 'tab' ) ) {
			return;
		}

		$url = self::url( 'attestation' );
		if ( '' === $url ) {
			return;
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Free's own sections.
	 *
	 * Each `render` is a static callable: this filter runs while the admin menu
	 * is built, on every admin page, so a listener must load nothing.
	 *
	 * @param mixed $sections Sections gathered so far.
	 * @return array<string,mixed>
	 */
	public static function add_own_sections( $sections ): array {
		$sections = is_array( $sections ) ? $sections : array();

		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			return $sections;
		}

		// An auditor holds the view capability only and may run this export; the
		// section asks for the manage capability only of someone who has it.
		$sections['attestation'] = array(
			'label'      => __( 'Attestation record', 'dantian-policy-management' ),
			'summary'    => __( 'Who acknowledged which document and when, for a date range, as a CSV or signed PDF.', 'dantian-policy-management' ),
			'capability' => current_user_can( 'dpma_manage_acknowledgements' ) ? 'dpma_manage_acknowledgements' : 'dpma_view_acknowledgements',
			'render'     => static fn() => \Dpma\Attestation_Export::instance()->render_form(),
		);

		$sections['compliance-summary'] = array(
			'label'      => __( 'Compliance summary', 'dantian-policy-management' ),
			'summary'    => __( 'Each document\'s completion figures as a CSV, the table on Compliance Overview.', 'dantian-policy-management' ),
			'capability' => 'dpma_view_analytics',
			'render'     => static fn() => Compliance_Overview::instance()->render_export_section(),
		);

		return $sections;
	}

	/**
	 * The sections the viewer may open, in the order they were added.
	 *
	 * An entry that is not an array, lacks a key, names no capability or whose
	 * `render` is not callable is dropped, as is one the viewer lacks the
	 * capability for.
	 *
	 * Filter `dpma_export_sections` collects the sections. Each entry is keyed
	 * by a lowercase section id (letters, digits, dashes, underscores) and holds
	 * `label` (rail text and heading), `summary` (one plain sentence under the
	 * heading), `capability` (the capability a viewer needs to see it) and
	 * `render` (a callable that prints the section). `render` runs only for the
	 * open section, inside the page's markup, so it prints the section's body
	 * and no heading of its own. The filter runs while the admin menu is built,
	 * on every admin page: a listener must load nothing there, and the capability
	 * only decides who sees the section, so the handlers it reaches keep their
	 * own checks.
	 *
	 * @return array<string,array{label:string,summary:string,capability:string,render:callable}>
	 */
	public static function sections(): array {
		/**
		 * Filters the sections of the Evidence & Exports screen.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,array{label:string,summary:string,capability:string,render:callable}> $sections Sections by id.
		 */
		$gathered = apply_filters( 'dpma_export_sections', array() );
		if ( ! is_array( $gathered ) ) {
			return array();
		}

		$sections = array();
		foreach ( $gathered as $id => $section ) {
			if ( ! is_string( $id ) || '' === $id || sanitize_key( $id ) !== $id || ! is_array( $section ) ) {
				continue;
			}
			foreach ( array( 'label', 'summary', 'capability' ) as $key ) {
				if ( ! isset( $section[ $key ] ) || ! is_string( $section[ $key ] ) || '' === $section[ $key ] ) {
					continue 2;
				}
			}
			if ( ! isset( $section['render'] ) || ! is_callable( $section['render'] ) ) {
				continue;
			}
			if ( ! current_user_can( $section['capability'] ) ) {
				continue;
			}
			$sections[ $id ] = array(
				'label'      => $section['label'],
				'summary'    => $section['summary'],
				'capability' => $section['capability'],
				'render'     => $section['render'],
			);
		}

		return $sections;
	}

	/**
	 * The capability the menu item needs: the first visible section's.
	 *
	 * WordPress takes one capability per page. Every user's value is one they
	 * hold, and the page re-filters what it shows.
	 *
	 * @return string Empty when the viewer has no section.
	 */
	public static function menu_capability(): string {
		foreach ( self::sections() as $section ) {
			return $section['capability'];
		}
		return '';
	}

	/**
	 * The section to build: the requested one, else the first the viewer may open.
	 *
	 * An unknown or hidden `section` falls to the first, so the address is no
	 * way to learn that a section exists.
	 *
	 * @return string Empty when the viewer has no section.
	 */
	public static function open_section(): string {
		$ids = array_keys( self::sections() );
		if ( array() === $ids ) {
			return '';
		}
		return Request::get_key( 'section', $ids, (string) $ids[0] );
	}

	/**
	 * The address of the screen, or of one section on it.
	 *
	 * @param string               $section Section id; empty for the screen's first section.
	 * @param array<string,scalar> $args    Query arguments to carry to the section.
	 * @return string Empty when the section is not one the viewer may open.
	 */
	public static function url( string $section = '', array $args = array() ): string {
		$ids = array_keys( self::sections() );
		if ( array() === $ids || ( '' !== $section && ! in_array( $section, $ids, true ) ) ) {
			return '';
		}

		$query = array( 'page' => self::PAGE_SLUG );
		if ( '' !== $section ) {
			$query['section'] = $section;
		}

		return add_query_arg( array_merge( $args, $query ), admin_url( 'admin.php' ) );
	}

	/**
	 * Whether the screen is the one being shown and the given section is open.
	 *
	 * @param string $hook    Current admin page hook (the value passed to admin_enqueue_scripts).
	 * @param string $section Section id.
	 * @return bool
	 */
	public static function is_open( string $hook, string $section ): bool {
		return \Dpma\Plugin::is_admin_page( $hook, self::PAGE_SLUG ) && self::open_section() === $section;
	}

	/**
	 * Render the screen: the rail, and the open section's body.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$sections = self::sections();
		if ( array() === $sections ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		$open_id = self::open_section();
		$open    = $sections[ $open_id ];
		?>
		<div class="wrap dpma-settings-wrap dpma-admin-root">
			<h1><?php esc_html_e( 'Evidence & Exports', 'dantian-policy-management' ); ?></h1>
			<p class="dpma-section-description"><?php esc_html_e( 'Choose the file you need. Each one is built from the site\'s records at the moment you ask for it.', 'dantian-policy-management' ); ?></p>

			<?php /* No data-storage-key and no tab script: each section is a plain link, the server builds only the open one, and the rail needs nothing from JavaScript. */ ?>
			<div class="dpma-settings-tabs dpma-settings-tabs--vertical">
				<nav class="dpma-tabs-nav" aria-label="<?php esc_attr_e( 'Exports', 'dantian-policy-management' ); ?>">
					<?php foreach ( $sections as $id => $section ) : ?>
						<a class="dpma-tabs-nav__button<?php echo esc_attr( $id === $open_id ? ' is-active' : '' ); ?>"
							href="<?php echo esc_url( self::url( (string) $id ) ); ?>"
							<?php echo $id === $open_id ? 'aria-current="page"' : ''; ?>>
							<?php echo esc_html( $section['label'] ); ?>
						</a>
					<?php endforeach; ?>
				</nav>

				<div class="dpma-tab-panels">
					<section class="dpma-tab-panel is-active" aria-labelledby="dpma-exports-heading">
						<h2 id="dpma-exports-heading"><?php echo esc_html( $open['label'] ); ?></h2>
						<p class="dpma-section-description"><?php echo esc_html( $open['summary'] ); ?></p>
						<?php call_user_func( $open['render'] ); ?>
					</section>
				</div>
			</div>

			<?php $this->render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * The footer line: where to read a report on screen.
	 *
	 * @return void
	 */
	private function render_footer(): void {
		if ( ! Feature_Flags::is_ack_system_enabled() || ! current_user_can( 'dpma_view_acknowledgements' ) ) {
			return;
		}

		$reports_url = add_query_arg(
			array(
				'page' => 'dpma-acknowledgements',
				'tab'  => 'reports',
			),
			admin_url( 'admin.php' )
		);
		?>
		<p class="description">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: link to the Reports tab of the Acknowledgements screen. */
					__( 'To read a report on screen, or to export one person\'s status as a CSV, open %s.', 'dantian-policy-management' ),
					'<a href="' . esc_url( $reports_url ) . '">' . esc_html__( 'Acknowledgements → Reports', 'dantian-policy-management' ) . '</a>'
				),
				array( 'a' => array( 'href' => array() ) )
			);
			?>
		</p>
		<?php
	}
}
