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

		$this->load_settings_dependencies();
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
			wp_send_json_error(array('sMessage' => __('Could not find the item with the given nano id', 'tickets-passes-for-woocommerce')));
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
		// A pass's max uses is a per-period allowance, so its status does not move on a check-in.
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
			$sSalesHide  = $bSales ? '' : 'hide';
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
			// fields saved, so it opens on the same year-long default the picker uses.
			$sMin = (string) $this->meta($iPostID, 'user_start_date_min');
			$sMax = (string) $this->meta($iPostID, 'user_start_date_max');
			if($sMin === '' || $sMin < $sToday) $sMin = $sToday;
			if($sMax === '' || $sMax < $sMin)   $sMax = gmdate('Y-m-d', strtotime('+1 year', current_time('timestamp')));
			// Only offered when the shop owns the dates and they are a window: a customer-picked
			// start is not known until purchase, and a predefined one publishes itself.
			$sHideWindow = ($bUserDate || $bPredefined) ? 'hide' : '';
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
						'wrapper_class' => $bPredefined ? '' : 'hide',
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
						'wrapper_class'     => $bUserDate ? '' : 'hide',
						'type'              => 'date',
						'custom_attributes' => array('min' => $sToday),
					));
					woocommerce_wp_text_input(array(
						'id'                => $p . 'user_start_date_max',
						'label'             => __('Selectable To', 'tickets-passes-for-woocommerce'),
						'description'       => __('The latest date the customer can pick on the product page.', 'tickets-passes-for-woocommerce'),
						'value'             => $sMax,
						'wrapper_class'     => $bUserDate ? '' : 'hide',
						'type'              => 'date',
						'custom_attributes' => array('min' => $sMin),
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
						'wrapper_class' => $bPredefined ? '' : 'hide',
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
		$mDuration = wp_unslash($_POST[$p . 'valid_duration'] ?? '');
		if(!is_scalar($mDuration) || !preg_match('/^[1-9][0-9]*$/', (string)$mDuration))
		{
			WC_Admin_Meta_Boxes::add_error(__('Enter a positive validity duration.', 'tickets-passes-for-woocommerce'));
			return;
		}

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

		$bUserStartDate = $this->oFunctions->save_checkbox_meta($post_id, $p . 'user_start_date_enable');
		$bPredefined    = sanitize_text_field(wp_unslash($_POST[$p . 'predefined_start_date_enable'] ?? '')) == 'yes' && !$bUserStartDate;

		if(!$this->oFunctions->save_customer_date_range($post_id, $bUserStartDate, $p . 'user_start_date_min', $p . 'user_start_date_max')) return;

		// Nothing to publish up front when the date is the customer's to pick, and a predefined
		// date publishes itself through its own row rather than as a window.
		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_valid_from', !$bUserStartDate && !$bPredefined);
		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_valid_to', !$bUserStartDate && !$bPredefined);
		$this->oFunctions->save_checkbox_meta($post_id, $p . 'show_predefined_date', $bPredefined);

		$sPredefinedDate = sanitize_text_field(wp_unslash($_POST[$p . 'predefined_start_date'] ?? ''));
		if($bPredefined && !$this->oFunctions->is_valid_ymd($sPredefinedDate))
		{
			WC_Admin_Meta_Boxes::add_error(__('Choose a valid predefined start date.', 'tickets-passes-for-woocommerce'));
			return;
		}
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
	 * Issues the type's entries for an order once it is paid, or once it is marked completed.
	 *
	 * Hooked by each subclass on woocommerce_payment_complete (the gateway confirmed payment -
	 * a card order is issued at that moment, without waiting for an admin to mark it completed)
	 * and on woocommerce_order_status_completed (the manual path, and how an unpaid checkout such
	 * as cash on delivery is issued once the shop marks it done). Also called directly by
	 * TPFW_Admin's force-create metabox action.
	 *
	 * The two hooks both fire for a card order, minutes apart, so a line whose nano ids are all
	 * already on it is skipped - no second write, no second "created" note. A line short of its
	 * quantity (an edited order, a cancelled-then-reinstated one) still goes through
	 * create_entry(), which reconciles rows against the quantity.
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
		$iOrderUserID = $oOrder->get_user_id();
		$aFailures = array();

		foreach($oOrder->get_items() as $iOrderItemKey => $oOrderItem)
		{
			$oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());
			if(empty($oOrderItemProduct)) continue;
			if(is_a($oOrderItemProduct, $this->sProductClass))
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
				// that order, and add-to-cart takes only the seat lock - so no path takes the two
				// the other way round and the pair cannot deadlock. On MySQL before 5.7 a session
				// could hold only one named lock, and taking the seat lock would quietly drop this
				// one; that is older than anything WooCommerce supports, and the seat lock - the
				// one guarding the scarce resource - would still be the one held.
				global $wpdb;
				list($bRan, $aResult) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_issue_' . (int)$oOrderItem->get_id(), function() use ($bForce, $oOrderItem, $iOrderID, $iOrderUserID)
				{
					if(!$bForce && count($this->issued_nano_ids_on_line($oOrderItem)) >= (int)$oOrderItem->get_quantity())
					{
						return null;
					}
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

				// Null means the line was already fully issued, so there is nothing to report.
				if($aResult === null) continue;

				$oOrder->add_order_note($aResult['sMessage']);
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

		foreach($oOrder->get_items() as $iOrderItemKey => $oOrderItem)
		{
			$oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());
			if(empty($oOrderItemProduct) || !is_a($oOrderItemProduct, $this->sProductClass)) continue;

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
		if(!is_array($aLive))
		{
			return array('sMessage' => __('Issued codes could not be loaded for this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
		}
		$iExcess = count($aLive) - max(0, (int)$iTarget);

		$aRevoked = array();
		foreach(array_slice($aLive, 0, $iExcess) as $oRow)
		{
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- soft delete on the plugin's own table.
			if($wpdb->query($wpdb->prepare('UPDATE %i SET deleted = %s, updated = %s WHERE nano_id = %s AND deleted IS NULL', $wpdb->prefix . $this->sTable, $sNow, $sNow, $oRow->nano_id)) !== 1)
				return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Refund could not revoke code %s; retry this line.', 'tickets-passes-for-woocommerce'), $oRow->nano_id), 'bStatus' => false);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- soft delete on the plugin's own table.
			if($wpdb->query($wpdb->prepare('UPDATE %i SET deleted = %s, updated = %s WHERE nano_id_fk = %s', $wpdb->prefix . $this->sStatsTable, $sNow, $sNow, $oRow->nano_id)) === false)
				return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Refund could not update check-ins for code %s; retry this line.', 'tickets-passes-for-woocommerce'), $oRow->nano_id), 'bStatus' => false);
			$this->oFunctions->delete_qr_code($oRow->nano_id);
			$aRevoked[] = $oRow->nano_id;
		}

		// Rewrite the line meta from the survivors, numbered from 1.
		$aLiveRemaining = array_map(function($oRow) { return $oRow->nano_id; }, array_slice($aLive, max(0, $iExcess)));
		$aSurvivors = array_values(array_intersect($this->issued_nano_ids_on_line($oOrderItem), $aLiveRemaining));
		foreach($aLiveRemaining as $sNanoID)
		{
			if(!in_array($sNanoID, $aSurvivors, true)) $aSurvivors[] = $sNanoID;
		}
		if(!$aRevoked && $aSurvivors === $this->issued_nano_ids_on_line($oOrderItem))
			return array('sMessage' => __('Refund noted; issued codes already match the remaining quantity', 'tickets-passes-for-woocommerce'), 'bStatus' => true, 'bNoop' => true);
		foreach($oOrderItem->get_meta_data() as $oMeta)
		{
			if(strpos($oMeta->key, $this->sLineIDMetaPrefix) === 0) $oOrderItem->delete_meta_data($oMeta->key);
		}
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
	 *
	 * @param WC_Order      $oOrder     Order being changed, for the "try again" note.
	 * @param WC_Order_Item $oOrderItem Line whose rows are about to be revoked.
	 * @param callable      $fnBody     Revoke to run while the line lock is held.
	 * @return array|null The body's result, or null when another request holds the line.
	 */
	protected function with_line_lock($oOrder, $oOrderItem, $fnBody)
	{
		global $wpdb;
		list($bRan, $aResult) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_issue_' . (int)$oOrderItem->get_id(), $fnBody, false);
		if($bRan)
		{
			return $aResult;
		}

		/* translators: %d: order line id. */
		$oOrder->add_order_note(sprintf(__('Nothing was changed on line #%d - it is being issued or cancelled in another request. Try again in a moment.', 'tickets-passes-for-woocommerce'), (int)$oOrderItem->get_id()));
		$oOrder->save();
		return null;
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

		foreach($oOrder->get_items() as $iOrderItemKey => $oOrderItem)
		{
			$oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());
			if(empty($oOrderItemProduct)) continue;
			if(is_a($oOrderItemProduct, $this->sProductClass))
			{
				$aResult = $this->with_line_lock($oOrder, $oOrderItem, function() use ($iOrderID, $iOrderUserID, $oOrderItem)
				{
					return $this->cancel_entry($iOrderID, $iOrderUserID, $oOrderItem);
				});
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
		return $aFailures;
	}
}
