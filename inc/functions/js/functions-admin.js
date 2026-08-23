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