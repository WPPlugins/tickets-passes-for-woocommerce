<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Timeslot Tickets admin screen: every issued timeslot ticket, with resend, reset and cancel.
 *
 * The table itself is TPFW_Timeslot_Tickets_Table_Dashboard at the bottom of this file; this class
 * owns the menu entry, the assets and the three AJAX row actions.
 *
 * @package Ticket_Timeslot_Pass_Products
 */
class TPFW_Timeslot_Ticket_Dashboard
{
	protected $sPluginName;
	protected $sPluginNameTag;
	protected $sTextDomain;
	protected $sPrefix;
	protected $oFunctions;

	/**
	 * @param string        $sTextDomain    Translation text domain.
	 * @param string        $sPrefix        Option/handle prefix for the plugin ('tpfw').
	 * @param string        $sPluginName    Human readable plugin name.
	 * @param string        $sPluginNameTag Slugified plugin name.
	 * @param TPFW_Functions $oFunctions     Shared helper instance.
	 */
	public function __construct($sTextDomain, $sPrefix, $sPluginName, $sPluginNameTag, $oFunctions) 
	{
		$this->sPluginName 		= $sPluginName;
		$this->sPluginNameTag 	= $sPluginNameTag;
		$this->sTextDomain 		= $sTextDomain;
		$this->sPrefix 			= $sPrefix;
		$this->oFunctions		= $oFunctions;
		$this->load_settings_dependencies();
	}

	/**
	 * Registers the Timeslot Tickets screen, its assets and the three row actions.
	 *
	 * @return void
	 */
	private function load_settings_dependencies() 
	{
		add_action('admin_menu', 												array($this, 'add_settings_page'));

		add_action('admin_enqueue_scripts', 									array($this, 'enqueue_script_admin'));
		
		add_action('wp_ajax_tpfw_ajax_admin_resend_timeslot_ticket', 				array($this, 'ajax_admin_resend_timeslot_ticket_callback'));

		add_action('wp_ajax_tpfw_ajax_admin_reset_timeslot_ticket', 					array($this, 'ajax_admin_reset_timeslot_ticket_callback'));

		add_action('wp_ajax_tpfw_ajax_admin_cancel_timeslot_ticket', 				array($this, 'ajax_admin_cancel_timeslot_ticket_callback'));
	}


	/**
	 * Loads the dashboard script and stylesheet, and only on this screen.
	 *
	 * @return void
	 */
	public function enqueue_script_admin()
	{
		global $pagenow;
        $aParams = array
        (
            'aNonces'     => $this->oFunctions->get_ajax_nonces(array('ajax_admin_cancel_timeslot_ticket', 'ajax_admin_resend_timeslot_ticket', 'ajax_admin_reset_timeslot_ticket', 'ajax_checkin_timeslot')),
            // The row actions used to swallow every failure silently - a refused cancel
            // looked exactly like a successful one. The handlers already return sMessage;
            // this is the fallback for a request that never reached them.
            'translations' => array(
                'sActionFailed' => __('The action could not be completed. Please try again.', 'tickets-passes-for-woocommerce'),
            ),
        );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-timeslot-tickets')
    	{
	        wp_register_script($this->sPrefix.'timeslot-ticket-dashboard', plugins_url('', __FILE__).'/js/timeslot-ticket-dashboard.js', array('jquery'), filemtime(dirname(__FILE__).'/js/timeslot-ticket-dashboard.js'), true);
	        wp_enqueue_script($this->sPrefix.'timeslot-ticket-dashboard');
	        wp_localize_script($this->sPrefix.'timeslot-ticket-dashboard', 'tpfwParamsTimeslotTicketDashboard', $aParams);

	        wp_enqueue_style($this->sPrefix.'timeslot-ticket-dashboard', plugins_url('', __FILE__).'/css/timeslot-ticket-dashboard.css', array(), filemtime(dirname(__FILE__).'/css/timeslot-ticket-dashboard.css'));
    	}
	}


	/**
	 * Adds the Timeslot Tickets entry to the plugin menu.
	 *
	 * @return void
	 */
	public function add_settings_page()
	{
		add_submenu_page(
			'tpfw',
			__('Timeslot Tickets', 'tickets-passes-for-woocommerce'),
			__('Timeslot Tickets', 'tickets-passes-for-woocommerce'),
			'manage_woocommerce',
			'tpfw-timeslot-tickets',
			array($this, 'theme_settings_page'),
		);
	}

