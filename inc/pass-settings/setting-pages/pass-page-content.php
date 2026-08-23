<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
/**
 * Markup for the Pass settings page.
 *
 * Included from TPFW_Pass_Settings with $settingsOptions already loaded. Everything is disabled
 * when the pass product type is switched off in the general settings, so the fields cannot be
 * edited into a state the rest of the plugin never reads.
 */

$bEnablePassProduct = false;
if(isset($settingsOptions['bEnablePassProduct']) && $settingsOptions['bEnablePassProduct'] != "")
{
    $bEnablePassProduct = $settingsOptions['bEnablePassProduct'];
}

$sPassHintText = __('Add a name for each person this pass covers. You can optionally email someone their own copy of the pass.', 'tickets-passes-for-woocommerce');
if(isset($settingsOptions['sPassHintText']) && $settingsOptions['sPassHintText'] != "")
{
    $sPassHintText = $settingsOptions['sPassHintText'];
}

$sProfileUploadPath = 'tpfw/profile-images/';
if(isset($settingsOptions['sProfileUploadPath']) && $settingsOptions['sProfileUploadPath'] != "")
{
    $sProfileUploadPath = $settingsOptions['sProfileUploadPath'];
}

$sColorAccent = '#000000';
if(isset($settingsOptions['sPassColorAccent']) && $settingsOptions['sPassColorAccent'] != "")
{
    $sColorAccent = $settingsOptions['sPassColorAccent'];
}

$sColorText = '#000000';
if(isset($settingsOptions['sPassColorText']) && $settingsOptions['sPassColorText'] != "")
{
    $sColorText = $settingsOptions['sPassColorText'];
}

$sColorBorder = '#000000';
if(isset($settingsOptions['sPassColorBorder']) && $settingsOptions['sPassColorBorder'] != "")
{
    $sColorBorder = $settingsOptions['sPassColorBorder'];
}

$sColorBackground = '#ffffff';
if(isset($settingsOptions['sPassColorBackground']) && $settingsOptions['sPassColorBackground'] != "")
{
    $sColorBackground = $settingsOptions['sPassColorBackground'];
}

$sColorHint = '#646970';
if(isset($settingsOptions['sPassColorHint']) && $settingsOptions['sPassColorHint'] != "")
{
    $sColorHint = $settingsOptions['sPassColorHint'];
}

?>
<div class="tpfw-settings-page tpfw-pass-settings-page">
    <div class="tpfw-pass-settings-intro">
        <span class="dashicons dashicons-tickets-alt" aria-hidden="true"></span>
        <div>
            <p class="tpfw-pass-settings-intro-lead"><?php echo esc_html__('Passes are one long-validity product that covers several people, each with their own name and optional pass copy.', 'tickets-passes-for-woocommerce'); ?></p>
            <p class="tpfw-pass-settings-intro-sub"><?php echo esc_html__('Turn the product type on below, then customize how it looks and behaves for customers.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
    </div>

    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><?php echo esc_html__('Enable Pass Product', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Lets shop admins create long-validity passes, optionally including guest passes for other people.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <label class="tpfw-toggle">
                    <input type="checkbox" class="tpfw-pass-enable" <?php checked($bEnablePassProduct); ?>>
                    <span class="tpfw-toggle-slider" aria-hidden="true"></span>
                </label>
            </td>
        </tr>
        <tr class="tpfw-pass-extra-row<?php echo esc_attr($bEnablePassProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Persons Section Hint Text', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Shown to customers just above the person fields on the pass product page, explaining what to fill in.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <textarea class="tpfw-pass-hint-text" rows="2"><?php echo esc_textarea($sPassHintText); ?></textarea>
            </td>
        </tr>
        <tr class="tpfw-pass-extra-row<?php echo esc_attr($bEnablePassProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Accent Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Used for the "Person" label, the card\'s left border, and focused input fields on the pass product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-pass-color-accent-hexcolor regular-text" value="<?php echo esc_attr($sColorAccent); ?>">
                    <input type="color" class="tpfw-pass-color-accent-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorAccent); ?>">
                </div>
            </td>
        </tr>
        <tr class="tpfw-pass-extra-row<?php echo esc_attr($bEnablePassProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Text Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Main text color used for labels and hint text on the pass product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-pass-color-text-hexcolor regular-text" value="<?php echo esc_attr($sColorText); ?>">
                    <input type="color" class="tpfw-pass-color-text-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorText); ?>">
                </div>
            </td>
        </tr>
        <tr class="tpfw-pass-extra-row<?php echo esc_attr($bEnablePassProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Border Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Used for the card border and the divider line above the email field on the pass product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-pass-color-border-hexcolor regular-text" value="<?php echo esc_attr($sColorBorder); ?>">
                    <input type="color" class="tpfw-pass-color-border-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorBorder); ?>">
                </div>
            </td>
        </tr>
        <tr class="tpfw-pass-extra-row<?php echo esc_attr($bEnablePassProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Background Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Background color of each person\'s card on the pass product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-pass-color-background-hexcolor regular-text" value="<?php echo esc_attr($sColorBackground); ?>">
                    <input type="color" class="tpfw-pass-color-background-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorBackground); ?>">
                </div>
            </td>
        </tr>
        <tr class="tpfw-pass-extra-row<?php echo esc_attr($bEnablePassProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Hint Text Color', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Color of the hint text shown above the person fields on the pass product page.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-color-field">
                    <input type="text" class="tpfw-pass-color-hint-hexcolor regular-text" value="<?php echo esc_attr($sColorHint); ?>">
                    <input type="color" class="tpfw-pass-color-hint-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sColorHint); ?>">
                </div>
            </td>
        </tr>
        <tr class="tpfw-pass-extra-row<?php echo esc_attr($bEnablePassProduct ? '' : ' hide'); ?>">
            <th scope="row"><?php echo esc_html__('Profile Photo Upload Path', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Where pass profile photos are stored on disk, relative to wp-content/uploads. Keep this outside any publicly executable folder.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <div class="tpfw-upload-path-field">
                    <span class="tpfw-upload-path-prefix"><?php echo esc_html(trailingslashit(wp_upload_dir()['basedir'])); ?></span>
                    <input class="tpfw-pass-upload-path" type="text" value="<?php echo esc_attr($sProfileUploadPath); ?>">
                </div>
                <p class="tpfw-upload-path-note">
                    <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                    <?php echo esc_html__('For security, keep this folder outside any publicly executable location and without execution permissions.', 'tickets-passes-for-woocommerce'); ?>
                </p>
            </td>
        </tr>
    </table>
    <p class="submit">
        <input type="button" class="button button-primary tpfw-admin-pass-settings-save" value="<?php echo esc_attr__('Save Settings', 'tickets-passes-for-woocommerce'); ?>">
    </p>
</div>
</div><!-- .wrap opened in print_settings_navigation() -->
