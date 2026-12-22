<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Base class of the three product types (pass, ticket, timeslot ticket).
 *
 * Holds what every type carries: the handle prefix, the shared TPFW_Functions instance and
 * the per-type identity - type key, table names (unprefixed; compose with $wpdb->prefix at
 * the point of use), meta key prefix and the WooCommerce product class WooCommerce
 * instantiates for the type. Subclasses set the identity as property defaults and register
 * their own hooks in load_settings_dependencies(), so hook priorities stay per-type.
 */
abstract class TPFW_Product_Type
{
	protected $sPrefix;
	protected $oFunctions;

	/** @var string Type key: 'pass', 'ticket' or 'timeslot'. */
	protected $sType;

	/** @var string Rows table, without the WordPress table prefix. */
	protected $sTable;

	/** @var string Check-in stats table, without the WordPress table prefix. */
	protected $sStatsTable;

	/** @var string Post meta key prefix, e.g. '_tpfw_pass_'. */
	protected $sMetaPrefix;

	/** @var string WooCommerce product class backing the type, e.g. 'TPFW_Product_Pass'. */
	protected $sProductClass;

	/** @var string Order-line meta key prefix create_entry() records nano ids under, e.g. 'tpfw_pass_id_'. */
	protected $sLineIDMetaPrefix;

	/** @var string Key of the type's on/off switch in tpfw_general_settings_options, e.g. 'bEnablePassProduct'. */
	protected $sEnableKey;

	/** @var array<int,true> Orders whose save in progress takes them from guest to a customer. */
	private $aOrdersGainingCustomer = array();

	/**
	 * Wires up the product type.
	 *
	 * @param string         $sPrefix    Handle prefix used for registered scripts, styles and options.
	 * @param TPFW_Functions $oFunctions Shared helper instance (QR generation, check-ins, formats).
	 */
	public function __construct($sPrefix, $oFunctions)
	{
		$this->sPrefix 			= $sPrefix;
		$this->oFunctions		= $oFunctions;

		// Every type's rows follow a guest order to its new customer the same way, so the pair
		// is registered here, once per type, rather than in each subclass.
		add_action('woocommerce_before_order_object_save', array($this, 'note_order_gaining_customer'));
		add_action('woocommerce_after_order_object_save', array($this, 'move_guest_rows_to_customer'));
		// A revoke that found its line or code locked is queued here - see with_line_lock().
		add_action('tpfw_retry_revoke_' . $this->sType, array($this, 'retry_revoke'));
		// A row sweep that found a code mid check-in is queued here - see revoke_order_rows().
		add_action('tpfw_retry_revoke_rows_' . $this->sType, array($this, 'revoke_order_rows'), 10, 3);
		// Trashing revokes the codes (revoke_order_rows()); restoring a paid order gives them back.
		add_action('woocommerce_untrash_order', array($this, 'order_restored'), 10, 2);
		add_action('untrashed_post', array($this, 'order_post_restored'), 10, 1);
		// An admin quantity edit on a paid order issues or revokes the difference.
		add_action('woocommerce_saved_order_items', array($this, 'order_items_saved'), 10, 1);
		// The type's switch in the general settings stops new sales and new products only. The
		// class itself is always loaded, so rows already sold keep checking in, a pending order
		// still issues when it is paid, and a refund or cancel still revokes.
		add_filter('woocommerce_is_purchasable', array($this, 'refuse_sale_while_disabled'), 10, 2);
		add_filter('woocommerce_is_purchasable', array($this, 'refuse_sale_after_start_dates'), 10, 2);
		// Pay-for-order skips the cart and its checks, so each type rechecks its own lines before
		// payment is taken. Two hooks: the block checkout's route never fires the first.
		add_action('woocommerce_before_pay_action',                      array($this, 'revalidate_order_pay'), 10, 1);
		add_action('woocommerce_checkout_validate_order_before_payment', array($this, 'revalidate_order_pay_store_api'), 10, 2);

		// The line remembers which type it was sold as, for note_unissued_line().
		add_action('woocommerce_checkout_create_order_line_item', array($this, 'mark_order_line'), 10, 1);
		add_filter('woocommerce_hidden_order_itemmeta', array($this, 'hide_line_marks'));

		// Issued when the gateway confirms payment, and again (a no-op for lines already issued)
		// when the order is marked completed - the latter is how an unpaid checkout is issued.
		add_action('woocommerce_payment_complete',                  array($this, 'order_completed'),   10, 1);
		add_action('woocommerce_order_status_completed',            array($this, 'order_completed'),   1, 1);
		// Cancelled / refunded / failed must all revoke, otherwise a refunded customer keeps a
		// scannable QR code. Each type's cancel is idempotent.
		add_action('woocommerce_order_status_cancelled',            array($this, 'order_cancelled'),   10, 1);
		add_action('woocommerce_order_status_refunded',             array($this, 'order_cancelled'),   10, 1);
		add_action('woocommerce_order_status_failed',               array($this, 'order_cancelled'),   10, 1);
		// A partial refund of item quantity revokes that many codes; an amount-only refund none.
		add_action('woocommerce_order_refunded',                    array($this, 'order_refunded'),    10, 2);
		add_action('woocommerce_refund_deleted',                    array($this, 'refund_deleted'),    10, 2);
		// A removed line or a trashed/deleted order revokes from the rows, before the items go.
		add_action('woocommerce_before_delete_order_item',          array($this, 'order_item_removed'), 10, 1);
		add_action('woocommerce_before_trash_order',                array($this, 'revoke_order_rows'), 10, 1);
		add_action('woocommerce_before_delete_order',               array($this, 'revoke_order_rows'), 10, 1);
		add_action('wp_trash_post',                                 array($this, 'order_post_removed'), 10, 1);
		add_action('before_delete_post',                            array($this, 'order_post_removed'), 10, 1);

		$this->load_settings_dependencies();
	}

	/**
	 * Whether the type's switch in the general settings is on.
	 *
	 * Untrusted: the stored option, which may be missing or not an array. Only a stored 1 counts
	 * as on, the same test TPFW_Main has always applied to these keys.
	 *
	 * @return bool
	 */
	public function is_type_enabled()
	{
		$aGeneralSettings = get_option('tpfw_general_settings_options');
		return is_array($aGeneralSettings) && isset($aGeneralSettings[$this->sEnableKey]) && $aGeneralSettings[$this->sEnableKey] == 1;
	}

	/**
	 * woocommerce_is_purchasable: a product of a switched-off type cannot be bought.
	 *
	 * WooCommerce asks this on add to cart (classic and Store API) and drops such a line from a
	 * cart restored from the session. The order-pay page does not ask, so an order placed before
	 * the switch went off can still be paid and is issued.
	 *
	 * Untrusted: nothing from the request. Only an object of this type's product class is
	 * refused; every other product's answer is passed through unchanged.
	 *
	 * @param bool   $bPurchasable What WooCommerce or an earlier filter decided.
	 * @param object $oProduct     Product being asked about.
	 * @return bool
	 */
	public function refuse_sale_while_disabled($bPurchasable, $oProduct)
	{
		if($bPurchasable && is_a($oProduct, $this->sProductClass) && !$this->is_type_enabled())
		{
			return false;
		}
		return $bPurchasable;
	}

	/**
	 * woocommerce_is_purchasable: a ticket or pass whose customer-picked start dates all lie in
	 * the past cannot be bought - add to cart would refuse every date, so the form (stock line,
	 * empty calendar and button) is not offered either. Neither can one whose shop-set date plus
	 * validity has passed: it would be issued expired.
	 *
	 * Untrusted: nothing from the request; product meta only, compared as Y-m-d strings the way
	 * the add-to-cart check compares them.
	 *
	 * @param bool   $bPurchasable What WooCommerce or an earlier filter decided.
	 * @param object $oProduct     Product being asked about.
	 * @return bool
	 */
	public function refuse_sale_after_start_dates($bPurchasable, $oProduct)
	{
		if(!$bPurchasable || !is_a($oProduct, $this->sProductClass)) return $bPurchasable;
		$iID = $oProduct->get_id();
		if($this->meta($iID, 'user_start_date_enable') != 'yes')
		{
			return $this->meta($iID, 'predefined_start_date_enable') != 'yes' || !$this->window_has_passed($iID, $this->meta($iID, 'predefined_start_date'));
		}
		$sMax = (string) $this->meta($iID, 'user_start_date_max');
		return $sMax === '' || $sMax >= gmdate('Y-m-d', current_time('timestamp'));
	}

	/**
	 * Whether a code issued with this start date would already have expired: start plus the
	 * product's validity, the sum create_entry() stores as valid_to, against the site-local clock
	 * check-in compares it with.
	 *
	 * Untrusted: the date comes from product meta, an order line or the cart session. It only goes
	 * through strtotime(); one that cannot be read answers false and is left to issuance.
	 *
	 * @param int    $iProductID Product whose validity applies.
	 * @param string $sStart     Start date, site-local.
	 * @return bool
	 */
	protected function window_has_passed($iProductID, $sStart)
	{
		$iStart = strtotime((string) $sStart);
		return $iStart !== false && $iStart + (int) $this->meta($iProductID, 'valid_duration', 0) <= current_time('timestamp');
	}

	/**
	 * woocommerce_before_pay_action: an error notice stops WooCommerce from taking the payment
	 * for an order whose codes could not be issued, or would be issued expired.
	 *
	 * Untrusted: nothing customer-supplied - see order_pay_errors().
	 *
	 * @param WC_Order $oOrder The order about to be paid.
	 * @return void
	 */
	public function revalidate_order_pay($oOrder)
	{
		foreach($this->order_pay_errors($oOrder) as $sError) wc_add_notice($sError, 'error');
	}

	/**
	 * woocommerce_checkout_validate_order_before_payment: the block checkout's pay-for-order route
	 * never fires woocommerce_before_pay_action, so the same check runs here. An error on
	 * $oErrors makes the Store API refuse the payment. Block checkout of a new order also passes
	 * here; the cart check already ran then, so this repeats it a moment later.
	 *
	 * Untrusted: nothing customer-supplied - see order_pay_errors().
	 *
	 * @param WC_Order $oOrder  The order about to be paid.
	 * @param WP_Error $oErrors Errors that stop the payment.
	 * @return void
	 */
	public function revalidate_order_pay_store_api($oOrder, $oErrors)
	{
		if(!is_a($oErrors, 'WP_Error')) return;
		foreach($this->order_pay_errors($oOrder) as $sError) $oErrors->add('tpfw_' . $this->sType . '_unavailable', $sError);
	}

	/**
	 * Why this type's lines on an order cannot be paid. A ticket or pass is refused once its dates
	 * have passed; a start date in the past that is still valid is not. The date is picked the way
	 * create_entry() picks it: the customer's, else the one frozen on the line, else the product's.
	 * An undated line starts at payment. The timeslot type overrides this with its slot check.
	 *
	 * Untrusted: line meta built from the add-to-cart post; window_has_passed() only parses it.
	 *
	 * @param WC_Order $oOrder The order about to be paid.
	 * @return string[] Error messages; empty when it can be paid.
	 */
	protected function order_pay_errors($oOrder)
	{
		$aErrors = array();
		if(!is_a($oOrder, 'WC_Order')) return $aErrors;
		foreach($oOrder->get_items() as $oOrderItem)
		{
			if(!is_a($oOrderItem->get_product(), $this->sProductClass)) continue;
			$iProductID = $oOrderItem->get_product_id();
			$sStart     = $oOrderItem->get_meta('tpfw_start_date');
			if(empty($sStart)) $sStart = $oOrderItem->get_meta('tpfw_predefined_date');
			if(strtotime((string) $sStart) === false && $this->meta($iProductID, 'predefined_start_date_enable') == 'yes') $sStart = $this->meta($iProductID, 'predefined_start_date');
			if($this->window_has_passed($iProductID, $sStart))
			{
				/* translators: %s: product name */
				$aErrors[] = sprintf(__('The dates for %s have passed, so this order cannot be paid. Please place a new order.', 'tickets-passes-for-woocommerce'), $oOrderItem->get_name());
			}
		}
		return $aErrors;
	}

