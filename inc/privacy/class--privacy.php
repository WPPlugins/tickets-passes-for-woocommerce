<?php
defined('ABSPATH') or die('No script kiddies please!');
/**
 * Personal data exporter, eraser and privacy-policy text for tickets and passes.
 *
 * A person's rows are the ones issued to their account (user_id), plus the user-0 rows of guest
 * orders placed with their billing email - the same order lookup WooCommerce's own exporter
 * uses. Rows moved to someone else by Transfer, and passes gifted to another account, belong to
 * that other person: only the buyer link a pass keeps (user_payer_id) is the buyer's, so that
 * link alone is exported and, on erasure, cleared.
 *
 * Erasure anonymises instead of deleting, so the shop's check-in history and analytics keep
 * their counts: the row's user link and a pass's holder name are cleared and the holder photo
 * file is deleted. Check-in rows record the scanning staff member, not the holder, so they stay
 * as they are and now point at an anonymous row. Tickets and passes still valid for an event
 * ahead are kept and reported as retained - erasing them would stop the holder getting in.
 *
 * Loaded in wp-admin, cron and WP-CLI, everywhere core's privacy tools and WooCommerce's order
 * anonymisation may run.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
class TPFW_Privacy
{
	protected $oFunctions;

	/** @var int Rows per exporter/eraser page. */
	const BATCH = 50;

	/** @var int Orders per requeue_ended_order_passes() run. */
	const REQUEUE_BATCH = 200;

	/** @var array<string,bool> Table (without prefix) => whether it is the pass table. */
	const TABLES = array('tpfw_tickets' => false, 'tpfw_timeslot_tickets' => false, 'tpfw_pass' => true);

	/**
	 * @param TPFW_Functions $oFunctions Shared helper instance.
	 */
	public function __construct($oFunctions)
	{
		$this->oFunctions = $oFunctions;

		// Priority 5 puts both ahead of WooCommerce's (10) in core's list. Its order eraser may
		// clear the billing email and customer id this plugin finds guest-order rows by.
		add_filter('wp_privacy_personal_data_exporters', array($this, 'register_exporter'), 5);
		add_filter('wp_privacy_personal_data_erasers', array($this, 'register_eraser'), 5);
		add_action('admin_init', array($this, 'add_privacy_policy_content'));
		// Fired by WooCommerce's order eraser, its bulk action and its retention cleanup alike.
		add_action('woocommerce_privacy_remove_order_personal_data', array($this, 'remove_order_line_holder_data'));
		// Only the eraser asks this; the bulk action and the retention cleanup go straight to the
		// removal hook above, which is why that one leaves the passes still ahead to the event.
		add_filter('woocommerce_privacy_erase_order_personal_data', array($this, 'keep_order_while_ahead'), 10, 2);
		add_action('tpfw_clear_ended_order_passes', array($this, 'clear_ended_order_passes'));
		// Queued by tpfw_activate_site().
		add_action('tpfw_requeue_ended_order_passes', array($this, 'requeue_ended_order_passes'));
	}

	/**
	 * woocommerce_privacy_erase_order_personal_data: keeps an order while it has a ticket or pass
	 * still ahead. A guest's rows are found by the order's billing email alone, so erasing that
	 * first would leave them out of reach of the repeat that erase() asks for.
	 *
	 * Rows another account holds (a gift, or moved on by Transfer) do not count: they are not
	 * found through this order. Only ever turns true into false.
	 *
	 * Untrusted: nothing from a request. The hook is public, so the order is only used when it is
	 * one; ids are cast to int and passed as placeholders. A failed read keeps the order.
	 *
	 * @param bool     $bErase Whether WooCommerce is about to anonymise the order.
	 * @param WC_Order $oOrder Order in question.
	 * @return bool
	 */
	public function keep_order_while_ahead($bErase, $oOrder)
	{
		if(!$bErase || !is_a($oOrder, 'WC_Abstract_Order')) return $bErase;

		global $wpdb;
		foreach(self::TABLES as $sTable => $bIsPass)
		{
			// Same rule as is_ahead in get_rows(); only the pass table has a parent to go by.
			$sEnds = $bIsPass ? 'r.valid_to, pr.valid_to' : 'r.valid_to';
			$sJoin = $bIsPass ? 'LEFT JOIN %i pr ON pr.nano_id = r.parent_nano_id_fk' : '';
			$sFull = $wpdb->prefix . $sTable;
			$mAhead = $wpdb->get_var($wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $sEnds and $sJoin are the literals above.
				"SELECT COUNT(*) FROM %i r {$sJoin} WHERE r.order_id = %d AND (r.user_id IN (0, %d) OR NOT EXISTS (SELECT 1 FROM %i u WHERE u.ID = r.user_id))
					AND r.deleted IS NULL AND r.manual_cancelled_at IS NULL AND COALESCE({$sEnds}, '9999-12-31') > %s",
				array_merge($bIsPass ? array($sFull, $sFull) : array($sFull), array((int)$oOrder->get_id(), (int)$oOrder->get_customer_id(), $wpdb->users, current_time('mysql')))
			));
			if($mAhead === null || (int)$mAhead > 0 || !empty($wpdb->last_error)) return false;
		}
		return $bErase;
	}

	/**
	 * @param array $aExporters Exporters registered so far.
	 * @return array
	 */
	public function register_exporter($aExporters)
	{
		$aExporters['tickets-passes-for-woocommerce'] = array(
			'exporter_friendly_name' => __('Tickets and passes', 'tickets-passes-for-woocommerce'),
			'callback'               => array($this, 'export'),
		);
		$aExporters['tickets-passes-for-woocommerce-holders'] = array(
			'exporter_friendly_name' => __('Ticket and pass holder details on orders', 'tickets-passes-for-woocommerce'),
			'callback'               => array($this, 'export_holder_lines'),
		);
		return $aExporters;
	}

	/**
	 * @param array $aErasers Erasers registered so far.
	 * @return array
	 */
	public function register_eraser($aErasers)
	{
		$aErasers['tickets-passes-for-woocommerce'] = array(
			'eraser_friendly_name' => __('Tickets and passes', 'tickets-passes-for-woocommerce'),
			'callback'             => array($this, 'erase'),
		);
		$aErasers['tickets-passes-for-woocommerce-holders'] = array(
			'eraser_friendly_name' => __('Ticket and pass holder details on orders', 'tickets-passes-for-woocommerce'),
			'callback'             => array($this, 'erase_holder_lines'),
		);
		return $aErasers;
	}

	/**
	 * Suggested text for Settings > Privacy. Static text only, nothing from a request.
	 *
	 * @return void
	 */
	public function add_privacy_policy_content()
	{
		if(!function_exists('wp_add_privacy_policy_content'))
		{
			return;
		}

		$sText = '<p>' . __('When you buy a ticket or pass we store it with your account or order: its validity dates, the order it came from and the times it was checked in at the entrance.', 'tickets-passes-for-woocommerce') . '</p>'
			. '<p>' . __('A pass also stores the holder\'s first and last name, and a photo if the holder uploads one, so staff can confirm who is using it.', 'tickets-passes-for-woocommerce') . '</p>'
			. '<p>' . __('When a pass is bought as a gift, the recipient\'s email address is used to create a customer account for them, and the pass is sent to that address.', 'tickets-passes-for-woocommerce') . '</p>'
			. '<p>' . __('On an erasure request the holder name and photo are removed and the ticket or pass is detached from the account. Tickets and passes for events that have not happened yet are kept until they have.', 'tickets-passes-for-woocommerce') . '</p>';

		wp_add_privacy_policy_content(__('Tickets & Passes for WooCommerce', 'tickets-passes-for-woocommerce'), wp_kses_post($sText));
	}

	/**
	 * Exporter callback: one page of the person's tickets and passes with their check-in times.
	 *
	 * Untrusted: $sEmail comes from the privacy request and reaches the database only through
	 * wc_get_orders() and get_user_by(); everything below is ids from those or from our own rows,
	 * cast to int and passed as placeholders. $iPage is cast and floored at 1.
	 *
	 * @param string $sEmail Email address of the request.
	 * @param int    $iPage  1-based page.
	 * @return array|WP_Error Core exporter response, or an error on a database failure.
	 */
	public function export($sEmail, $iPage = 1)
	{
		global $wpdb;

		$iPage = max(1, (int)$iPage);
		$aRows = $this->get_rows($sEmail, 'ORDER BY row_table, id LIMIT %d OFFSET %d', array(self::BATCH, ($iPage - 1) * self::BATCH));
		if($aRows === false)
		{
			return new WP_Error('tpfw_privacy_db_error', __('Your tickets and passes could not be exported because of a database error. Try again.', 'tickets-passes-for-woocommerce'));
		}

		// Check-in times, one query per table on this page.
		$aCheckins = array();
		foreach(self::TABLES as $sTable => $bIsPass)
		{
			$aNanoIDs = array();
			foreach($aRows as $oRow)
			{
				if($oRow->row_table === $sTable && empty($oRow->is_payer_only)) { $aNanoIDs[] = (string)$oRow->nano_id; }
			}
			if(empty($aNanoIDs)) continue;

			// One %s per id: $sNanoIn holds placeholders only, the ids go in as values.
			// Revoked check-ins too: cancel and refund keep them, soft-deleted, so they are still held.
			$sNanoIn = implode(', ', array_fill(0, count($aNanoIDs), '%s'));
			$aStats  = $wpdb->get_results($wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sNanoIn is %s placeholders only.
				"SELECT nano_id_fk, created FROM %i WHERE nano_id_fk IN ({$sNanoIn}) ORDER BY created",
				array_merge(array($wpdb->prefix . $sTable . '_stats'), $aNanoIDs)
			));
			// A failed read is an empty list, which would export the person's rows with no check-in times.
			if(!is_array($aStats) || !empty($wpdb->last_error))
			{
				return new WP_Error('tpfw_privacy_db_error', __('Your tickets and passes could not be exported because of a database error. Try again.', 'tickets-passes-for-woocommerce'));
			}
			foreach($aStats as $oStat)
			{
				$aCheckins[$sTable][(string)$oStat->nano_id_fk][] = (string)$oStat->created;
			}
		}

		$aTypes = array(
			'tpfw_tickets'          => __('Ticket', 'tickets-passes-for-woocommerce'),
			'tpfw_timeslot_tickets' => __('Timeslot ticket', 'tickets-passes-for-woocommerce'),
			'tpfw_pass'             => __('Pass', 'tickets-passes-for-woocommerce'),
		);

		$aItems = array();
		foreach($aRows as $oRow)
		{
			$sType = !empty($oRow->parent_nano_id_fk) ? __('Guest pass', 'tickets-passes-for-woocommerce') : $aTypes[$oRow->row_table];
			$aData = array(
				array('name' => __('Type', 'tickets-passes-for-woocommerce'),       'value' => $sType),
				array('name' => __('ID', 'tickets-passes-for-woocommerce'),         'value' => (string)$oRow->nano_id),
				array('name' => __('Product', 'tickets-passes-for-woocommerce'),    'value' => get_the_title((int)$oRow->product_id)),
				array('name' => __('Order', 'tickets-passes-for-woocommerce'),      'value' => (string)(int)$oRow->order_id),
				array('name' => __('Valid from', 'tickets-passes-for-woocommerce'), 'value' => (string)$oRow->valid_from),
				array('name' => __('Valid to', 'tickets-passes-for-woocommerce'),   'value' => (string)$oRow->valid_to),
			);
			if(!empty($oRow->is_payer_only))
			{
				// Bought for someone else: the holder's name, photo and check-ins are theirs.
				$aData[] = array('name' => __('Your role', 'tickets-passes-for-woocommerce'), 'value' => __('Buyer; the pass is held by another account', 'tickets-passes-for-woocommerce'));
			}
			else
			{
				if($oRow->row_table === 'tpfw_pass' && empty($oRow->parent_nano_id_fk))
				{
					$aData[] = array('name' => __('Holder name', 'tickets-passes-for-woocommerce'), 'value' => trim($oRow->firstname . ' ' . $oRow->lastname));
					$aData[] = array('name' => __('Holder photo', 'tickets-passes-for-woocommerce'), 'value' => !empty($oRow->profile_image_type) ? __('Yes', 'tickets-passes-for-woocommerce') : __('No', 'tickets-passes-for-woocommerce'));
				}
				$aData[] = array('name' => __('Check-ins', 'tickets-passes-for-woocommerce'), 'value' => implode(', ', $aCheckins[$oRow->row_table][(string)$oRow->nano_id] ?? array()));
			}

			$aItems[] = array(
				'group_id'    => 'tpfw-tickets-passes',
				'group_label' => __('Tickets and passes', 'tickets-passes-for-woocommerce'),
				'item_id'     => $oRow->row_table . '-' . (int)$oRow->id,
				'data'        => $aData,
			);
		}

		return array('data' => $aItems, 'done' => count($aRows) < self::BATCH);
	}

	/**
	 * Eraser callback: anonymises one batch of the person's past rows.
	 *
	 * No offset: an anonymised row stops matching needs_erase, so every call takes the next
	 * batch from the top, and a short batch means none are left. A failed UPDATE would leave its
	 * row matching forever, so it ends the run as done with a message instead of looping.
	 *
	 * Untrusted: $sEmail, as in export(). Rows are updated by their own integer id; the photo
	 * file name is rebuilt from a nano id and an extension that must pass an allowlist, and the
	 * resolved path must sit inside the profile image folder before it is deleted.
	 *
	 * @param string $sEmail Email address of the request.
	 * @param int    $iPage  1-based page; unused, see above.
	 * @return array Core eraser response.
	 */
	public function erase($sEmail, $iPage = 1)
	{
		global $wpdb;

		$aResponse = array('items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true);
		$aRows     = $this->get_rows($sEmail, 'WHERE is_ahead = 0 AND needs_erase = 1 ORDER BY row_table, id LIMIT %d', array(self::BATCH));
		if($aRows === false)
		{
			$aResponse['items_retained'] = true;
			$aResponse['messages'][]     = __('A ticket or pass could not be checked because of a database error. Run the erasure again.', 'tickets-passes-for-woocommerce');
			return $aResponse;
		}
		$sNow    = current_time('mysql');
		$oUser   = is_email($sEmail) ? get_user_by('email', $sEmail) : false;
		$iUserID = $oUser ? (int)$oUser->ID : 0;

		foreach($aRows as $oRow)
		{
			if(!empty($oRow->is_payer_only))
			{
				// A pass this person bought for someone else: only the buyer link is theirs. The
				// user_payer_id guard leaves a row whose buyer changed since the SELECT alone.
				$mResult = $wpdb->query($wpdb->prepare(
					'UPDATE %i SET user_payer_id = 0, updated = %s WHERE id = %d AND user_payer_id = %d',
					$wpdb->prefix . $oRow->row_table, $sNow, (int)$oRow->id, $iUserID
				));
			}
			elseif(self::TABLES[$oRow->row_table])
			{
				// SET runs left to right, so the payer is compared with the holder before the holder
				// is cleared: a pass bought for oneself, or by this person, loses both links, a gift
				// from someone else keeps its buyer. A user id of 0 (no account) matches no buyer.
				$mResult = $wpdb->query($wpdb->prepare(
					'UPDATE %i SET user_payer_id = IF(user_payer_id IN (user_id, %d), 0, user_payer_id), user_id = 0, firstname = %s, lastname = %s, profile_image_type = NULL, updated = %s WHERE id = %d',
					$wpdb->prefix . $oRow->row_table, $iUserID, '', '', $sNow, (int)$oRow->id
				));
			}
			else
			{
				$mResult = $wpdb->query($wpdb->prepare('UPDATE %i SET user_id = 0, updated = %s WHERE id = %d', $wpdb->prefix . $oRow->row_table, $sNow, (int)$oRow->id));
			}

			if($mResult === false)
			{
				$aResponse['items_retained'] = true;
				$aResponse['messages'][]     = __('A ticket or pass could not be anonymised because of a database error. Run the erasure again.', 'tickets-passes-for-woocommerce');
				return $aResponse;
			}
			$aResponse['items_removed'] = true;
			$this->delete_pdf((string)$oRow->nano_id);

			if(!empty($oRow->profile_image_type))
			{
				$this->delete_profile_photo((string)$oRow->nano_id, (string)$oRow->profile_image_type);
			}
		}

		if(count($aRows) >= self::BATCH)
		{
			$aResponse['done'] = false;
			return $aResponse;
		}

		$mRetained = $this->get_rows($sEmail, 'WHERE is_ahead = 1', array(), 'COUNT(*)');
		if($mRetained === false)
		{
			$aResponse['items_retained'] = true;
			$aResponse['messages'][]     = __('A ticket or pass could not be checked because of a database error. Run the erasure again.', 'tickets-passes-for-woocommerce');
			return $aResponse;
		}

		$iRetained = (int)$mRetained;
		if($iRetained > 0)
		{
			$aResponse['items_retained'] = true;
			/* translators: %d: number of tickets and passes kept */
			$aResponse['messages'][] = sprintf(_n('%d ticket or pass for an upcoming event was kept so it can still be used. Erase again after the event.', '%d tickets or passes for upcoming events were kept so they can still be used. Erase again after the events.', $iRetained, 'tickets-passes-for-woocommerce'), $iRetained);
		}

		return $aResponse;
	}

	/**
	 * Blanks the holder name and email this plugin copies onto order lines, once WooCommerce has
	 * anonymised the order - so they go when the shop's own settings say the billing data goes.
	 * The name and photo on the order's guest passes go too, see clear_ended_order_passes().
	 *
	 * Untrusted: nothing from a request. The hook is public, so the argument is only used when it
	 * is a WooCommerce order; the keys written are the fixed list below, the value always ''.
	 *
	 * @param WC_Order $oOrder Order just anonymised.
	 * @return void
	 */
	public function remove_order_line_holder_data($oOrder)
	{
		if(!is_a($oOrder, 'WC_Abstract_Order')) return;
		foreach($oOrder->get_items() as $oItem)
		{
			$this->blank_line_holder_data($oItem);
		}
		$this->clear_ended_order_passes($oOrder->get_id());
	}

	/**
	 * Clears the holder name, photo and cached PDF on an anonymised order's passes that no account
	 * holds and that are no longer ahead. Once the order is anonymised nothing links those rows to
	 * a person's email, so no later erasure would find them. While any are still ahead it
	 * schedules itself for when the first of them ends; it is the handler of that event too.
	 *
	 * Untrusted: the order id (public hook, cron arguments), cast to int and passed as a
	 * placeholder. The no-holder test (no account, or one deleted since) is repeated in the UPDATE, so a pass that has moved to an account
	 * since the read is left alone. File names are validated by the two delete helpers.
	 *
	 * @param int $iOrderID Order already anonymised.
	 * @return void
	 */
	public function clear_ended_order_passes($iOrderID)
	{
		global $wpdb;

		$iOrderID = (int)$iOrderID;
		if($iOrderID <= 0) return;

		$sNow   = current_time('mysql');
		$sTable = $wpdb->prefix . 'tpfw_pass';
		$aRows  = $wpdb->get_results($wpdb->prepare(
			"SELECT r.id, r.nano_id, r.profile_image_type, COALESCE(r.valid_to, pr.valid_to) AS ends,
				(r.deleted IS NULL AND r.manual_cancelled_at IS NULL AND COALESCE(r.valid_to, pr.valid_to, '9999-12-31') > %s) AS is_ahead
				FROM %i r LEFT JOIN %i pr ON pr.nano_id = r.parent_nano_id_fk
				WHERE (COALESCE(r.firstname, '') <> '' OR COALESCE(r.lastname, '') <> '' OR r.profile_image_type IS NOT NULL)
					AND (r.user_id = 0 OR NOT EXISTS (SELECT 1 FROM %i u WHERE u.ID = r.user_id)) AND r.order_id = %d",
			$sNow, $sTable, $sTable, $wpdb->users, $iOrderID
		));
		$bFailed = !is_array($aRows) || !empty($wpdb->last_error);
		$aNext   = array();
		foreach($bFailed ? array() : $aRows as $oRow)
		{
			if((int)$oRow->is_ahead === 1)
			{
				// A pass or guest pass without dates starts on first use: look again in a month.
				$aNext[] = empty($oRow->ends) ? time() + MONTH_IN_SECONDS : (int)get_gmt_from_date($oRow->ends, 'U') + 60;
				continue;
			}
			$mResult = $wpdb->query($wpdb->prepare(
				"UPDATE %i SET firstname = '', lastname = '', profile_image_type = NULL, updated = %s WHERE (user_id = 0 OR NOT EXISTS (SELECT 1 FROM %i u WHERE u.ID = user_id)) AND id = %d",
				$sTable, $sNow, $wpdb->users, (int)$oRow->id
			));
			if($mResult === false) $bFailed = true;
			if(!$mResult) continue;
			$this->delete_pdf((string)$oRow->nano_id);
			if(!empty($oRow->profile_image_type)) $this->delete_profile_photo((string)$oRow->nano_id, (string)$oRow->profile_image_type);
		}
		if($bFailed) $aNext[] = time() + DAY_IN_SECONDS;
		if(!empty($aNext)) wp_schedule_single_event(min($aNext), 'tpfw_clear_ended_order_passes', array($iOrderID));
	}

	/**
	 * Queues clear_ended_order_passes() again for anonymised orders that have lost it: WP-Cron drops
	 * an event that falls due while the plugin is off. Erases nothing itself. Reads one page of
	 * order ids from the pass table per run and leaves the next page to an event of its own.
	 *
	 * Anonymised means WooCommerce's own mark on the order, read through wc_get_order() so it holds
	 * for both order storages. Only its order eraser writes that mark; a guest order that merely
	 * lacks an email or an account does not have it.
	 *
	 * Untrusted: the cursor (public hook, cron arguments), cast to int and passed as a placeholder.
	 * An order that is gone or cannot be read counts as not anonymised.
	 *
	 * @param int $iAfterOrderID Last order id of the page before.
	 * @return void
	 */
	public function requeue_ended_order_passes($iAfterOrderID = 0)
	{
		global $wpdb;

		$iAfterOrderID = (int)$iAfterOrderID;
		$aOrderIDs     = $wpdb->get_col($wpdb->prepare(
			"SELECT DISTINCT r.order_id FROM %i r
				WHERE (COALESCE(r.firstname, '') <> '' OR COALESCE(r.lastname, '') <> '' OR r.profile_image_type IS NOT NULL)
					AND (r.user_id = 0 OR NOT EXISTS (SELECT 1 FROM %i u WHERE u.ID = r.user_id)) AND r.order_id > %d ORDER BY r.order_id LIMIT %d",
			$wpdb->prefix . 'tpfw_pass', $wpdb->users, $iAfterOrderID, self::REQUEUE_BATCH
		));
		if(!is_array($aOrderIDs) || !empty($wpdb->last_error))
		{
			wp_schedule_single_event(time() + DAY_IN_SECONDS, 'tpfw_requeue_ended_order_passes', array($iAfterOrderID));
			return;
		}

		foreach($aOrderIDs as $mOrderID)
		{
			// Cast: the event's arguments must match those clear_ended_order_passes() schedules with.
			$aArgs  = array((int)$mOrderID);
			$oOrder = wc_get_order($aArgs[0]);
			if(!$oOrder || $oOrder->get_meta('_anonymized') !== 'yes') continue;
			if(!wp_next_scheduled('tpfw_clear_ended_order_passes', $aArgs)) wp_schedule_single_event(time(), 'tpfw_clear_ended_order_passes', $aArgs);
		}
		if(count($aOrderIDs) >= self::REQUEUE_BATCH) wp_schedule_single_event(time(), 'tpfw_requeue_ended_order_passes', array((int)end($aOrderIDs)));
	}

	/**
	 * Blanks the holder name and email on one order line, saving it only when something changed.
	 *
	 * @param WC_Order_Item $oItem Order line.
	 * @return void
	 */
	private function blank_line_holder_data($oItem)
	{
		$bChanged = false;
		foreach(array('tpfw_firstname', 'tpfw_lastname', 'tpfw_email') as $sKey)
		{
			if($oItem->get_meta($sKey) === '') continue;
			$oItem->update_meta_data($sKey, '');
			$bChanged = true;
		}
		if($bChanged) $oItem->save();
	}

	/**
	 * Order lines, on anyone's order, whose holder email is this one: a gift recipient's name
	 * and email sit on the buyer's order, which WooCommerce's own exporter never reaches.
	 *
	 * Untrusted: $sEmail, passed only as a placeholder value.
	 *
	 * @param string $sEmail  Email address of the request.
	 * @param int    $iLimit  Rows to return.
	 * @param int    $iOffset Rows to skip.
	 * @return array|false Rows of order_item_id, order_id, order_item_name; false on a database error.
	 */
	private function get_holder_lines($sEmail, $iLimit, $iOffset = 0)
	{
		global $wpdb;
		if(!is_email($sEmail)) return array();

		$aRows = $wpdb->get_results($wpdb->prepare(
			"SELECT i.order_item_id, i.order_id, i.order_item_name FROM %i m JOIN %i i ON i.order_item_id = m.order_item_id WHERE m.meta_key = 'tpfw_email' AND m.meta_value = %s ORDER BY i.order_item_id LIMIT %d OFFSET %d",
			$wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->prefix . 'woocommerce_order_items', $sEmail, (int)$iLimit, (int)$iOffset
		));
		return (!is_array($aRows) || !empty($wpdb->last_error)) ? false : $aRows;
	}

	/**
	 * Exporter callback: the holder name and email on order lines issued to this email.
	 *
	 * @param string $sEmail Email address of the request.
	 * @param int    $iPage  1-based page.
	 * @return array|WP_Error Core exporter response, or an error on a database failure.
	 */
	public function export_holder_lines($sEmail, $iPage = 1)
	{
		$iPage = max(1, (int)$iPage);
		$aRows = $this->get_holder_lines($sEmail, self::BATCH, ($iPage - 1) * self::BATCH);
		if($aRows === false)
		{
			return new WP_Error('tpfw_privacy_db_error', __('Your tickets and passes could not be exported because of a database error. Try again.', 'tickets-passes-for-woocommerce'));
		}

		$aItems = array();
		foreach($aRows as $oRow)
		{
			$iItemID  = (int)$oRow->order_item_id;
			$aItems[] = array(
				'group_id'    => 'tpfw-holder-lines',
				'group_label' => __('Ticket and pass holder details on orders', 'tickets-passes-for-woocommerce'),
				'item_id'     => 'tpfw-line-' . $iItemID,
				'data'        => array(
					array('name' => __('Order', 'tickets-passes-for-woocommerce'),       'value' => (string)(int)$oRow->order_id),
					array('name' => __('Product', 'tickets-passes-for-woocommerce'),     'value' => (string)$oRow->order_item_name),
					array('name' => __('Holder name', 'tickets-passes-for-woocommerce'), 'value' => trim(wc_get_order_item_meta($iItemID, 'tpfw_firstname', true) . ' ' . wc_get_order_item_meta($iItemID, 'tpfw_lastname', true))),
					array('name' => __('Email', 'tickets-passes-for-woocommerce'),       'value' => (string)wc_get_order_item_meta($iItemID, 'tpfw_email', true)),
				),
			);
		}

		return array('data' => $aItems, 'done' => count($aRows) < self::BATCH);
	}

	/**
	 * Eraser callback: blanks the holder name and email on order lines issued to this email,
	 * except on orders not yet issued (pending, on hold, processing), which still need them.
	 *
	 * @param string $sEmail Email address of the request.
	 * @param int    $iPage  1-based page; unused, the whole set is read in one go.
	 * @return array Core eraser response.
	 */
	public function erase_holder_lines($sEmail, $iPage = 1)
	{
		$aResponse = array('items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true);
		// shortcut: one unpaged read, a person is the holder on few lines; page it if that grows.
		$aRows = $this->get_holder_lines($sEmail, PHP_INT_MAX);
		if($aRows === false)
		{
			$aResponse['items_retained'] = true;
			$aResponse['messages'][]     = __('A ticket or pass could not be checked because of a database error. Run the erasure again.', 'tickets-passes-for-woocommerce');
			return $aResponse;
		}

		foreach($aRows as $oRow)
		{
			$oOrder = wc_get_order((int)$oRow->order_id);
			$oItem  = $oOrder ? $oOrder->get_item((int)$oRow->order_item_id) : false;
			if(!$oItem) continue;
			if($oOrder->has_status(array('pending', 'on-hold', 'processing')))
			{
				$aResponse['items_retained'] = true;
				continue;
			}
			$this->blank_line_holder_data($oItem);
			$aResponse['items_removed'] = true;
		}

		if($aResponse['items_retained'])
		{
			$aResponse['messages'][] = __('Holder details on orders not yet completed were kept so the tickets can still be issued. Erase again once the orders are completed.', 'tickets-passes-for-woocommerce');
		}
		return $aResponse;
	}

	/**
	 * Deletes a pass photo, only from inside the profile image folder.
	 *
	 * Untrusted: both parts come from our own row, which is not trusted either - the nano id
	 * must be alphanumeric, the extension must be one the upload accepts or an upload claim like
	 * 'p1a2b3c4d' (a crashed upload can leave its .tmp or the published photo behind), and realpath() of the file must sit
	 * directly under realpath() of the folder, which also rules out symlinks pointing out of it.
	 *
	 * @param string $sNanoID Pass nano id the file is named after.
	 * @param string $sType   Stored extension.
	 * @return void
	 */
	private function delete_profile_photo($sNanoID, $sType)
	{
		$bClaim = preg_match('/^p[0-9a-f]{8}$/', $sType) === 1;
		if(!preg_match('/^[a-zA-Z0-9]+$/', $sNanoID) || (!$bClaim && !in_array($sType, array('jpeg', 'jpg', 'png', 'webp'), true)))
		{
			return;
		}

		foreach($bClaim ? array($sType . '.tmp', 'jpeg', 'png', 'webp') : array($sType) as $sExt)
		{
			$this->delete_from_dir($this->oFunctions->get_profile_image_upload_dir(), $sNanoID . '.' . $sExt);
		}
	}

	/**
	 * Deletes a cached ticket or pass PDF, which prints the holder's name and photo. The file
	 * access handler renders a fresh one on the next download, so nothing is lost.
	 *
	 * @param string $sNanoID Nano id the file is named after; must be alphanumeric.
	 * @return void
	 */
	private function delete_pdf($sNanoID)
	{
		if(!preg_match('/^[a-zA-Z0-9]+$/', $sNanoID)) return;
		$this->delete_from_dir($this->oFunctions->get_pdf_upload_dir(), $sNanoID . '.pdf');
	}

	/**
	 * Deletes a file only when realpath() puts it directly in realpath() of the folder.
	 *
	 * @param string $sDir      Trailing-slashed folder.
	 * @param string $sFileName File name, already validated by the caller.
	 * @return void
	 */
	private function delete_from_dir($sDir, $sFileName)
	{
		$sRealDir = realpath($sDir);
		$sFile    = realpath($sDir . $sFileName);
		if($sRealDir !== false && $sFile !== false && dirname($sFile) === $sRealDir && is_file($sFile))
		{
			wp_delete_file($sFile);
		}
	}

	/**
	 * The person's rows across the three tables, as one derived table the caller filters.
	 *
	 * Columns: row_table, id, nano_id, parent_nano_id_fk, product_id, order_id, valid_from,
	 * valid_to, firstname, lastname, profile_image_type, is_ahead, needs_erase, is_payer_only.
	 * is_ahead is a live (not deleted, not cancelled) row whose validity ends after now; a guest
	 * pass that is not yet activated has no dates and goes by its parent's. needs_erase is a row
	 * that still carries a user link, a name or a photo, or this person as its buyer.
	 * is_payer_only is a pass this person's account bought but someone else holds: it carries no
	 * name or photo, and is never ahead, as dropping the buyer does not stop the holder getting in.
	 *
	 * Untrusted: $sEmail, used only as a wc_get_orders()/get_user_by() argument. Table names
	 * come from self::TABLES and go in as %i; ids and the timestamp as %d/%s. $sTail and
	 * $sSelect are literals from this class, never request data.
	 *
	 * @param string $sEmail  Email address of the request.
	 * @param string $sTail   WHERE/ORDER/LIMIT clause after the derived table, with placeholders.
	 * @param array  $aTail   Values for $sTail's placeholders.
	 * @param string $sSelect Select list; 'COUNT(*)' returns a single value.
	 * @return array|string|false Rows, the count when $sSelect is COUNT(*), or false on a database error.
	 */
	private function get_rows($sEmail, $sTail, $aTail, $sSelect = '*')
	{
		global $wpdb;

		$oUser   = is_email($sEmail) ? get_user_by('email', $sEmail) : false;
		$iUserID = $oUser ? (int)$oUser->ID : 0;

		// Same lookup as WooCommerce's exporter: billing email, or customer id when there is one.
		$aOrderIDs = array();
		if(is_email($sEmail) && function_exists('wc_get_orders'))
		{
			$aCustomer = $iUserID > 0 ? array($sEmail, $iUserID) : array($sEmail);
			$aOrderIDs = array_values(array_filter(array_map('intval', (array)wc_get_orders(array('customer' => $aCustomer, 'limit' => -1, 'return' => 'ids')))));
		}

		// A user id of 0 is every guest row on the site, so it only ever matches next to an order id.
		$aMatch = array();
		$aArgs  = array();
		if($iUserID > 0)
		{
			$aMatch[] = 'r.user_id = %d';
			$aArgs[]  = $iUserID;
		}
		if(!empty($aOrderIDs))
		{
			// Or a user id whose account was deleted since: WooCommerce detaches the order, the row keeps the id.
			$aMatch[] = '((r.user_id = 0 OR NOT EXISTS (SELECT 1 FROM %i u WHERE u.ID = r.user_id)) AND r.order_id IN (' . implode(', ', array_fill(0, count($aOrderIDs), '%d')) . '))';
			$aArgs    = array_merge($aArgs, array($wpdb->users), $aOrderIDs);
		}
		if(empty($aMatch))
		{
			return $sSelect === '*' ? array() : '0';
		}
		$sMatch = '(' . implode(' OR ', $aMatch) . ')';

		$sNow   = current_time('mysql');
		$aParts = array();
		$aAll   = array();
		foreach(self::TABLES as $sTable => $bIsPass)
		{
			if($bIsPass)
			{
				// The buyer test needs the user_payer_id <> 0 half: without an account $iUserID is 0.
				$aParts[] = "SELECT %s AS row_table, r.id, r.nano_id, r.parent_nano_id_fk, r.product_id, r.order_id, r.valid_from, r.valid_to, r.firstname, r.lastname, r.profile_image_type,
					(r.deleted IS NULL AND r.manual_cancelled_at IS NULL AND COALESCE(r.valid_to, pr.valid_to, '9999-12-31') > %s) AS is_ahead,
					(r.user_id <> 0 OR COALESCE(r.firstname, '') <> '' OR COALESCE(r.lastname, '') <> '' OR r.profile_image_type IS NOT NULL OR (r.user_payer_id <> 0 AND r.user_payer_id = %d)) AS needs_erase,
					0 AS is_payer_only
					FROM %i r LEFT JOIN %i pr ON pr.nano_id = r.parent_nano_id_fk WHERE $sMatch";
				$aAll = array_merge($aAll, array($sTable, $sNow, $iUserID, $wpdb->prefix . $sTable, $wpdb->prefix . $sTable), $aArgs);

				// Passes the account bought that someone else holds (a gift, or moved on by Transfer),
				// or that nobody holds any more (the holder was erased, user_id 0) on an order WC no
				// longer returns for this person. NOT $sMatch keeps the two parts disjoint; COALESCE
				// counts a NULL match as no match.
				if($iUserID > 0)
				{
					$aParts[] = "SELECT %s AS row_table, r.id, r.nano_id, r.parent_nano_id_fk, r.product_id, r.order_id, r.valid_from, r.valid_to, NULL AS firstname, NULL AS lastname, NULL AS profile_image_type,
						0 AS is_ahead, 1 AS needs_erase, 1 AS is_payer_only
						FROM %i r WHERE r.user_payer_id = %d AND NOT COALESCE($sMatch, 0)";
					$aAll = array_merge($aAll, array($sTable, $wpdb->prefix . $sTable, $iUserID), $aArgs);
				}
			}
			else
			{
				$aParts[] = "SELECT %s AS row_table, r.id, r.nano_id, NULL AS parent_nano_id_fk, r.product_id, r.order_id, r.valid_from, r.valid_to, NULL AS firstname, NULL AS lastname, NULL AS profile_image_type,
					(r.deleted IS NULL AND r.manual_cancelled_at IS NULL AND COALESCE(r.valid_to, '9999-12-31') > %s) AS is_ahead,
					(r.user_id <> 0) AS needs_erase,
					0 AS is_payer_only
					FROM %i r WHERE $sMatch";
				$aAll = array_merge($aAll, array($sTable, $sNow, $wpdb->prefix . $sTable), $aArgs);
			}
		}

		// $sUnion is the literal parts above, $sSelect and $sTail literals from this class's callers:
		// placeholders and SQL keywords only, every value goes in through prepare().
		$sUnion = implode(' UNION ALL ', $aParts);
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- see above.
		$sSQL = $wpdb->prepare("SELECT {$sSelect} FROM ({$sUnion}) AS rowset {$sTail}", array_merge($aAll, $aTail));

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared just above; privacy requests are rare and must read live rows.
		$mResult = $sSelect === '*' ? (array)$wpdb->get_results($sSQL) : (string)$wpdb->get_var($sSQL);

		return $wpdb->last_error === '' ? $mResult : false;
	}
}
