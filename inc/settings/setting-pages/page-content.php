<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- this template is include()d inside a class method, so every variable in it is method-scope, not global.
/**
 * Markup for the General settings page.
 *
 * Included from TPFW_Settings with $settingsOptions already loaded. The switches here decide which
 * product types and dashboards exist at all, which is why every other settings page reads the
 * same option array before rendering.
 */

$bEnableAnalytics = false;
if(isset($settingsOptions['bEnableAnalytics']) && $settingsOptions['bEnableAnalytics'] != "")
{
    $bEnableAnalytics = $settingsOptions['bEnableAnalytics'];
}

$sDateTimeFormat = $this->oFunctions->get_datetime_format('datetime');

?>
<div class="tpfw-settings-page">
    <div class="tpfw-general-settings-intro">
        <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
        <div>
            <p class="tpfw-general-settings-intro-lead"><?php echo esc_html__('General settings for the Tickets & Passes plugin.', 'tickets-passes-for-woocommerce'); ?></p>
            <p class="tpfw-general-settings-intro-sub"><?php echo esc_html__('These apply across your whole store.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
    </div>

    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><label for="tpfw-general-datetime-format"><?php echo esc_html__('Display Date Format', 'tickets-passes-for-woocommerce'); ?></label> <?php echo wp_kses_post(wc_help_tip(__('Controls how dates and times are displayed across the plugin\'s dashboards and customer-facing pages.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <select id="tpfw-general-datetime-format" class="tpfw-general-datetime-format">
                    <optgroup label="">
                        <option <?php selected($sDateTimeFormat, 'Y-m-d H:i:s'); ?> value="Y-m-d H:i:s">Y-m-d H:i:s</option>
                        <option <?php selected($sDateTimeFormat, 'Y-m-d H:i'); ?> value="Y-m-d H:i">Y-m-d H:i</option>
                        <option <?php selected($sDateTimeFormat, 'd-m-Y H:i:s'); ?> value="d-m-Y H:i:s">d-m-Y H:i:s</option>
                        <option <?php selected($sDateTimeFormat, 'd-m-Y H:i'); ?> value="d-m-Y H:i">d-m-Y H:i</option>
                    </optgroup>
                    <optgroup label="">
                        <option <?php selected($sDateTimeFormat, 'Y.m.d H:i:s'); ?> value="Y.m.d H:i:s">Y.m.d H:i:s</option>
                        <option <?php selected($sDateTimeFormat, 'Y.m.d H:i'); ?> value="Y.m.d H:i">Y.m.d H:i</option>
                        <option <?php selected($sDateTimeFormat, 'd.m.Y H:i:s'); ?> value="d.m.Y H:i:s">d.m.Y H:i:s</option>
                        <option <?php selected($sDateTimeFormat, 'd.m.Y H:i'); ?> value="d.m.Y H:i">d.m.Y H:i</option>
                    </optgroup>
                    <optgroup label="">
                        <option <?php selected($sDateTimeFormat, 'Y/m/d H:i:s'); ?> value="Y/m/d H:i:s">Y/m/d H:i:s</option>
                        <option <?php selected($sDateTimeFormat, 'Y/m/d H:i'); ?> value="Y/m/d H:i">Y/m/d H:i</option>
                        <option <?php selected($sDateTimeFormat, 'd/m/Y H:i:s'); ?> value="d/m/Y H:i:s">d/m/Y H:i:s</option>
                        <option <?php selected($sDateTimeFormat, 'd/m/Y H:i'); ?> value="d/m/Y H:i">d/m/Y H:i</option>
                    </optgroup>
                </select>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php echo esc_html__('Enable Analytics Dashboard', 'tickets-passes-for-woocommerce'); ?> <?php echo wp_kses_post(wc_help_tip(__('Adds a dashboard showing check-in and sales statistics for tickets, timeslot tickets and passes.', 'tickets-passes-for-woocommerce'))); ?></th>
            <td>
                <label class="tpfw-toggle">
                    <input type="checkbox" class="tpfw-general-enable-analytics" <?php checked($bEnableAnalytics); ?>>
                    <span class="tpfw-toggle-slider" aria-hidden="true"></span>
                </label>
            </td>
        </tr>
    </table>
    <p class="submit">
        <input type="button" class="button button-primary tpfw-admin-general-settings-save" value="<?php echo esc_attr__('Save Settings', 'tickets-passes-for-woocommerce'); ?>">
    </p>

    <?php
    // Nothing on this panel is a setting and nothing here is required. QR codes, PDFs and pass
    // photos are already served through the plugin, which checks the caller every time, from a
    // folder with a random name. This is the optional second lock, and it is shown here because
    // readme.txt is a wordpress.org page that nobody running the plugin ever opens.
    $aServerRule = $this->oFunctions->get_private_files_server_rule();
    ?>
    <div class="tpfw-server-rule">
        <h2><?php echo esc_html__('Private file protection', 'tickets-passes-for-woocommerce'); ?></h2>

        <?php if($aServerRule['sKind'] === 'apache') : ?>

            <p class="tpfw-server-rule-ok">
                <span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
                <?php echo esc_html__('Nothing to do. Your server reads .htaccess, and the plugin writes one into its upload folder that denies direct access.', 'tickets-passes-for-woocommerce'); ?>
            </p>

        <?php else : ?>

            <p>
                <?php echo esc_html__('Your ticket QR codes, PDFs and pass photos are already private: they are served through the plugin, which checks on every request that the caller is allowed to see them, and they live in a folder with a random name. Everything works as it is.', 'tickets-passes-for-woocommerce'); ?>
            </p>
            <p>
                <?php
                if($aServerRule['sKind'] === 'unknown')
                {
                    echo esc_html__('This server did not identify itself, so one of the two rules below may apply. Apache and LiteSpeed need nothing - they read the .htaccess the plugin already writes.', 'tickets-passes-for-woocommerce');
                }
                else
                {
                    printf(
                        /* translators: 1: server name, e.g. nginx. 2: config file name, e.g. nginx.conf. */
                        esc_html__('%1$s ignores .htaccess files, so if you want a second lock on the door, add this to %2$s and reload the server. Click the box to select it.', 'tickets-passes-for-woocommerce'),
                        esc_html($aServerRule['sKind'] === 'nginx' ? 'nginx' : 'IIS'),
                        esc_html($aServerRule['sFile'])
                    );
                }
                ?>
            </p>

            <?php
            $aShow = ($aServerRule['sKind'] === 'unknown')
                ? array(
                    'nginx' => $this->oFunctions->get_private_files_server_rule('nginx'),
                    'IIS'   => $this->oFunctions->get_private_files_server_rule('Microsoft-IIS'),
                )
                : array(($aServerRule['sKind'] === 'nginx' ? 'nginx' : 'IIS') => $aServerRule);

            foreach($aShow as $sLabel => $aRule) :
            ?>
                <p class="tpfw-server-rule-row">
                    <label for="tpfw-server-rule-<?php echo esc_attr(strtolower($sLabel)); ?>"><?php echo esc_html($sLabel); ?></label>
                    <input type="text" readonly class="tpfw-server-rule-snippet large-text code"
                        id="tpfw-server-rule-<?php echo esc_attr(strtolower($sLabel)); ?>"
                        value="<?php echo esc_attr($aRule['sSnippet']); ?>">
                </p>
            <?php endforeach; ?>

            <p class="description">
                <?php echo esc_html__('It blocks direct links to the plugin\'s upload folder only - not the rest of your media library, and not the plugin\'s own file route, which is what the links in your customers\' emails use.', 'tickets-passes-for-woocommerce'); ?>
            </p>

        <?php endif; ?>
    </div>
</div>
</div><!-- .wrap opened in print_settings_navigation() -->
