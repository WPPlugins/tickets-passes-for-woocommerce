<?php
defined('ABSPATH') or die('No script kiddies please!');

require_once dirname(__FILE__) . '/../settings/class--settings-tab.php';

/**
 * Email Settings tab, and the plugin's three hooks into WooCommerce's own emails.
 *
 * Customers never get a separate ticket email: the codes ride along on the order emails
 * WooCommerce already sends, so there is one message to configure and one to receive. The
 * page shell lives in TPFW_Settings_Tab.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
class TPFW_Emails extends TPFW_Settings_Tab
{
	protected $sSlug           = 'tpfw-email-settings';
	protected $sTabKey         = 'emails';
	protected $sTemplate       = 'template/page-content.php';
	protected $sScriptFile     = 'js/email-settings.js';
	protected $sStyleFile      = 'css/email-settings.css';
	protected $aScriptDeps     = array('postbox');
	protected $sParamsName     = 'tpfwParamsEmailSettings';
	protected $sSaveAction     = 'ajax_save_tpfw_email_settings';
	protected $sOptionName     = 'tpfw_email_settings_options';
	protected $sSanitizeMethod = 'sanitize_email_settings';
	/** @var array Per order id, the order's codes as own_codes() returned them. */
	private $aOwnCodes         = array();

	/**
	 * @param string         $sPrefix    Option/handle prefix for the plugin ('tpfw').
	 * @param TPFW_Functions $oFunctions Shared helper instance.
	 */
	public function __construct($sPrefix, $oFunctions)
	{
		$this->sMenuLabel = __('Email Settings', 'tickets-passes-for-woocommerce');
		parent::__construct($sPrefix, $oFunctions);
	}

	/** @return string */
	protected function get_dir() { return dirname(__FILE__); }

	/**
	 * The three WooCommerce email hooks (one action, two filters) this class exists for.
	 *
	 * @return void
	 */
	protected function register_extra()
	{
		add_action('woocommerce_email_order_details',                array($this, 'add_ticket_and_pass_text'), 20, 4);
		add_filter('woocommerce_order_item_get_formatted_meta_data', array($this, 'unset_specific_order_item_meta_data'), 10, 2);
		add_filter('woocommerce_email_enabled_customer_completed_order', array($this, 'completed_email_allowed'), 10, 2);
	}

	/**
	 * Holds back WooCommerce's "order completed" email while any ticket or pass line is not fully
	 * issued - live rows matching the line's meta, and a QR file for each - so a customer never
	 * gets a completed email with codes missing from it. The order note says which line, and how
	 * to recover: Create in the order's product-actions box, then resend from Order actions.
	 *
	 * Refunded quantity is not expected: order_refunded() has already revoked those codes. Codes
	 * cancelled from the order screen are not expected either: the email goes out for the other goods
	 * on the order, and is held back when there are none.
	 *
	 * Untrusted: nothing from the request - the order comes from WooCommerce, and its own meta is
	 * compared strictly.
	 *
	 * @param bool          $bEnabled Whether the email is switched on.
	 * @param WC_Order|null $oOrder   The order; null when WooCommerce asks from a settings screen.
	 * @return bool
	 */
	public function completed_email_allowed($bEnabled, $oOrder)
	{
		if(!$bEnabled || !is_a($oOrder, 'WC_Order')) return $bEnabled;
		// The order handed in may have loaded its items before issuance wrote the line meta
		// (legacy order storage, mail sent in the same request), so validate a fresh read.
		$oFresh = wc_get_order($oOrder->get_id());
		if(is_a($oFresh, 'WC_Order')) $oOrder = $oFresh;
		if($oOrder->get_meta('_tpfw_codes_cancelled') === 'yes')
		{
			foreach($oOrder->get_items() as $oItem)
			{
				if($this->line_class($oItem) === '') return $bEnabled;
			}
			$oOrder->add_order_note(__('The completed order email was not sent: the tickets and passes on this order were cancelled on the order screen, and the order holds nothing else.', 'tickets-passes-for-woocommerce'));
			return false;
		}
		$iCancelled = 0;
		$oItem = $this->first_unissued_line($oOrder, $iCancelled);
		if(!$oItem) return $bEnabled;
		// Create refuses a pass cancelled on the Passes screen, so only Reset helps there.
		if($iCancelled > 0 && $this->line_class($oItem) === 'TPFW_Product_Pass')
		{
			/* translators: %d: order line id. */
			$sNote = __('The completed order email was not sent: the pass on line #%d was cancelled on the Passes screen. Press Reset there, then resend the email from Order actions.', 'tickets-passes-for-woocommerce');
		}
		else
		{
			/* translators: %d: order line id. */
			$sNote = __('The completed order email was not sent: line #%d is not fully issued. Press Create under TPFW Product Actions, then resend the email from Order actions.', 'tickets-passes-for-woocommerce');
		}
		$oOrder->add_order_note(sprintf($sNote, (int)$oItem->get_id()));
		return false;
	}

	/**
	 * The first ticket or pass line still short of codes, see line_fully_issued().
	 *
	 * Untrusted: nothing from the request - the order's own lines and rows.
	 *
	 * @param WC_Order $oOrder     The order.
	 * @param int      $iCancelled Set to that line's dashboard-cancelled codes.
	 * @return WC_Order_Item|null Null when no code is missing from any line.
	 */
	private function first_unissued_line($oOrder, &$iCancelled = 0)
	{
		$aTypes = array(
			'TPFW_Product_Ticket' => array('tpfw_tickets', 'tpfw_ticket_id_'),
			'TPFW_Product_Timeslot_Ticket' => array('tpfw_timeslot_tickets', 'tpfw_timeslot_ticket_id_'),
			'TPFW_Product_Pass' => array('tpfw_pass', 'tpfw_pass_id_'),
		);
		foreach($oOrder->get_items() as $oItem)
		{
			$sClass = $this->line_class($oItem);
			if(isset($aTypes[$sClass]) && !$this->line_fully_issued($oOrder, $oItem, $aTypes[$sClass][0], $aTypes[$sClass][1], $sClass === 'TPFW_Product_Pass', $iCancelled)) return $oItem;
		}
		return null;
	}

	/**
	 * Which admission class an order line belongs to: its product's class, or, when the product
	 * is deleted or retyped, the class of the ids issuance saved on the line. A line that has codes
	 * of another admission type only keeps those, so that type is the line's.
	 *
	 * Untrusted: nothing from the request - the line's own meta, only tested for being there.
	 *
	 * @param WC_Order_Item $oItem The line.
	 * @return string One of the three product class names, or '' for any other line.
	 */
	private function line_class($oItem)
	{
		$oProduct      = wc_get_product($oItem->get_product_id());
		$sProductClass = '';
		$sIssuedClass  = '';
		foreach(array('TPFW_Product_Ticket' => 'tpfw_ticket_id_1', 'TPFW_Product_Timeslot_Ticket' => 'tpfw_timeslot_ticket_id_1', 'TPFW_Product_Pass' => 'tpfw_pass_id_1') as $sClass => $sKey)
		{
			$bHasIDs = (string)$oItem->get_meta($sKey) !== '';
			if(is_a($oProduct, $sClass))
			{
				if($bHasIDs) return $sClass;
				$sProductClass = $sClass;
			}
			elseif($bHasIDs && $sIssuedClass === '') $sIssuedClass = $sClass;
		}
		return $sIssuedClass !== '' ? $sIssuedClass : $sProductClass;
	}

	/**
	 * Every code this order itself has, over the three types, in one query. The ids in the line meta
	 * alone do not say whose codes they are: an order copied with its line meta names the original's.
	 *
	 * Untrusted: nothing from the request - the order id is bound as %d, the table names are fixed.
	 *
	 * @param int $iOrderID Order id.
	 * @return array<string, bool>|null "<line id>:<nano id>" => whether the code is live; null when the read failed.
	 */
	private function own_codes($iOrderID)
	{
		global $wpdb;
		$aRows = $wpdb->get_results($wpdb->prepare(
			'SELECT nano_id, order_line_id, deleted FROM %i WHERE order_id = %d UNION ALL SELECT nano_id, order_line_id, deleted FROM %i WHERE order_id = %d UNION ALL SELECT nano_id, order_line_id, deleted FROM %i WHERE order_id = %d;',
			$wpdb->prefix . 'tpfw_tickets', (int)$iOrderID, $wpdb->prefix . 'tpfw_timeslot_tickets', (int)$iOrderID, $wpdb->prefix . 'tpfw_pass', (int)$iOrderID
		));
		if(!is_array($aRows) || !empty($wpdb->last_error)) return null;
		$aOwn = array();
		foreach($aRows as $oRow) $aOwn[(int)$oRow->order_line_id . ':' . $oRow->nano_id] = empty($oRow->deleted);
		return $aOwn;
	}

	/**
	 * Whether an id shown on a line is one of this order's own codes there. The order's codes are
	 * read once; an id that is not among them is looked up again, as it may be issued since.
	 *
	 * shortcut: a line that names another order's code costs one read each time it is shown, cache
	 * the misses if copied orders with many lines get slow.
	 *
	 * Untrusted: the id, from line meta - only compared with this order's own codes. A failed read
	 * says no, so another customer's code is never shown.
	 *
	 * @param WC_Order_Item $oItem   The line.
	 * @param string        $sNanoID Id named in its meta.
	 * @return bool
	 */
	private function is_own_code($oItem, $sNanoID)
	{
		$iOrderID = (int)$oItem->get_order_id();
		$sKey     = (int)$oItem->get_id() . ':' . $sNanoID;
		if(!isset($this->aOwnCodes[$iOrderID][$sKey])) $this->aOwnCodes[$iOrderID] = $this->own_codes($iOrderID);
		return isset($this->aOwnCodes[$iOrderID][$sKey]);
	}

	/**
	 * Whether one order line carries exactly its unrefunded quantity of codes: distinct ids in
	 * the line meta, each a live row of this line, each with its QR file written.
	 *
	 * @param WC_Order      $oOrder      The order.
	 * @param WC_Order_Item $oItem       The line.
	 * @param string        $sTable      Row table without prefix.
	 * @param string        $sMetaPrefix Line meta key prefix, e.g. tpfw_ticket_id_.
	 * @param bool          $bPass       Passes are one per line and keep guest rows in the same table.
	 * @param int           $iCancelled  Set to the line's dashboard-cancelled codes; guest passes not counted.
	 * @return bool
	 */
	private function line_fully_issued($oOrder, $oItem, $sTable, $sMetaPrefix, $bPass, &$iCancelled)
	{
		global $wpdb;
		$aIDs = array();
		foreach($oItem->get_meta_data() as $oMeta)
		{
			if(str_starts_with($oMeta->key, $sMetaPrefix) && is_string($oMeta->value) && $oMeta->value !== '') $aIDs[] = $oMeta->value;
		}
		$iExpected = max(0, (int)$oItem->get_quantity() - abs((int)$oOrder->get_qty_refunded_for_item($oItem->get_id())));
		if($bPass) $iExpected = min(1, $iExpected);
		// An admin-cancelled code is never reissued, so the line may carry that many fewer. The
		// refund path does not subtract it (4 bought, 1 cancelled, 1 refunded keeps 3), so both
		// counts are a fully issued line.
		// A failed count reads as 0, which holds the email back rather than passing a short line.
		$iCancelled = (int)$wpdb->get_var($bPass
			? $wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND manual_cancelled_at IS NOT NULL AND parent_nano_id_fk IS NULL;',
				$wpdb->prefix . $sTable, $oOrder->get_id(), $oItem->get_id()
			)
			: $wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND manual_cancelled_at IS NOT NULL;',
				$wpdb->prefix . $sTable, $oOrder->get_id(), $oItem->get_id()
			));
		if(count($aIDs) === max(0, $iExpected - $iCancelled)) $iExpected = count($aIDs);
		if(count($aIDs) !== $iExpected || count(array_unique($aIDs)) !== $iExpected) return false;
		if($iExpected === 0) return true;

		// Two whole literal queries: pass lines skip guest passes (parent_nano_id_fk set).
		if($bPass)
		{
			$aLive = $wpdb->get_col($wpdb->prepare(
				'SELECT nano_id FROM %i WHERE product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL AND parent_nano_id_fk IS NULL;',
				$wpdb->prefix . $sTable, $oItem->get_product_id(), $oOrder->get_id(), $oItem->get_id()
			));
		}
		else
		{
			$aLive = $wpdb->get_col($wpdb->prepare(
				'SELECT nano_id FROM %i WHERE product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL;',
				$wpdb->prefix . $sTable, $oItem->get_product_id(), $oOrder->get_id(), $oItem->get_id()
			));
		}
		if(!is_array($aLive) || count($aLive) !== $iExpected || array_diff($aIDs, $aLive)) return false;
		foreach($aIDs as $sNanoID)
		{
			if(!file_exists($this->oFunctions->get_qr_upload_dir() . $sNanoID . '.webp')) return false;
		}
		return true;
	}

	/**
	 * Adds the email screen's own script strings; core's postbox script comes in as a dependency of the screen script.
	 *
	 * @return array
	 */
	protected function get_script_params()
	{
		$aParams = parent::get_script_params();
		$aParams['translations']['sCopied']     = __('Copied!', 'tickets-passes-for-woocommerce');
		$aParams['translations']['sSaveFailed'] = __('Failed to save settings.', 'tickets-passes-for-woocommerce');
		return $aParams;
	}

	/**
	 * @return void
	 */
	public function ajax_save_callback()
	{
		$this->ajax_save_tpfw_email_settings_callback();
	}

	/**
	 * Hides the raw ticket/pass nano ids from the order line meta shown to customers.
	 *
	 * Those ids are the codes themselves. They are stored as line meta so the order stays the
	 * record of what was issued, but printing them as a "tpfw_ticket_id_1: xxx" row is both noise
	 * and a way to read a code without the QR. The QR images are rendered separately by
	 * add_ticket_and_pass_text().
	 *
	 * Admin screens keep the meta so staff can still look a code up, and so do the customer's own
	 * My Account / order-received pages (is_wc_endpoint_url()), where the order is theirs anyway.
	 * An id that belongs to another order, on a line copied with its meta, is left out there too.
	 * The exception is any email: it is sent from wp-admin and admin-ajax too (a status change, a
	 * resend), where is_admin() is true, so an email render is detected by WooCommerce's own
	 * order-details actions being on the stack instead, and the meta is stripped as usual.
	 *
	 * Untrusted: the ids in the line meta - see is_own_code().
	 *
	 * @param array         $formatted_meta Meta ready for display.
	 * @param WC_Order_Item $item           Line the meta belongs to.
	 * @return array
	 */
	public function unset_specific_order_item_meta_data($formatted_meta, $item)
	{
		$bInEmail = doing_action('woocommerce_email_order_details') || doing_action('woocommerce_email_fulfillment_details');

		if(!$bInEmail && (is_admin() || is_wc_endpoint_url()))
		{
			foreach($formatted_meta as $key => $meta)
			{
				if(isset($meta->key, $meta->value) && preg_match('/^tpfw_(?:ticket|timeslot_ticket|pass)_id_\d+$/', $meta->key)
					&& is_callable(array($item, 'get_order_id')) && !$this->is_own_code($item, (string)$meta->value))
				{
					unset($formatted_meta[$key]);
				}
			}
			return $formatted_meta;
		}

		foreach($formatted_meta as $key => $meta)
		{
			// isset() first: another plugin filtering this list can hand over an entry with no
			// key at all, and str_contains(null, ...) is a deprecation notice on PHP 8.1+.
			if(!isset($meta->key)) continue;

			if(str_contains($meta->key, 'tpfw_timeslot_ticket_id_') || str_contains($meta->key, 'tpfw_ticket_id_') || str_contains($meta->key, 'tpfw_pass_id_'))
			{			
				unset($formatted_meta[$key]);
			}
		}

		return $formatted_meta;
	}
	/**
	 * Appends the QR codes for every ticket, timeslot ticket and pass in the order to the email.
	 *
	 * One row per issued code, not per line item: a quantity of three tickets was paid for as
	 * one line but admits three people, and each needs its own QR. The ids are read back from
	 * the per-unit line meta written when the order completed, so an order that has not issued
	 * its codes yet simply renders nothing.
	 *
	 * The intro text is the admin-configured message with its placeholders substituted. It is
	 * stored through wp_kses_post() when saved, so it is emitted as markup on purpose.
	 *
	 * Timeslot tickets also get an "Add to Calendar" link to the .ics endpoint, which is registered
	 * whatever the API and scanner toggles say. A plain-text email gets one block per code
	 * instead - product, holder name, the signed QR URL and the calendar URL - since a guest has
	 * no My Account to fall back on. The admin's copy of an email is left untouched.
	 *
	 * Untrusted: the ids in the line meta, which a copied order carries over from the original. Only
	 * those that are live codes of this order and line are shown; a failed read shows none.
	 *
	 * @param WC_Order $order         Order the email is about.
	 * @param bool     $sent_to_admin Whether this copy goes to an admin.
	 * @param bool     $plain_text    Whether the email is plain text.
	 * @param WC_Email $email         Email being sent.
	 * @return void
	 */
	public function add_ticket_and_pass_text($order, $sent_to_admin, $plain_text, $email)
	{
		$oOrder = $order;
		if ($order == null)
		{
			return;
		}

		// The admin copy of a "new order" email is a staff notification, not the customer's
		// confirmation, so it gets neither the greeting nor the codes.
		if ($sent_to_admin)
		{
			return;
		}

		// Payment completes and the email goes out in one request, so the order handed in can hold
		// line items cached before issuance wrote the codes; read it again, as the gate does.
		$oFresh = wc_get_order($oOrder->get_id());
		if (is_a($oFresh, 'WC_Order')) $oOrder = $oFresh;

		if (empty($oOrder->get_items())) 
		{ 
			return; 
		}

		// Cancelled from the order screen: no codes to promise, and one a busy line still carries is
		// about to be revoked.
		if ($oOrder->get_meta('_tpfw_codes_cancelled') === 'yes')
		{
			return;
		}
	
		$aQRCodes           = array();
		// Tracked separately from $aQRCodes: the codes are only issued once the order is
		// completed, so on every earlier email there is nothing in $aQRCodes even though the
		// order is full of tickets. Keying the whole block off $aQRCodes meant the order
		// confirmation text never went out at all.
		$bHasAdmissionItem  = false;
		foreach ($oOrder->get_items() as $oOrderItem)
		{
			$sItemClass = $this->line_class($oOrderItem);
			if ($sItemClass !== '')
			{
				$bHasAdmissionItem = true;
			}
			if ($sItemClass === 'TPFW_Product_Ticket')
			{
				for ($iLoopValue = 1; $iLoopValue <= $oOrderItem->get_quantity(); $iLoopValue++) 
				{            						
					if ($oOrderItem->get_meta('tpfw_ticket_id_' . $iLoopValue) !== null && $oOrderItem->get_meta('tpfw_ticket_id_' . $iLoopValue) != "") 
					{
						$aQRCodes[] = array(
							'line_id' 		=> $oOrderItem->get_id(),
							'qr_id' 		=> $oOrderItem->get_meta('tpfw_ticket_id_' . $iLoopValue),							
							'product_id' 	=> $oOrderItem->get_product_id(),
							'product_name' 	=> $oOrderItem->get_name(),
							'firstname'     => $oOrderItem->get_meta('tpfw_firstname'),
							'lastname'      => $oOrderItem->get_meta('tpfw_lastname'),
							'type' 			=> 'ticket',
						);							
					}
				}                
			}			
			if ($sItemClass === 'TPFW_Product_Timeslot_Ticket') 
			{
				for ($iLoopValue = 1; $iLoopValue <= $oOrderItem->get_quantity(); $iLoopValue++) 
				{            						
					if ($oOrderItem->get_meta('tpfw_timeslot_ticket_id_' . $iLoopValue) !== null && $oOrderItem->get_meta('tpfw_timeslot_ticket_id_' . $iLoopValue) != "") 
					{
						$aQRCodes[] = array(
							'line_id' 		=> $oOrderItem->get_id(),
							'qr_id' 		=> $oOrderItem->get_meta('tpfw_timeslot_ticket_id_' . $iLoopValue),							
							'product_id' 	=> $oOrderItem->get_product_id(),
							'product_name' 	=> $oOrderItem->get_name(),
							'firstname'     => $oOrderItem->get_meta('tpfw_firstname'),
							'lastname'      => $oOrderItem->get_meta('tpfw_lastname'),
							'type' 			=> 'timeslot_ticket',
						);							
					}
				}                
			} 
			else if ($sItemClass === 'TPFW_Product_Pass') 
			{
				for ($iLoopValue = 1; $iLoopValue <= $oOrderItem->get_quantity(); $iLoopValue++) 
				{            						
					if ($oOrderItem->get_meta('tpfw_pass_id_' . $iLoopValue) !== null && $oOrderItem->get_meta('tpfw_pass_id_' . $iLoopValue) != "") 
					{
						$aQRCodes[] = array(
							'line_id' 		=> $oOrderItem->get_id(),
							'qr_id' 		=> $oOrderItem->get_meta('tpfw_pass_id_' . $iLoopValue),							
							'product_id' 	=> $oOrderItem->get_product_id(),
							'product_name' 	=> $oOrderItem->get_name(),
							'firstname'     => $oOrderItem->get_meta('tpfw_firstname'),
							'lastname'      => $oOrderItem->get_meta('tpfw_lastname'),
							'type' 			=> 'pass',
						);							
					}
				}                
			}
		} 
	
		if (!$bHasAdmissionItem)
		{
			return;
		}

		$aOwnCodes = array();
		if ($aQRCodes)
		{
			$aOwnCodes = $this->own_codes($oOrder->get_id());
			$aQRCodes  = array_filter($aQRCodes, function($aQR) use ($aOwnCodes) { return !empty($aOwnCodes[$aQR['line_id'] . ':' . $aQR['qr_id']]); });
		}

		// WooCommerce fires this hook from its plain-text templates too, where a <table> of <img>
		// is unreadable; the same signed URLs go out as text lines, in WooCommerce's own plain
		// layout. Nothing is printed before the codes are issued.
		if ($plain_text)
		{
			if (empty($aQRCodes))
			{
				return;
			}
			echo "\n" . esc_html(wc_strtoupper(esc_html__('Purchased Items', 'tickets-passes-for-woocommerce'))) . "\n\n";
			foreach ($aQRCodes as $oQR)
			{
				echo esc_html($oQR['product_name']) . "\n";
				if (!empty($oQR['firstname']) || !empty($oQR['lastname']))
				{
					echo esc_html__('Firstname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oQR['firstname']) . "\n";
					echo esc_html__('Lastname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oQR['lastname']) . "\n";
				}
				echo esc_html__('Your QR Code', 'tickets-passes-for-woocommerce') . ': ' . esc_url($this->oFunctions->get_file_url('qr', $oQR['qr_id'], 'png', true)) . "\n";
				if ($oQR['type'] === 'timeslot_ticket')
				{
					echo esc_html__('Add to Calendar', 'tickets-passes-for-woocommerce') . ': ' . esc_url(rest_url('tpfw/v1/timeslot-ticket/ics/'.$oQR['qr_id'])) . "\n";
				}
				echo "\n";
			}
			echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
			return;
		}

		// The completed-order email is the first one that can actually carry the QR codes, so
		// it gets its own template: the earlier emails have to promise the codes rather than
		// show them, and one text cannot honestly do both.
		// Any email that already carries the codes (a resent order-details email, say) gets the completed text too.
		$sTemplateKey = ((is_a($email, 'WC_Email') && $email->id === 'customer_completed_order') || !empty($aQRCodes)) ? 'wc_completed_email' : 'wc_confirmation_email';
		// A refunded, cancelled or failed order will not be sent its codes, so the confirmation
		// text promising them would be false there; those emails get no message at all.
		$bNoPromise = is_a($email, 'WC_Email') && in_array($email->id, array('customer_refunded_order', 'customer_partially_refunded_order', 'customer_pos_refunded_order', 'customer_cancelled_order', 'customer_failed_order'), true);
		// Nor may any other email promise them when none is shown and none is to come: the order's
		// status says so, or every line's codes are cancelled or refunded. A failed read of the
		// order's codes says nothing about that.
		if (empty($aQRCodes) && ($bNoPromise || $oOrder->has_status(array('cancelled', 'refunded', 'failed'))
			|| ($aOwnCodes !== null && !$this->first_unissued_line($oOrder))))
		{
			return;
		}

		?>
		<h2><?php echo esc_html__('Purchased Items', 'tickets-passes-for-woocommerce'); ?></h2>
		<?php
		if (!$bNoPromise)
		{
			?>
			<div style="padding-bottom: 10px;">
				<?php
				$sEmailMessage = $this->oFunctions->get_email_setting($sTemplateKey, 'message');

				foreach($this->oFunctions->wc_confirmation_email_replacement($oOrder) as $sReplacementKey => $sReplacementText)
				{
					$sEmailMessage = str_replace($sReplacementKey, $sReplacementText, $sEmailMessage);
				}
				echo wp_kses_post($sEmailMessage);
				?>
			</div>
			<?php
		}
		if (!empty($aQRCodes))
		{
			?>
			<table style="width: 100%; border-collapse: collapse; border: 1px solid #e0e0e0;">
				<thead>
					<tr>
						<th style="padding: 8px; text-align: left; border: 1px solid #e0e0e0;">
							<?php echo esc_html__('Product', 'tickets-passes-for-woocommerce'); ?>
						</th>
						<th style="padding: 8px; text-align: center; border: 1px solid #e0e0e0;">
							<?php echo esc_html__('Your QR Code', 'tickets-passes-for-woocommerce'); ?>
						</th>
					</tr>
				</thead>			
				<tbody>
					<?php
					foreach ($aQRCodes as $iQRKey => $oQR) 
					{
						?>
						<tr>
							<td style="padding: 8px; border: 1px solid #e0e0e0;">
								<strong><?php echo esc_html($oQR['product_name']); ?></strong><br/>
								<?php if (!empty($oQR['firstname']) || !empty($oQR['lastname'])): ?>
									<?php echo esc_html__('Firstname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oQR['firstname']); ?><br/>
									<?php echo esc_html__('Lastname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oQR['lastname']); ?><br/>
								<?php endif; ?>
								<?php if ($oQR['type'] === 'timeslot_ticket'): ?>
									<a href="<?php echo esc_url(rest_url('tpfw/v1/timeslot-ticket/ics/'.$oQR['qr_id'])); ?>"><?php echo esc_html__('Add to Calendar', 'tickets-passes-for-woocommerce'); ?></a><br/>
								<?php endif; ?>
							</td>
							<td style="padding: 20px; border: 1px solid #e0e0e0; text-align: center;">
								<img src="<?php echo esc_url($this->oFunctions->get_file_url('qr', $oQR['qr_id'], 'png', true)); ?>" alt="<?php echo esc_attr__('QR code', 'tickets-passes-for-woocommerce'); ?>" style="width: 150px; height: auto;">
							</td>
						</tr>
						<?php
					}
					?>
				</tbody>
			</table>
			<br><br><br>
			<?php
		}
	}

	/**
	 * Saves the Email Settings tab.
	 *
	 * Requires the admin nonce and manage_woocommerce. Subjects are plain text; message bodies
	 * come from wp_editor and are meant to contain markup, so they go through wp_kses_post()
	 * rather than being stored raw. Both were previously written straight off $_POST, where a
	 * missing key raised an undefined-index warning that ended up in the JSON response.
	 *
	 * @return void
	 */
	public function ajax_save_tpfw_email_settings_callback()
	{
		$response = $this->guard_ajax();

		// Messages come from wp_editor and are meant to contain markup, so they go through
		// wp_kses_post rather than being stored raw; subjects are plain text. Both were
		// previously written to the option straight off $_POST, and a missing key raised an
		// undefined-index warning that ended up in the JSON response.
		$aSubjectKeys = array(
			'resend_ticket_email_subject',
			'resend_pass_email_subject',
			'gifted_pass_email_new_user_subject',
			'gifted_pass_email_existing_user_subject',
		);
		$aMessageKeys = array(
			'wc_confirmation_email_message',
			'wc_completed_email_message',
			'resend_ticket_email_message',
			'resend_pass_email_message',
			'gifted_pass_email_new_user_message',
			'gifted_pass_email_existing_user_message',
		);

		$aTPFWEmailSettings = array();
		foreach($aSubjectKeys as $sSubjectKey)
		{
			$aTPFWEmailSettings[$sSubjectKey] = isset($_POST[$sSubjectKey]) ? sanitize_text_field(wp_unslash($_POST[$sSubjectKey] ?? '')) : '';
		}
		foreach($aMessageKeys as $sMessageKey)
		{
			$aTPFWEmailSettings[$sMessageKey] = isset($_POST[$sMessageKey]) ? wp_kses_post(wp_unslash($_POST[$sMessageKey] ?? '')) : '';
		}

		update_option('tpfw_email_settings_options', $aTPFWEmailSettings, false); // Six message bodies, read only when sending or in admin: kept out of every page load.

		$response['sMessage']              = __('Email Settings have successfully been updated', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
}
