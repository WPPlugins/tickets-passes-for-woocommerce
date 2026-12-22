<?php
/**
 * Runs when the plugin is DELETED from the Plugins screen - not on deactivation.
 *
 * Two tiers, deliberately:
 *
 *  - Always removed: this plugin's own settings, the Scanner role it adds, and its scheduled
 *    events. All of that is configuration, it is ours alone, and reactivating rebuilds it.
 *
 *  - Only on explicit opt-in: the nine data tables and the generated QR/PDF/photo files.
 *    Those are sales and admission records. Someone clicking "Delete" to troubleshoot a
 *    plugin conflict must not silently destroy a season's ticket history, and a venue may
 *    still be legally required to hold it. This mirrors WooCommerce's own WC_REMOVE_ALL_DATA
 *    convention: define TPFW_REMOVE_ALL_DATA as true in wp-config.php to wipe everything.
 */

defined('WP_UNINSTALL_PLUGIN') or die('No script kiddies please!');

/**
 * Configuration-only cleanup. Safe to run unconditionally.
 *
 * @return void
 */
function tpfw_uninstall_site()
{
	global $wpdb;

	// Read before the delete loop below: the upload folder is named after this, so losing
	// it first would leave the files behind with no way to find them.
	$sUploadSlug = get_option('tpfw_upload_slug');
	$aUploadSettings = get_option('tpfw_general_settings_options');
	$sMigrationSource = get_option('tpfw_profile_migration_source');

	$aOptions = array(
		'tpfw_general_settings_options',
		'tpfw_email_settings_options',
		'tpfw_api_settings_options',
		'tpfw_db_version',
		'tpfw_rewrite_version',
		'tpfw_scanner_rewrite_version', // legacy, superseded by tpfw_rewrite_version
		'tpfw_scanner_role_version',
		'tpfw_upload_slug',
		'tpfw_profile_path_migrated',
		'tpfw_profile_migration_source',
		'tpfw_qr_redraw_jobs',
		'tpfw_expired_reservation_cursor',
		'tpfw_expired_reservation_skipped',
	);
	foreach($aOptions as $sOption)
	{
		delete_option($sOption);
	}
	delete_transient('tpfw_db_install_backoff');

	// Both are recurring, so they survive deletion of the code that handled them and keep
	// firing a hook nothing listens to until someone clears them by hand.
	wp_clear_scheduled_hook('tpfw_hourly_create_recurring_timeslots_cronjob');
	wp_clear_scheduled_hook('tpfw_minute_delete_expired_reservations_cronjob');

	// A QR redraw left running when the plugin was deleted has batches queued in both places a
	// single event can live: WordPress's own cron array, and Action Scheduler's tables. Each
	// batch carries (product id, type) as args, and wp_clear_scheduled_hook() and
	// as_unschedule_all_actions() with a group both match on args - empty args matched none of
	// them. These two forms match the hook whatever the args. Same for queued gift emails and revoke retries.
	wp_unschedule_hook('tpfw_qr_redraw_batch');
	wp_unschedule_hook('tpfw_retry_gift_pass_email');
	wp_unschedule_hook('tpfw_clear_ended_order_passes');
	wp_unschedule_hook('tpfw_requeue_ended_order_passes');
	foreach(array('pass', 'ticket', 'timeslot') as $sType)
	{
		wp_unschedule_hook('tpfw_retry_revoke_' . $sType);
		wp_unschedule_hook('tpfw_retry_revoke_rows_' . $sType);
	}
	if(function_exists('as_unschedule_all_actions'))
	{
		as_unschedule_all_actions('tpfw_qr_redraw_batch');
	}

	tpfw_uninstall_scanner_role();

	if(!defined('TPFW_REMOVE_ALL_DATA') || TPFW_REMOVE_ALL_DATA !== true)
	{
		return;
	}

	// ---- opt-in destructive section below this line ----

	// Read before the tables go: in a hand-picked photo folder, which may be shared, these rows
	// are the only record of which files are the plugin's. A failed read deletes none of them.
	$aPhotoRows = $wpdb->get_results($wpdb->prepare('SELECT nano_id, profile_image_type FROM %i WHERE profile_image_type IS NOT NULL AND profile_image_type != %s', $wpdb->prefix.'tpfw_pass', ''));
	if(!is_array($aPhotoRows) || $wpdb->last_error !== '')
	{
		$aPhotoRows = array();
	}

	// Child rows first is irrelevant for DROP, but the order keeps the list readable and
	// matches the installer. Names are hardcoded literals, never user input.
	$aTables = array(
		'tpfw_tickets',
		'tpfw_tickets_stats',
		'tpfw_timeslot_tickets',
		'tpfw_timeslot_tickets_stats',
		'tpfw_timeslots',
		'tpfw_timeslots_recurring',
		'tpfw_timeslot_reservations',
		'tpfw_pass',
		'tpfw_pass_stats',
	);
	foreach($aTables as $sTable)
	{
		$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix.$sTable));
	}

	// Product settings (_tpfw_* post meta) and the per-unit ids on order lines (tpfw_* order
	// item meta, plus the hidden _tpfw_* gift bookkeeping there) are this plugin's too. Products
	// and orders themselves are left alone.
	$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $wpdb->esc_like('_tpfw_') . '%'));
	$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->esc_like('tpfw_') . '%', $wpdb->esc_like('_tpfw_') . '%'));
	// With HPOS the order-level flag (_tpfw_codes_issued) lives in wc_orders_meta, not postmeta.
	$sOrdersMeta = $wpdb->prefix . 'wc_orders_meta';
	if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($sOrdersMeta))) === $sOrdersMeta)
		$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s', $sOrdersMeta, $wpdb->esc_like('_tpfw_') . '%'));

	tpfw_uninstall_delete_uploads($sUploadSlug, $aUploadSettings, $sMigrationSource, $aPhotoRows);
	// Kept on a plain uninstall so emailed QR and PDF links still verify after a reinstall.
	delete_option('tpfw_file_secret');
}

