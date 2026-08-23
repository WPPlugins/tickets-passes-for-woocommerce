<?php
defined('ABSPATH') or die('No script kiddies please!');

class TPFW_DB_Installer
{
	const DB_VERSION = '1.0.0';

	protected $sPrefix;

	/**
	 * @param string $sPrefix Option prefix used for the stored schema version ('tpfw').
	 */
	public function __construct($sPrefix)
	{
		$this->sPrefix = $sPrefix;
		$this->maybe_install();
	}

	/**
	 * Creates the tables once per DB_VERSION bump, then records the new version.
	 *
	 * @return void
	 */
	public function maybe_install()
	{
		if(get_option('tpfw_db_version') === self::DB_VERSION)
		{
			return;
		}

		$this->install();
		update_option('tpfw_db_version', self::DB_VERSION);
	}


	/**
	 * Creates any missing table.
	 *
	 * CREATE TABLE IF NOT EXISTS never alters a table that already exists, so a schema change
	 * has to go with a DB_VERSION bump and a matching ALTER.
	 *
	 * @return void
	 */
	public function install()
	{
		global $wpdb;
		$sCharsetCollate = $wpdb->get_charset_collate();
		$sPrefix         = $wpdb->prefix;

		$aTables = array();

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_tickets` (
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
			PRIMARY KEY (`id`),
			UNIQUE KEY `nano_id` (`nano_id`),
			KEY `product_id` (`product_id`),
			KEY `user_id` (`user_id`),
			KEY `order_id` (`order_id`)
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_tickets_stats` (
			`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`nano_id_fk` VARCHAR(32) NOT NULL,
			`user_id` BIGINT UNSIGNED NOT NULL,
			`created` DATETIME NULL DEFAULT NULL,
			`updated` DATETIME NULL DEFAULT NULL,
			`deleted` DATETIME NULL DEFAULT NULL,
			PRIMARY KEY (`id`),
			KEY `nano_id_fk` (`nano_id_fk`)
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_timeslot_tickets` (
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
			PRIMARY KEY (`id`),
			UNIQUE KEY `nano_id` (`nano_id`),
			KEY `timeslot_id` (`timeslot_id`),
			KEY `product_id` (`product_id`),
			KEY `user_id` (`user_id`),
			KEY `order_id` (`order_id`)
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_timeslot_tickets_stats` (
			`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`nano_id_fk` VARCHAR(32) NOT NULL,
			`user_id` BIGINT UNSIGNED NOT NULL,
			`created` DATETIME NULL DEFAULT NULL,
			`updated` DATETIME NULL DEFAULT NULL,
			`deleted` DATETIME NULL DEFAULT NULL,
			PRIMARY KEY (`id`),
			KEY `nano_id_fk` (`nano_id_fk`)
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_timeslots` (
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
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_timeslots_recurring` (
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
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_timeslot_reservations` (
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
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_pass` (
			`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`nano_id` VARCHAR(32) NOT NULL,
			`parent_nano_id_fk` VARCHAR(32) NULL DEFAULT NULL,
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
			PRIMARY KEY (`id`),
			UNIQUE KEY `nano_id` (`nano_id`),
			KEY `parent_nano_id_fk` (`parent_nano_id_fk`),
			KEY `product_id` (`product_id`),
			KEY `user_id` (`user_id`),
			KEY `order_id` (`order_id`)
		) {$sCharsetCollate};";

		$aTables[] = "CREATE TABLE IF NOT EXISTS `{$sPrefix}tpfw_pass_stats` (
			`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`nano_id_fk` VARCHAR(32) NOT NULL,
			`user_id` BIGINT UNSIGNED NOT NULL,
			`created` DATETIME NULL DEFAULT NULL,
			`updated` DATETIME NULL DEFAULT NULL,
			`deleted` DATETIME NULL DEFAULT NULL,
			PRIMARY KEY (`id`),
			KEY `nano_id_fk` (`nano_id_fk`)
		) {$sCharsetCollate};";

		foreach($aTables as $sTableSQL)
		{
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- schema DDL built from $wpdb->prefix and get_charset_collate(); identifiers cannot be placeholders.
			$wpdb->query($sTableSQL);
		}
	}
}
