/**
 * Shared script for the General, Ticket, Timeslot Ticket and Pass settings tabs.
 *
 * Everything screen-specific arrives in the localized tpfwParamsSettingsTab object: which
 * fields to post (aFields), which toggle hides which rows, and which colour pickers mirror
 * which hex inputs. Saving reloads on success so the page re-renders from the stored options.
 */
jQuery(document).ready(function()
{
    var oParams = window.tpfwParamsSettingsTab;
    if(!oParams) return;

    // The rows below the enable toggle only mean anything once the type is switched on.
    if(oParams.sEnableSelector && oParams.sExtraRowSelector)
    {
        jQuery(oParams.sEnableSelector).on('change', function()
        {
            jQuery(oParams.sExtraRowSelector).toggleClass('hide', !jQuery(this).is(':checked'));
        });
    }

    // Each colour row is a native colour input plus a hex text field writing the same option -
    // the text field is there so a brand colour can be pasted rather than eyeballed.
    (oParams.aColorRows || []).forEach(function(oRow)
    {
        jQuery(oRow.sPicker).on('change', function() { jQuery(oRow.sHex).val(jQuery(this).val()); });
        jQuery(oRow.sHex).on('change', function() { jQuery(oRow.sPicker).val(jQuery(this).val()); });
    });

    jQuery(oParams.sSaveButton).on('click', function()
    {
        var oThis = jQuery(this);
        var oPage = oThis.closest('.tpfw-settings-page');

        var data = { action: 'tpfw_' + oParams.sAction, security: oParams.aNonces[oParams.sAction] };
        (oParams.aFields || []).forEach(function(oField)
        {
            var oInput = jQuery(oField.sSelector);
            data[oField.sKey] = oField.sType === 'checkbox' ? (oInput.is(':checked') ? 1 : 0) : oInput.val();
        });

        oThis.css('pointer-events', 'none').fadeTo('fast', 0.2);
        oPage.css('pointer-events', 'none').fadeTo('fast', 0.2);

        jQuery.ajax({ url: ajaxurl, data: data, dataType: 'JSON', method: 'POST' })
        .done(function(oResult)
        {
            if(oResult.success == true)
            {
                window.location.reload();
            }
            else
            {
                alert((oResult.data && oResult.data.sMessage) || oParams.translations.sSaveFailed);
            }
        })
        .fail(function()
        {
            alert(oParams.translations.sSaveFailed);
        })
        .always(function()
        {
            oThis.css('pointer-events', 'auto').fadeTo('450', 1);
            oPage.css('pointer-events', 'auto').fadeTo('450', 1);
        });
    });
});
