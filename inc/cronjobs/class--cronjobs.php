<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Scheduled maintenance for timeslot products.
 *
 * Two jobs: generating the next batch of recurring timeslots, and releasing reservations
 * whose hold has expired.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
class TPFW_Cronjobs
{
	protected $oFunctions;

	/**
	 * The order statuses a product lets the expiry job clean up, limited to unpaid ones.
	 *
	 * Products saved by earlier versions could list processing, completed or refunded; those are
	 * dropped here, so an old setting can never release or remove a paid line.
	 *
	 * @param int    $iProductID Timeslot product id.
	 * @param string $sMetaKey   _tpfw_timeslot_ticket_reservation_status_delete or ..._orderline_status_delete.
	 * @return string[]
	 */
	private function cleanup_statuses($iProductID, $sMetaKey)
	{
		$aSaved = get_post_meta($iProductID, $sMetaKey, true);
		$aDefault = array('on-hold', 'cancelled', 'failed', 'checkout-draft', 'pending');
		// Untrusted: stored meta. Only a missing ('') or non-array value means "never chosen"; a
		// saved empty array is the admin's choice of no statuses and cleans nothing up.
		if(!is_array($aSaved)) return $aDefault;
		return array_values(array_intersect($aSaved, $aDefault));
	}

	/**
	 * @param TPFW_Functions $oFunctions     Shared helper instance.
	 */
	public function __construct($oFunctions) 
	{
		$this->oFunctions 		= $oFunctions;
		$this->load_cronjobs();
	}


	/**
	 * Registers the two recurring events and schedules them if they are not already queued.
	 *
	 * Both are cleared again on deactivation and uninstall - see tpfw_deactivate_plugin().
	 *
	 * @return void
	 */
	private function load_cronjobs() 
	{	
		add_filter('cron_schedules',                                array($this, 'tpfw_add_every_minutes_schedules'));

		add_action('tpfw_hourly_create_recurring_timeslots_cronjob', array($this, 'tpfw_hourly_create_recurring_timeslots_function'));
		if(!wp_next_scheduled('tpfw_hourly_create_recurring_timeslots_cronjob')) 
		{
			wp_schedule_event(time(), 'hourly', 'tpfw_hourly_create_recurring_timeslots_cronjob');
		}

		add_action('tpfw_minute_delete_expired_reservations_cronjob',                         array($this, 'tpfw_minute_delete_expired_reservations_function'));
		if(!wp_next_scheduled('tpfw_minute_delete_expired_reservations_cronjob')) 
		{
			wp_schedule_event(time(), 'tpfw_every_minute', 'tpfw_minute_delete_expired_reservations_cronjob');
		}

	}


	
	/**
	 * Adds the one-minute interval WP-Cron does not ship with.
	 *
	 * Reservations hold stock, so releasing them on the default five-minute floor would keep
	 * sold-out timeslots looking sold out for minutes after the cart expired.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array
	 */
	public function tpfw_add_every_minutes_schedules($schedules) 
    {
        $schedules['tpfw_every_minute'] = array(
                'interval'  => 60,
                'display'   => __('Once per Minute', 'tickets-passes-for-woocommerce')
        );
        return $schedules;
    }