	/**
	 * Whether the product type dropdown offers this type.
	 *
	 * While the type is off only the edit screen of a product that already has it does: the
	 * dropdown would otherwise fall back to Simple, and the next save would retype a product
	 * that has sold rows.
	 *
	 * Untrusted: the post being edited. Only its id reaches wc_get_product(), and only an
	 * object of this type's product class counts.
	 *
	 * @return bool
	 */
	protected function offers_product_type()
	{
		if($this->is_type_enabled()) return true;
		$oPost = get_post();
		return $oPost && $oPost->post_type === 'product' && is_a(wc_get_product($oPost->ID), $this->sProductClass);
	}

	/**
	 * Before an order is saved: remembers it if this save links a guest order to a customer.
	 *
	 * Guest checkouts issue rows with user_id 0, so they never showed in My Account, even after
	 * WooCommerce linked the order to an account. Every way an existing order gains a customer
	 * - WC_Order::set_customer_id() from the order edit screen (HPOS or posts), the REST API,
	 * wc_update_new_customer_past_orders() (run by WooCommerce 11's email verification and by
	 * shops on registration) - ends in WC_Order::save(), which fires this pair of actions on
	 * both storage backends. Only here are the unsaved change and the stored value both
	 * readable; the rows move after the save, so a save that throws moves nothing.
	 *
	 * Only guest -> customer counts. Moving a paid order from one real customer to another
	 * leaves the rows where they are: that is what the dashboard's Transfer action is for, and
	 * it records who did it.
	 *
	 * Untrusted: nothing from the request - the order object WooCommerce is saving. The ids
	 * are cast to int before they reach a query.
	 *
	 * @param WC_Order $oOrder Order about to be saved.
	 * @return void
	 */
	public function note_order_gaining_customer($oOrder)
	{
		if(!is_a($oOrder, 'WC_Order') || !$oOrder->get_id())
		{
			return;
		}

		$aChanges = $oOrder->get_changes();
		if(!isset($aChanges['customer_id']) || (int) $aChanges['customer_id'] <= 0)
		{
			return;
		}

		// get_data() still holds the stored value while the new one waits in get_changes().
		$aStored = $oOrder->get_data();
		if((int) ($aStored['customer_id'] ?? -1) === 0)
		{
			$this->aOrdersGainingCustomer[(int) $oOrder->get_id()] = true;
		}
	}

	/**
	 * After an order is saved: moves this type's guest rows on it to the order's customer.
	 *
	 * Only rows still on user 0 move - a gifted pass already belongs to its recipient's account
	 * and stays there. Cancelled rows move too, so a later reinstate lands in the right account.
	 * The pass table also records the payer, which for a guest order was 0 as well. A failed
	 * UPDATE leaves the rows as they were; the dashboard's Resend still reaches a guest row
	 * through the order's billing email.
	 *
	 * Untrusted: nothing from the request. Order and customer ids are ints from the saved
	 * order; the table name is this class's own constant property; the UPDATE is prepared.
	 *
	 * @param WC_Order $oOrder Order that has just been saved.
	 * @return void
	 */
	public function move_guest_rows_to_customer($oOrder)
	{
		$iOrderID = is_a($oOrder, 'WC_Order') ? (int) $oOrder->get_id() : 0;
		if(!isset($this->aOrdersGainingCustomer[$iOrderID]))
		{
			return;
		}
		unset($this->aOrdersGainingCustomer[$iOrderID]);

		$iCustomerID = (int) $oOrder->get_customer_id();
		if($iCustomerID <= 0)
		{
			return;
		}

		global $wpdb;
		$sNow = current_time('mysql');
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- ownership update on the plugin's own table.
		$wpdb->query($wpdb->prepare('UPDATE %i SET user_id = %d, updated = %s WHERE order_id = %d AND user_id = 0', $wpdb->prefix . $this->sTable, $iCustomerID, $sNow, $iOrderID));
		if($this->sTable === 'tpfw_pass')
		{
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- ownership update on the plugin's own table.
			$wpdb->query($wpdb->prepare('UPDATE %i SET user_payer_id = %d, updated = %s WHERE order_id = %d AND user_payer_id = 0', $wpdb->prefix . $this->sTable, $iCustomerID, $sNow, $iOrderID));
		}
	}

	/**
	 * Registers every WordPress/WooCommerce hook the product type owns.
	 *
	 * Called once from the constructor; nothing else in a product class registers hooks, so
	 * each subclass's implementation is the single place to look for what its type reacts to.
	 *
	 * @return void
	 */
	abstract protected function load_settings_dependencies();

	/**
	 * Creates the type's rows for one order line. Idempotent per line.
	 *
	 * @param int           $iOrderID    Order id.
	 * @param int           $iCustomerID Purchasing customer's user id.
	 * @param WC_Order_Item $oOrderItem  Line item being processed.
	 * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
	 */
	abstract protected function create_entry($iOrderID, $iCustomerID, $oOrderItem);

	/**
	 * Soft deletes the type's rows for one order line. Idempotent per line.
	 *
	 * @param int           $iOrderID    Order id.
	 * @param int           $iCustomerID Purchasing customer's user id.
	 * @param WC_Order_Item $oOrderItem  Line item being cancelled.
	 * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
	 */
	abstract protected function cancel_entry($iOrderID, $iCustomerID, $oOrderItem);

	/**
	 * AJAX: checks one of this type's rows in from the admin dashboard's manual check-in button.
	 *
	 * Either the current user manages the plugin, or the row belongs to them - anything else is
	 * rejected. That second case has no caller yet (nothing on the front end posts to this
	 * action), but the check is cheap to keep for a holder self-check-in feature later. Only a
	 * manager may bypass the validity window (a holder checking themselves in outside it would be
	 * refused like a scan would be). A refusal from the shared check-in helper (cooldown, max
	 * uses, lock contention) is reported as a failure rather than swallowed. Answers with the
	 * refreshed usage counter, and for tickets the refreshed status pill, so the calling table row
	 * can be patched without a reload.
	 *
	 * Each subclass keeps a thin, hook-named wrapper around this so the wp_ajax_* action names
	 * stay what the dashboard scripts post to.
	 *
	 * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
	 */
	public function ajax_checkin_callback()
	{
		check_ajax_referer('tpfw_ajax_checkin_' . $this->sType, 'security');

		$sNanoID = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
		if($sNanoID === '')
		{
			wp_send_json_error(array('sMessage' => __('Could not find the nano id', 'tickets-passes-for-woocommerce')));
		}

		global $wpdb;
		$oRow = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE nano_id = %s AND deleted IS NULL', $wpdb->prefix . $this->sTable, $sNanoID));
		if(!$oRow)
		{
			wp_send_json_error(array('sMessage' => !empty($wpdb->last_error)
				? __('The check-in could not be recorded - nobody was let through, try again', 'tickets-passes-for-woocommerce')
				: __('Could not find the item with the given nano id', 'tickets-passes-for-woocommerce')));
		}

		$bManager = $this->oFunctions->user_can_manage();
		if(!$bManager && (int) $oRow->user_id !== get_current_user_id())
		{
			wp_send_json_error(array('sMessage' => __('You are not permitted to do this action', 'tickets-passes-for-woocommerce')));
		}

		$mData = $this->oFunctions->checkin($wpdb, $this->sType, $oRow, get_current_user_id(), $bManager);
		if(is_a($mData, 'WP_REST_Response'))
		{
			$aErrorData = $mData->get_data();
			wp_send_json_error(array('sMessage' => $aErrorData['sMessage'] ?? __('Could not check in', 'tickets-passes-for-woocommerce')));
		}

		$iMaxUses = (int) $oRow->max_uses;
		$iUsed    = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE nano_id_fk = %s AND deleted IS NULL', $wpdb->prefix . $this->sStatsTable, $sNanoID));

		$response = array(
			'sMessage'        => __('Successfully checked in', 'tickets-passes-for-woocommerce'),
			'sNewUses'        => $iUsed . ' / ' . $iMaxUses,
			'bMaxUsesReached' => $iUsed >= $iMaxUses,
		);
		// A pass's status pill shows its validity window, not its use count (max uses is a lifetime
		// total checked at scan time), so it does not move on a check-in.
		if($this->sType !== 'pass')
		{
			$sLabel = $iUsed >= $iMaxUses ? __('Used', 'tickets-passes-for-woocommerce') : ($iUsed >= 1 ? __('Partial', 'tickets-passes-for-woocommerce') : __('Unused', 'tickets-passes-for-woocommerce'));
			$response['sNewStatus'] = $this->oFunctions->get_status_pill_html($sLabel);
		}
		wp_send_json_success($response);
	}

	/**
	 * A stored meta value, or a fallback when it has never been saved.
	 *
	 * @param int    $iPostID  Product id.
	 * @param string $sKey     Key without the type prefix, e.g. 'max_uses'.
	 * @param mixed  $mDefault Value to use when empty.
	 * @return mixed
	 */
	protected function meta($iPostID, $sKey, $mDefault = '')
	{
		$mValue = get_post_meta($iPostID, $this->sMetaPrefix . $sKey, true);
		return ($mValue === '' || $mValue === null || $mValue === false) ? $mDefault : $mValue;
	}

