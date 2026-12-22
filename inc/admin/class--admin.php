<?php
defined('ABSPATH') or die('No script kiddies please!');
/**
 * Admin-side integration with the WooCommerce order screen.
 *
 * Adds a metabox to any order holding a TPFW product, letting an administrator force the
 * issue or cancellation of its tickets and passes without moving the order's status.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
class TPFW_Admin
{
	protected $sPrefix;
	protected $oFunctions;
	protected $oPassWCProduct;
	protected $oTicketWCProduct;
	protected $oTimeslotTicketWCProduct;

	/**
	 * @param string                     $sPrefix                  Option/handle prefix for the plugin ('tpfw').
	 * @param TPFW_Functions              $oFunctions               Shared helper instance.
	 * @param TPFW_Pass_WC_Product        $oPassWCProduct           Pass type; loaded even while passes are switched off.
	 * @param TPFW_Ticket_WC_Product      $oTicketWCProduct         Ticket type; loaded even while tickets are switched off.
	 * @param TPFW_Timeslot_Ticket_WC_Product $oTimeslotTicketWCProduct Timeslot type; loaded even while switched off.
	 */
	public function __construct($sPrefix, $oFunctions, $oPassWCProduct, $oTicketWCProduct, $oTimeslotTicketWCProduct) 
	{
		$this->sPrefix                  = $sPrefix;
		$this->oFunctions               = $oFunctions;
		$this->oPassWCProduct           = $oPassWCProduct;
		$this->oTicketWCProduct         = $oTicketWCProduct;
		$this->oTimeslotTicketWCProduct = $oTimeslotTicketWCProduct;
		$this->load_admin_dependencies();
	}


	/**
	 * Registers the admin hooks: asset enqueues, the order metabox, and its two AJAX actions.
	 *
	 * @return void
	 */
	private function load_admin_dependencies() 
	{
		add_action('admin_enqueue_scripts', array($this, 'enqueue_script_admin'));
		add_action('add_meta_boxes', array($this, 'tpfw_order_meta_box'), 10, 2);
		add_action('wp_ajax_tpfw_ajax_admin_cancel_tpfw_order', array($this, 'ajax_admin_cancel_tpfw_order_callback'));
		add_action('wp_ajax_tpfw_ajax_admin_create_tpfw_order', array($this, 'ajax_admin_create_tpfw_order_callback'));
	}


	   
    /**
     * Enqueues the order screen script, scoped to the WooCommerce orders page only.
     *
     * @return void
     */
    public function enqueue_script_admin()
    {
        $aParams = array
        (
            'aNonces'     => $this->oFunctions->get_ajax_nonces(array('ajax_admin_cancel_tpfw_order', 'ajax_admin_create_tpfw_order')),
            // Both buttons reload the page on success and used to do nothing at all on
            // failure, so a refused issue/cancel looked identical to one that never fired.
            'translations' => array(
                'sActionFailed'  => __('The action could not be completed. Please try again.', 'tickets-passes-for-woocommerce'),
                'sConfirmCancel' => __('Cancel every ticket, timeslot ticket and pass on this order? Their QR codes will stop working until you press Create.', 'tickets-passes-for-woocommerce'),
            ),
        );

		// Both order edit screens: HPOS (admin.php?page=wc-orders) and the legacy post table (post.php, shop_order).
		$oScreen = function_exists('get_current_screen') ? get_current_screen() : null;
		if($oScreen && in_array($oScreen->id, array('woocommerce_page_wc-orders', 'shop_order'), true))
    	{
	        wp_register_script($this->sPrefix.'admin-single', plugins_url('', __FILE__).'/js/admin-single.js', array('jquery'), TPFW_VERSION, true);
	        wp_enqueue_script($this->sPrefix.'admin-single');
	        wp_localize_script($this->sPrefix.'admin-single', 'tpfwParamsAdminSingle', $aParams);
    	}
    }



	/**
	 * Adds the TPFW actions metabox to any order containing at least one ticket, timeslot
	 * ticket or pass line item.
	 *
	 * Accepts either a WP_Post or a WC_Order as $post so the callback works under both the
	 * legacy post table (screen 'shop_order', WP_Post) and HPOS (screen
	 * 'woocommerce_page_wc-orders', WC_Order).
	 *
	 * @param string           $post_type Current screen id.
	 * @param WP_Post|WC_Order $post      The order being edited.
	 * @return void
	 */
	public function tpfw_order_meta_box($post_type, $post)
	{
		if(!in_array($post_type, array('woocommerce_page_wc-orders', 'shop_order'), true)) { return; }
		
		if(is_a($post, 'WP_Post'))
		{
			$oOrder 				= wc_get_order($post->ID);
		}
		else
		{
			$oOrder 				= $post;		
		}
		
		if(empty($oOrder)) 					{ return; }	
		if(empty($oOrder->get_items())) 	{ return; }	
		
		// Issued orders keep the box even when a sold product was later deleted or retyped,
		// since Cancel still revokes those lines (is_own_line() falls back to the code rows).
		$bTPFWOrder 	= $oOrder->get_meta('_tpfw_codes_issued') === 'yes';
		if(!$bTPFWOrder) foreach($oOrder->get_items() as $oOrderItem)
		{		
			$oProduct = wc_get_product($oOrderItem->get_product_id());
			if(!$oProduct) continue;
			if(is_a($oProduct, 'TPFW_Product_Ticket') || is_a($oProduct, 'TPFW_Product_Pass') || is_a($oProduct, 'TPFW_Product_Timeslot_Ticket'))
			{
				$bTPFWOrder = true;				
				break;				                			
			}	
		}

		if($bTPFWOrder)
		{
			add_meta_box( 
				'tpfw_custom_action_meta_box',
				__( 'TPFW Product Actions', 'tickets-passes-for-woocommerce'),
				array($this, 'tpfw_meta_box_html'),
				$post_type,
				'side',
				'high',				
			);		
		}
	}
	/**
	 * Renders the metabox body: a Create and a Cancel button carrying the order id.
	 *
	 * @param WP_Post|WC_Order $post          The order being edited (WP_Post on the legacy screen).
	 * @param array            $callback_args Metabox args (unused).
	 * @return void
	 */
	public function tpfw_meta_box_html($post, $callback_args)
	{
		$iOrderID = is_a($post, 'WP_Post') ? $post->ID : $post->get_id();
		?>
			<div class="order-tpfw-attribution-metabox">
				<div class="woocommerce-tpfw-order-attribution-pass-container">
					<h4><?php echo esc_html__('Tickets, Timeslot Tickets & Passes', 'tickets-passes-for-woocommerce'); ?></h4>
					<input data-attr-orderid="<?php echo esc_attr($iOrderID); ?>" style="width: 49%;" type="button" class="button create-admin-order-tpfw button-primary" value="<?php echo esc_attr__('Create', 'tickets-passes-for-woocommerce'); ?>">
					<input data-attr-orderid="<?php echo esc_attr($iOrderID); ?>" style="width: 49%;" type="button" class="button cancel-admin-order-tpfw button-primary" value="<?php echo esc_attr__('Cancel', 'tickets-passes-for-woocommerce'); ?>">
				</div>
			</div>
		<?php
	}

	/**
	 * AJAX: force-cancels every ticket, timeslot ticket and pass issued for an order,
	 * without requiring an order status change. The order is marked first, so no later save,
	 * completion or restore issues them again; only the Create button clears the mark.
	 *
	 * Untrusted: the posted order id. The action's own nonce and manage_woocommerce come first; the
	 * id is cast with absint() and only names an order through wc_get_order().
	 *
	 * @return void
	 */
	public function ajax_admin_cancel_tpfw_order_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_cancel_tpfw_order', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['order_id']) || empty($_POST['order_id']))
		{
			$response['sMessage'] = __('Order ID seems to be missing', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$iOrderID = absint(wp_unslash($_POST['order_id'] ?? ''));

		// An order that never had codes is not marked: it must still be issued when it is paid.
		$oOrder = wc_get_order($iOrderID);
		if($oOrder && ($this->oPassWCProduct->order_has_codes($oOrder) || $this->oTicketWCProduct->order_has_codes($oOrder) || $this->oTimeslotTicketWCProduct->order_has_codes($oOrder)))
		{
			$oOrder->update_meta_data('_tpfw_codes_cancelled', 'yes');
			$oOrder->save();
		}

		$aFailures = array_merge(
			$this->oPassWCProduct->order_cancelled($iOrderID),
			$this->oTicketWCProduct->order_cancelled($iOrderID),
			$this->oTimeslotTicketWCProduct->order_cancelled($iOrderID)
		);
		if($aFailures)
		{
			$response['sMessage'] = __('Some lines could not be cancelled. Review the order notes and retry.', 'tickets-passes-for-woocommerce');
			$response['failures'] = $aFailures;
			wp_send_json_error($response);
		}

		$response['sMessage'] = __('Tickets, timeslot tickets and passes cancelled for this order', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
	/**
	 * AJAX: force-creates every ticket, timeslot ticket and pass for an order, without
	 * requiring an order status change. Clears the mark the Cancel button left.
	 *
	 * Untrusted: the posted order id. The action's own nonce and manage_woocommerce come first; the
	 * id is cast with absint() and only names an order through wc_get_order().
	 *
	 * @return void
	 */
	public function ajax_admin_create_tpfw_order_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_create_tpfw_order', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['order_id']) || empty($_POST['order_id']))
		{
			$response['sMessage'] = __('Order ID seems to be missing', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		
		$iOrderID = absint(wp_unslash($_POST['order_id'] ?? ''));

		$oOrder = wc_get_order($iOrderID);
		if($oOrder && $oOrder->get_meta('_tpfw_codes_cancelled') !== '')
		{
			$oOrder->delete_meta_data('_tpfw_codes_cancelled');
			$oOrder->delete_meta_data('_tpfw_cancel_noted');
			$oOrder->save();
		}
		// A revoke still queued from before (see order_restored()) would take the codes made below.
		foreach(array('pass', 'ticket', 'timeslot') as $sType) wp_clear_scheduled_hook('tpfw_retry_revoke_rows_' . $sType, array($iOrderID, 0, array()));

		// Forced: a pressed button must act even on a line that already looks fully issued (regenerates its QR files).
		$aFailures = array_merge(
			$this->oPassWCProduct->order_completed($iOrderID, true),
			$this->oTicketWCProduct->order_completed($iOrderID, true),
			$this->oTimeslotTicketWCProduct->order_completed($iOrderID, true)
		);
		// checkin_fresh_row() refuses codes on an order in these two statuses.
		if($oOrder && $oOrder->has_status(array('on-hold', 'pending')))
		{
			$oOrder->add_order_note(__('Create was pressed while this order is On hold or Pending payment. Its tickets and passes only work once the order is Processing or Completed.', 'tickets-passes-for-woocommerce'));
		}
		if($aFailures)
		{
			$response['sMessage'] = __('Some lines could not be issued. Review the order notes and retry.', 'tickets-passes-for-woocommerce');
			$response['failures'] = $aFailures;
			wp_send_json_error($response);
		}
		
		$response['sMessage'] = __('Tickets, timeslot tickets and passes created for this order', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
}
