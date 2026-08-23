<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
/**
 * Markup for the API settings page.
 *
 * Included from TPFW_Api with $settingsOptions already loaded, so the whole form below is hidden
 * behind the same bEnableAPI flag the REST routes check before registering themselves.
 */
$bEnableAPI = true;
if(isset($settingsOptions['bEnableAPI']) && !$settingsOptions['bEnableAPI'])
{
    $bEnableAPI = false;
}

// A missing key means "on": see TPFW_Functions::is_scanner_enabled() - sites that saved these
// settings before the scanner had its own toggle must not lose their scanner on update.
$bEnableScanner = true;
if(isset($settingsOptions['bEnableScanner']) && !$settingsOptions['bEnableScanner'])
{
    $bEnableScanner = false;
}

$sStatus200Hex = '';
if(isset($settingsOptions['status_200']) && $settingsOptions['status_200'] != "") { $sStatus200Hex = $settingsOptions['status_200']; }

$sStatus202Hex = '';
if(isset($settingsOptions['status_202']) && $settingsOptions['status_202'] != "") { $sStatus202Hex = $settingsOptions['status_202']; }

$sStatus406Hex = '';
if(isset($settingsOptions['status_406']) && $settingsOptions['status_406'] != "") { $sStatus406Hex = $settingsOptions['status_406']; }

?>
<div class="tpfw-settings-page tpfw-api-settings-page">
    <div class="tpfw-api-settings-intro">
        <span class="dashicons dashicons-rest-api" aria-hidden="true"></span>
        <div>
            <p class="tpfw-api-settings-intro-lead"><?php echo esc_html__('This is the check-in API external scanner apps use to validate tickets, timeslot tickets and passes.', 'tickets-passes-for-woocommerce'); ?></p>
            <p class="tpfw-api-settings-intro-sub"><?php echo esc_html__('Turn the API and the built-in scanner page on or off below, and set the colors returned to the scanner for each scan result.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
    </div>

    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><?php echo esc_html__('Enable API', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('An API is how an external app - like the scanner your door staff uses - talks to this site to check tickets in and out. This toggle turns those endpoints on or off; disable it if you don\'t use an external scanner app and the endpoints won\'t be registered at all.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <label class="tpfw-toggle">
                    <input type="checkbox" class="tpfw-api-enable-api" <?php checked($bEnableAPI); ?>>
                    <span class="tpfw-toggle-slider" aria-hidden="true"></span>
                </label>
            </td>
        </tr>
        <tr class="tpfw-api-dependent-row<?php echo esc_attr($bEnableAPI ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Enable built-in scanner', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Turns on the check-in page at /check-in/ - a full-screen camera scanner your door staff open on a phone, with no wp-admin around it. They sign in with a WordPress account that has the Scanner role, and a link to it appears in this plugin\'s menu. Leave it off if you check people in with a third-party scanner app instead; the API above stays available either way.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <label class="tpfw-toggle">
                    <input type="checkbox" class="tpfw-api-enable-scanner" <?php checked($bEnableScanner); ?>>
                    <span class="tpfw-toggle-slider" aria-hidden="true"></span>
                </label>
                <p class="description tpfw-scanner-url<?php echo esc_attr($bEnableScanner ? '' : ' hide'); ?>">
                    <a href="<?php echo esc_url(home_url('/check-in/')); ?>"><?php echo esc_html(home_url('/check-in/')); ?></a>
                </p>
            </td>
        </tr>
        <tr class="tpfw-api-dependent-row<?php echo esc_attr($bEnableAPI ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Successful Check-in (200)', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color the scanner app should show when a ticket, timeslot ticket or pass is successfully checked in.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-status-200-hexcolor regular-text" value="<?php echo esc_attr($sStatus200Hex); ?>">
                    <input type="color" class="tpfw-status-200-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sStatus200Hex); ?>">
                </div>
            </td>
        </tr>
        <tr class="tpfw-api-dependent-row<?php echo esc_attr($bEnableAPI ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Not Valid or Already Used (202)', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color shown when a scan happens outside its valid time window, on cooldown after a previous scan, or after it has already reached its maximum uses.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-status-202-hexcolor regular-text" value="<?php echo esc_attr($sStatus202Hex); ?>">
                    <input type="color" class="tpfw-status-202-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sStatus202Hex); ?>">
                </div>
            </td>
        </tr>
        <tr class="tpfw-api-dependent-row<?php echo esc_attr($bEnableAPI ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Invalid Request (406)', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color shown when the request itself is invalid, e.g. the scanned code doesn\'t match any known ticket, timeslot ticket or pass.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-status-406-hexcolor regular-text" value="<?php echo esc_attr($sStatus406Hex); ?>">
                    <input type="color" class="tpfw-status-406-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sStatus406Hex); ?>">
                </div>
            </td>
        </tr>
    </table>
    <p class="submit">
        <input type="button" class="button button-primary tpfw-admin-api-settings-save" value="<?php echo esc_attr__('Save Settings', 'tickets-passes-for-woocommerce'); ?>">
    </p>
</div>
</div><!-- .wrap opened in print_settings_navigation() -->