	/**
	 * Renders the settings cards shared by tickets and passes: Product Note, Access & Usage,
	 * Check-in Rules, Sales Window and Validity Window.
	 *
	 * Every field id is the type's meta prefix plus the same key the save handler reads, so the
	 * two can only ever agree. The ticket and pass classes used to carry their own ~320-line
	 * copies of this markup that differed in the prefix, the card colour and a noun.
	 *
	 * @param string $sCardModifier tpfw-card--{modifier} accent class: 'ticket' or 'annual'.
	 * @param string $sNoun         Translated lower-case noun for descriptions: 'ticket' or 'pass'.
	 * @return void Prints the cards; the caller owns the surrounding panel and grid.
	 */
	protected function render_settings_cards($sCardModifier, $sNoun)
	{
		global $post;
		// Only ever rendered inside the product edit screen, where $post exists. Bailing rather
		// than dereferencing null keeps a third-party call site from fataling.
		if(empty($post)) { return; }

		$iPostID = $post->ID;
		$p       = $this->sMetaPrefix;
		$sToday  = gmdate('Y-m-d', current_time('timestamp'));
		$sCard   = 'tpfw-card tpfw-card--' . esc_attr($sCardModifier);
		?>
		<div class="<?php echo esc_attr($sCard); ?> tpfw-card--wide">
			<div class="tpfw-card-header">
				<svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h11l3 3v13H5z"/><path d="M8 10h8M8 14h5"/></svg>
				<h3 class="tpfw-card-title"><?php echo esc_html__('Product Note', 'tickets-passes-for-woocommerce'); ?></h3>
				<span class="tpfw-card-tag"><?php echo esc_html__('Max 350 characters', 'tickets-passes-for-woocommerce'); ?></span>
			</div>
			<div class="tpfw-card-body">
				<?php
					$sNote = (string) $this->meta($iPostID, 'note');
					woocommerce_wp_textarea_input(array(
						'id'                => $p . 'note',
						'label'             => __('Note', 'tickets-passes-for-woocommerce'),
						'value'             => $sNote,
						/* translators: %s: "ticket" or "pass" */
						'description'       => sprintf(__('Shown on the %s PDF, in the customer emails, on the order view and in My Account.', 'tickets-passes-for-woocommerce'), $sNoun),
						'custom_attributes' => array('maxlength' => '350'),
					));
				?>
				<span class="tpfw-note-counter" id="tpfw-<?php echo esc_attr($this->sType); ?>-note-counter"><?php echo esc_html(mb_strlen($sNote) . ' / 350'); ?></span>
			</div>
		</div>

		<div class="<?php echo esc_attr($sCard); ?>">
			<div class="tpfw-card-header">
				<svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l8 4v6c0 4-3.4 7.2-8 8-4.6-.8-8-4-8-8V7z"/><path d="M9 12l2 2 4-4"/></svg>
				<h3 class="tpfw-card-title"><?php echo esc_html__('Access & Usage', 'tickets-passes-for-woocommerce'); ?></h3>
			</div>
			<div class="tpfw-card-body">
				<?php
					woocommerce_wp_text_input(array(
						'id'                => $p . 'max_uses',
						'label'             => __('Max Uses', 'tickets-passes-for-woocommerce'),
						'type'              => 'number',
						'value'             => $this->meta($iPostID, 'max_uses', 1),
						/* translators: %s: "ticket" or "pass" */
						'description'       => sprintf(__('The maximum number of times a %s can be checked in before further check-ins are rejected.', 'tickets-passes-for-woocommerce'), $sNoun),
						'custom_attributes' => array('step' => '1', 'min' => '1', 'max' => '9999'),
					));
					woocommerce_wp_checkbox(array(
						'id'          => $p . 'show_max_uses',
						'label'       => __('Show On Product Page', 'tickets-passes-for-woocommerce'),
						'description' => __('Enable this to list the maximum number of uses in the details table on the product page.', 'tickets-passes-for-woocommerce'),
						'value'       => $this->meta($iPostID, 'show_max_uses'),
					));
				?>
			</div>
		</div>

		<div class="<?php echo esc_attr($sCard); ?>">
			<div class="tpfw-card-header">
				<svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/></svg>
				<h3 class="tpfw-card-title"><?php echo esc_html__('Check-in Rules', 'tickets-passes-for-woocommerce'); ?></h3>
			</div>
			<div class="tpfw-card-body">
				<?php
					$this->oFunctions->render_duration_field(
						$p . 'cooldown_sec',
						__('Checkin Cooldown', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						sprintf(__('The minimum time required between check-ins on a %s that allows multiple uses.', 'tickets-passes-for-woocommerce'), $sNoun),
						(int) $this->meta($iPostID, 'cooldown_sec', 1)
					);
				?>
			</div>
		</div>

		<?php
			$bSales      = $this->meta($iPostID, 'sales_timespan_enable') == 'yes';
			$sSalesStart = (string) $this->meta($iPostID, 'sales_timespan_start', $sToday);
			$sSalesEnd   = (string) $this->meta($iPostID, 'sales_timespan_end', $sToday);
			if($sSalesEnd < $sSalesStart) $sSalesEnd = $sSalesStart;
			$sSalesHide  = $bSales ? '' : 'tpfw-hide';
		?>
		<div class="<?php echo esc_attr($sCard); ?>">
			<div class="tpfw-card-header">
				<svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8l2-4h12l2 4"/><path d="M4 8h16v12H4z"/><path d="M9 12h6"/></svg>
				<h3 class="tpfw-card-title"><?php echo esc_html__('Sales Window', 'tickets-passes-for-woocommerce'); ?></h3>
			</div>
			<div class="tpfw-card-body">
				<?php
					woocommerce_wp_checkbox(array(
						'id'          => $p . 'sales_timespan_enable',
						'label'       => __('Sales Timespan', 'tickets-passes-for-woocommerce'),
						'description' => __('Enable this to restrict purchasing to a specific date range - the product can only be bought while today\'s date falls within it.', 'tickets-passes-for-woocommerce'),
						'value'       => $bSales ? 'yes' : 'no',
					));
					woocommerce_wp_text_input(array(
						'id'            => $p . 'sales_timespan_start',
						'label'         => __('Sales Timespan, Start Date', 'tickets-passes-for-woocommerce'),
						'description'   => __('The date from which this product can be purchased.', 'tickets-passes-for-woocommerce'),
						'value'         => $sSalesStart,
						'wrapper_class' => $sSalesHide,
						'type'          => 'date',
					));
					woocommerce_wp_text_input(array(
						'id'                => $p . 'sales_timespan_end',
						'label'             => __('Sales Timespan, End Date', 'tickets-passes-for-woocommerce'),
						'description'       => __('The last date on which this product can be purchased.', 'tickets-passes-for-woocommerce'),
						'value'             => $sSalesEnd,
						'wrapper_class'     => $sSalesHide,
						'type'              => 'date',
						'custom_attributes' => array('min' => $sSalesStart),
					));
					woocommerce_wp_checkbox(array(
						'id'            => $p . 'show_sales_window',
						'label'         => __('Show On Product Page', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						'description'   => sprintf(__('Enable this to list the dates between which the %s can be bought in the details table on the product page.', 'tickets-passes-for-woocommerce'), $sNoun),
						'value'         => $this->meta($iPostID, 'show_sales_window'),
						'wrapper_class' => $sSalesHide,
					));
				?>
			</div>
		</div>

		<?php
			$bPredefined = $this->meta($iPostID, 'predefined_start_date_enable') == 'yes';
			$bUserDate   = $this->meta($iPostID, 'user_start_date_enable') == 'yes';
			// A blank range is not "no limit" here - it is a product that has never had the
			// fields saved, so it opens on the same year-long default the picker uses. A stored one is
			// shown as it is, expired or not: every Update posts it again.
			$sMin = (string) $this->meta($iPostID, 'user_start_date_min', $sToday);
			$sMax = (string) $this->meta($iPostID, 'user_start_date_max', gmdate('Y-m-d', strtotime('+1 year', current_time('timestamp'))));
			// Only offered when the shop owns the dates and they are a window: a customer-picked
			// start is not known until purchase, and a predefined one publishes itself.
			$sHideWindow = ($bUserDate || $bPredefined) ? 'tpfw-hide' : '';
		?>
		<div class="<?php echo esc_attr($sCard); ?>">
			<div class="tpfw-card-header">
				<svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16v14H4z"/><path d="M4 10h16M9 3v4M15 3v4"/></svg>
				<h3 class="tpfw-card-title"><?php echo esc_html__('Validity Window', 'tickets-passes-for-woocommerce'); ?></h3>
			</div>
			<div class="tpfw-card-body">
				<?php
					woocommerce_wp_checkbox(array(
						'id'          => $p . 'predefined_start_date_enable',
						'label'       => __('Predefined Start Date', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						'description' => sprintf(__('Enable this to make the %s valid from a fixed date, instead of the validity period starting the moment it is purchased.', 'tickets-passes-for-woocommerce'), $sNoun),
						'value'       => $bPredefined ? 'yes' : 'no',
					));
					woocommerce_wp_text_input(array(
						'id'            => $p . 'predefined_start_date',
						'label'         => __('Predefined Start Date', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						'description'   => sprintf(__('The fixed date the %s becomes valid from, regardless of when it was purchased.', 'tickets-passes-for-woocommerce'), $sNoun),
						'value'         => $this->meta($iPostID, 'predefined_start_date', $sToday),
						'wrapper_class' => $bPredefined ? '' : 'tpfw-hide',
						'type'          => 'date',
					));
					// Mutually exclusive with the fixed date: the panel's script unticks whichever
					// was on, and save_settings_cards() is what actually refuses both.
					woocommerce_wp_checkbox(array(
						'id'          => $p . 'user_start_date_enable',
						'label'       => __('Customer Selected Start Date', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						'description' => sprintf(__('Enable this to let the customer pick the date the %s is valid from, on the product page. Cannot be combined with a predefined start date.', 'tickets-passes-for-woocommerce'), $sNoun),
						'value'       => $bUserDate ? 'yes' : 'no',
					));
					woocommerce_wp_text_input(array(
						'id'                => $p . 'user_start_date_min',
						'label'             => __('Selectable From', 'tickets-passes-for-woocommerce'),
						'description'       => __('The earliest date the customer can pick on the product page.', 'tickets-passes-for-woocommerce'),
						'value'             => $sMin,
						'wrapper_class'     => $bUserDate ? '' : 'tpfw-hide',
						'type'              => 'date',
						// The browser refuses Update, silently while hidden, for a value below its own min.
						'custom_attributes' => array('min' => min($sToday, $sMin)),
					));
					woocommerce_wp_text_input(array(
						'id'                => $p . 'user_start_date_max',
						'label'             => __('Selectable To', 'tickets-passes-for-woocommerce'),
						'description'       => __('The latest date the customer can pick on the product page.', 'tickets-passes-for-woocommerce'),
						'value'             => $sMax,
						'wrapper_class'     => $bUserDate ? '' : 'tpfw-hide',
						'type'              => 'date',
						'custom_attributes' => array('min' => min($sMin, $sMax)),
					));
					$this->oFunctions->render_duration_field(
						$p . 'valid_duration',
						__('Valid Duration', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						sprintf(__('How long a %s is valid, from the point of purchase.', 'tickets-passes-for-woocommerce'), $sNoun),
						(int) $this->meta($iPostID, 'valid_duration', 1)
					);
					woocommerce_wp_checkbox(array(
						'id'            => $p . 'show_predefined_date',
						'label'         => __('Show Date On Product Page', 'tickets-passes-for-woocommerce'),
						'description'   => __('Enable this to list the predefined date in the details table on the product page.', 'tickets-passes-for-woocommerce'),
						'value'         => $this->meta($iPostID, 'show_predefined_date'),
						'wrapper_class' => $bPredefined ? '' : 'tpfw-hide',
					));
					woocommerce_wp_checkbox(array(
						'id'            => $p . 'show_valid_from',
						'label'         => __('Show Valid from On Product Page', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						'description'   => sprintf(__('Enable this to list the date the %s becomes valid in the details table on the product page.', 'tickets-passes-for-woocommerce'), $sNoun),
						'value'         => $this->meta($iPostID, 'show_valid_from'),
						'wrapper_class' => $sHideWindow,
					));
					woocommerce_wp_checkbox(array(
						'id'            => $p . 'show_valid_to',
						'label'         => __('Show Valid to On Product Page', 'tickets-passes-for-woocommerce'),
						/* translators: %s: "ticket" or "pass" */
						'description'   => sprintf(__('Enable this to list the date the %s expires in the details table on the product page.', 'tickets-passes-for-woocommerce'), $sNoun),
						'value'         => $this->meta($iPostID, 'show_valid_to'),
						'wrapper_class' => $sHideWindow,
					));
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Persists everything render_settings_cards() renders.
	 *
	 * Runs on the woocommerce_process_product_meta_{type} hook, where WooCommerce has already
	 * verified woocommerce_meta_nonce and edit_post. Numbers are stored as whole numbers or
	 * dropped; the two start-date toggles are mutually exclusive, with the customer's date
	 * winning so a stale form cannot store both; disabled windows clear their dates so a later
	 * re-enable cannot silently reuse them.
	 *
	 * @param int $post_id Product id being saved.
	 * @return void
	 */
	protected function save_settings_cards($post_id)
	{
		$p = $this->sMetaPrefix;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
		// Not absint(): it would turn "-3" into 3 and let it past the check. An array becomes ''.
		// Issuance needs both, so blank or 0 is refused rather than deleting the meta; the caps are the field's max and the INT column.
		$aRequired = array(
			'valid_duration' => array(2147483647, __('Enter a positive validity duration.', 'tickets-passes-for-woocommerce')),
			'max_uses'       => array(9999, __('Enter a whole number of max uses from 1 to 9999.', 'tickets-passes-for-woocommerce')),
		);
		foreach($aRequired as $sKey => list($iMax, $sError))
		{
			$sValue = sanitize_text_field(wp_unslash($_POST[$p . $sKey] ?? ''));
			if(!preg_match('/^[1-9][0-9]{0,9}$/', $sValue) || (int)$sValue > $iMax)
			{
				WC_Admin_Meta_Boxes::add_error($sError);
				return;
			}
		}

		// Every check that refuses the save runs here, before anything is written: a refusal
		// further down used to return with the fields above it saved and the rest not.
		$bUserStartDate  = sanitize_text_field(wp_unslash($_POST[$p . 'user_start_date_enable'] ?? '')) == 'yes';
		$bPredefined     = sanitize_text_field(wp_unslash($_POST[$p . 'predefined_start_date_enable'] ?? '')) == 'yes' && !$bUserStartDate;
		$sPredefinedDate = sanitize_text_field(wp_unslash($_POST[$p . 'predefined_start_date'] ?? ''));
		if($bPredefined && !$this->oFunctions->is_valid_ymd($sPredefinedDate))
		{
			WC_Admin_Meta_Boxes::add_error(__('Choose a valid predefined start date.', 'tickets-passes-for-woocommerce'));
			return;
		}
		$sSalesStart = sanitize_text_field(wp_unslash($_POST[$p . 'sales_timespan_start'] ?? ''));
		$sSalesEnd   = sanitize_text_field(wp_unslash($_POST[$p . 'sales_timespan_end'] ?? ''));
		if(sanitize_text_field(wp_unslash($_POST[$p . 'sales_timespan_enable'] ?? '')) === 'yes'
			&& (!$this->oFunctions->is_valid_ymd($sSalesStart) || !$this->oFunctions->is_valid_ymd($sSalesEnd) || $sSalesEnd < $sSalesStart))
		{
			WC_Admin_Meta_Boxes::add_error(__('Choose a valid sales window in ascending order.', 'tickets-passes-for-woocommerce'));
			return;
		}
		// Validates before it writes the pair, so a refusal leaves the product untouched.
		if(!$this->oFunctions->save_customer_date_range($post_id, $bUserStartDate, $p . 'user_start_date_min', $p . 'user_start_date_max')) return;

		$sNote = mb_substr(sanitize_textarea_field(wp_unslash($_POST[$p . 'note'] ?? '')), 0, 350);
		if($sNote !== '')
		{
			if(!$this->oFunctions->save_admin_meta($post_id, $p . 'note', $sNote))
			{
				WC_Admin_Meta_Boxes::add_error(__('Product note could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
				return;
			}
		}
		else               delete_post_meta($post_id, $p . 'note');

		foreach(array('max_uses', 'valid_duration', 'cooldown_sec') as $sKey)
		{
			$iValue = absint($_POST[$p . $sKey] ?? 0);
			if($iValue > 0)
			{
				if(!$this->oFunctions->save_admin_meta($post_id, $p . $sKey, $iValue))
				{
					WC_Admin_Meta_Boxes::add_error(__('Product setting could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
					return;
				}
			}
			else            delete_post_meta($post_id, $p . $sKey);
		}

		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_max_uses');

		$this->oFunctions->save_checkbox_meta($post_id, $p . 'user_start_date_enable');

		// Nothing to publish up front when the date is the customer's to pick, and a predefined
		// date publishes itself through its own row rather than as a window.
		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_valid_from', !$bUserStartDate && !$bPredefined);
		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_valid_to', !$bUserStartDate && !$bPredefined);
		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_predefined_date', $bPredefined);

		if($bPredefined)
		{
			if(!$this->oFunctions->save_admin_meta($post_id, $p . 'predefined_start_date', $sPredefinedDate)
				|| !$this->oFunctions->save_admin_meta($post_id, $p . 'predefined_start_date_enable', 'yes'))
				WC_Admin_Meta_Boxes::add_error(__('Predefined start date could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
		}
		else
		{
			delete_post_meta($post_id, $p . 'predefined_start_date');
			delete_post_meta($post_id, $p . 'predefined_start_date_enable');
		}

		$bSales = $this->oFunctions->save_sales_timespan($post_id, $p);
		// Without a sales window there are no dates to publish.
		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_sales_window', $bSales);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * woocommerce_checkout_create_order_line_item: records the type a line was sold as. An undated
	 * ticket carries nothing else that would tell it from an ordinary line once its product is gone.
	 *
	 * Untrusted: nothing from the request - the value is this class's own type key.
	 *
	 * @param WC_Order_Item_Product $oOrderItem Order line being built; WooCommerce saves it.
	 * @return void
	 */
	public function mark_order_line($oOrderItem)
	{
		if(is_a(wc_get_product($oOrderItem->get_product_id()), $this->sProductClass)) $oOrderItem->update_meta_data('_tpfw_line_type', $this->sType);
	}

	/**
	 * woocommerce_hidden_order_itemmeta: keeps this plugin's internal keys off the order
	 * screen, which prints every other key of a line, underscore or not.
	 *
	 * Untrusted: another plugin's filter value, cast to an array.
	 *
	 * @param string[] $aKeys Hidden meta keys.
	 * @return string[]
	 */
	public function hide_line_marks($aKeys)
	{
		return array_unique(array_merge((array)$aKeys, array(
			'_tpfw_line_type', '_tpfw_unissued_noted', '_tpfw_type_change_noted', '_tpfw_refund_revoked', '_tpfw_gift_email_attempts', '_tpfw_gift_new_account_id', '_tpfw_gift_notification_sent',
			'tpfw_reservation_id', 'tpfw_reservation_required', 'tpfw_reservation_duration', 'tpfw_reservation_time', 'tpfw_reservation_started', 'tpfw_timeslot_id',
		)));
	}

	/**
	 * Issues the type's entries for an order once it is paid, or once it is marked completed.
	 *
	 * Hooked by each subclass on woocommerce_payment_complete (the gateway confirmed payment -
	 * a card order is issued at that moment, without waiting for an admin to mark it completed)
	 * and on woocommerce_order_status_completed (the manual path, and how an unpaid checkout such
	 * as cash on delivery is issued once the shop marks it done). Also called directly by
	 * TPFW_Admin's force-create metabox action.
	 *
	 * The two hooks both fire for a card order, minutes apart, so a line whose nano ids are all
	 * already on it, each a live code of this line, is skipped - no second write, no second
	 * "created" note. A line short of or
	 * over its unrefunded quantity (an edited order, a cancelled-then-reinstated one) still goes
	 * through create_entry(), which reconciles rows against that quantity.
	 *
	 * @param int  $order_id WooCommerce order id supplied by the hook.
	 * @param bool $bForce   True from the admin "Create" button: re-run create_entry() even on
	 *                       lines that look fully issued, so a pressed button always acts.
	 * @return array Failed line IDs and messages; empty means every applicable line was fulfilled.
	 */
	public function order_completed($order_id, $bForce = false)
	{
		$iOrderID     = $order_id;
		$oOrder       = wc_get_order($iOrderID);
		// The empty() guard has to come before get_user_id(): wc_get_order() returns false for
		// an order that no longer exists, and calling a method on that is a fatal.
		if(empty($oOrder))
		{
			return array(array('line_id' => 0, 'message' => __('Order could not be found.', 'tickets-passes-for-woocommerce')));
		}
		// Cancelled from the order screen: only Create, which clears the mark first, issues again.
		// Before the retry marker goes, or a line that was busy during that Cancel stays valid.
		if($this->order_codes_cancelled($oOrder))
		{
			$this->note_codes_cancelled($oOrder);
			return array();
		}
		// A reinstated order must not be cancelled by a retry queued before it.
		delete_transient($this->cancel_retry_key($oOrder));
		// Every caller runs this on a paid, completed or admin-forced order: remember that, for
		// order_paid_for_codes(), on the order itself and so for every type of line on it.
		if($oOrder->get_meta('_tpfw_codes_issued') !== 'yes')
		{
			$oOrder->update_meta_data('_tpfw_codes_issued', 'yes');
			$oOrder->save();
		}
		$iOrderUserID = $oOrder->get_user_id();
		$aFailures = array();

		foreach($oOrder->get_items() as $oOrderItem)
		{
			$oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());
			if(!is_a($oOrderItemProduct, $this->sProductClass))
			{
				$sFailure = $this->note_unissued_line($oOrder, $oOrderItem, $oOrderItemProduct);
				if($sFailure !== '') $aFailures[] = array('line_id' => (int)$oOrderItem->get_id(), 'message' => $sFailure);
			}
			else
			{
				// The whole reconcile is read-then-write: count what the line already carries,
				// insert the shortfall. The two hooks above can land in two requests at once - a
				// gateway callback while an admin marks the order Completed - and both would read
				// the same shortfall and both insert it. Counting and inserting therefore happen
				// under one lock keyed on the order line. Fail closed: a line issued twice hands
				// two people a working code for one purchase, which is worse than a line an admin
				// has to press Create on.
				//
				// The timeslot type takes a second lock (on the seat) inside this one, always in
				// that order. Add-to-cart takes only the seat lock, and the admin slot and series
				// cancels take this one only after releasing the seat lock (the order-line pass in
				// finish_ticket_cancels()), so no path holds the seat lock while waiting for this one
				// and the pair cannot deadlock. On MySQL before 5.7 a session
				// could hold only one named lock, and taking the seat lock would quietly drop this
				// one; that is older than anything WooCommerce supports, and the seat lock - the
				// one guarding the scarce resource - would still be the one held.
				global $wpdb;
				list($bRan, $aResult) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_issue_' . (int)$oOrderItem->get_id(), function() use ($bForce, $oOrder, $oOrderItem, $iOrderID, $iOrderUserID)
				{
					// A Cancel in another request may have landed since the order was loaded.
					$oOrder->read_meta_data(true);
					if($this->order_codes_cancelled($oOrder)) return null;
					$aUnreadable = array('sMessage' => __('Issued rows could not be read for this line; press Create to retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
					$aLive = $this->own_live_ids_on_line($iOrderID, $oOrderItem);
					if($aLive === null) return $aUnreadable;
					// Skip only an exact match against the unrefunded quantity. More codes than that
					// (the quantity was lowered on the order screen) goes through create_entry(),
					// which revokes the surplus; a partly refunded line is not re-issued to its full
					// quantity, because create_entry() targets the same unrefunded count. Codes cancelled
					// from the dashboard, or by a slot/series cancel, are left out of that count the same way, or
					// the line never matched and both hooks re-ran it and noted it as failed twice;
					// they are counted only when the line does not already match. An id on the line that
					// is not live (the order was trashed, a revoke was half done) never matches either.
					$iIssued = count($aLive);
					$iTarget = $this->unrefunded_quantity($iOrderID, $oOrderItem);
					// A pass line issues one pass whatever its quantity, so a quantity above 1 still matches.
					if($this->sType === 'pass') $iTarget = min(1, $iTarget);
					if(!$bForce && $iIssued === count($this->issued_nano_ids_on_line($oOrderItem))
						&& ($iIssued === $iTarget || $iIssued === max(0, $iTarget - $this->manually_cancelled_on_line($iOrderID, $oOrderItem))))
					{
						return null;
					}
					$iOtherType = $this->live_rows_of_other_types($iOrderID, $oOrderItem);
					if($iOtherType === null) return $aUnreadable;
					if($iOtherType > 0) return $this->refuse_changed_type($oOrderItem);
					return $this->create_entry($iOrderID, $iOrderUserID, $oOrderItem);
				}, true);

				if(!$bRan)
				{
					/* translators: %d: order line id. */
					$sFailure = sprintf(__('Nothing was issued for line #%d - it is being issued in another request. Press Create to retry.', 'tickets-passes-for-woocommerce'), (int)$oOrderItem->get_id());
					$oOrder->add_order_note($sFailure);
					$aFailures[] = array('line_id' => (int)$oOrderItem->get_id(), 'message' => $sFailure);
					$oOrder->save();
					continue;
				}

				// Null means the line was already fully issued, or the codes were cancelled meanwhile.
				if($aResult === null)
				{
					if($this->order_codes_cancelled($oOrder)) $this->note_codes_cancelled($oOrder);
					continue;
				}

				if(empty($aResult['bNoted'])) $oOrder->add_order_note($aResult['sMessage']);
				$oOrder->save();
				if(empty($aResult['bStatus']))
				{
					$aFailures[] = array('line_id' => (int)$oOrderItem->get_id(), 'message' => $aResult['sMessage']);
				}
			}
		}
		return $aFailures;
	}

	/**
	 * Tells staff, once, that nothing was issued because the order's codes are cancelled. Every
	 * product type runs order_completed() on the same order, and two requests can do so at once, so
	 * the note is written under an order-wide lock and marked on the order. Create clears the mark
	 * together with the cancel mark (TPFW_Admin). It holds the order's own id, so a copy of the order
	 * that took the mark along still gets its note.
	 *
	 * Untrusted: nothing from the request - the order's own meta, compared strictly after a fresh
	 * read under the lock; the lock name carries the order id cast to int.
	 *
	 * @param WC_Order $oOrder Order whose codes were cancelled on the order screen.
	 * @return void
	 */
	private function note_codes_cancelled($oOrder)
	{
		$sOrderID = (string)(int)$oOrder->get_id();
		if((string)$oOrder->get_meta('_tpfw_cancel_noted') === $sOrderID) return;
		$bAdmission = false;
		foreach($oOrder->get_items() as $oOrderItem)
		{
			if($this->is_admission_product(wc_get_product($oOrderItem->get_product_id())) || (string)$oOrderItem->get_meta('_tpfw_line_type') !== '')
			{
				$bAdmission = true;
				break;
			}
		}
		if(!$bAdmission) return;

		global $wpdb;
		// Held elsewhere means that request is writing this very note.
		$this->oFunctions->with_named_lock($wpdb, 'tpfw_cancel_note_' . $sOrderID, function() use ($oOrder, $sOrderID)
		{
			$oOrder->read_meta_data(true);
			if(!$this->order_codes_cancelled($oOrder) || (string)$oOrder->get_meta('_tpfw_cancel_noted') === $sOrderID) return;
			$oOrder->update_meta_data('_tpfw_cancel_noted', $sOrderID);
			$oOrder->save();
			$oOrder->add_order_note(__('No tickets or passes were issued: the codes on this order are cancelled. Press Create under TPFW Product Actions to issue them.', 'tickets-passes-for-woocommerce'));
		}, false);
	}

	/**
	 * Whether a product is one of the three admission types.
	 *
	 * Untrusted: nothing - only the object's class is tested.
	 *
	 * @param WC_Product|false $oProduct Product, or false when it was deleted.
	 * @return bool
	 */
	private function is_admission_product($oProduct)
	{
		return is_a($oProduct, 'TPFW_Product_Ticket') || is_a($oProduct, 'TPFW_Product_Pass') || is_a($oProduct, 'TPFW_Product_Timeslot_Ticket');
	}

	/**
	 * The codes named on a line that are live codes of this order and line. Ids without any row here
	 * came along when the line was copied from another order: they are taken off this line, and the
	 * rows of the order they belong to are not touched. Guest passes are never named on a line.
	 *
	 * Runs under the line's issue lock.
	 *
	 * Untrusted: the ids in the line meta, which a copied order carries over. They are only compared
	 * with the rows of this order and line, never used in SQL; order and line id are bound as %d.
	 *
	 * @param int           $iOrderID   Order id.
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return string[]|null Null when the rows could not be read or the line could not be saved.
	 */
	private function own_live_ids_on_line($iOrderID, $oOrderItem)
	{
		$aOnLine = array_map('strval', $this->issued_nano_ids_on_line($oOrderItem));
		if(!$aOnLine) return array();

		global $wpdb;
		$aRows = $wpdb->get_results($wpdb->prepare(
			'SELECT nano_id, deleted FROM %i WHERE order_id = %d AND order_line_id = %d;',
			$wpdb->prefix . $this->sTable, (int)$iOrderID, (int)$oOrderItem->get_id()
		));
		if(!is_array($aRows) || !empty($wpdb->last_error)) return null;

		$aOwn = $aLive = array();
		foreach($aRows as $oRow)
		{
			$aOwn[] = (string)$oRow->nano_id;
			if(empty($oRow->deleted)) $aLive[] = (string)$oRow->nano_id;
		}
		$aKept = array_values(array_intersect($aOnLine, $aOwn));
		if($aKept !== $aOnLine)
		{
			$this->clear_line_ids($oOrderItem);
			foreach($aKept as $iKey => $sNanoID) $oOrderItem->add_meta_data($this->sLineIDMetaPrefix . ($iKey + 1), $sNanoID);
			if($oOrderItem->save() === false) return null;
		}
		return array_values(array_intersect(array_unique($aKept), $aLive));
	}

	/**
	 * How many live codes of the other two types a line has: its product was changed to this type
	 * after they were issued.
	 *
	 * Untrusted: nothing from the request - the ids come from the order and are bound as %d; the
	 * table names are fixed.
	 *
	 * @param int           $iOrderID   Order id.
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return int|null Null when the read failed.
	 */
	private function live_rows_of_other_types($iOrderID, $oOrderItem)
	{
		global $wpdb;
		list($sFirst, $sSecond) = array_values(array_diff(array('tpfw_pass', 'tpfw_tickets', 'tpfw_timeslot_tickets'), array($this->sTable)));
		$iLineID = (int)$oOrderItem->get_id();
		$mLive = $wpdb->get_var($wpdb->prepare(
			'SELECT (SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND deleted IS NULL) + (SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND deleted IS NULL);',
			$wpdb->prefix . $sFirst, (int)$iOrderID, $iLineID, $wpdb->prefix . $sSecond, (int)$iOrderID, $iLineID
		));
		return $mLive === null || !empty($wpdb->last_error) ? null : (int)$mLive;
	}

	/**
	 * The result for a line that keeps its codes from before its product became this type. Marked on
	 * the line, so the order gets the note once while Create keeps saying why. Runs under the line's
	 * issue lock; the mark is read fresh, past what this request loaded before it waited.
	 *
	 * Untrusted: nothing from the request - the line's own meta, compared strictly. The line name in
	 * the note is escaped by WooCommerce where it prints order notes.
	 *
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return array{sMessage:string,bStatus:bool,bNoted:bool} bNoted: the order already has the note.
	 */
	private function refuse_changed_type($oOrderItem)
	{
		$oOrderItem->read_meta_data(true);
		$bNoted = $oOrderItem->get_meta('_tpfw_type_change_noted') === $this->sType;
		if(!$bNoted)
		{
			$oOrderItem->update_meta_data('_tpfw_type_change_noted', $this->sType);
			$oOrderItem->save();
		}
		return array(
			/* translators: %s: name of the order line. */
			'sMessage' => sprintf(__('Nothing was issued for %s: its product was changed to another ticket or pass type after its codes were issued. The old codes stay valid. To issue the new type instead, press Cancel and then Create under TPFW Product Actions.', 'tickets-passes-for-woocommerce'), $oOrderItem->get_name()),
			'bStatus'  => false,
			'bNoted'   => $bNoted,
		);
	}

	/**
	 * Reports a paid line that was sold as this type but cannot be issued, because its product has
	 * been deleted or is an ordinary product now. The order gets one note per line; the caller gets
	 * the message every time, so Create keeps saying so.
	 *
	 * Nothing to report: a line of another type, one whose product is another admission type now
	 * (that type issues it and notes the result), a free line, a line refunded in full, and a line
	 * that has its codes or had them cancelled by staff.
	 *
	 * Untrusted: nothing from the request - ids come from the order, are cast to int and reach SQL
	 * only through prepare(); the table name is a class property. The line name in the note is
	 * escaped by WooCommerce where it prints order notes.
	 *
	 * @param WC_Order         $oOrder     Order being issued.
	 * @param WC_Order_Item    $oOrderItem Line whose product is not this type's.
	 * @param WC_Product|false $oProduct   The line's product as it is now; false when deleted.
	 * @return string The message, or '' when there is nothing to report.
	 */
	private function note_unissued_line($oOrder, $oOrderItem, $oProduct)
	{
		if($this->is_admission_product($oProduct)) return '';
		$iOrderID = (int)$oOrder->get_id();
		if($oOrderItem->get_meta('_tpfw_line_type') !== $this->sType && !$this->is_own_line($iOrderID, $oOrderItem)) return '';
		$iTarget = $this->unrefunded_quantity($iOrderID, $oOrderItem);
		if($this->sType === 'pass') $iTarget = min(1, $iTarget);
		if($iTarget <= 0 || (float)$oOrderItem->get_total() <= 0) return '';

		global $wpdb;
		$iHandled = (int)$wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND (deleted IS NULL OR manual_cancelled_at IS NOT NULL);',
			$wpdb->prefix . $this->sTable, $iOrderID, (int)$oOrderItem->get_id()
		));
		if($iHandled >= $iTarget) return '';

		/* translators: %s: name of the order line. */
		$sFailure = sprintf(__('Nothing was issued for %s: its product has been deleted or is no longer a ticket or pass. Refund the line, or change the product back and press Create.', 'tickets-passes-for-woocommerce'), $oOrderItem->get_name());
		if($oOrderItem->get_meta('_tpfw_unissued_noted') !== 'yes')
		{
			$oOrderItem->update_meta_data('_tpfw_unissued_noted', 'yes');
			$oOrderItem->save();
			$oOrder->add_order_note($sFailure);
		}
		return $sFailure;
	}

	/**
	 * Restores entries when a refund is deleted from a paid order.
	 *
	 * Deleting a refund makes WooCommerce count its units as unrefunded again, while their rows
	 * stay revoked. order_completed() reconciles each line to the unrefunded quantity under the
	 * issue lock, restoring them. Orders that are not paid are left alone.
	 *
	 * @param int $refund_id Deleted refund's id (unused).
	 * @param int $order_id  Order the refund belonged to.
	 * @return void
	 */
	public function refund_deleted($refund_id, $order_id)
	{
		$oOrder = wc_get_order((int)$order_id);
		if(empty($oOrder) || !$this->order_paid_for_codes($oOrder)) return;
		$this->order_completed((int)$order_id);
	}

	/**
	 * Drops issued entries to match a refund of ITEM quantity.
	 *
	 * Hooked on woocommerce_order_refunded by each subclass. WooCommerce fires it for every
	 * refund, partial or full, and reports the refunded quantity per line as a negative number
	 * (refund 1 -> -1). Only quantity counts: a refund of money alone leaves every code in place.
	 * Refunding the whole line takes the same path as a cancelled order; refunding part of it
	 * revokes that many codes, the last issued first, and renumbers the line's meta.
	 *
	 * A refund that flips the order to the "refunded" status also fires order_cancelled();
	 * cancelling an already-cancelled line is a no-op there, so the two never fight.
	 *
	 * @param int $order_id  WooCommerce order id.
	 * @param int $refund_id The refund order's id (unused - the quantities are read off the order).
	 * @return void
	 */
	public function order_refunded($order_id, $refund_id = 0)
	{
		$iOrderID = $order_id;
		$oOrder   = wc_get_order($iOrderID);
		if(empty($oOrder))
		{
			return;
		}
		$iOrderUserID = $oOrder->get_user_id();

		foreach($oOrder->get_items() as $oOrderItem)
		{
			if(!$this->is_own_line($iOrderID, $oOrderItem)) continue;

			$iRefunded = abs((int)$oOrder->get_qty_refunded_for_item($oOrderItem->get_id()));
			if($iRefunded <= 0) continue;

			$iTarget = (int)$oOrderItem->get_quantity() - $iRefunded;
			$aResult = $this->with_line_lock($oOrder, $oOrderItem, function() use ($iTarget, $iOrderID, $iOrderUserID, $oOrderItem)
			{
				return ($iTarget <= 0)
					? $this->cancel_entry($iOrderID, $iOrderUserID, $oOrderItem)
					: $this->shrink_entry($iOrderID, $iOrderUserID, $oOrderItem, $iTarget);
			});
			if($aResult === null) continue;

			$oOrder->add_order_note($aResult['sMessage']);
			$oOrder->save();
		}
	}

	/**
	 * Revokes issued entries on one line until $iTarget remain, newest first.
	 *
	 * Rows are soft-deleted with their check-in stats, the QR file is removed, and the line's
	 * "<prefix>N" meta is rewritten so it lists exactly the survivors, numbered from 1 - cancel_*
	 * walks that numbering, so a gap would leave a stale id behind. Passes override this: they
	 * are sold one per line, so any quantity refund is a full cancel.
	 *
	 * @param int           $iOrderID    Order id.
	 * @param int           $iCustomerID Purchasing customer's user id.
	 * @param WC_Order_Item $oOrderItem  Line item being processed.
	 * @param int           $iTarget     How many entries should remain live.
	 * @return array{sMessage:string,bStatus:bool}
	 */
	protected function shrink_entry($iOrderID, $iCustomerID, $oOrderItem, $iTarget)
	{
		global $wpdb;
		$sNow = current_time('mysql');

		$aLive = $wpdb->get_results($wpdb->prepare(
			'SELECT id, nano_id FROM %i WHERE order_id = %d AND order_line_id = %d AND deleted IS NULL ORDER BY created DESC, id DESC;',
			$wpdb->prefix . $this->sTable, $iOrderID, $oOrderItem->get_id()
		));
		// A failed read is an empty array with last_error set; taken as "nothing live" it
		// reported the refund as already matching and revoked nothing.
		if(!is_array($aLive) || !empty($wpdb->last_error))
		{
			return array('sMessage' => __('Issued codes could not be loaded for this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
		}
		if(!$this->finish_half_revoked($iOrderID, $oOrderItem))
			return array('sMessage' => __('Codes revoked by an earlier attempt on this line could not be finished. Retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
		// Floored at 0: a line already below its target (4 bought, 2 cancelled, 1 refunded) has
		// nothing to revoke, and a negative length made array_slice() revoke all but one paid code.
		$iExcess = max(0, count($aLive) - max(0, (int)$iTarget));

		$aRevoked = array();
		foreach(array_slice($aLive, 0, $iExcess) as $oRow)
		{
			$sFailed = $this->revoke_row($oRow, $sNow);
			if($sFailed === 'stats')
				return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Refund could not update check-ins for code %s; retry this line.', 'tickets-passes-for-woocommerce'), $oRow->nano_id), 'bStatus' => false);
			if($sFailed !== '')
				return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Refund could not revoke code %s; retry this line.', 'tickets-passes-for-woocommerce'), $oRow->nano_id), 'bStatus' => false, 'bRetry' => $sFailed === 'busy');
			$aRevoked[] = $oRow->nano_id;
		}

		// Recorded even when nothing was revoked: the list existing is what tells reissue_target()
		// that this refund landed on an already-cancelled seat.
		$mRefundList = $oOrderItem->get_meta('_tpfw_refund_revoked', true);
		$oOrderItem->update_meta_data('_tpfw_refund_revoked', array_values(array_unique(array_merge(is_array($mRefundList) ? $mRefundList : array(), $aRevoked))));
		if(!$aRevoked && !is_array($mRefundList) && $oOrderItem->save() === false)
			return array('sMessage' => __('Refund changed codes but line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

		// Rewrite the line meta from the survivors, numbered from 1.
		$aLiveRemaining = array_map(function($oRow) { return $oRow->nano_id; }, array_slice($aLive, max(0, $iExcess)));
		$aSurvivors = array_values(array_intersect($this->issued_nano_ids_on_line($oOrderItem), $aLiveRemaining));
		foreach($aLiveRemaining as $sNanoID)
		{
			if(!in_array($sNanoID, $aSurvivors, true)) $aSurvivors[] = $sNanoID;
		}
		if(!$aRevoked && $aSurvivors === $this->issued_nano_ids_on_line($oOrderItem))
			return array('sMessage' => __('Refund noted; issued codes already match the remaining quantity', 'tickets-passes-for-woocommerce'), 'bStatus' => true, 'bNoop' => true);
		$this->clear_line_ids($oOrderItem);
		foreach($aSurvivors as $i => $sNanoID)
		{
			$oOrderItem->add_meta_data($this->sLineIDMetaPrefix . ($i + 1), $sNanoID);
		}
		if($oOrderItem->save() === false)
			return array('sMessage' => __('Refund changed codes but line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

		return array(
			/* translators: 1: number of codes revoked, 2: their ids. */
			'sMessage' => sprintf(__('Refund: %1$d code(s) revoked (%2$s); the rest stay valid', 'tickets-passes-for-woocommerce'), count($aRevoked), implode(', ', $aRevoked)),
			'bStatus'  => true,
		);
	}

	/**
	 * Soft deletes one issued row and its check-ins and removes its QR file.
	 *
	 * Shared by shrink_entry(), revoke_order_rows(), finish_half_revoked() and the ticket and
	 * timeslot cancels. A pass guest row (parent_nano_id_fk set) keeps its QR in the guest
	 * folder, so it is removed from there. A row already soft deleted (deleted set) skips that
	 * step and gets the rest, so finishing a half-done revoke runs the same code as a fresh one;
	 * the check-in UPDATE only touches live check-ins, so a rerun moves no timestamps. The
	 * check-ins get the time stored on the row, also when that is older than $sNow: create_entry()
	 * gives back exactly the check-ins whose `deleted` equals the row's.
	 *
	 * Untrusted: nothing from the request - the row was read from this type's own table; its
	 * nano id reaches SQL only through prepare(), and the table names are class properties.
	 *
	 * @param object $oRow Row with at least nano_id; deleted, when set, is the stored time it was soft deleted.
	 * @param string $sNow Timestamp to stamp deleted/updated with.
	 * @return string '' when revoked, 'row' when the row was not soft deleted, 'busy' when its
	 *                code was mid check-in (nothing changed; with_line_lock() queues a retry),
	 *                'stats' when its check-ins were not soft deleted.
	 */
	protected function revoke_row($oRow, $sNow)
	{
		global $wpdb;
		if(empty($oRow->deleted))
		{
			// Under the code's check-in lock, so a scan in progress either lands first or sees
			// the row gone - see TPFW_Functions::with_checkin_locks().
			list($bRan, $mChanged) = $this->oFunctions->with_checkin_locks($wpdb, array($oRow->nano_id), function() use ($wpdb, $sNow, $oRow)
			{
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- soft delete on the plugin's own table.
				return $wpdb->query($wpdb->prepare('UPDATE %i SET deleted = %s, updated = %s WHERE nano_id = %s AND deleted IS NULL', $wpdb->prefix . $this->sTable, $sNow, $sNow, $oRow->nano_id));
			});
			if(!$bRan) return 'busy';
			if($mChanged !== 1) return 'row';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- soft delete on the plugin's own table.
		if($wpdb->query($wpdb->prepare('UPDATE %i SET deleted = %s, updated = %s WHERE nano_id_fk = %s AND deleted IS NULL', $wpdb->prefix . $this->sStatsTable, empty($oRow->deleted) ? $sNow : $oRow->deleted, $sNow, $oRow->nano_id)) === false)
			return 'stats';
		if(!empty($oRow->parent_nano_id_fk))
			$this->oFunctions->delete_guest_qr_code($oRow->nano_id);
		else
			$this->oFunctions->delete_qr_code($oRow->nano_id);
		return '';
	}

	/**
	 * Finishes revokes an earlier attempt left half done on one line.
	 *
	 * A revoke soft deletes the row first, then its check-ins, then removes the QR file and
	 * rewrites the line meta. When a later step failed, the retry read only live rows, found
	 * none and reported the line already cancelled, so the check-ins stayed live, the QR file
	 * stayed on disk and the id stayed on the line. Such a row is deleted but still named in
	 * the line meta - the meta is rewritten last, and every finished revoke takes the id off -
	 * so exactly those rows get the remaining steps again, through revoke_row().
	 *
	 * Untrusted: nothing from the request - the ids come from the order line and this type's own
	 * rows, are cast to int, and reach SQL only through prepare(); the table name is a class
	 * property.
	 *
	 * @param int           $iOrderID   Order id.
	 * @param WC_Order_Item $oOrderItem Line item being revoked.
	 * @return bool False when a read or a step failed; the caller fails the line so it is retried.
	 */
	protected function finish_half_revoked($iOrderID, $oOrderItem)
	{
		$aOnLine = array_map('strval', $this->issued_nano_ids_on_line($oOrderItem));
		if(!$aOnLine) return true;

		global $wpdb;
		$aRows = $wpdb->get_results($wpdb->prepare(
			'SELECT nano_id, deleted FROM %i WHERE order_id = %d AND order_line_id = %d AND deleted IS NOT NULL;',
			$wpdb->prefix . $this->sTable, (int)$iOrderID, (int)$oOrderItem->get_id()
		));
		if(!is_array($aRows) || !empty($wpdb->last_error)) return false;

		$sNow = current_time('mysql');
		foreach($aRows as $oRow)
		{
			if(!in_array((string)$oRow->nano_id, $aOnLine, true)) continue;
			if($this->revoke_row((object)array('nano_id' => (string)$oRow->nano_id, 'deleted' => (string)$oRow->deleted), $sNow) !== '') return false;
		}
		return true;
	}

	/**
	 * Removes every "<prefix>N" id from a line's meta (in memory; the caller saves).
	 *
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return bool Whether there was anything to remove.
	 */
	protected function clear_line_ids($oOrderItem)
	{
		$bAny = false;
		foreach($oOrderItem->get_meta_data() as $oMeta)
		{
			if(strpos($oMeta->key, $this->sLineIDMetaPrefix) !== 0) continue;
			$oOrderItem->delete_meta_data($oMeta->key);
			$bAny = true;
		}
		return $bAny;
	}

	/**
	 * Revokes every live row of this type on an order, or on one line of it, from the rows alone.
	 *
	 * order_cancelled() and order_refunded() walk the order's items. A line whose item is gone -
	 * removed on the order screen, or the whole order trashed or deleted - has nothing to walk,
	 * and its codes stayed scannable. This reads only the plugin's own rows by order_id (and
	 * order_line_id), so it needs neither the item nor the product. Pass guest rows carry their
	 * parent's order and line, so they go in the same sweep. Hooked directly on
	 * woocommerce_before_trash_order and woocommerce_before_delete_order (first argument only).
	 *
	 * Each line is revoked under its issue lock, the one with_line_lock() takes. A line still
	 * busy after the wait is revoked anyway: the item or order is about to go, and a code left
	 * live is the worse failure. A code mid check-in (revoke_row() says 'busy') is left live
	 * with nothing changed, and these hooks never fire again for it, so the same sweep is queued
	 * once more a minute out on tpfw_retry_revoke_rows_<type>, keyed on its own arguments.
	 * Idempotent: only rows with deleted IS NULL are touched, so a second hook or a retry on the
	 * same order changes nothing already revoked.
	 *
	 * Untrusted: nothing from the request - the ids come from WooCommerce hooks, the plugin's
	 * own rows or the retry event's own arguments, are cast to int, and reach SQL only through
	 * prepare(); the table name is a class property.
	 *
	 * @param int   $order_id     Order id.
	 * @param int   $iLineID      Only this order line; 0 for every line on the order.
	 * @param int[] $aSkipLineIDs Lines to leave alone (order_cancelled() has handled them).
	 * @return bool False when a row could not be revoked; the failure is logged.
	 */
	public function revoke_order_rows($order_id, $iLineID = 0, $aSkipLineIDs = array())
	{
		global $wpdb;
		$iOrderID = (int)$order_id;
		$iLineID  = (int)$iLineID;
		if($iOrderID <= 0) return true;

		$sTable   = $wpdb->prefix . $this->sTable;
		$aLineIDs = ($iLineID > 0)
			? array($iLineID)
			: $wpdb->get_col($wpdb->prepare('SELECT DISTINCT order_line_id FROM %i WHERE order_id = %d AND deleted IS NULL;', $sTable, $iOrderID));
		$bOK = is_array($aLineIDs) && empty($wpdb->last_error);
		$aSkipLineIDs = array_values(array_map('intval', (array)$aSkipLineIDs));
		$aLineIDs = $bOK ? array_diff(array_map('intval', $aLineIDs), $aSkipLineIDs) : array();
		$bBusy    = false;

		foreach($aLineIDs as $iLine)
		{
			$fnRevoke = function() use ($wpdb, $sTable, $iOrderID, $iLine, &$bBusy)
			{
				$aRows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE order_id = %d AND order_line_id = %d AND deleted IS NULL;', $sTable, $iOrderID, $iLine));
				if(!is_array($aRows) || !empty($wpdb->last_error)) return false;
				$sNow = current_time('mysql');
				$bAll = true;
				foreach($aRows as $oRow)
				{
					$sFailed = $this->revoke_row($oRow, $sNow);
					if($sFailed === 'busy') $bBusy = true;
					if($sFailed !== '') $bAll = false;
				}
				return $bAll;
			};
			list($bRan, $bLineOK) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_issue_' . $iLine, $fnRevoke, false);
			if(!$bRan)
			{
				// Lock held elsewhere, probably an issue in flight: revoke what exists now, and
				// come back for a row that lands after this read.
				$bLineOK = $fnRevoke();
				$bBusy   = true;
			}
			if(!$bLineOK) $bOK = false;
		}

		$aRetryArgs = array($iOrderID, $iLineID, $aSkipLineIDs);
		if(($bBusy || !$bOK) && !wp_next_scheduled('tpfw_retry_revoke_rows_' . $this->sType, $aRetryArgs))
		{
			wp_schedule_single_event(time() + 60, 'tpfw_retry_revoke_rows_' . $this->sType, $aRetryArgs);
		}

		if(!$bOK && function_exists('wc_get_logger')) wc_get_logger()->error(
			wp_json_encode(array('event' => 'order_rows_revoke_failed', 'order_id' => $iOrderID, 'line_id' => $iLineID, 'product_type' => $this->sType)),
			array('source' => 'tickets-passes-for-woocommerce')
		);
		return $bOK;
	}

	/**
	 * woocommerce_before_delete_order_item: revokes the line's rows before the line is deleted.
	 *
	 * Untrusted: nothing from the request - the item id comes from WooCommerce and is cast to int.
	 *
	 * @param int $item_id Order item id about to be deleted.
	 * @return void
	 */
	public function order_item_removed($item_id)
	{
		$iLineID = (int)$item_id;
		if($iLineID <= 0 || !function_exists('wc_get_order_id_by_order_item_id')) return;
		$this->revoke_order_rows((int)wc_get_order_id_by_order_item_id($iLineID), $iLineID);
	}

	/**
	 * wp_trash_post / before_delete_post: revokes an order's rows when the posts-table order list
	 * trashes or deletes it, which calls the core functions and never WC_Order::delete().
	 *
	 * Untrusted: nothing from the request - the post id comes from core, is cast to int, and only
	 * a shop_order post goes on; anything else (products, pages) is ignored.
	 *
	 * @param int $post_id Post about to be trashed or deleted.
	 * @return void
	 */
	public function order_post_removed($post_id)
	{
		$iPostID = (int)$post_id;
		if($iPostID <= 0 || get_post_type($iPostID) !== 'shop_order') return;
		$this->revoke_order_rows($iPostID);
	}

	/**
	 * woocommerce_untrash_order: re-issues the codes trashing revoked, when the restored order is paid.
	 *
	 * The lines still list their old nano ids, so order_completed() would read them as issued and
	 * skip; it is forced, and create_entry() revives the line's own rows. A revoke sweep still queued
	 * from the trash would undo that a minute later, so it is unscheduled first - unless the codes
	 * were cancelled from the order screen, when nothing is restored and that sweep still has to run.
	 *
	 * Untrusted: nothing from the request - the id comes from WooCommerce and is cast to int; the
	 * previous status is only compared, in order_paid_for_codes().
	 *
	 * @param int    $order_id        Order id that is being restored.
	 * @param string $sPreviousStatus Status before the trash, as stored ('wc-completed'); '' when not given.
	 * @return void
	 */
	public function order_restored($order_id, $sPreviousStatus = '')
	{
		$iOrderID = (int)$order_id;
		if($iOrderID <= 0) return;
		$oOrder = wc_get_order($iOrderID);
		if(!empty($oOrder) && $this->order_codes_cancelled($oOrder)) return;
		wp_clear_scheduled_hook('tpfw_retry_revoke_rows_' . $this->sType, array($iOrderID, 0, array()));
		if(empty($oOrder) || !$this->order_paid_for_codes($oOrder, $sPreviousStatus)) return;
		$this->order_completed($iOrderID, true);
	}

	/**
	 * woocommerce_saved_order_items: after an admin edits a paid order's items, order_completed()
	 * brings each line's codes to its new quantity - it issues the shortfall, and create_entry()
	 * revokes a surplus. Lines that already match are skipped there.
	 *
	 * @param int $order_id Order id whose items were saved.
	 * @return void
	 */
	public function order_items_saved($order_id)
	{
		$oOrder = wc_get_order((int)$order_id);
		if(empty($oOrder) || !$this->order_paid_for_codes($oOrder)) return;
		$this->order_completed((int)$order_id);
	}

	/**
	 * untrashed_post: order_restored() for the posts-table order list, which untrashes through core.
	 *
	 * @param int $post_id Post that was just restored.
	 * @return void
	 */
	public function order_post_restored($post_id)
	{
		$iPostID = (int)$post_id;
		if($iPostID <= 0 || get_post_type($iPostID) !== 'shop_order') return;
		$this->order_restored($iPostID);
	}

	/**
	 * Whether an order line belongs to this type.
	 *
	 * Normally the product says so. A deleted product returns nothing, and one changed to another
	 * type is no longer this class; the refund and cancel paths used to skip such a line, so its
	 * codes stayed live. Then this type's own rows decide.
	 *
	 * Untrusted: nothing from the request - ids come from the order and reach SQL only through
	 * prepare().
	 *
	 * @param int           $iOrderID   Order id.
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return bool
	 */
	protected function is_own_line($iOrderID, $oOrderItem)
	{
		$oProduct = wc_get_product($oOrderItem->get_product_id());
		if(!empty($oProduct) && is_a($oProduct, $this->sProductClass)) return true;
		global $wpdb;
		return (bool)$wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE order_id = %d AND order_line_id = %d LIMIT 1;', $wpdb->prefix . $this->sTable, (int)$iOrderID, (int)$oOrderItem->get_id()));
	}

	/**
	 * Runs a revoke of one order line under that line's issue lock.
	 *
	 * Cancel, full refund and partial refund all rewrite the rows order_completed() writes, so
	 * they take the same lock it takes - tpfw_issue_<line id> - and for the same reason: each
	 * one decides what to do from a read, and an interleaved write makes that decision stale.
	 *
	 * The fail-safe direction is the OPPOSITE of the issue path's, which is the whole reason
	 * this is a separate helper rather than a shared one. with_named_lock()'s last argument
	 * only governs a database with no GET_LOCK at all:
	 *
	 *   issuing  fails closed - a line issued twice hands two people one purchase, and an
	 *                           admin can always press Create afterwards.
	 *   revoking fails open   - a refund that silently never revokes leaves a working code in
	 *                           a refunded customer's hands, and nothing later notices. A race
	 *                           is the lesser risk, so the revoke runs unserialised instead.
	 *
	 * A lock held by another request ('0') never runs the body either way; that case returns
	 * null so the caller can note it on the order rather than report a cancel that did nothing.
	 * Nothing else would ever come back for it - the refund or status change has already fired
	 * its hook - so a retry is queued too, as it is when the body reports a code busy at a door
	 * (bRetry). See retry_revoke().
	 *
	 * @param WC_Order      $oOrder     Order being changed, for the "try again" note.
	 * @param WC_Order_Item $oOrderItem Line whose rows are about to be revoked.
	 * @param callable      $fnBody     Revoke to run while the line lock is held.
	 * @return array|null The body's result, or null when another request holds the line.
	 */
	protected function with_line_lock($oOrder, $oOrderItem, $fnBody, $bCancel = false)
	{
		global $wpdb;
		list($bRan, $aResult) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_issue_' . (int)$oOrderItem->get_id(), $fnBody, false);
		if($bRan)
		{
			// Any failed result, not only a busy code: a read or write that failed once may not fail again, and the refund hook will not fire twice.
			if(!empty($aResult['bRetry']) || (is_array($aResult) && array_key_exists('bStatus', $aResult) && empty($aResult['bStatus']))) $this->queue_revoke_retry($oOrder, $bCancel);
			return $aResult;
		}

		$this->queue_revoke_retry($oOrder, $bCancel);
		/* translators: %d: order line id. */
		$oOrder->add_order_note(sprintf(__('Nothing was changed on line #%d - it is being issued or cancelled in another request. It will be retried automatically in a minute.', 'tickets-passes-for-woocommerce'), (int)$oOrderItem->get_id()));
		$oOrder->save();
		return null;
	}

	/**
	 * Queues one retry_revoke() for an order, a minute out, unless one is already queued.
	 *
	 * The same single-event cron the gift-pass mail retry uses. Keyed on the order alone, so any
	 * number of busy lines or repeated failures on one order queue a single event.
	 *
	 * Untrusted: nothing from the request - the order id comes from the order object and is cast
	 * to int.
	 *
	 * @param WC_Order $oOrder Order with a line left unrevoked.
	 * @return void
	 */
	protected function queue_revoke_retry($oOrder, $bCancel = false)
	{
		// An order-screen Cancel leaves the order status unchanged, so the retry cannot tell it from a refund; remember it.
		if($bCancel) set_transient($this->cancel_retry_key($oOrder), 1, DAY_IN_SECONDS);
		$sHook = 'tpfw_retry_revoke_' . $this->sType;
		$aArgs = array((int)$oOrder->get_id());
		if($aArgs[0] > 0 && !wp_next_scheduled($sHook, $aArgs))
		{
			wp_schedule_single_event(time() + 60, $sHook, $aArgs);
		}
	}

	/**
	 * Transient key marking an order whose order-screen Cancel left a line unrevoked.
	 *
	 * @param WC_Order $oOrder Order.
	 * @return string
	 */
	protected function cancel_retry_key($oOrder)
	{
		return 'tpfw_cancel_retry_' . $this->sType . '_' . (int)$oOrder->get_id();
	}

	/**
	 * Cron: re-runs the revoke for an order whose line was locked when its refund or cancel came.
	 *
	 * Decides afresh from the order as it is now, under the same locks: a cancelled, refunded or
	 * failed order is cancelled again, anything else is reconciled against its refunded
	 * quantities. Both are idempotent - a line already revoked, or already at its unrefunded
	 * quantity, changes nothing - so a retry that arrives after an admin pressed Cancel, or after
	 * the order was reinstated and completed, does no harm. A line still locked queues the next
	 * retry through with_line_lock().
	 *
	 * Untrusted: the order id is the event's own argument; it is cast to int and only names an
	 * order through wc_get_order(). A missing order returns; the trash/delete hooks revoke those.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function retry_revoke($order_id)
	{
		$iOrderID = (int)$order_id;
		$oOrder   = $iOrderID > 0 ? wc_get_order($iOrderID) : false;
		if(empty($oOrder)) return;
		$sKey = $this->cancel_retry_key($oOrder);
		$bAsked = (bool)get_transient($sKey);
		delete_transient($sKey);
		if($bAsked || $this->order_codes_cancelled($oOrder) || $oOrder->has_status(array('cancelled', 'refunded', 'failed')))
			$this->order_cancelled($iOrderID);
		else
			$this->order_refunded($iOrderID);
	}

	/**
	 * Whether a paid-looking order may get codes outside the payment hooks. Completed always may.
	 * Processing is also an unpaid cash-on-delivery order, so it may only once issuance has run:
	 * order_completed() flagged the order, or - an order issued before that flag existed - some
	 * line of this type already carries codes.
	 *
	 * Order tables (HPOS) announce a restore while the order still has status trash, so then the
	 * status it returns to decides.
	 *
	 * Untrusted: the previous status comes from WooCommerce's stored order meta. It is only compared
	 * against two literals, and only while the order really is in the trash; anything else is unpaid.
	 *
	 * @param WC_Order $oOrder          Order to check.
	 * @param string   $sPreviousStatus Status before the trash, with or without WooCommerce's wc- prefix.
	 * @return bool
	 */
	protected function order_paid_for_codes($oOrder, $sPreviousStatus = '')
	{
		$sRestoredTo = $oOrder->has_status('trash') ? preg_replace('/^wc-/', '', (string)$sPreviousStatus) : '';
		if($sRestoredTo === 'completed' || $oOrder->has_status('completed')) return true;
		if($sRestoredTo !== 'processing' && !$oOrder->has_status('processing')) return false;
		return $this->order_has_codes($oOrder);
	}

	/**
	 * Whether codes were ever issued for an order: the flag order_completed() leaves, or, on an
	 * order issued before that flag existed, a line that carries this type's codes, revoked ones
	 * included: a restored order's codes are all revoked at that moment.
	 *
	 * Untrusted: the ids in the line meta, which a copied order carries over from the original. They
	 * count only when this order has codes of its own; the order id is bound as %d. A failed read
	 * counts as never issued.
	 *
	 * @param WC_Order $oOrder Order to check.
	 * @return bool
	 */
	public function order_has_codes($oOrder)
	{
		if($oOrder->get_meta('_tpfw_codes_issued') === 'yes') return true;
		foreach($oOrder->get_items() as $oOrderItem)
		{
			if(empty($this->issued_nano_ids_on_line($oOrderItem))) continue;
			global $wpdb;
			return (bool)$wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE order_id = %d LIMIT 1;', $wpdb->prefix . $this->sTable, (int)$oOrder->get_id()));
		}
		return false;
	}

	/**
	 * Whether staff cancelled the order's codes with Cancel on the order screen, which leaves the
	 * order's status alone. Set and cleared by TPFW_Admin's two buttons.
	 *
	 * Untrusted: nothing from the request - one of the order's own meta values, compared strictly.
	 *
	 * @param WC_Order $oOrder Order to check.
	 * @return bool
	 */
	protected function order_codes_cancelled($oOrder)
	{
		return $oOrder->get_meta('_tpfw_codes_cancelled') === 'yes';
	}

	/**
	 * Nano ids recorded on an order line by create_entry(), in meta order.
	 *
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return string[]
	 */
	protected function issued_nano_ids_on_line($oOrderItem)
	{
		$aIDs = array();
		foreach($oOrderItem->get_meta_data() as $oMeta)
		{
			if(strpos($oMeta->key, $this->sLineIDMetaPrefix) === 0 && !empty($oMeta->value)) $aIDs[] = $oMeta->value;
		}
		return $aIDs;
	}

	/**
	 * How many entries a line should carry: its quantity less what WooCommerce has refunded.
	 *
	 * Untrusted: the quantity is admin-editable on the order screen and the refunded count comes
	 * off refund records. Both are cast to int, the refund (reported negative) is taken as abs(),
	 * and the result is floored at 0, so no input yields a negative target. A missing order
	 * leaves the quantity as is - nothing is issued for it anyway.
	 *
	 * @param int           $iOrderID   Order id.
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return int
	 */
	protected function unrefunded_quantity($iOrderID, $oOrderItem)
	{
		$oOrder    = wc_get_order($iOrderID);
		$iRefunded = empty($oOrder) ? 0 : abs((int)$oOrder->get_qty_refunded_for_item($oOrderItem->get_id()));
		return max(0, (int)$oOrderItem->get_quantity() - $iRefunded);
	}

	/**
	 * Target for create_entry(): the unrefunded quantity less the dashboard cancellations that are
	 * not themselves refunded units.
	 *
	 * A refund revokes live rows; when too few were live (a seat already cancelled) it lands on the
	 * cancelled seat instead. shrink_entry() lists the rows a refund revoked in _tpfw_refund_revoked,
	 * so rows an order cancel revoked are not taken for refunded units. A line refunded before that
	 * list existed counts every revoked row, as before.
	 *
	 * @param WC_Order_Item $oOrderItem  Line item.
	 * @param array         $aRows       Every row of the line, deleted ones included.
	 * @param int           $iUnrefunded unrefunded_quantity() for the line.
	 * @return int
	 */
	protected function reissue_target($oOrderItem, $aRows, $iUnrefunded)
	{
		$mList = $oOrderItem->get_meta('_tpfw_refund_revoked', true);
		$iManualCancelled = 0;
		$iRefundRevoked   = 0;
		foreach((array)$aRows as $oRow)
		{
			if(!empty($oRow->manual_cancelled_at)) $iManualCancelled++;
			elseif(!empty($oRow->deleted) && (!is_array($mList) || in_array($oRow->nano_id, $mList, true))) $iRefundRevoked++;
		}
		$iOverlap = max(0, min($iManualCancelled, ((int)$oOrderItem->get_quantity() - $iUnrefunded) - $iRefundRevoked));
		return max(0, $iUnrefunded - ($iManualCancelled - $iOverlap));
	}

	/**
	 * Drops ids that are live again from the line's refund-revoked list (see reissue_target()), so
	 * an order cancel that later revokes them is not counted as a refund. Saved with the line.
	 *
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @param string[]      $aLiveIDs   Ids the line now lists.
	 * @return void
	 */
	protected function forget_refund_revoked($oOrderItem, $aLiveIDs)
	{
		$mList = $oOrderItem->get_meta('_tpfw_refund_revoked', true);
		if(is_array($mList)) $oOrderItem->update_meta_data('_tpfw_refund_revoked', array_values(array_diff($mList, (array)$aLiveIDs)));
	}

	/**
	 * How many of a line's codes were cancelled from the dashboard, or by a slot/series cancel
	 * (manual_cancelled_at set).
	 *
	 * create_entry() keeps those seats taken and never issues them again, so a fully issued line
	 * carries that many fewer codes than its unrefunded quantity. Passes count 0: create_pass()
	 * handles a cancelled pass on its own, and guest rows share the parent's order line.
	 *
	 * Untrusted: nothing from the request - the ids come from the order, are cast to int and reach
	 * SQL only through prepare(); the table name is a class property. A failed read counts 0, so
	 * the line goes through create_entry() again, as it did before this count existed.
	 *
	 * @param int           $iOrderID   Order id.
	 * @param WC_Order_Item $oOrderItem Line item.
	 * @return int
	 */
	protected function manually_cancelled_on_line($iOrderID, $oOrderItem)
	{
		if($this->sTable === 'tpfw_pass') return 0;
		global $wpdb;
		return (int)$wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND manual_cancelled_at IS NOT NULL;',
			$wpdb->prefix . $this->sTable, (int)$iOrderID, (int)$oOrderItem->get_id()
		));
	}

	/**
	 * Revokes the type's entries on an order that has just been cancelled, refunded or failed.
	 *
	 * Hooked on all three statuses by each subclass - see its load_settings_dependencies().
	 * Also called directly by TPFW_Admin's cancel metabox action.
	 *
	 * @param int $order_id WooCommerce order id supplied by the status hook.
	 * @return array Failed line IDs and messages; empty means all applicable lines were handled.
	 */
	public function order_cancelled($order_id)
	{
		$iOrderID     = $order_id;
		$oOrder       = wc_get_order($iOrderID);
		// Same as order_completed(): guard before dereferencing, wc_get_order() can return false.
		if(empty($oOrder))
		{
			return array(array('line_id' => 0, 'message' => __('Order could not be found.', 'tickets-passes-for-woocommerce')));
		}
		$iOrderUserID = $oOrder->get_user_id();
		$aFailures = array();
		$aHandledLineIDs = array();

		foreach($oOrder->get_items() as $oOrderItem)
		{
			if($this->is_own_line($iOrderID, $oOrderItem))
			{
				$aHandledLineIDs[] = (int)$oOrderItem->get_id();
				$aResult = $this->with_line_lock($oOrder, $oOrderItem, function() use ($iOrderID, $iOrderUserID, $oOrderItem)
				{
					return $this->cancel_entry($iOrderID, $iOrderUserID, $oOrderItem);
				}, true);
				if($aResult === null)
				{
					$aFailures[] = array('line_id' => (int)$oOrderItem->get_id(), 'message' => __('This line is busy; retry cancellation.', 'tickets-passes-for-woocommerce'));
					continue;
				}

				$oOrder->add_order_note($aResult['sMessage']);
				$oOrder->save();
				if(empty($aResult['bStatus']))
				{
					$aFailures[] = array('line_id' => (int)$oOrderItem->get_id(), 'message' => $aResult['sMessage']);
					if(function_exists('wc_get_logger')) wc_get_logger()->error(
						wp_json_encode(array('event' => 'order_line_cancel_failed', 'order_id' => (int)$iOrderID, 'line_id' => (int)$oOrderItem->get_id(), 'product_type' => $this->sType)),
						array('source' => 'tickets-passes-for-woocommerce')
					);
				}
			}
		}

		// Rows on a line the loop never reached - removed from the order by a path that fired no
		// item hook - have no item left to walk, so they are revoked from the rows themselves.
		if(!$this->revoke_order_rows($iOrderID, 0, $aHandledLineIDs))
		{
			$aFailures[] = array('line_id' => 0, 'message' => __('Codes on lines removed from this order could not all be revoked. Retry cancellation.', 'tickets-passes-for-woocommerce'));
		}
		return $aFailures;
	}
}
