/**
 * General settings screen.
 *
 * Saves the whole panel over AJAX and reloads on success, so the reloaded page renders from
 * the stored options rather than from whatever the form happened to hold.
 */
jQuery(document).ready(function()
{
    jQuery('.tpfw-admin-general-settings-save').on('click', function()
    {
        var oThis            = jQuery(this);
        var oThisPageContent = jQuery(oThis).closest('.tpfw-settings-page');

        // var, not a bare assignment - this was an implicit global on window.
        var bEnableAnalytics = 0;
        if(jQuery('.tpfw-general-enable-analytics').is(':checked'))
        {
            bEnableAnalytics = 1;
        }

        var data =
        {
            action                  : 'tpfw_ajax_save_tpfw_general_settings',
            security                : tpfwParamsSettingsAdmin.aNonces.ajax_save_tpfw_general_settings,
            bEnableAnalytics        : bEnableAnalytics,
            sDateTimeformat         : jQuery('.tpfw-general-datetime-format').val(),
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
                alert(oResult.data.sMessage || tpfwParamsSettingsAdmin.translations.sSaveFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsSettingsAdmin.translations.sSaveFailed);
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
