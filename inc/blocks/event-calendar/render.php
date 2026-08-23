<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
/**
 * Server-rendered markup for the Event Calendar block.
 *
 * Registered through inc/blocks/class--blocks.php, so $attributes is the block's saved settings -
 * only 'months' is used, defaulting to twelve.
 *
 * The dates that have something on sale are resolved here rather than fetched, so the calendar
 * renders with the right days already enabled; picking one of them asks
 * get_calendar_block_products over admin-ajax for the product cards to show in the modal.
 */
$sPluginName    = 'Tickets & Passes for WooCommerce';
$sTextDomain    = 'tickets-passes-for-woocommerce';
$sPluginNameTag = 'ticket-pass-for-woocommerce';
$sPrefix        = 'tpfw';

require_once TPFW_PLUGIN_DIR . 'inc/functions/class--functions.php';
$oFunctions				= new TPFW_Functions($sTextDomain, $sPrefix, $sPluginName, $sPluginNameTag);

$sDateTimeFormatJS  = $oFunctions->get_datepicker_format();

if(empty($attributes) || !isset($attributes) || !isset($attributes['months']))
{
	$iMonth          = 12;
}
else
{
	$iMonth          = $attributes['months'];
}

$sStartDate      = gmdate("Y-m-01 H:i:s", current_time('timestamp'));
$sEndDate        = gmdate("Y-m-t H:i:s", strtotime('+' . $iMonth . ' months', current_time('timestamp')));
$aAvailableDates = $oFunctions->get_calendar_event_dates($sStartDate, $sEndDate);

wp_enqueue_style($sPrefix.'event-calendar', plugins_url('', __FILE__).'/css/event-calendar.css', array(), filemtime(__DIR__.'/css/event-calendar.css'));

wp_enqueue_style($sPrefix.'air-datepicker', TPFW_PLUGIN_URL . 'lib/air-datepicker/css/air-datepicker.min.css', array(), filemtime(TPFW_PLUGIN_DIR . 'lib/air-datepicker/css/air-datepicker.min.css'));
wp_register_script($sPrefix.'air-datepicker', TPFW_PLUGIN_URL . 'lib/air-datepicker/js/air-datepicker.min.js', array(), filemtime(TPFW_PLUGIN_DIR . 'lib/air-datepicker/js/air-datepicker.min.js'), true);
wp_enqueue_script($sPrefix.'air-datepicker');

wp_register_script($sPrefix.'event-calendar', plugins_url('', __FILE__).'/js/event-calendar.js', array('jquery', $sPrefix.'air-datepicker'), filemtime(__DIR__.'/js/event-calendar.js'), true);
wp_localize_script($sPrefix.'event-calendar', 'tpfwParamsEventCalendar', array
(
	'sDateTimeFormatJS'          => $sDateTimeFormatJS,
	'sAjaxUrl'                   => admin_url('admin-ajax.php'),
	'aAvailableDatesKeys'        => array_keys($aAvailableDates),
	'aAvailableDatesProducts'    => $aAvailableDates,
	'aTranslations'              => array
	(
		'sLoadFailed' => __('The events for this date could not be loaded. Please try again.', 'tickets-passes-for-woocommerce'),
	),
	'aLocale' => array
	(
		'days' => array
		(
			__('Sunday', 'tickets-passes-for-woocommerce'),
			__('Monday', 'tickets-passes-for-woocommerce'),
			__('Tuesday', 'tickets-passes-for-woocommerce'),
			__('Wednesday', 'tickets-passes-for-woocommerce'),
			__('Thursday', 'tickets-passes-for-woocommerce'),
			__('Friday', 'tickets-passes-for-woocommerce'),
			__('Saturday', 'tickets-passes-for-woocommerce'),
		),
		'daysShort' => array
		(
			__('Sun', 'tickets-passes-for-woocommerce'),
			__('Mon', 'tickets-passes-for-woocommerce'),
			__('Tue', 'tickets-passes-for-woocommerce'),
			__('Wed', 'tickets-passes-for-woocommerce'),
			__('Thu', 'tickets-passes-for-woocommerce'),
			__('Fri', 'tickets-passes-for-woocommerce'),
			__('Sat', 'tickets-passes-for-woocommerce'),
		),
		'daysMin' => array
		(
			__('Su', 'tickets-passes-for-woocommerce'),
			__('Mo', 'tickets-passes-for-woocommerce'),
			__('Tu', 'tickets-passes-for-woocommerce'),
			__('We', 'tickets-passes-for-woocommerce'),
			__('Th', 'tickets-passes-for-woocommerce'),
			__('Fr', 'tickets-passes-for-woocommerce'),
			__('Sa', 'tickets-passes-for-woocommerce'),
		),
		'months' => array
		(
			__('January', 'tickets-passes-for-woocommerce'),
			__('February', 'tickets-passes-for-woocommerce'),
			__('March', 'tickets-passes-for-woocommerce'),
			__('April', 'tickets-passes-for-woocommerce'),
			__('May', 'tickets-passes-for-woocommerce'),
			__('June', 'tickets-passes-for-woocommerce'),
			__('July', 'tickets-passes-for-woocommerce'),
			__('August', 'tickets-passes-for-woocommerce'),
			__('September', 'tickets-passes-for-woocommerce'),
			__('October', 'tickets-passes-for-woocommerce'),
			__('November', 'tickets-passes-for-woocommerce'),
			__('December', 'tickets-passes-for-woocommerce'),
		),
		'monthsShort' => array
		(
			__('Jan', 'tickets-passes-for-woocommerce'),
			__('Feb', 'tickets-passes-for-woocommerce'),
			__('Mar', 'tickets-passes-for-woocommerce'),
			__('Apr', 'tickets-passes-for-woocommerce'),
			__('May', 'tickets-passes-for-woocommerce'),
			__('Jun', 'tickets-passes-for-woocommerce'),
			__('Jul', 'tickets-passes-for-woocommerce'),
			__('Aug', 'tickets-passes-for-woocommerce'),
			__('Sep', 'tickets-passes-for-woocommerce'),
			__('Oct', 'tickets-passes-for-woocommerce'),
			__('Nov', 'tickets-passes-for-woocommerce'),
			__('Dec', 'tickets-passes-for-woocommerce'),
		),
		'today' => __('Today', 'tickets-passes-for-woocommerce'),
		'clear' => __('Clear', 'tickets-passes-for-woocommerce'),
	),
));
wp_enqueue_script($sPrefix.'event-calendar');

?>
	<p <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attribute string is built and escaped by WordPress core. ?>>
	<input style="display: none;" type="text" class="event-calender" placeholder="<?php echo esc_attr__('Select a date', 'tickets-passes-for-woocommerce'); ?>">

	<div class="modal-product-wrapper">
		<div class="modal-product">
			<span class="modal-product-close">&times;</span>

			<!-- Filled in by event-calendar.js once a date is picked. -->
			<div class="modal-product-content"></div>
		</div>
	</div>

</p>
