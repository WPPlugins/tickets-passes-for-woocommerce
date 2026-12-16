<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Creates the plugin's nine custom tables and tracks the installed schema version.
 *
 * Runs on every load rather than only on activation, because activation does not fire on
 * plugin updates - bumping DB_VERSION is what triggers the next install pass.
 */
class TPFW_DB_Installer
{
	// 1.0.4 added no table and no column. It existed so that a site which recorded 1.0.3 at the
	// end of a pass that had actually failed part-way ran the pass again: before 1.0.4 the
	// version was stored whatever happened, and recording it is what stops the installer from
	// ever trying again.
	// 1.0.5 adds a product_id index to the three row tables - the QR redraw control counts a
	// product's issued codes, which was a full scan on every product edit screen.
	// 1.0.6 adds manual_cancelled_at to the two ticket row tables. The issue path refills a
	// line by un-deleting rows it already has, and without this column it could not tell a row
	// the order cancelled from one an admin cancelled on purpose - so it resurrected the second
	// kind. Rows deleted before the upgrade stay NULL: they are not retrospectively claimed as
	// manual cancels, which keeps the upgrade from changing what any existing line does.
	// 1.0.7 gives passes the same explicit manual-cancellation marker as tickets.
	// 1.0.8 adds no table and no column. It exists to trigger migrate_renamed_cron_hooks() -
	// see there - on the next load of every already-installed site.
	// 1.0.9 adds no table and no column. It exists to trigger migrate_option_autoload().
	const DB_VERSION = '1.0.9';

	// Transient set after a failed install pass; see maybe_install().
	const RETRY_BACKOFF = 'tpfw_db_install_backoff';

	// The nine tables, unprefixed. uninstall.php keeps its own copy: it runs without this file.
	const TABLES = array('tpfw_tickets', 'tpfw_tickets_stats', 'tpfw_timeslot_tickets', 'tpfw_timeslot_tickets_stats', 'tpfw_timeslots', 'tpfw_timeslots_recurring', 'tpfw_timeslot_reservations', 'tpfw_pass', 'tpfw_pass_stats');

	/**
	 * Adds a deleted subsite's tables to the ones WordPress drops (wpmu_drop_tables).
	 *
	 * @param string[] $aTables Table names WordPress will drop.
	 * @param int      $iBlogID The site being deleted.
	 * @return string[]
	 */
	public static function add_site_tables($aTables, $iBlogID)
	{
		global $wpdb;
		$sPrefix = $wpdb->get_blog_prefix($iBlogID);
		foreach(self::TABLES as $sTable) { $aTables[] = $sPrefix . $sTable; }
		return $aTables;
	}

	/**
	 * Runs the schema check immediately - the class is only ever instantiated on plugin load.
	 */
	public function __construct()
	{
		$this->maybe_install();
	}

	/**
	 * Whether the recorded schema version matches this build.
	 *
	 * @return bool
	 */
	public static function schema_is_current()
	{
		return get_option('tpfw_db_version') === self::DB_VERSION;
	}