	/**
	 * Hourly: rolls recurring timeslot templates forward into concrete timeslots.
	 *
	 * @return void
	 */
	public function tpfw_hourly_create_recurring_timeslots_function() 
	{
		$this->oFunctions->create_recurring_timeslots();		
	}


	
	/**
	 * Every minute: releases timeslot reservations whose valid_to has passed.
	 *
	 * Reservations fall into two groups. Ones already attached to an order are only released
	 * if that order is still in a status the product marks as abandonable (default: anything
	 * short of paid), and the matching order line is removed with them. A paid order, or a line
	 * that already has a live ticket, is never touched whatever the product says. Ones never attached
	 * to an order - a cart that was simply left - are released unconditionally.
	 *
	 * Rows are soft-deleted (deleted = now) rather than removed, so the history stays intact.
	 *
	 * @return void
	 */
	public function tpfw_minute_delete_expired_reservations_function() 
    {					
        global $wpdb;
		$sReservationTableName = $wpdb->prefix . "tpfw_timeslot_reservations";
		$sCurrentDatetime      = current_time('mysql');
		$iCursor = max(0, (int)get_option('tpfw_expired_reservation_cursor', 0));
		// Rows the job could not release because the line is paid or issued, or the order has
		// no items, are parked below by stamping updated = now, which is at or past valid_to. A
		// row attached at checkout has updated < valid_to, so it is picked up on its first pass;
		// a parked row is re-checked once a day, so a later refund still releases it (an
		// expired reservation holds no capacity, so the delay costs nothing).
		$sParkedBefore = gmdate('Y-m-d H:i:s', current_time('timestamp') - DAY_IN_SECONDS);
		$sUpdateReservationSQL = $wpdb->prepare('	SELECT * FROM %i
				WHERE deleted IS NULL AND valid_to <= %s AND order_id IS NOT NULL AND order_line_id IS NOT NULL AND id > %d
				AND (updated IS NULL OR updated < valid_to OR updated <= %s) ORDER BY id ASC LIMIT 100', $sReservationTableName, $sCurrentDatetime, $iCursor, $sParkedBefore);
		// get_results(), not query(): query() returns the ROW COUNT for a SELECT, so !empty()
		// passed on a number and the foreach below silently walked over an int - this entire
		// branch had never run, and the job still finished without an error. A read that
		// produces no result set at all comes back as null, which would warn the same way.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateReservationSQL is the return value of $wpdb->prepare() above.
		$oOrderCreatedReservationResult = $wpdb->get_results($sUpdateReservationSQL);
		if(!is_array($oOrderCreatedReservationResult))
		{
			$oOrderCreatedReservationResult = array();
		}
		if($oOrderCreatedReservationResult)
			update_option('tpfw_expired_reservation_cursor', (int)end($oOrderCreatedReservationResult)->id, false);
		else
			delete_option('tpfw_expired_reservation_cursor');
		// Rows a transient order-store failure skipped are behind the cursor now, and while more
		// than a page of newer rows keeps arriving the cursor never wraps back to them - so they
		// are kept in their own list and read again by id on the next pass. Untrusted: our own
		// option; every entry is cast to a positive int, capped at 100 and bound as %d.
		$aSkippedIDs   = array_slice(array_values(array_unique(array_filter(array_map('absint', (array)get_option('tpfw_expired_reservation_skipped', array()))))), 0, 100);
		$aStillSkipped = array();
		if($aSkippedIDs)
		{
			// One %d per id: $sSkippedPlaceholders holds placeholders only, the ids go in as values.
			$sSkippedPlaceholders = implode(', ', array_fill(0, count($aSkippedIDs), '%d'));
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list is generated to match the array length.
			$mSkippedRows = $wpdb->get_results($wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sSkippedPlaceholders is %d placeholders only; every value goes through prepare().
				"SELECT * FROM %i WHERE deleted IS NULL AND valid_to <= %s AND order_id IS NOT NULL AND order_line_id IS NOT NULL AND id IN ({$sSkippedPlaceholders}) ORDER BY id ASC",
				array_merge(array($sReservationTableName, $sCurrentDatetime), $aSkippedIDs)
			));
			// A failed read keeps the whole list for the next pass; it returns array(), not false.
			if(!is_array($mSkippedRows) || $wpdb->last_error !== '') { $aStillSkipped = $aSkippedIDs; $mSkippedRows = array(); }
			$aSeen = array();
			foreach($oOrderCreatedReservationResult as $oRow) $aSeen[(int)$oRow->id] = true;
			foreach($mSkippedRows as $oRow)
			{
				if(empty($aSeen[(int)$oRow->id])) $oOrderCreatedReservationResult[] = $oRow;
			}
		}
		if(!empty($oOrderCreatedReservationResult))
		{
			foreach($oOrderCreatedReservationResult as $iOrderCreatedReservationKey => $oOrderCreatedReservation)
			{
				$wpdb->last_error = '';
				try { $oOrder = wc_get_order($oOrderCreatedReservation->order_id); }
				catch(\Throwable $oError) { $aStillSkipped[] = (int)$oOrderCreatedReservation->id; continue; } // A transient order-store failure must be retried.
				if(empty($oOrder))
				{
					if(!empty($wpdb->last_error)) { $aStillSkipped[] = (int)$oOrderCreatedReservation->id; continue; }
					$iRetired = $wpdb->query($wpdb->prepare(
						'UPDATE %i SET deleted = %s, updated = %s WHERE reservation_id = %s AND deleted IS NULL AND valid_to <= %s',
						$sReservationTableName, $sCurrentDatetime, $sCurrentDatetime, $oOrderCreatedReservation->reservation_id, $sCurrentDatetime
					));
					if($iRetired === 1 && function_exists('wc_get_logger')) wc_get_logger()->warning(
						wp_json_encode(array('event' => 'orphan_reservation_retired', 'reservation_id' => $oOrderCreatedReservation->reservation_id, 'order_id' => (int)$oOrderCreatedReservation->order_id)),
						array('source' => 'tickets-passes-for-woocommerce')
					);
					continue;
				}
				if(empty($oOrder->get_items()))
				{
					$this->park_reservation($sReservationTableName, $oOrderCreatedReservation->id, $sCurrentDatetime);
					continue;
				}

				$_timeslot_ticket_reservation_status_delete = $this->cleanup_statuses($oOrderCreatedReservation->product_id, '_tpfw_timeslot_ticket_reservation_status_delete');
				$sOrderStatus = $oOrder->get_status();
				$bPaid = $this->order_is_paid($oOrder);
				$mIssued = $this->issued_on_line($oOrder, (int)$oOrderCreatedReservation->order_line_id);
				$iIssued = $mIssued === null ? 1 : $mIssued;
				// An order that ended without ever completing (refunded, trashed) is outside both
				// status lists by default, so its reservation used to be re-fetched here every
				// minute for ever. Nothing can issue a ticket from it any more, so it is released.
				$bOrderIsFinished = in_array($sOrderStatus, array('refunded', 'trash'), true);
				$_timeslot_ticket_orderline_status_delete = $this->cleanup_statuses($oOrderCreatedReservation->product_id, '_tpfw_timeslot_ticket_orderline_status_delete');
				// The line goes before the reservation is released: a release takes the row out of
				// every later pass, so a removal that could not decide yet must leave it behind.
				$bLineSettled = true;
				if(!$bPaid && !$iIssued && in_array($sOrderStatus, $_timeslot_ticket_orderline_status_delete, true))
				{
					foreach($oOrder->get_items() as $oOrderItem)
					{
						$oProduct = wc_get_product($oOrderItem->get_product_id());
						if(!is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) continue;
						if($oOrderItem->get_meta('tpfw_reservation_id', true) == null || $oOrderItem->get_meta('tpfw_reservation_id', true) == "") continue;
						if($oOrderItem->get_meta('tpfw_reservation_id', true) != $oOrderCreatedReservation->reservation_id) continue;
						// Only a line actually removed recalculates and saves the order.
						if(!$this->remove_unpaid_line((int)$oOrderCreatedReservation->order_id, (int)$oOrderItem->get_id(), $_timeslot_ticket_orderline_status_delete)) $bLineSettled = false;
					}
				}
				if(!$bLineSettled) continue;
				// An issued line's ticket holds the place now, so its expired hold is released rather
				// than parked: parked rows came back daily, so every reservation ever sold was
				// re-read for good.
				if(($mIssued !== null && $mIssued > 0) || (!$iIssued && ($bOrderIsFinished || (!$bPaid && in_array($sOrderStatus, $_timeslot_ticket_reservation_status_delete, true)))))
				{
					$sUpdateReservationSQL = $wpdb->prepare('	UPDATE %i
																SET   deleted        = %s, updated = %s
																WHERE deleted IS NULL AND valid_to <= %s AND reservation_id=%s', $sReservationTableName, $sCurrentDatetime, $sCurrentDatetime, $sCurrentDatetime, $oOrderCreatedReservation->reservation_id);
        			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateReservationSQL is the return value of $wpdb->prepare() above.
        			$wpdb->query($sUpdateReservationSQL);
				}
				// Paid but not issued yet, or unpaid in a status the product does not clean up: parked,
				// so it is looked at once a day rather than on every pass. A failed COUNT read is no
				// answer - that row is left to the next pass.
				else if($mIssued !== null)
				{
					$this->park_reservation($sReservationTableName, $oOrderCreatedReservation->id, $sCurrentDatetime);
				}
			}
		}
		if($aStillSkipped)
			update_option('tpfw_expired_reservation_skipped', array_slice(array_values(array_unique($aStillSkipped)), 0, 100), false);
		else if($aSkippedIDs)
			delete_option('tpfw_expired_reservation_skipped');
        $sUpdateReservationSQL = $wpdb->prepare('	UPDATE %i
                                                        SET   deleted        = %s, updated = %s
                                                        WHERE deleted IS NULL AND valid_to <= %s AND order_id IS NULL AND order_line_id IS NULL LIMIT 100', $sReservationTableName, $sCurrentDatetime, $sCurrentDatetime, $sCurrentDatetime);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateReservationSQL is the return value of $wpdb->prepare() above.
        $wpdb->query($sUpdateReservationSQL);
    }

	/**
	 * Parks an expired reservation the job cannot release, so the next passes skip it (see the
	 * SELECT above). Untrusted: nothing - the id is this table's own primary key, bound as %d.
	 *
	 * @param string $sTable Reservation table name.
	 * @param int    $iID    Row id.
	 * @param string $sNow   current_time('mysql').
	 * @return void
	 */
	private function park_reservation($sTable, $iID, $sNow)
	{
		global $wpdb;
		$wpdb->query($wpdb->prepare('UPDATE %i SET updated = %s WHERE id = %d AND deleted IS NULL', $sTable, $sNow, $iID));
	}

	/**
	 * Whether an order counts as paid for the cleanup: a paid status, is_paid() or a paid date.
	 *
	 * @param WC_Order $oOrder Order to test.
	 * @return bool
	 */
	private function order_is_paid($oOrder)
	{
		return in_array($oOrder->get_status(), array('processing', 'completed', 'refunded'), true)
			|| (method_exists($oOrder, 'is_paid') && $oOrder->is_paid())
			|| (method_exists($oOrder, 'get_date_paid') && $oOrder->get_date_paid());
	}

	/**
	 * How many tickets a line has: live ticket rows (authoritative even if the line's metadata
	 * was not saved) plus ticket ids on the line. Untrusted: nothing from a request - the line id
	 * is bound as %d.
	 *
	 * @param WC_Order $oOrder  Order holding the line.
	 * @param int      $iLineID Order line id.
	 * @return int|null Null when the COUNT read failed.
	 */
	private function issued_on_line($oOrder, $iLineID)
	{
		global $wpdb;
		$mIssued = $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND deleted IS NULL;',
			$wpdb->prefix . 'tpfw_timeslot_tickets', $oOrder->get_id(), $iLineID
		));
		if($mIssued === false || $mIssued === null) return null;
		$iIssued = (int)$mIssued;
		foreach($oOrder->get_items() as $oExistingItem)
		{
			if($oExistingItem->get_id() != $iLineID || !method_exists($oExistingItem, 'get_meta_data')) continue;
			foreach($oExistingItem->get_meta_data() as $oMeta)
			{
				if(str_starts_with($oMeta->key, 'tpfw_timeslot_ticket_id_') && !empty($oMeta->value)) $iIssued++;
			}
		}
		return $iIssued;
	}

