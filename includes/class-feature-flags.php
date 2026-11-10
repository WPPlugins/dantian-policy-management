<?php
/**
 * Feature Flags Resolver
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Feature_Flags
 *
 * Resolves the plugin's feature switches from its own settings. Each value is
 * read from the site option the matching Settings screen saves.
 */
class Feature_Flags {

	/**
	 * Whether the Regulatory Frameworks taxonomy is enabled.
	 *
	 * Reads the site option so installs that enabled the framework via the
	 * settings page continue to work.
	 *
	 * @return bool
	 */
	public static function is_regulatory_frameworks_enabled(): bool {
		return (bool) get_option( 'dpma_enable_regulatory_frameworks', false );
	}

	/**
	 * Whether Page Gating is enabled.
	 *
	 * Page gating (restrict pages until required documents are acknowledged) is
	 * an opt-in feature: off by default so a fresh install isn't surprised by an
	 * access-control surface it didn't ask for. When off, the Page Gating submenu
	 * is not registered and no gating rules are enforced. Reads the site option
	 * so installs that enabled it via Settings → Features keep working.
	 *
	 * @return bool
	 */
	public static function is_page_gating_enabled(): bool {
		return (bool) get_option( 'dpma_enable_page_gating', false );
	}

	/**
	 * Whether the acknowledgement system is enabled.
	 *
	 * On by default: a fresh install acknowledges documents until an admin
	 * switches the system off under Settings → Features.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function is_ack_system_enabled(): bool {
		return (bool) get_option( 'dpma_enable_ack_system', true );
	}

	/**
	 * Whether the Edit Suggestions feature is enabled.
	 *
	 * Opt-in: off by default, so a fresh install registers no suggestion
	 * surfaces until an admin switches it on under Settings → Features.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function is_suggestions_enabled(): bool {
		return (bool) get_option( 'dpma_enable_suggestions', false );
	}

	/**
	 * Whether Ack Campaigns are enabled.
	 *
	 * Campaigns group documents into named acknowledgement drives for roll-up
	 * reporting. Only meaningful when the acknowledgement system itself is on,
	 * so it inherits that switch.
	 *
	 * @return bool
	 */
	public static function is_ack_campaigns_enabled(): bool {
		return self::is_ack_system_enabled();
	}

	/**
	 * Whether the Pending Approvals admin page should be registered.
	 *
	 * The page must be reachable whenever version approval is switched on
	 * (the normal workflow), OR whenever there is at least one in-flight
	 * pending version stranded from a prior toggle-on period — otherwise
	 * the Overview KPI card's link 403s and the frontend
	 * [dpma_pending_approvals] queue has no admin counterpart to resolve it.
	 *
	 * @param bool $version_approval_enabled Whether dpma_enable_version_approval is on.
	 * @param int  $pending_count            Count of documents with an in-flight pending version.
	 * @return bool
	 */
	public static function should_offer_pending_approvals( bool $version_approval_enabled, int $pending_count ): bool {
		return $version_approval_enabled || $pending_count > 0;
	}
}