/**
 * Removes the Scanner role from the current site. Users keep their accounts; they simply lose
 * this role.
 *
 * remove_role() alone deletes only the role definition and leaves 'tpfw_scanner' in every
 * holder's saved capabilities, so a reinstall that recreates the role would silently hand door
 * access back to staff who may have left since. Each holder loses the role first, while it still
 * exists (WP_User::remove_role() ignores a role that is not registered). Both are no-ops if the
 * role was never created. Runs per site: get_users() and WP_User read the current blog.
 *
 * @return void
 */
function tpfw_uninstall_scanner_role()
{
	foreach(get_users(array('role' => 'tpfw_scanner', 'fields' => 'ID')) as $iUserID)
	{
		$oUser = new WP_User($iUserID);
		$oUser->remove_role('tpfw_scanner');
	}
	remove_role('tpfw_scanner');
}

/**
 * Removes the generated QR codes, guest passes, PDFs, previews and pass photos.
 *
 * Everything the plugin writes lives under uploads/tpfw-<slug>/ (uploads/tpfw/ for a site that
 * predates the per-site random slug), except pass photos when a custom folder was configured -
 * that path is read back out of the settings, and out of the profile-upload migration source,
 * before they are deleted. Only the two plugin roots are removed recursively. A custom folder
 * was the owner's choice and may hold other files, so only the photos the pass rows name are
 * deleted from it, and the folder itself stays.
 *
 * @param string $sUploadSlug      Per-site random slug stored in the 'tpfw_upload_slug' option.
 * @param array  $aSettings        'tpfw_general_settings_options' option value.
 * @param string $sMigrationSource 'tpfw_profile_migration_source' option value: a pending old
 *                                 profile-photo path left by migrate_custom_profile_dir(), if any.
 * @param array  $aPhotoRows       tpfw_pass rows (nano_id, profile_image_type) that record a photo.
 * @return void
 */
function tpfw_uninstall_delete_uploads($sUploadSlug = '', $aSettings = array(), $sMigrationSource = '', $aPhotoRows = array())
{
	$aUpload = wp_upload_dir();
	if(!empty($aUpload['error']) || empty($aUpload['basedir']))
	{
		return;
	}

	// 'tpfw' is the pre-randomisation folder name, kept here so a site that ran an early
	// build does not get files orphaned in it.
	$aDirs = array(trailingslashit($aUpload['basedir']).'tpfw');
	if(is_string($sUploadSlug) && preg_match('/^[a-f0-9]{10}$/', $sUploadSlug))
	{
		$aDirs[] = trailingslashit($aUpload['basedir']).'tpfw-'.$sUploadSlug;
	}

	$aCustomPaths = array($sMigrationSource);
	if(is_array($aSettings)) $aCustomPaths[] = $aSettings['sProfileUploadPath'] ?? '';
	foreach($aCustomPaths as $sCustom)
	{
		if(!is_string($sCustom) || !preg_match('#^[A-Za-z0-9_/-]+$#', $sCustom) || strpos($sCustom, '..') !== false) continue;
		$sCustom = trim($sCustom, '/');
		if($sCustom !== '') tpfw_uninstall_delete_photos(trailingslashit($aUpload['basedir']).$sCustom, trailingslashit($aUpload['basedir']), $aPhotoRows);
	}

	foreach($aDirs as $sDir)
	{
		tpfw_uninstall_rmdir($sDir, trailingslashit($aUpload['basedir']));
	}
}