	/**
	 * Removes one abandoned timeslot line, deciding again from a fresh read under its issue lock.
	 *
	 * Untrusted: the batch's order object, which can be stale - a payment committing after it was
	 * loaded has made the line paid. So the order is read again, past WooCommerce's in-request
	 * order cache, under tpfw_issue_<line id> (the lock issuance holds while it writes tickets),
	 * and the line goes only if that read still shows it unpaid, unissued and in a cleanup status.
	 * A busy or missing lock, a failed read or a throw removes nothing; the next pass decides again.
	 *
	 * ponytail: a payment saved between this read and save() can still lose the line; closing that
	 * needs the payment path itself to take the line lock.
	 *
	 * @param int      $iOrderID  Order id, from the reservation row.
	 * @param int      $iLineID   Order line to remove.
	 * @param string[] $aStatuses Order statuses the product lets the job remove a line in.
	 * @return bool False when the decision could not be made (busy lock, failed read, throw).
	 */
	private function remove_unpaid_line($iOrderID, $iLineID, $aStatuses)
	{
		global $wpdb;
		list($bRan, $bSettled) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_issue_' . $iLineID, function() use ($iOrderID, $iLineID, $aStatuses, $wpdb)
		{
			$wpdb->last_error = '';
			try
			{
				if(function_exists('wc_get_container') && class_exists('\Automattic\WooCommerce\Caches\OrderCache'))
					wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($iOrderID);
				clean_post_cache($iOrderID);
				$oOrder = wc_get_order($iOrderID);
			}
			catch(\Throwable $oError) { return false; }
			if(empty($oOrder) || !empty($wpdb->last_error)) return false;
			if($this->order_is_paid($oOrder) || !in_array($oOrder->get_status(), $aStatuses, true)) return true;
			$mIssued = $this->issued_on_line($oOrder, $iLineID);
			if($mIssued !== 0) return $mIssued !== null;
			$oOrder->remove_item($iLineID);
			$oOrder->calculate_totals();
			$oOrder->save();
			return true;
		}, true);
		return $bRan && $bSettled === true;
	}
}
