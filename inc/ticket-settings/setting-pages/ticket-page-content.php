<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
/**
 * Markup for the Ticket settings page.
 *
 * Included from TPFW_Ticket_Settings with $settingsOptions already loaded. Disabled in full when
 * the ticket product type is switched off in the general settings.
 */

$bEnableTicketProduct = false;
if(isset($settingsOptions['bEnableTicketProduct']) && $settingsOptions['bEnableTicketProduct'] != "")
{
    $bEnableTicketProduct = $settingsOptions['bEnableTicketProduct'];
}

$sColorAccent = '#000000';
if(isset($settingsOptions['sTicketColorAccent']) && $settingsOptions['sTicketColorAccent'] != "")
{
    $sColorAccent = $settingsOptions['sTicketColorAccent'];
}

?>
<div class="tpfw-settings-page tpfw-ticket-settings-page">
    <div class="tpfw-ticket-settings-intro">
        <span class="dashicons dashicons-tickets" aria-hidden="true"></span>
        <div>
            <p class="tpfw-ticket-settings-intro-lead"><?php echo esc_html__('Tickets are simple, non-timed entry products - one product, one QR code, no time slot attached.', 'tickets-passes-for-woocommerce'); ?></p>
            <p class="tpfw-ticket-settings-intro-sub"><?php echo esc_html__('Turn the product type on below, then customize how it looks and behaves for customers.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
    </div>

    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><?php echo esc_html__('Enable Ticket Product', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Lets shop admins create simple, non-timed entry tickets as a WooCommerce product type.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <label class="tpfw-toggle">
                    <input type="checkbox" class="tpfw-ticket-enable" <?php checked($bEnableTicketProduct); ?>>
                    <span class="tpfw-toggle-slider" aria-hidden="true"></span>
                </label>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Accent Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Used for the card border and buttons on My Account -> Tickets, for regular (non-timeslot) tickets.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-accent-hexcolor regular-text" value="<?php echo esc_attr($sColorAccent); ?>">
                    <input type="color" class="tpfw-ticket-color-accent-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorAccent); ?>">
                </div>
            </td>
        </tr>
    </table>
    <p class="submit">
        <input type="button" class="button button-primary tpfw-admin-ticket-settings-save" value="<?php echo esc_attr__('Save Settings', 'tickets-passes-for-woocommerce'); ?>">
    </p>
</div>
</div><!-- .wrap opened in print_settings_navigation() -->
