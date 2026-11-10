<?php
/**
 * The capabilities this plugin owns, declared by name.
 *
 * Uninstall strips these from every role, and the plugin's own grants must be a
 * subset of them: a grant that is missing here would survive an uninstall that
 * was asked to remove the plugin's capabilities. A test reads the Activator's
 * grant ledger and fails when an entry names a capability this class does not.
 *
 * Pure data with no WordPress calls, so uninstall.php can load it without the
 * autoloader. The audience-list capabilities are not repeated here: they come
 * from `User_List::get_full_caps()`, which uninstall loads beside this class.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Declared capability inventory.
 */
final class Capability_Registry {

	/**
	 * Plural capability-type name of the Document type (the second element of
	 * `CPT_Manager::DOCUMENT_CAPABILITY_TYPE`).
	 *
	 * @var string
	 */
	public const DOCUMENT_PLURAL = 'dpma_documents';

	/**
	 * Plural capability-type name of the FAQ type (the second element of
	 * `CPT_Manager::FAQ_CAPABILITY_TYPE`).
	 *
	 * @var string
	 */
	public const FAQ_PLURAL = 'dpma_faqs';

	/**
	 * The plugin's own capabilities that are not a post type's primitives.
	 *
	 * @var list<string>
	 */
	public const CUSTOM = array(
		'dpma_manage_settings',
		'dpma_approve_edits',
		'dpma_view_analytics',
		'dpma_manage_acknowledgements',
		'dpma_view_acknowledgements',
		'dpma_view_all_documents',
	);

	/**
	 * Verbs `map_meta_cap` can turn into a primitive of a plugin-owned type.
	 * `create_posts` is `edit_{plural}` and `read` stays core's own, so neither
	 * is listed.
	 *
	 * @var list<string>
	 */
	private const CONTENT_VERBS = array(
		'edit',
		'edit_others',
		'edit_published',
		'edit_private',
		'publish',
		'delete',
		'delete_others',
		'delete_published',
		'delete_private',
		'read_private',
	);

	/**
	 * Every primitive capability `map_meta_cap` can require for the plugin-owned
	 * Document and FAQ types.
	 *
	 * Singular names (`edit_dpma_document`) are meta capabilities and are never
	 * granted.
	 *
	 * @return string[]
	 */
	public static function content(): array {
		$caps = array();
		foreach ( array( self::DOCUMENT_PLURAL, self::FAQ_PLURAL ) as $plural ) {
			foreach ( self::CONTENT_VERBS as $verb ) {
				$caps[] = $verb . '_' . $plural;
			}
		}
		return $caps;
	}

	/**
	 * Every capability the plugin grants, apart from the audience lists'.
	 * Uninstall removes these from every role.
	 *
	 * @return string[]
	 */
	public static function owned(): array {
		return array_merge( self::CUSTOM, self::content() );
	}
}
