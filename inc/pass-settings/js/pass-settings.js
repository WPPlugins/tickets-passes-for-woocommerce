jQuery(document).ready(function()
{

    /**
     * Pass settings screen: the enable toggle, the five colour rows, the profile image upload
     * path and the AJAX save. Saving reloads on success so the page re-renders from the
     * stored options.
     */

    // The colour rows and the rest of the panel only mean anything once the type is enabled.
    jQuery('.tpfw-pass-enable').on('change', function()
    {
        jQuery('.tpfw-pass-extra-row').toggleClass('hide', !jQuery(this).is(':checked'));
    });

    // Each colour row is a native colour input plus a hex text field writing the same option -
    // the text field is there so a brand colour can be pasted rather than eyeballed. Five
    // copies of the same two handlers had to be kept in step by hand; one loop over the row
    // keys does it, since the classes are named tpfw-pass-color-<key>-colorpicker/-hexcolor.
    ['accent', 'text', 'border', 'background', 'hint'].forEach(function(sKey)
    {
        var sPicker = '.tpfw-pass-color-' + sKey + '-colorpicker';
        var sHex    = '.tpfw-pass-color-' + sKey + '-hexcolor';

        jQuery(sPicker).on('change', function() { jQuery(sHex).val(jQuery(this).val()); });
        jQuery(sHex).on('change', function() { jQuery(sPicker).val(jQuery(this).val()); });
    });

    jQuery('.tpfw-admin-pass-settings-save').on('click', function()
    {
        var oThis            = jQuery(this);
        var oThisPageContent = jQuery(oThis).closest('.tpfw-settings-page');

        // var, not a bare assignment - this was an implicit global on window.
        var bEnablePassProduct = 0;
        if(jQuery('.tpfw-pass-enable').is(':checked'))
        {
            bEnablePassProduct = 1;
        }

        var data =
        {
            action                  : 'tpfw_ajax_save_tpfw_pass_settings',
            security                : tpfwParamsPassSettings.aNonces.ajax_save_tpfw_pass_settings,
            bEnablePassProduct: bEnablePassProduct,
            sPassHintText     : jQuery('.tpfw-pass-hint-text').val(),
            sProfileUploadPath      : jQuery('.tpfw-pass-upload-path').val(),
            sPassColorAccent    : jQuery('.tpfw-pass-color-accent-hexcolor').val(),
            sPassColorText      : jQuery('.tpfw-pass-color-text-hexcolor').val(),
            sPassColorBorder    : jQuery('.tpfw-pass-color-border-hexcolor').val(),
            sPassColorBackground: jQuery('.tpfw-pass-color-background-hexcolor').val(),
            sPassColorHint      : jQuery('.tpfw-pass-color-hint-hexcolor').val(),
        }

        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThisPageContent).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        jQuery(oThisPageContent).fadeTo('fast', 0.2);

        jQuery.ajax({
            url: ajaxurl,
            data: data,
            dataType: 'JSON',
            method: 'POST',
        })
        .done(function(oResult)
        {
            if(oResult.success == true)
            {
                window.location.reload();
            }
            else
            {
                alert(oResult.data.sMessage || tpfwParamsPassSettings.translations.sSaveFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsPassSettings.translations.sSaveFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisPageContent).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisPageContent).fadeTo('450', 1);
        });
    })
})
