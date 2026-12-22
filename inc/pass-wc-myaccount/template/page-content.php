<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- this template is include()d inside a class method, so every variable in it is method-scope, not global.
/**
 * The Passes tab on the WooCommerce My Account page.
 *
 * Rendered from TPFW_Pass_WC_MyAccount, so $this is that class and the variables used below
 * ($aUserPasses, $sMyAccountColorStyle, ...) are the ones it sets up before including this file.
 *
 * pass-wc-myaccount.js drives everything interactive here by class name - the photo picker
 * (.select-btn / .remove-btn / .upload-btn), the guest-pass modal and the PDF download - so
 * renaming a class in this template silently disables the matching handler.
 */
// Check-ins per pass on this page, in one read, so a used-up pass shows Used as the scanner
// treats it (same count as get_checkin_usage()). A page holds at most 20 passes.
global $wpdb;
$aPassCheckinCounts = array();
if(!empty($aUserPass))
{
    $aPassIDs = array_pad(array_values(array_unique(wp_list_pluck($aUserPass, 'nano_id'))), 20, '');
    $aPassCheckinCounts = wp_list_pluck($wpdb->get_results($wpdb->prepare(
        'SELECT nano_id_fk, COUNT(*) AS used_count FROM %i WHERE deleted IS NULL AND nano_id_fk IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s) GROUP BY nano_id_fk',
        $wpdb->prefix . 'tpfw_pass_stats', ...array_slice($aPassIDs, 0, 20)
    )), 'used_count', 'nano_id_fk');
    // The page's orders in one read, for the payment check in the card loop below.
    $aOrderIDs = array_values(array_unique(array_filter(array_map('intval', wp_list_pluck($aUserPass, 'order_id')))));
    if($aOrderIDs) { wc_get_orders(array('limit' => -1, 'post__in' => $aOrderIDs)); }
}
?>
<div class="tpfw-pass-myaccount-wrap" style="<?php echo esc_attr($sMyAccountColorStyle); ?>">
<div class="tpfw-pass-page">
    <div class="tpfw-pass-header">
        <h1><?php echo esc_html__("Passes", 'tickets-passes-for-woocommerce'); ?></h1>
        <?php if(!empty($aUserPass)) : ?>
            <p class="tpfw-pass-lede"><?php echo esc_html__('Show the QR code at the door, or download a printable copy.', 'tickets-passes-for-woocommerce'); ?></p>
        <?php endif; ?>
    </div>

    <?php if(empty($aUserPass)) : ?>

        <div class="tpfw-pass-empty">
            <svg class="tpfw-pass-empty__icon" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                <path d="M3 8.5A1.5 1.5 0 0 1 4.5 7h15A1.5 1.5 0 0 1 21 8.5v1.75a1.75 1.75 0 0 0 0 3.5v1.75a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 15.5v-1.75a1.75 1.75 0 0 0 0-3.5V8.5Z"/>
                <path d="M9.5 7v10" stroke-dasharray="2.5 2.5"/>
            </svg>
            <?php if($iPassPage > 1) : // Past the last page (a stale link): the passes are on page 1. ?>
            <p class="tpfw-pass-empty__text"><?php echo esc_html__('There is nothing on this page.', 'tickets-passes-for-woocommerce'); ?></p>
            <a class="tpfw-pass-empty__cta" href="<?php echo esc_url(wc_get_account_endpoint_url('tpfw-pass')); ?>"><?php echo esc_html__('Go to the first page', 'tickets-passes-for-woocommerce'); ?></a>
            <?php else : ?>
            <p class="tpfw-pass-empty__text"><?php echo esc_html__("You don't have any passes yet.", 'tickets-passes-for-woocommerce'); ?></p>
            <?php if(function_exists('wc_get_page_permalink')) : ?>
                <a class="tpfw-pass-empty__cta" href="<?php echo esc_url(wc_get_page_permalink('shop')); ?>"><?php echo esc_html__('Browse passes', 'tickets-passes-for-woocommerce'); ?></a>
            <?php endif; ?>
            <?php endif; ?>
        </div>

    <?php else : ?>

        <ul class="tpfw-pass-grid">
            <?php
                foreach ($aUserPass as $iUserPassKey => $oUserUserPass)
                {
                    $sCustomerName     = $oUserUserPass->firstname . ' ' . $oUserUserPass->lastname;
                    // A deleted product does not void a pass already issued, so the card stays,
                    // named after the order line it was bought on.
                    $oProduct          = wc_get_product($oUserUserPass->product_id);
                    $oPassOrder        = $oProduct ? false : wc_get_order($oUserUserPass->order_id);
                    $oPassOrderItem    = $oPassOrder ? $oPassOrder->get_item($oUserUserPass->order_line_id) : false;
                    $sProductName     = $oProduct ? $oProduct->get_name() : ($oPassOrderItem ? $oPassOrderItem->get_name() : __('Product Not Found', 'tickets-passes-for-woocommerce'));
                    $sDateTimeFormat   = $this->oFunctions->get_datetime_format('datetime');
                    $sValidFrom        = gmdate($sDateTimeFormat, strtotime($oUserUserPass->valid_from));
                    $sValidTo          = $this->oFunctions->format_valid_to($oUserUserPass, $sDateTimeFormat);
                    $sPlaceholderImage = TPFW_PLUGIN_URL . 'images/avatar-placeholder.webp';

                    $sStatusText 		= "";
                    $sStatusModifier	= "";
                    $iUsesLeft          = max(0, (int)$oUserUserPass->max_uses - (int)($aPassCheckinCounts[$oUserUserPass->nano_id] ?? 0));
                    // The row query already filters deleted IS NULL, so a cancelled row never reaches here.
                    if($iUsesLeft === 0)
                    {
                        $sStatusText 		= __('Used', 'tickets-passes-for-woocommerce');
                        $sStatusModifier	= 'used';
                    }
                    else if(strtotime($oUserUserPass->valid_to) < current_time('timestamp'))
                    {
                        $sStatusText 		= __('Expired', 'tickets-passes-for-woocommerce');
                        $sStatusModifier	= 'expired';
                    }
                    else if($this->oFunctions->order_awaits_payment($oUserUserPass->order_id))
                    {
                        $sStatusText 		= __('Awaiting payment', 'tickets-passes-for-woocommerce');
                        $sStatusModifier	= 'pending';
                    }
                    else if(strtotime($oUserUserPass->valid_from) > current_time('timestamp'))
                    {
                        $sStatusText 		= __('Not valid yet', 'tickets-passes-for-woocommerce');
                        $sStatusModifier	= 'pending';
                    }
                    else
                    {
                        $sStatusText 		= __('Active', 'tickets-passes-for-woocommerce');
                        $sStatusModifier	= 'active';
                    }

                    $profileImageType = $oUserUserPass->profile_image_type ?? '';
                    $sAvatarSrc        = !empty($profileImageType) ? $this->oFunctions->get_file_url('profile', $oUserUserPass->nano_id, $profileImageType) : $sPlaceholderImage;
                    ?>
                    <li class="pass-container tpfw-pass-card" data-attr-rowid="<?php echo esc_attr($oUserUserPass->id);?>" data-attr-nanoid="<?php echo esc_attr($oUserUserPass->nano_id);?>">
                        <div class="tpfw-pass-card-stub">
                            <div class="tpfw-pass-card-qr">
                                <?php $bQRReady = file_exists($this->oFunctions->get_qr_upload_dir() . $oUserUserPass->nano_id . '.webp'); // The PDF prints the QR, so no file means no Download either. ?>
                                <?php if($bQRReady) : ?>
                                <?php /* translators: %s: name of the product the QR code belongs to. */ ?>
                                <img src="<?php echo esc_url($this->oFunctions->get_file_url('qr', $oUserUserPass->nano_id, 'webp', true)); ?>" alt="<?php echo esc_attr(sprintf(__('QR code for %s', 'tickets-passes-for-woocommerce'), $sProductName)); ?>" width="112" height="112">
                                <?php else : ?>
                                <span class="tpfw-qr-missing"><?php echo esc_html__('QR code not ready yet', 'tickets-passes-for-woocommerce'); ?></span>
                                <?php endif; ?>
                            </div>
                            <span class="tpfw-status-pill tpfw-status-pill--<?php echo esc_attr($sStatusModifier); ?>"><?php echo esc_html($sStatusText); ?></span>
                        </div>

                        <div class="tpfw-pass-card-divider" aria-hidden="true"></div>

                        <div class="tpfw-pass-card-body">
                            <div class="tpfw-pass-card-top">
                                <div class="pass-image">
                                    <img src="<?php echo esc_url($sAvatarSrc); ?>" alt="" width="40" height="40">
                                </div>
                                <div class="tpfw-pass-card-top-text">
                                    <span class="variation-name"><?php echo esc_html($sProductName); ?></span>
                                    <span class="customer-name"><?php echo esc_html($sCustomerName); ?></span>
                                </div>
                            </div>

                            <dl class="tpfw-valid-dates">
                                <div class="valid-from">
                                    <dt><?php echo esc_html__('Valid from', 'tickets-passes-for-woocommerce'); ?></dt>
                                    <dd><?php echo esc_html($sValidFrom); ?></dd>
                                </div>
                                <div class="valid-to">
                                    <dt><?php echo esc_html__('Valid to', 'tickets-passes-for-woocommerce'); ?></dt>
                                    <dd><?php echo esc_html($sValidTo); ?></dd>
                                </div>
                                <div class="uses-left">
                                    <dt><?php echo esc_html__('Uses left', 'tickets-passes-for-woocommerce'); ?></dt>
                                    <dd><?php echo esc_html($iUsesLeft); ?></dd>
                                </div>
                            </dl>

                            <?php $sProductNote = $this->oFunctions->get_product_note($oUserUserPass->product_id); ?>
                            <?php if($sProductNote != '') : ?>
                                <p class="tpfw-pass-card-note"><?php echo nl2br(esc_html($sProductNote)); ?></p>
                            <?php endif; ?>

                            <div class="tpfw-pass-card-actions">
                                <?php
                                    if(get_post_meta($oUserUserPass->product_id, '_tpfw_pass_profile_image_upload_enable', true) == 'yes' && empty($profileImageType) && (class_exists('Imagick') || function_exists('imagewebp')))
                                    {
                                        ?>
                                            <button type="button" class="select-btn">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                                    <path d="M4 8.5A1.5 1.5 0 0 1 5.5 7h1.6l1-1.8A1 1 0 0 1 9 4.7h6a1 1 0 0 1 .9.5l1 1.8h1.6A1.5 1.5 0 0 1 20 8.5v9A1.5 1.5 0 0 1 18.5 19h-13A1.5 1.5 0 0 1 4 17.5v-9Z"/>
                                                    <circle cx="12" cy="13" r="3.2"/>
                                                </svg>
                                                <?php echo esc_html__('Add Profile Photo', 'tickets-passes-for-woocommerce'); ?>
                                            </button>
                                            <button type="button" style="display: none;" class="remove-btn"><?php echo esc_html__('Cancel', 'tickets-passes-for-woocommerce'); ?></button>
                                            <button type="button" style="display: none;" class="upload-btn"><?php echo esc_html__('Save Photo', 'tickets-passes-for-woocommerce'); ?></button>
                                            <input type="file" class="fileinput-image" accept="image/jpeg, image/png, image/jpg, image/webp" data-max-bytes="<?php echo esc_attr($this->get_profile_image_max_mb($oUserUserPass->product_id) * 1024 * 1024); ?>" style="display: none;">
                                        <?php
                                    }
                                ?>
                                <?php
                                    // Only when the product actually grants some: with a quantity of 0 the button
                                    // could only ever answer with an error. An expired pass cannot hand out guest passes either.
                                    if($sStatusModifier !== 'expired' && get_post_meta($oUserUserPass->product_id, '_tpfw_pass_guest_pass_enable', true) == 'yes' && (int) get_post_meta($oUserUserPass->product_id, '_tpfw_pass_guest_pass_quantity', true) > 0)
                                    {
                                        ?>
                                            <button type="button" class="guesspass-btn">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                                    <circle cx="9" cy="8.5" r="2.6"/>
                                                    <path d="M3.8 18c.5-3 2.6-4.7 5.2-4.7s4.7 1.7 5.2 4.7"/>
                                                    <path d="M15.8 7.5a2.4 2.4 0 1 1 0 4.8M18.6 18c-.4-2.3-1.6-3.8-3.4-4.4"/>
                                                </svg>
                                                <?php echo esc_html__('Guest Pass', 'tickets-passes-for-woocommerce'); ?>
                                            </button>
                                            <?php
                                    }
                                ?>
                                <?php
                                    if($bQRReady && extension_loaded('mbstring'))
                                    {
                                        ?>
                                            <button type="button" class="download-pass-pdf-btn">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                    <path d="M12 4v11m0 0 4-4m-4 4-4-4M5 19h14"/>
                                                </svg>
                                                <?php echo esc_html__('Download', 'tickets-passes-for-woocommerce'); ?>
                                            </button>
                                        <?php
                                    }
                                ?>
                            </div>
                        </div>
                    </li>
                <?php
                }
            ?>
        </ul>
		<?php if($iPassPage > 1 || $bMorePasses) : ?>
		<nav class="woocommerce-pagination" aria-label="<?php echo esc_attr__('Pass pages', 'tickets-passes-for-woocommerce'); ?>">
			<?php if($iPassPage > 1) : ?><a href="<?php echo esc_url(add_query_arg('tpfw_pass_page', $iPassPage - 1, wc_get_account_endpoint_url('tpfw-pass'))); ?>"><?php echo esc_html__('Previous', 'tickets-passes-for-woocommerce'); ?></a><?php endif; ?>
			<?php /* translators: %d: page number. */ ?>
			<span><?php echo esc_html(sprintf(__('Page %d', 'tickets-passes-for-woocommerce'), $iPassPage)); ?></span>
			<?php if($bMorePasses) : ?><a href="<?php echo esc_url(add_query_arg('tpfw_pass_page', $iPassPage + 1, wc_get_account_endpoint_url('tpfw-pass'))); ?>"><?php echo esc_html__('Next', 'tickets-passes-for-woocommerce'); ?></a><?php endif; ?>
		</nav>
		<?php endif; ?>

    <?php endif; ?>
</div>

<div class="tpfw-modal-guest-wrapper">
    <div class="tpfw-modal-guest" role="dialog" aria-modal="true" aria-labelledby="tpfw-modal-guest-title" tabindex="-1">
        <button type="button" class="tpfw-modal-guest-close" aria-label="<?php echo esc_attr__('Close', 'tickets-passes-for-woocommerce'); ?>">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                <path d="M5 5l14 14M19 5 5 19"/>
            </svg>
        </button>
        <div class="tpfw-modal-guest-top">
            <span class="tpfw-modal-guest-title" id="tpfw-modal-guest-title"><?php echo esc_html__('Guest Pass', 'tickets-passes-for-woocommerce'); ?></span>
            <p class="tpfw-modal-guest-subtitle"><?php echo esc_html__('Scan one of these codes at check-in.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
        <div class="tpfw-modal-tabs-header" role="tablist"></div>
        <div class="tpfw-modal-tabs-content"></div>
    </div>
</div>
</div><!-- .tpfw-pass-myaccount-wrap -->