	/**
	 * Creates the tables once per DB_VERSION bump, then records the new version.
	 *
	 * The version is recorded only after a complete pass. Recording it is the point of no
	 * return - the check above is what stops every later page load - so a pass that could not
	 * finish must leave the old value in place and be retried later (after the backoff) instead.
	 *
	 * @return bool True when the schema is current, false when a required step failed.
	 */
	public function maybe_install()
	{
		if(self::schema_is_current())
		{
			return true;
		}

		// After a failed pass, wait an hour before the next one instead of re-running every
		// CREATE/SHOW and logging on each request. Still false, so every schema-gated sales and
		// issue path stays closed meanwhile. Activation clears this to retry at once.
		if(get_transient(self::RETRY_BACKOFF))
		{
			return false;
		}

		$this->migrate_renamed_cron_hooks();
		$this->migrate_option_autoload();

		if($this->install() === false)
		{
			set_transient(self::RETRY_BACKOFF, 1, HOUR_IN_SECONDS);
			error_log('TPFW: database install failed; leaving tpfw_db_version unchanged and retrying in an hour'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a schema that did not land has no user-facing place to report itself outside activation.
			return false;
		}

		update_option('tpfw_db_version', self::DB_VERSION);
		return true;
	}

	/**
	 * Cancels the expired-reservations cron event under its old misspelled hook name.
	 *
	 * Runs once per upgrade pass (gated by the same DB_VERSION check as the schema itself).
	 * wp_clear_scheduled_hook() only matches an event scheduled with the exact args it is
	 * given, so wp_unschedule_hook() - the any-args, no-group form - is used instead to be
	 * sure a live site's queued event is actually cancelled. A fresh install never has the
	 * old event queued, so this is a no-op there. TPFW_Cronjobs::load_cronjobs() schedules
	 * the new hook name on every load, so nothing here needs to do that.
	 *
	 * @return void
	 */
	private function migrate_renamed_cron_hooks()
	{
		// Unconditional: wp_next_scheduled() without args only finds an event scheduled with none.
		wp_unschedule_hook('tpfw_minut_delete_expired_reservations_cronjob');
	}


	/**
	 * Turns autoload on for tpfw_profile_path_migrated.
	 *
	 * Versions 1.4.1 to 1.5.0 wrote it with autoload off, and migrate_custom_profile_dir()
	 * reads it on every request and returns before anything rewrites it, so upgraded sites
	 * paid one extra SELECT per request. Nothing untrusted here: a fixed option name, and
	 * wp_set_option_autoload() is a no-op when the option does not exist.
	 *
	 * @return void
	 */
	private function migrate_option_autoload()
	{
		wp_set_option_autoload('tpfw_profile_path_migrated', true);
	}


	/**
	 * Creates any missing table.
	 *
	 * CREATE TABLE IF NOT EXISTS never alters a table that already exists, so a schema change
	 * has to go with a DB_VERSION bump and a matching ALTER.
	 *
	 * @return bool False as soon as a required statement fails. Zero affected rows is not a
	 *              failure - DDL affects no rows on success.
	 */
	public function install()
	{
		global $wpdb;
		$sPrefix  = $wpdb->prefix;
		$sCharset = $wpdb->charset;
		$sCollate = $wpdb->collate;

		// Every CREATE binds the table name, charset and collation through %i. get_charset_collate()
		// leaves out whichever name is empty and lets MySQL fill it in - the database default for
		// both, or the charset's default collation - so ask MySQL for that same answer. Untrusted:
		// nothing; the names are wpdb's connection settings and the server's own answers.
		if(empty($sCharset) && empty($sCollate))
		{
			$aDefault = $wpdb->get_row('SELECT @@character_set_database AS sCharset, @@collation_database AS sCollate;', ARRAY_A);
			$sCharset = $aDefault['sCharset'] ?? '';
			$sCollate = $aDefault['sCollate'] ?? '';
		}
		elseif(empty($sCollate))
		{
			$sCollate = $wpdb->get_var($wpdb->prepare('SELECT DEFAULT_COLLATE_NAME FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = %s;', $sCharset));
		}
		elseif(empty($sCharset))
		{
			$sCharset = $wpdb->get_var($wpdb->prepare('SELECT CHARACTER_SET_NAME FROM information_schema.COLLATIONS WHERE COLLATION_NAME = %s;', $sCollate));
		}
		if(empty($sCharset) || empty($sCollate))
		{
			return false;
		}

		// One literal per table; || stops at the first CREATE that fails, as the loop did.
		if(
			   $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`nano_id` VARCHAR(32) NOT NULL,
				`product_id` BIGINT UNSIGNED NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`order_id` BIGINT UNSIGNED NOT NULL,
				`order_line_id` BIGINT UNSIGNED NOT NULL,
				`valid_duration` INT UNSIGNED NOT NULL DEFAULT 0,
				`valid_from` DATETIME NULL DEFAULT NULL,
				`valid_to` DATETIME NULL DEFAULT NULL,
				`max_uses` INT UNSIGNED NOT NULL DEFAULT 1,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				`manual_cancelled_at` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				UNIQUE KEY `nano_id` (`nano_id`),
				KEY `product_id` (`product_id`),
				KEY `user_id` (`user_id`),
				KEY `order_id` (`order_id`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_tickets', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`nano_id_fk` VARCHAR(32) NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				KEY `nano_id_fk` (`nano_id_fk`),
				KEY `user_created` (`user_id`, `created`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_tickets_stats', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`timeslot_id` VARCHAR(32) NOT NULL,
				`nano_id` VARCHAR(32) NOT NULL,
				`product_id` BIGINT UNSIGNED NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`order_id` BIGINT UNSIGNED NOT NULL,
				`order_line_id` BIGINT UNSIGNED NOT NULL,
				`before_checkin_duration` INT NOT NULL DEFAULT 0,
				`valid_from` DATETIME NULL DEFAULT NULL,
				`valid_to` DATETIME NULL DEFAULT NULL,
				`max_uses` INT UNSIGNED NOT NULL DEFAULT 1,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				`manual_cancelled_at` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				UNIQUE KEY `nano_id` (`nano_id`),
				KEY `timeslot_id` (`timeslot_id`),
				KEY `product_id` (`product_id`),
				KEY `user_id` (`user_id`),
				KEY `order_id` (`order_id`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_timeslot_tickets', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`nano_id_fk` VARCHAR(32) NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				KEY `nano_id_fk` (`nano_id_fk`),
				KEY `user_created` (`user_id`, `created`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_timeslot_tickets_stats', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` VARCHAR(32) NOT NULL,
				`product_id` BIGINT UNSIGNED NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`start` DATETIME NULL DEFAULT NULL,
				`end` DATETIME NULL DEFAULT NULL,
				`available_slots` INT UNSIGNED NOT NULL DEFAULT 0,
				`timeslot_recurring_id_fk` VARCHAR(32) NULL DEFAULT NULL,
				`manual` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				KEY `product_id` (`product_id`),
				KEY `timeslot_recurring_id_fk` (`timeslot_recurring_id_fk`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_timeslots', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` VARCHAR(32) NOT NULL,
				`start` DATETIME NULL DEFAULT NULL,
				`end` DATETIME NULL DEFAULT NULL,
				`slot_start` TIME NULL DEFAULT NULL,
				`slot_end` TIME NULL DEFAULT NULL,
				`weekday` TINYINT UNSIGNED NOT NULL DEFAULT 0,
				`week_number_start` INT NOT NULL DEFAULT 0,
				`week_number_end` INT NOT NULL DEFAULT 0,
				`available_slots` INT UNSIGNED NOT NULL DEFAULT 0,
				`product_id` BIGINT UNSIGNED NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				KEY `product_id` (`product_id`),
				KEY `end` (`end`),
				KEY `updated` (`updated`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_timeslots_recurring', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`timeslot_id` VARCHAR(32) NOT NULL,
				`reservation_id` VARCHAR(32) NOT NULL,
				`product_id` BIGINT UNSIGNED NOT NULL,
				`quantity` INT UNSIGNED NOT NULL DEFAULT 1,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`order_id` BIGINT UNSIGNED NULL DEFAULT NULL,
				`order_line_id` BIGINT UNSIGNED NULL DEFAULT NULL,
				`valid_from` DATETIME NULL DEFAULT NULL,
				`valid_to` DATETIME NULL DEFAULT NULL,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				KEY `reservation_id` (`reservation_id`),
				KEY `timeslot_id` (`timeslot_id`),
				KEY `order_id` (`order_id`),
				KEY `valid_to` (`valid_to`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_timeslot_reservations', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`nano_id` VARCHAR(32) NOT NULL,
				`parent_nano_id_fk` VARCHAR(32) NULL DEFAULT NULL,
				`guest_slot` TINYINT UNSIGNED NULL DEFAULT NULL,
				`product_id` BIGINT UNSIGNED NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`user_payer_id` BIGINT UNSIGNED NOT NULL,
				`order_id` BIGINT UNSIGNED NOT NULL,
				`order_line_id` BIGINT UNSIGNED NOT NULL,
				`firstname` VARCHAR(255) NULL DEFAULT NULL,
				`lastname` VARCHAR(255) NULL DEFAULT NULL,
				`valid_duration` INT UNSIGNED NOT NULL DEFAULT 0,
				`valid_from` DATETIME NULL DEFAULT NULL,
				`valid_to` DATETIME NULL DEFAULT NULL,
				`max_uses` INT UNSIGNED NOT NULL DEFAULT 1,
				`profile_image_type` VARCHAR(10) NULL DEFAULT NULL,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				`manual_cancelled_at` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				UNIQUE KEY `nano_id` (`nano_id`),
				UNIQUE KEY `parent_guest_slot` (`parent_nano_id_fk`, `guest_slot`),
				KEY `parent_nano_id_fk` (`parent_nano_id_fk`),
				KEY `product_id` (`product_id`),
				KEY `user_id` (`user_id`),
				KEY `order_id` (`order_id`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_pass', $sCharset, $sCollate)) === false

			|| $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`nano_id_fk` VARCHAR(32) NOT NULL,
				`user_id` BIGINT UNSIGNED NOT NULL,
				`created` DATETIME NULL DEFAULT NULL,
				`updated` DATETIME NULL DEFAULT NULL,
				`deleted` DATETIME NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				KEY `nano_id_fk` (`nano_id_fk`),
				KEY `user_created` (`user_id`, `created`)
			) DEFAULT CHARACTER SET %i COLLATE %i;', $sPrefix . 'tpfw_pass_stats', $sCharset, $sCollate)) === false
		)
		{
			return false;
		}

		// CREATE TABLE IF NOT EXISTS leaves an existing table exactly as it is, so an index added
		// after a site's first install only arrives through here.
		foreach(array('tpfw_tickets_stats', 'tpfw_timeslot_tickets_stats', 'tpfw_pass_stats') as $sStatsTable)
		{
			if(!$this->maybe_add_index($sPrefix.$sStatsTable, 'user_created'))
			{
				return false;
			}
		}

		// The three admin dashboards page by ORDER BY created DESC, and the product page and
		// cron filter timeslots by start; neither had an index, so both were full scans.
		foreach(array('tpfw_tickets', 'tpfw_timeslot_tickets', 'tpfw_pass') as $sRowTable)
		{
			if(!$this->maybe_add_index($sPrefix.$sRowTable, 'created'))
			{
				return false;
			}
		}
		if(!$this->maybe_add_index($sPrefix.'tpfw_timeslots', 'product_start'))
		{
			return false;
		}

		// The QR redraw control counts and pages a product's issued codes by product_id, and the
		// row tables were only ever queried by nano id or by date before that.
		foreach(array('tpfw_tickets', 'tpfw_timeslot_tickets', 'tpfw_pass') as $sRowTable)
		{
			if(!$this->maybe_add_index($sPrefix.$sRowTable, 'product_id'))
			{
				return false;
			}
		}

		// Tells a row the ORDER cancelled from one an ADMIN cancelled on the dashboard. The
		// issue path refills a line by un-deleting rows it already has, and only the second
		// kind must be left alone. Rows deleted before this column existed stay NULL, so the
		// upgrade never retro-classifies an old cancel as manual.
		foreach(array('tpfw_tickets', 'tpfw_timeslot_tickets') as $sRowTable)
		{
			if(!$this->maybe_add_column($sPrefix.$sRowTable, 'manual_cancelled_at'))
			{
				return false;
			}
		}
		if(!$this->maybe_add_column($sPrefix.'tpfw_pass', 'manual_cancelled_at'))
		{
			return false;
		}

		// A guest pass claims a numbered slot under its parent, and the unique index is what
		// refuses a second row for a slot that is already taken. The named lock around minting
		// is the first line; this is the one that still holds when GET_LOCK does not - a
		// connection pool can hand the INSERT to a different backend than the lock was taken on.
		// Rows that predate the column keep guest_slot NULL, and MySQL counts NULLs as distinct,
		// so the index goes on without touching them and they simply claim no number.
		if(!$this->maybe_add_column($sPrefix.'tpfw_pass', 'guest_slot'))
		{
			return false;
		}
		if(!$this->maybe_add_index($sPrefix.'tpfw_pass', 'parent_guest_slot'))
		{
			return false;
		}

		return true;
	}


	/**
	 * Adds a column to an existing table, unless it is already there.
	 *
	 * Same reasoning as maybe_add_index(): CREATE TABLE IF NOT EXISTS never alters a table that
	 * exists, so a column added after a site's first install only arrives through here.
	 *
	 * Untrusted: nothing; both arguments are literals from install(). The table reaches SQL only
	 * through %i, and each column's definition is its own literal ALTER - a name with no ALTER
	 * here fails, so a typo cannot record the schema version.
	 *
	 * @param string $sTable  Full table name, prefix included.
	 * @param string $sColumn Column name.
	 * @return bool False when the lookup or the ALTER fails.
	 */
	private function maybe_add_column($sTable, $sColumn)
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- schema inspection on install.
		$aExisting = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $sTable, $sColumn));
		if(!$this->lookup_ok($wpdb, $aExisting)) return false;
		if(!empty($aExisting)) return true;

		$mResult = match($sColumn)
		{
			'manual_cancelled_at' => $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD COLUMN `manual_cancelled_at` DATETIME NULL DEFAULT NULL', $sTable)),
			'guest_slot'          => $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD COLUMN `guest_slot` TINYINT UNSIGNED NULL DEFAULT NULL AFTER `parent_nano_id_fk`', $sTable)),
			default               => false,
		};
		return $mResult !== false;
	}



	/**
	 * Adds an index to an existing table, unless it is already there.
	 *
	 * MySQL has no ADD KEY IF NOT EXISTS, and this runs on every DB_VERSION bump, so the
	 * existence check is the idempotency.
	 *
	 * Untrusted: nothing; both arguments are literals from install(). The table reaches SQL only
	 * through %i, and each index's columns are its own literal ALTER - a name with no ALTER here
	 * fails, so a typo cannot record the schema version.
	 *
	 * @param string $sTable Full table name, prefix included.
	 * @param string $sIndex Index name.
	 * @return bool False when the lookup or the ALTER fails.
	 */
	private function maybe_add_index($sTable, $sIndex)
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- schema inspection on install.
		$aExisting = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $sTable, $sIndex));
		if(!$this->lookup_ok($wpdb, $aExisting)) return false;
		if(!empty($aExisting)) return true;

		$mResult = match($sIndex)
		{
			'user_created'      => $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY `user_created` (`user_id`, `created`)', $sTable)),
			'created'           => $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY `created` (`created`)', $sTable)),
			'product_start'     => $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY `product_start` (`product_id`, `start`)', $sTable)),
			'product_id'        => $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY `product_id` (`product_id`)', $sTable)),
			'parent_guest_slot' => $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD UNIQUE KEY `parent_guest_slot` (`parent_nano_id_fk`, `guest_slot`)', $sTable)),
			default             => false,
		};
		return $mResult !== false;
	}


	/**
	 * Whether a SHOW COLUMNS / SHOW INDEX answer can be trusted.
	 *
	 * An empty list means the column or index is not there. false, null or a last_error means
	 * the question was never answered, which is not the same thing: read that way round, a
	 * database that cannot be inspected looks exactly like one that needs the ALTER, and the
	 * pass reports success on a schema nobody checked.
	 *
	 * @param object $wpdb     The database handle the lookup ran on.
	 * @param mixed  $mResults Whatever get_results() returned.
	 * @return bool
	 */
	private function lookup_ok($wpdb, $mResults)
	{
		if($mResults === false || $mResults === null)
		{
			return false;
		}
		return !(is_object($wpdb) && isset($wpdb->last_error) && $wpdb->last_error !== '');
	}
}
// shortcut: fires only where the plugin is loaded in network admin (network-activated); a per-site
// activation leaves the tables on site delete, as before.
add_filter('wpmu_drop_tables', array('TPFW_DB_Installer', 'add_site_tables'), 10, 2);
