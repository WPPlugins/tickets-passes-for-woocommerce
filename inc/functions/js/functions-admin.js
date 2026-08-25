/**
 * Navigation for the settings tab bar built by TPFW_Functions::get_settings_navigation().
 *
 * The tabs are <button> elements rather than links, so the destination travels in
 * data-attr-href and the jump has to happen here.
 */
jQuery(document).ready(function()
{
    jQuery('.settings_tab_not_active').on('click', function()
    {				
        if(jQuery(this).attr('data-attr-href') != "" && jQuery(this).attr('data-attr-href') != undefined)
        {
            window.location.href = jQuery(this).attr('data-attr-href');
        }
    })
})
/**
 * Reset button on every colour row: the settings screens (.tpfw-color-field) and the QR
 * tabs on the product edit screen (.tpfw-color-control).
 *
 * Delegated and colour-key agnostic: the shipped default travels in data-tpfw-default from
 * the same PHP array the field's own fallback comes from, so this file never learns what
 * any product type's colours are. Both inputs in the row are written, since each screen's
 * own script only syncs them on a user change event.
 */
jQuery(document).on('click', '.tpfw-color-reset', function()
{
    jQuery(this).closest('.tpfw-color-field, .tpfw-color-control').find('input').val(jQuery(this).attr('data-tpfw-default'));
})
