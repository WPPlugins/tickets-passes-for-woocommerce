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
		$this->load_settings_dependencies();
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
	 * Issues the type's entries for an order once it reaches the "completed" status.
	 *
	 * Hooked on woocommerce_order_status_completed by each subclass, so priorities stay
	 * per-type. Also called directly by TPFW_Admin's force-create metabox action.
	 *
	 * @param int $order_id WooCommerce order id supplied by the status hook.
	 * @return void
	 */
	public function order_completed($order_id)
	{
		$iOrderID     = $order_id;
		$oOrder       = wc_get_order($iOrderID);
		// The empty() guard has to come before get_user_id(): wc_get_order() returns false for
		// an order that no longer exists, and calling a method on that is a fatal.
		if(empty($oOrder))
		{
			return;
		}
		$iOrderUserID = $oOrder->get_user_id();

		foreach($oOrder->get_items() as $iOrderItemKey => $oOrderItem)
		{
			$oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());
			if(empty($oOrderItemProduct)) continue;
			if(is_a($oOrderItemProduct, $this->sProductClass))
			{
				$aResult = $this->create_entry($iOrderID, $iOrderUserID, $oOrderItem);
				$oOrder->add_order_note($aResult['sMessage']);
				$oOrder->save();
			}
		}
	}

	/**
	 * Revokes the type's entries on an order that has just been cancelled, refunded or failed.
	 *
	 * Hooked on all three statuses by each subclass - see its load_settings_dependencies().
	 * Also called directly by TPFW_Admin's cancel metabox action.
	 *
	 * @param int $order_id WooCommerce order id supplied by the status hook.
	 * @return void
	 */
	public function order_cancelled($order_id)
	{
		$iOrderID     = $order_id;
		$oOrder       = wc_get_order($iOrderID);
		// Same as order_completed(): guard before dereferencing, wc_get_order() can return false.
		if(empty($oOrder))
		{
			return;
		}
		$iOrderUserID = $oOrder->get_user_id();

		foreach($oOrder->get_items() as $iOrderItemKey => $oOrderItem)
		{
			$oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());
			if(empty($oOrderItemProduct)) continue;
			if(is_a($oOrderItemProduct, $this->sProductClass))
			{
				$aResult = $this->cancel_entry($iOrderID, $iOrderUserID, $oOrderItem);
				$oOrder->add_order_note($aResult['sMessage']);
				$oOrder->save();
			}
		}
	}
}