/**
 * Deletes the plugin's pass photos from a folder it does not own, and nothing else there.
 *
 * Untrusted: the folder (from a settings snapshot) and the rows (read back from the database).
 * The folder must resolve, through realpath(), to a directory inside uploads/; a file name is
 * built only from a nano id of plain characters and a safelisted image extension, so a row
 * can never name a path outside that folder or a file the plugin did not write.
 *
 * @param string $sDir       Custom photo folder.
 * @param string $sBaseDir   Uploads base directory; nothing outside it is touched.
 * @param array  $aPhotoRows tpfw_pass rows (nano_id, profile_image_type) that record a photo.
 * @return void
 */
function tpfw_uninstall_delete_photos($sDir, $sBaseDir, $aPhotoRows)
{
	$sReal = realpath($sDir);
	$sBase = realpath($sBaseDir);
	if($sReal === false || $sBase === false || !is_array($aPhotoRows) || empty($aPhotoRows))
	{
		return;
	}

	$sReal = wp_normalize_path($sReal);
	$sBase = trailingslashit(wp_normalize_path($sBase));
	if(strpos($sReal, $sBase) !== 0 || !is_dir($sReal))
	{
		return;
	}

	global $wp_filesystem;
	if(!function_exists('WP_Filesystem'))
	{
		require_once ABSPATH.'wp-admin/includes/file.php';
	}
	if(!WP_Filesystem())
	{
		return;
	}

	foreach($aPhotoRows as $oRow)
	{
		if(!is_object($oRow) || !preg_match('/^[A-Za-z0-9-]+\z/', (string)($oRow->nano_id ?? '')) || !in_array($oRow->profile_image_type ?? '', array('jpeg', 'jpg', 'png', 'webp'), true)) continue;
		$sFile = $sReal.'/'.$oRow->nano_id.'.'.$oRow->profile_image_type;
		if(is_file($sFile)) $wp_filesystem->delete($sFile);
	}
}

/**
 * Recursive delete, refusing to act outside the uploads directory.
 *
 * realpath() resolves symlinks and traversal before the prefix test, so a tampered settings
 * value cannot walk this out of uploads/ and into the rest of the site.
 *
 * @param string $sDir     Directory to remove.
 * @param string $sBaseDir Uploads base directory; nothing outside it is touched.
 * @return void
 */
function tpfw_uninstall_rmdir($sDir, $sBaseDir)
{
	$sReal = realpath($sDir);
	$sBase = realpath($sBaseDir);
	if($sReal === false || $sBase === false)
	{
		return;
	}

	$sReal = wp_normalize_path($sReal);
	$sBase = trailingslashit(wp_normalize_path($sBase));
	if(strpos($sReal, $sBase) !== 0 || !is_dir($sReal))
	{
		return;
	}

	global $wp_filesystem;
	if(!function_exists('WP_Filesystem'))
	{
		require_once ABSPATH.'wp-admin/includes/file.php';
	}
	// Returns false on hosts that need FTP/SSH credentials, which uninstall cannot prompt for;
	// leaving the files behind is the only safe outcome there.
	if(WP_Filesystem())
	{
		$wp_filesystem->delete($sReal, true);
	}
}

// On multisite WordPress runs this file once, not once per site, so every site's tables and
// options would otherwise survive on all but the one that happened to be current.
if(is_multisite())
{
	$tpfw_aSiteIDs = get_sites(array('fields' => 'ids', 'number' => 0));
	foreach($tpfw_aSiteIDs as $tpfw_iSiteID)
	{
		switch_to_blog($tpfw_iSiteID);
		tpfw_uninstall_site();
		restore_current_blog();
	}
}
else
{
	tpfw_uninstall_site();
}