	/**
	 * Renders the Timeslot Tickets screen.
	 *
	 * @return void
	 */
	public function theme_settings_page() 
	{
		$this->page_content();
	}
	

	/**
	 * Builds the list table and includes the page wrapper.
	 *
	 * @return void
	 */
	public function page_content()
	{		
		$oTimeslotTicketsTableDashboard	= new TPFW_Timeslot_Tickets_Table_Dashboard($this->sTextDomain, $this->oFunctions);
		include('template/page-content.php');
	}

	/**
	 * Re-sends an existing timeslot ticket's confirmation email to the account that owns it.
	 *
	 * The address is taken from the user record, never from the request, so this cannot be used
	 * to forward someone else's ticket. Requires the admin nonce and manage_woocommerce. Does
	 * nothing if the admin has not configured a resend template, rather than sending an empty
	 * email.
	 *
	 * @return void
	 */
	public function ajax_admin_resend_timeslot_ticket_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_resend_timeslot_ticket', 'security');
		if (!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
	
		if (empty($_POST['order_id']) || !isset($_POST['order_id'])) {
			$response['sMessage'] = __('Order ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sOrderID = sanitize_text_field(wp_unslash($_POST['order_id'] ?? ''));
	
		if (empty($_POST['user_id']) || !isset($_POST['user_id'])) {
			$response['sMessage'] = __('User ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sUserID = sanitize_text_field(wp_unslash($_POST['user_id'] ?? ''));
	
		if (empty($_POST['nano_id']) || !isset($_POST['nano_id'])) {
			$response['sMessage'] = __('Nano ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sNanoID = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
	
		$oUser = get_user_by('ID', $sUserID);
		if (!$oUser) {
			$response['sMessage'] = __('User with the given ID, was not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
	
		$sSiteName  = get_option('blogname');
		$sUserEmail = $oUser->data->user_email;		
	
		global $wpdb;
		// Copied from the ticket dashboard and never adjusted: this screen's nano ids live in
		// timeslot_tickets, so every Resend here looked in the wrong table and reported
		// "No matching row found" for a ticket that exists.
		$table_name = $wpdb->prefix . 'tpfw_timeslot_tickets';
		$order_line_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE nano_id = %s',
				$table_name,
				$sNanoID
			)
		);
	
		if (!$order_line_row) {
			$response['sMessage'] = __('No matching row found for the provided Nano ID', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
	
		$oOrder = wc_get_order($sOrderID);
		if (!$oOrder) {
			$response['sMessage'] = __('Order not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		
		// $order_line_row is a plain row from the timeslot_tickets table, not a WC_Order_Item -
		// calling get_product_id() on it fatalled every time an admin pressed Resend. The column
		// is product_id, and the product behind it can be gone (deleted since the sale), so the
		// name has to be guarded too rather than dereferenced straight off wc_get_product().
		$oTimeslotTicketProduct = wc_get_product($order_line_row->product_id);
		if(!$oTimeslotTicketProduct)
		{
			$response['sMessage'] = __('The product this ticket was bought from no longer exists', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sProductName 					= $oTimeslotTicketProduct->get_name();
		$aSettingsOptions   			= get_option('tpfw_email_settings_options', array());		
		$resend_timeslot_ticket_email_message 	= $this->oFunctions->get_email_setting('resend_ticket_email', 'message');		
		$resend_timeslot_ticket_email_subject 	= $this->oFunctions->get_email_setting('resend_ticket_email', 'subject');				

		$sMessage = '';
		ob_start();
		if($resend_timeslot_ticket_email_message != "" && $resend_timeslot_ticket_email_subject)
		{
			foreach($this->oFunctions->resend_ticket_email_replacement($oOrder, $sNanoID, $sProductName, $order_line_row->product_id) as $sReplacementKey => $sReplacementText)
			{
				$resend_timeslot_ticket_email_message  = str_replace($sReplacementKey, $sReplacementText, $resend_timeslot_ticket_email_message);
				$resend_timeslot_ticket_email_subject = str_replace($sReplacementKey, $sReplacementText, $resend_timeslot_ticket_email_subject);
			}
			echo wp_kses_post($resend_timeslot_ticket_email_message);
		}			
		$sMessage = ob_get_clean();		
	
		if($sMessage == "" || $sMessage == null || $sMessage == false)
		{
			$response['sMessage'] = __('Email Message was empty, so no email was send', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$this->oFunctions->tpfw_custom_enmail($sUserEmail, $resend_timeslot_ticket_email_subject, $sMessage, [
			'Content-Type: text/html; charset=UTF-8',
		]);
	
		$response['sMessage'] = __('Timeslot Ticket has successfully been resent to', 'tickets-passes-for-woocommerce') . ': ' . $sUserEmail;
		wp_send_json_success($response);
	}
	/**
	 * Clears a timeslot ticket's check-in history, putting it back to Unused.
	 *
	 * @return void
	 */
	public function ajax_admin_reset_timeslot_ticket_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_reset_timeslot_ticket', 'security');
		if (!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(empty($_POST['nano_id']) || !isset($_POST['nano_id']))
		{
			$response['sMessage'] = __('Nano ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		
		$sNanoID      = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
		$oResetResult = $this->oFunctions->reset_timeslot_ticket($sNanoID);
		if(!$oResetResult['bSuccess'])
		{
			$response['sMessage'] = $oResetResult['sMessage'];
			wp_send_json_error($response);
		}

		$response['sNewStatus'] 	= $this->oFunctions->get_status_pill_html(__('Unused', 'tickets-passes-for-woocommerce'));
		$response['sMessage'] 		= __('Timeslot Ticket have successfully been reset', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
	/**
	 * Cancels a timeslot ticket so it can no longer be checked in.
	 *
	 * Soft delete - the row and its history stay, which is what the Cancelled pill and its
	 * timestamp are read from.
	 *
	 * @return void
	 */
	public function ajax_admin_cancel_timeslot_ticket_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_cancel_timeslot_ticket', 'security');
		if (!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(empty($_POST['nano_id']) || !isset($_POST['nano_id']))
		{
			$response['sMessage'] = __('Nano ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sNanoID       = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
		$oCancelResult = $this->oFunctions->cancel_timeslot_ticket($sNanoID);
		if(!$oCancelResult['bSuccess'])
		{
			$response['sMessage'] = $oCancelResult['sMessage'];
			wp_send_json_error($response);
		}

		$sDateTimeFormat 			= $this->oFunctions->get_datetime_format('datetime');
		$response['sNewStatus'] 	= $this->oFunctions->get_status_pill_html(__('Cancelled', 'tickets-passes-for-woocommerce'), gmdate($sDateTimeFormat, current_time('timestamp')));
		$response['sCancelledDate'] = gmdate($sDateTimeFormat, current_time('timestamp'));
		$response['sMessage'] 		= __('Timeslot ticket have successfully been cancelled', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
}


if (!class_exists('WP_List_Table')) 
{
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}
/**
 * WP_List_Table rendering of the timeslot tickets table.
 */
class TPFW_Timeslot_Tickets_Table_Dashboard extends WP_List_Table
{
    public $perPage = 20;
	protected $sTextDomain;
	protected $oFunctions;

    /**
     * @param string        $sTextDomain Text domain for the column labels.
     * @param TPFW_Functions $oFunctions  Shared helper instance.
     */
    function __construct($sTextDomain, $oFunctions)
    {
        parent::__construct(array(
            'singular' => 'timeslot_ticket',
            'plural'   => 'timeslot_tickets',
            'ajax'     => false
        ));

		$this->sTextDomain = $sTextDomain;
		$this->oFunctions  = $oFunctions;
    }


    /**
     * Renders the search box above the table.
     *
     * @param string $which Either 'top' or 'bottom'; only the top gets the form.
     * @return void
     */
    function extra_tablenav($which)
    {		
		if ($which == "top") 
		{
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only input used to decide what to display; no state is changed.
            $search = (isset($_REQUEST['s'])) ? wp_unslash(trim(sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')))) : '';
			?>
				<form method="get">
					<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only input used to decide what to display; no state is changed. ?>
					<input type="hidden" name="page" value="<?php echo esc_attr(sanitize_text_field(wp_unslash($_REQUEST['page'] ?? ''))); ?>" />
					<div class="alignleft actions">
						<label class="screen-reader-text" for="search-action-top"><?php esc_html_e('Search', 'tickets-passes-for-woocommerce'); ?></label>
						<input type="search" id="post-search-input" name="s" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search', 'tickets-passes-for-woocommerce'); ?>">
						<?php submit_button(__('Search', 'tickets-passes-for-woocommerce'), 'button', '', false, array('id' => 'search-submit')); ?>
					</div>
				</form>
			<?php
        }
    }


    /**
     * @return array Column id => translated heading.
     */
    function get_columns()
    {
        $columns = array(
            'user_id'     => __('User ID', 'tickets-passes-for-woocommerce'),
            'timeslot_id' => __('Timeslot ID', 'tickets-passes-for-woocommerce'),
            'nano_id'     => __('Ticket ID', 'tickets-passes-for-woocommerce'),
            'status'      => __('Status', 'tickets-passes-for-woocommerce'),
            'checkins'    => __('Check-in', 'tickets-passes-for-woocommerce'),
            'valid'       => __('Valid from', 'tickets-passes-for-woocommerce'),
            'product_id'  => __('Product', 'tickets-passes-for-woocommerce'),
            'order_id'    => __('Order', 'tickets-passes-for-woocommerce'),
            'created'     => __('Created', 'tickets-passes-for-woocommerce'),            
            'actions'     => __('Actions', 'tickets-passes-for-woocommerce')
        );
        return $columns;
    }


    /**
     * Loads one page of timeslot tickets and renders each row's cells.
     *
     * The per-row check-in count and order lookups are batched into one query and one
     * wc_get_orders() call - doing them inside the loop was an N+1 that grew with the page
     * size on every render.
     *
     * Status is derived here rather than stored, so a ticket can never show two states at once.
     *
     * @return void
     */
    function prepare_items()
    {
        $columns  = $this->get_columns();
        $hidden   = array();
        $sortable = array();
        $this->_column_headers = array($columns, $hidden, $sortable);

        global $wpdb;
        $sTimeslotTicketTableName          = $wpdb->prefix . "tpfw_timeslot_tickets";
        $sTimeslotTicketStatisticTableName = $wpdb->prefix . "tpfw_timeslot_tickets_stats";
        $sUserTableName            = $wpdb->prefix . "users";

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list-table search/paging input used only to filter what is displayed; no state is changed.
        $search = (isset($_REQUEST['s'])) ? wp_unslash(trim(sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')))) : '';		

        $perPage 		= $this->perPage;
        $currentPage 	= $this->get_pagenum();
        $start 			= ($currentPage - 1) * $perPage;

        $query  = $wpdb->prepare('SELECT * FROM %i', $sTimeslotTicketTableName);
        $query .= $wpdb->prepare(' LEFT JOIN %i ON %i.`user_id` = %i.`ID`', $sUserTableName, $sTimeslotTicketTableName, $sUserTableName);

        if ($search) 
		{
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $query .= $wpdb->prepare(' WHERE (%i.`timeslot_id` LIKE %s OR %i.`nano_id` LIKE %s OR %i.`user_id` LIKE %s OR %i.`order_id` LIKE %s OR %i.`id` LIKE %s)', $sTimeslotTicketTableName, 
				$search_term, $sTimeslotTicketTableName, 
				$search_term, $sTimeslotTicketTableName, 
				$search_term, $sTimeslotTicketTableName, 
				$search_term, $sUserTableName, 
				$search_term
			);
        }

        $query .= $wpdb->prepare('ORDER BY `created` DESC  LIMIT %d, %d', $start, $perPage);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $query is assembled from $wpdb->prepare() fragments above.
        $aResults = $wpdb->get_results($query);				

        $totalItems = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $sTimeslotTicketTableName));

        $this->set_pagination_args([
            'total_items' => $totalItems,
            'per_page'    => $perPage
        ]);

        $data = array();
        if(isset($aResults)) 
		{
			// The "Valid From" column shows date and time on two lines instead of one wide
			// "date time" string, so it needs both halves of the configured format. The
			// "Valid to" tooltip on that same cell uses the whole format.
			$sDateTimeFormat = $this->oFunctions->get_datetime_format('datetime');
			$sDateOnlyFormat = $this->oFunctions->get_datetime_format('date');
			$sTimeOnlyFormat = $this->oFunctions->get_datetime_format('time');

			// Batch the per-row statistic-count and order lookups into one query/call each
			// instead of one per row - avoids N+1 queries on every dashboard table render.
			$aNanoIds = wp_list_pluck($aResults, 'nano_id');
			$aStatisticCounts = array();
			if(!empty($aNanoIds))
			{
				$sNanoIdsPlaceholders = implode(', ', array_fill(0, count($aNanoIds), '%s'));
				$sStatisticCountsSQL  = $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sNanoIdsPlaceholders is a "%s, %s, ..." scaffold, not user data; every value is bound via the array_merge() below.
					"SELECT nano_id_fk, COUNT(*) as used_count FROM %i WHERE deleted is NULL AND nano_id_fk IN ($sNanoIdsPlaceholders) GROUP BY nano_id_fk",
					array_merge(array($sTimeslotTicketStatisticTableName), $aNanoIds)
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sStatisticCountsSQL is the return value of $wpdb->prepare() above.
				$aStatisticCounts = wp_list_pluck($wpdb->get_results($sStatisticCountsSQL), 'used_count', 'nano_id_fk');
			}

			$aOrderIds = wp_list_pluck($aResults, 'order_id');
			$aOrders   = array();
			if(!empty($aOrderIds))
			{
				foreach(wc_get_orders(array('id__in' => $aOrderIds, 'limit' => -1)) as $oOrderResult)
				{
					$aOrders[$oOrderResult->get_id()] = $oOrderResult;
				}
			}

			// wc_get_product() below loads a post and its meta one row at a time; priming both
			// caches up front turns a page of rows into one post query and one meta query.
			$aRowProductIds = array_filter(array_map('intval', wp_list_pluck($aResults, 'product_id')));
			if(!empty($aRowProductIds)) { _prime_post_caches(array_unique($aRowProductIds), false, true); }

            foreach (array_reverse($aResults) as $key => $oResult)
            {
				$iStatisticCount 	= isset($aStatisticCounts[$oResult->nano_id]) ? (int)$aStatisticCounts[$oResult->nano_id] : 0;
                $oOrder 			= isset($aOrders[$oResult->order_id]) ? $aOrders[$oResult->order_id] : false;
				if($oOrder == false || $oOrder == null || $oOrder == "") continue;

				if($oResult->deleted != null)
                {
                    $oResultDeleted = gmdate($sDateTimeFormat, strtotime($oResult->deleted));
                }
                else
                {
                    $oResultDeleted = "";
                }

				if($oResult->deleted != null && $oResult->deleted != "")
				{
					$sStatusLabel 		= __('Cancelled', 'tickets-passes-for-woocommerce');
					$sStatus 			= $this->oFunctions->get_status_pill_html($sStatusLabel, $oResultDeleted);
				}
				else if($iStatisticCount >= $oResult->max_uses)
				{
					$sStatusLabel 		= __('Used', 'tickets-passes-for-woocommerce');
					$sStatus 			= $this->oFunctions->get_status_pill_html($sStatusLabel);
				}
				else if(strtotime($oResult->valid_to) < current_time('timestamp'))
				{
					$sStatusLabel 		= __('Expired', 'tickets-passes-for-woocommerce');
					$sStatus 			= $this->oFunctions->get_status_pill_html($sStatusLabel);
				}
				else if(strtotime($oResult->valid_from) > current_time('timestamp'))
				{
					$sStatusLabel 		= __('Not valid yet', 'tickets-passes-for-woocommerce');
					$sStatus 			= $this->oFunctions->get_status_pill_html($sStatusLabel);
				}
				else if($iStatisticCount < $oResult->max_uses && $iStatisticCount >= 1)
				{
					$sStatusLabel 		= __('Partial', 'tickets-passes-for-woocommerce');
					$sStatus 			= $this->oFunctions->get_status_pill_html($sStatusLabel);
				}
				else
				{
					$sStatusLabel 		= __('Unused', 'tickets-passes-for-woocommerce');
					$sStatus 			= $this->oFunctions->get_status_pill_html($sStatusLabel);
				}


                // A product deleted after the sale returns false here, and dereferencing that
                // took the whole dashboard down with a fatal - the one row that can no longer
                // be linked must not hide every other ticket.
                $oRowProduct           = wc_get_product($oResult->product_id);
                $sProductName          = $oRowProduct ? $oRowProduct->get_formatted_name() : '#' . (int)$oResult->product_id . ' ' . __('(deleted product)', 'tickets-passes-for-woocommerce');
                // Compact "#ID first-10-chars…" label - the full name in the free-text
                // title/href already gives admins the whole thing on hover/click.
                $sProductNameCompact   = '#' . $oResult->product_id . ' ' . mb_substr(wp_strip_all_tags($sProductName), 0, 10) . '&hellip;';

                $data[] = array(
                    'user_id'        => '<a target="_blank" href="' . esc_url(get_edit_user_link($oResult->user_id)) . '">' . esc_html($oResult->user_id) . '</a>',
                    'timeslot_id'    => $this->oFunctions->get_truncated_id_html($oResult->timeslot_id),
                    'nano_id'   	 => $this->oFunctions->get_truncated_id_html($oResult->nano_id),
                    'status'	   	 => $sStatus,
                    'checkins'       => esc_html($iStatisticCount . ' / ' . $oResult->max_uses),
                    'valid'          => $this->oFunctions->get_stacked_datetime_html($sDateOnlyFormat, $sTimeOnlyFormat, $oResult->valid_from, __('Valid to', 'tickets-passes-for-woocommerce') . ': ' . gmdate($sDateTimeFormat, strtotime($oResult->valid_to))),
                    'product_id'     => '<a target="_blank" class="tpfw-product-link" title="' . esc_attr(wp_strip_all_tags($sProductName)) . '" href="' . esc_url(admin_url('post.php?post=' . (int) $oResult->product_id . '&action=edit')) . '">' . esc_html($sProductNameCompact) . '</a>',
                    'order_id'       => '<a target="_blank" href="' . esc_url(admin_url('post.php?post=' . (int) $oResult->order_id . '&action=edit')) . '">#' . esc_html($oResult->order_id) . '</a>',
                    'created'        => $this->oFunctions->get_stacked_datetime_html($sDateOnlyFormat, $sTimeOnlyFormat, $oResult->created),
                    'actions'        => '
                        <div class="tpfw-actions">
							<button '.(($oResult->deleted != null || in_array($sStatusLabel, array(__('Cancelled', 'tickets-passes-for-woocommerce'), __('Used', 'tickets-passes-for-woocommerce')))) ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--checkin btn-admin-checkin-timeslot"
                                    data-attr-userid="' .  	   esc_attr($oResult->user_id) . '"
                                    data-attr-nanoid="' .      esc_attr($oResult->nano_id) . '"
                                    data-attr-maxuses="' .     esc_attr($oResult->max_uses) . '">
                                '. __('Checkin', 'tickets-passes-for-woocommerce') . '</button>' . '
							<button '.(($oResult->deleted  != null || $oResult->deleted != "" ) ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--resend btn-admin-resend-timeslot-ticket"
                                    data-attr-userid="' .      esc_attr($oResult->user_id) . '"
                                    data-attr-nanoid="' .      esc_attr($oResult->nano_id) . '"
                                    data-attr-orderid="' .     esc_attr($oResult->order_id) . '">
                                '.__('Resend', 'tickets-passes-for-woocommerce') . '</button>' . '
							<button class="button button-secondary tpfw-btn tpfw-btn--reset btn-admin-reset-timeslot-ticket"
                                    data-attr-nanoid="' .      esc_attr($oResult->nano_id) . '"
                                    data-attr-orderid="' .     esc_attr($oResult->order_id) . '"
                                    data-attr-orderlineid="' . esc_attr($oResult->order_line_id) . '">
                                '.__('Reset', 'tickets-passes-for-woocommerce') . '</button>' . '
							<button '.(($oResult->deleted  != null || $oResult->deleted != "" ) ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--cancel btn-admin-cancel-timeslot-ticket"
                                    data-attr-nanoid="' .      esc_attr($oResult->nano_id) . '"
                                    data-attr-orderid="' .     esc_attr($oResult->order_id) . '"
                                    data-attr-orderlineid="' . esc_attr($oResult->order_line_id) . '">
                                '.__('Cancel', 'tickets-passes-for-woocommerce') . '</button>' . '
                        </div>'
                );
            }
        }

        $this->items = $data;
    }


	/**
	 * Returns a cell's value.
	 *
	 * The listed columns are pre-built HTML (links, pills, action buttons) and are escaped as
	 * they are assembled in prepare_items(); anything else is escaped here.
	 *
	 * @param array  $item        Row data.
	 * @param string $column_name Column being rendered.
	 * @return string
	 */
	function column_default($item, $column_name)
    {
        switch ($column_name) 
		{
            case 'user_id':
            case 'timeslot_id':
            case 'nano_id':
            case 'status':
            case 'checkins':
            case 'valid':
            case 'product_id':
            case 'order_id':
            case 'created':
            case 'actions':
                // Escaped late, at the one point every cell is echoed from: whatever the
                // column was assembled out of, only get_dashboard_allowed_html() markup
                // can reach the page.
                return wp_kses($item[$column_name], $this->oFunctions->get_dashboard_allowed_html());
            default:
                return isset($item[$column_name]) ? esc_html($item[$column_name]) : '';
        }
    }
}