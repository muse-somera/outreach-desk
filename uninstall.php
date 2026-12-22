<?php
/**
 * Runs when the plugin is DELETED from the Plugins screen (not when it is just deactivated).
 *
 * It removes the reminder-email settings and its schedule. It deliberately does NOT delete
 * your threads: they are a record you may need, and a plugin deletion (or a mis-click) should
 * never erase it silently. Use "Export backup" in the desk first if you want a copy, and
 * remove the saved threads yourself if you truly want them gone.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'outreach_desk_settings' );
wp_clear_scheduled_hook( 'outreach_desk_digest' );
