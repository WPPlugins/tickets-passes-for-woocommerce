<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- this template is include()d inside a class method, so every variable in it is method-scope, not global.
/**
 * Markup for the Ticket settings page.
 *
 * Included from TPFW_Ticket_Settings with $settingsOptions already loaded. Disabled in full when
 * the ticket product type is switched off in the general settings.
 *
 * The hint text and the seven colour rows mirror the Timeslot Ticket tab one for one: the Ticket
 * product page now renders the same start date calendar, so it needs the same knobs.
 */

$bEnableTicketProduct = false;
if(isset($settingsOptions['bEnableTicketProduct']) && $settingsOptions['bEnableTicketProduct'] != "")
{
    $bEnableTicketProduct = $settingsOptions['bEnableTicketProduct'];
}

$sTicketHintText = __('Pick the date this ticket should be valid from.', 'tickets-passes-for-woocommerce');
if(isset($settingsOptions['sTicketHintText']) && $settingsOptions['sTicketHintText'] != "")
{
    $sTicketHintText = $settingsOptions['sTicketHintText'];
}

// One place for the shipped defaults: the fallbacks below and the reset button on each
// colour row read the same array, so a default can never drift between the two.
$aColorDefaults = array(
    'accent' => '#000000',
    'text' => '#000000',
    'border' => '#c3c4c7',
    'background' => '#ffffff',
    'hint' => '#646970',
    'dayname' => '#646970',
    'navtitle' => '#000000',
);

$sColorAccent = $aColorDefaults['accent'];
if(isset($settingsOptions['sTicketColorAccent']) && $settingsOptions['sTicketColorAccent'] != "")
{
    $sColorAccent = $settingsOptions['sTicketColorAccent'];
}

$sColorText = $aColorDefaults['text'];
if(isset($settingsOptions['sTicketColorText']) && $settingsOptions['sTicketColorText'] != "")
{
    $sColorText = $settingsOptions['sTicketColorText'];
}

$sColorBorder = $aColorDefaults['border'];
if(isset($settingsOptions['sTicketColorBorder']) && $settingsOptions['sTicketColorBorder'] != "")
{
    $sColorBorder = $settingsOptions['sTicketColorBorder'];
}

$sColorBackground = $aColorDefaults['background'];
if(isset($settingsOptions['sTicketColorBackground']) && $settingsOptions['sTicketColorBackground'] != "")
{
    $sColorBackground = $settingsOptions['sTicketColorBackground'];
}

$sColorHint = $aColorDefaults['hint'];
if(isset($settingsOptions['sTicketColorHint']) && $settingsOptions['sTicketColorHint'] != "")
{
    $sColorHint = $settingsOptions['sTicketColorHint'];
}

$sColorDayName = $aColorDefaults['dayname'];
if(isset($settingsOptions['sTicketColorDayName']) && $settingsOptions['sTicketColorDayName'] != "")
{
    $sColorDayName = $settingsOptions['sTicketColorDayName'];
}

$sColorNavTitle = $aColorDefaults['navtitle'];
if(isset($settingsOptions['sTicketColorNavTitle']) && $settingsOptions['sTicketColorNavTitle'] != "")
{
    $sColorNavTitle = $settingsOptions['sTicketColorNavTitle'];
}

?>
<div class="tpfw-settings-page">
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
            <th scope="row"><?php echo esc_html__('Date Picker Hint Text', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Shown to customers just above the calendar on the ticket product page, explaining what to do. Only visible when the ticket lets the customer choose a start date.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <textarea class="tpfw-ticket-hint-text" rows="2"><?php echo esc_textarea($sTicketHintText); ?></textarea>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Accent Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Used for the selected date in the calendar and the chosen date pill on the ticket product page, and for the card border and buttons on My Account -> Tickets.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-accent-hexcolor regular-text" value="<?php echo esc_attr($sColorAccent); ?>">
                    <input type="color" class="tpfw-ticket-color-accent-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorAccent); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['accent']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Text Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Main text color used for the ticket details list and the calendar dates on the ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-text-hexcolor regular-text" value="<?php echo esc_attr($sColorText); ?>">
                    <input type="color" class="tpfw-ticket-color-text-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorText); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['text']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Border Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Used for the card outlines and row separators on the ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-border-hexcolor regular-text" value="<?php echo esc_attr($sColorBorder); ?>">
                    <input type="color" class="tpfw-ticket-color-border-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorBorder); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['border']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Background Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Background color of the ticket details card and the calendar on the ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-background-hexcolor regular-text" value="<?php echo esc_attr($sColorBackground); ?>">
                    <input type="color" class="tpfw-ticket-color-background-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorBackground); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['background']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Hint Text Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color of the hint text above the calendar, the detail labels and the validity summary on the ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-hint-hexcolor regular-text" value="<?php echo esc_attr($sColorHint); ?>">
                    <input type="color" class="tpfw-ticket-color-hint-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorHint); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['hint']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Day Name Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color of the weekday header row (MO, TU, WE...) in the calendar on the ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-dayname-hexcolor regular-text" value="<?php echo esc_attr($sColorDayName); ?>">
                    <input type="color" class="tpfw-ticket-color-dayname-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorDayName); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['dayname']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-ticket-extra-row<?php echo esc_attr($bEnableTicketProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Month/Year Title Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color of the calendar\'s month/year heading (e.g. "August, 2026") on the ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-ticket-color-navtitle-hexcolor regular-text" value="<?php echo esc_attr($sColorNavTitle); ?>">
                    <input type="color" class="tpfw-ticket-color-navtitle-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorNavTitle); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['navtitle']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
    </table>
    <p class="submit">
        <input type="button" class="button button-primary tpfw-admin-ticket-settings-save" value="<?php echo esc_attr__('Save Settings', 'tickets-passes-for-woocommerce'); ?>">
    </p>
</div>
</div><!-- .wrap opened in print_settings_navigation() -->
