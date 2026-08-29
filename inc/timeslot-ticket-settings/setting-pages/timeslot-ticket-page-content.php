<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- this template is include()d inside a class method, so every variable in it is method-scope, not global.
/**
 * Markup for the Timeslot Ticket settings page.
 *
 * Included from TPFW_Timeslot_Ticket_Settings with $settingsOptions already loaded. Disabled in
 * full when the timeslot product type is switched off in the general settings.
 */

$bEnableTimeslotProduct = false;
if(isset($settingsOptions['bEnableTimeslotProduct']) && $settingsOptions['bEnableTimeslotProduct'] != "")
{
    $bEnableTimeslotProduct = $settingsOptions['bEnableTimeslotProduct'];
}

$sTimeslotHintText = __('Pick an available date below, then choose a time.', 'tickets-passes-for-woocommerce');
if(isset($settingsOptions['sTimeslotHintText']) && $settingsOptions['sTimeslotHintText'] != "")
{
    $sTimeslotHintText = $settingsOptions['sTimeslotHintText'];
}

// One place for the shipped defaults: the fallbacks below and the reset button on each
// colour row read the same array, so a default can never drift between the two.
$aColorDefaults = array(
    'accent' => '#000000',
    'text' => '#000000',
    'border' => '#000000',
    'background' => '#ffffff',
    'hint' => '#646970',
    'dayname' => '#b45309',
    'navtitle' => '#000000',
);

$sColorAccent = $aColorDefaults['accent'];
if(isset($settingsOptions['sTimeslotColorAccent']) && $settingsOptions['sTimeslotColorAccent'] != "")
{
    $sColorAccent = $settingsOptions['sTimeslotColorAccent'];
}

$sColorText = $aColorDefaults['text'];
if(isset($settingsOptions['sTimeslotColorText']) && $settingsOptions['sTimeslotColorText'] != "")
{
    $sColorText = $settingsOptions['sTimeslotColorText'];
}

$sColorBorder = $aColorDefaults['border'];
if(isset($settingsOptions['sTimeslotColorBorder']) && $settingsOptions['sTimeslotColorBorder'] != "")
{
    $sColorBorder = $settingsOptions['sTimeslotColorBorder'];
}

$sColorBackground = $aColorDefaults['background'];
if(isset($settingsOptions['sTimeslotColorBackground']) && $settingsOptions['sTimeslotColorBackground'] != "")
{
    $sColorBackground = $settingsOptions['sTimeslotColorBackground'];
}

$sColorHint = $aColorDefaults['hint'];
if(isset($settingsOptions['sTimeslotColorHint']) && $settingsOptions['sTimeslotColorHint'] != "")
{
    $sColorHint = $settingsOptions['sTimeslotColorHint'];
}

$sColorDayName = $aColorDefaults['dayname'];
if(isset($settingsOptions['sTimeslotColorDayName']) && $settingsOptions['sTimeslotColorDayName'] != "")
{
    $sColorDayName = $settingsOptions['sTimeslotColorDayName'];
}

$sColorNavTitle = $aColorDefaults['navtitle'];
if(isset($settingsOptions['sTimeslotColorNavTitle']) && $settingsOptions['sTimeslotColorNavTitle'] != "")
{
    $sColorNavTitle = $settingsOptions['sTimeslotColorNavTitle'];
}

?>
<div class="tpfw-settings-page">
    <div class="tpfw-timeslot-ticket-settings-intro">
        <span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
        <div>
            <p class="tpfw-timeslot-ticket-settings-intro-lead"><?php echo esc_html__('Timeslot tickets are tied to a specific date and time slot, with a set capacity per slot.', 'tickets-passes-for-woocommerce'); ?></p>
            <p class="tpfw-timeslot-ticket-settings-intro-sub"><?php echo esc_html__('Turn the product type on below, then customize how it looks and behaves for customers.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
    </div>

    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><?php echo esc_html__('Enable Timeslot Ticket Product', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Lets shop admins create tickets tied to a specific date and time slot, with a set capacity per slot.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <label class="tpfw-toggle">
                    <input type="checkbox" class="tpfw-timeslot-enable" <?php checked($bEnableTimeslotProduct); ?>>
                    <span class="tpfw-toggle-slider" aria-hidden="true"></span>
                </label>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Date Picker Hint Text', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Shown to customers just above the calendar on the timeslot ticket product page, explaining what to do.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <textarea class="tpfw-timeslot-hint-text" rows="2"><?php echo esc_textarea($sTimeslotHintText); ?></textarea>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Accent Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Used for the date picker and the selected/available time slot pills on the timeslot ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-timeslot-color-accent-hexcolor regular-text" value="<?php echo esc_attr($sColorAccent); ?>">
                    <input type="color" class="tpfw-timeslot-color-accent-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorAccent); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['accent']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Text Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Main text color used for labels and time slot text on the timeslot ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-timeslot-color-text-hexcolor regular-text" value="<?php echo esc_attr($sColorText); ?>">
                    <input type="color" class="tpfw-timeslot-color-text-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorText); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['text']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Border Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Used for the calendar and time slot pill borders on the timeslot ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-timeslot-color-border-hexcolor regular-text" value="<?php echo esc_attr($sColorBorder); ?>">
                    <input type="color" class="tpfw-timeslot-color-border-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorBorder); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['border']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Background Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Background color of the calendar and the available time slot pills on the timeslot ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-timeslot-color-background-hexcolor regular-text" value="<?php echo esc_attr($sColorBackground); ?>">
                    <input type="color" class="tpfw-timeslot-color-background-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorBackground); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['background']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Hint Text Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color of the hint text shown above the calendar on the timeslot ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-timeslot-color-hint-hexcolor regular-text" value="<?php echo esc_attr($sColorHint); ?>">
                    <input type="color" class="tpfw-timeslot-color-hint-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorHint); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['hint']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Day Name Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color of the weekday header row (MO, TU, WE...) in the calendar on the timeslot ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-timeslot-color-dayname-hexcolor regular-text" value="<?php echo esc_attr($sColorDayName); ?>">
                    <input type="color" class="tpfw-timeslot-color-dayname-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorDayName); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['dayname']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
        <tr class="tpfw-timeslot-ticket-extra-row<?php echo esc_attr($bEnableTimeslotProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Month/Year Title Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color of the calendar\'s month/year heading (e.g. "August, 2026") on the timeslot ticket product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-timeslot-color-navtitle-hexcolor regular-text" value="<?php echo esc_attr($sColorNavTitle); ?>">
                    <input type="color" class="tpfw-timeslot-color-navtitle-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorNavTitle); ?>">
                    <button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aColorDefaults['navtitle']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
                </div>
            </td>
        </tr>
    </table>
    <p class="submit">
        <input type="button" class="button button-primary tpfw-admin-timeslot-ticket-settings-save" value="<?php echo esc_attr__('Save Settings', 'tickets-passes-for-woocommerce'); ?>">
    </p>
</div>
</div><!-- .wrap opened in print_settings_navigation() -->
