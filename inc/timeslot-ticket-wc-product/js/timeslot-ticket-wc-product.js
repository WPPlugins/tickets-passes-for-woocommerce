/**
 * The Timeslot Ticket panel on the WooCommerce product edit screen.
 *
 * Most of this file is the timeslot table. A timeslot product sells entry to a specific window,
 * and those windows are edited as rows that can be added, deleted and - for a recurring rule -
 * expanded into the individual timeslots it generates. Rows are cloned from hidden templates in
 * the markup rather than built in JS, so the fields stay defined in one place, in PHP.
 *
 * The rest is the QR design section, which works the same way as the one on the Ticket and Pass
 * panels: colour rows, a live preview card and a server-rendered QR preview.
 */
jQuery(document).ready(function()
{

    let aTranslations       = tpfwParamsTimeslotTicketWcProduct.aTranslations
    let oDatepickerLocale   = tpfwParamsTimeslotTicketWcProduct.aDatepickerLocale

    /**
     * Renumbers every timeslot row's field names so they post as one contiguous array.
     *
     * The rows carry their index inside the field name (timeslots[3][start]), so deleting or
     * inserting a row anywhere in the table leaves a gap or a collision unless every row is
     * relabelled afterwards. Hence the call at the end of every add and delete path.
     *
     * @returns {void}
     */
    function relabel_timeslot_rows()
    {
        let count = 1;
        jQuery('.timeslot-row-wrapper .row').each(function()
        {
            if(jQuery(this).hasClass('timeslot-row'))
            {
                jQuery(this).find('.timeslot-start').attr("name", 'timeslots['+count+'][start]')
                jQuery(this).find('.timeslot-end').attr("name", 'timeslots['+count+'][end]')
                jQuery(this).find('.timeslot-qty').attr("name", 'timeslots['+count+'][qty]')                        
                jQuery(this).find('.timeslot-id').attr("name", 'timeslots['+count+'][id]')                        
                jQuery(this).find('.timeslot-recurring-id').attr("name", 'timeslots['+count+'][recurring-id]')                        
            }
            else if(jQuery(this).hasClass('timeslot-row-recurring'))
            {
                jQuery(this).find('.timeslot-recurring-weekday').attr("name", 'timeslots['+count+'][weekday]')
                jQuery(this).find('.timeslot-recurring-time-start').attr("name", 'timeslots['+count+'][time-start]')
                jQuery(this).find('.timeslot-recurring-time-end').attr("name", 'timeslots['+count+'][time-end]')                        
                jQuery(this).find('.timeslot-recurring-week-number-start').attr("name", 'timeslots['+count+'][week-number-start]')                        
                jQuery(this).find('.timeslot-recurring-week-number-end').attr("name", 'timeslots['+count+'][week-number-end]')                        
                jQuery(this).find('.timeslot-recurring-qty').attr("name", 'timeslots['+count+'][qty]')                        
                jQuery(this).find('.timeslot-recurring-id').attr("name", 'timeslots['+count+'][id]')      
            }
            count++;
        })
    }

    /**
     * Formats a Date as the 'Y-m-d H:i:s' string the hidden field submits and MySQL stores.
     *
     * Built by hand from the local getters rather than through toISOString(), which would
     * convert to UTC and shift every timeslot by the site's offset.
     *
     * @param {Date} oDate The date to format.
     * @returns {string} 'YYYY-MM-DD HH:MM:00' in local time.
     */
    function tpfwFormatTimeslotStorageValue(oDate)
    {
        let fnPad = function(iNum) { return (iNum < 10 ? '0' : '') + iNum; }
        return oDate.getFullYear() + '-' + fnPad(oDate.getMonth() + 1) + '-' + fnPad(oDate.getDate()) + ' ' + fnPad(oDate.getHours()) + ':' + fnPad(oDate.getMinutes()) + ':00';
    }

    /**
     * Reads a stored 'Y-m-d H:i:s' value back into a Date.
     *
     * @param {string} sValue Stored value, or an empty string for a row with no date yet.
     * @returns {Date|null} Null for an empty or unparseable value.
     */
    function tpfwParseTimeslotStorageValue(sValue)
    {
        if(!sValue) return null;
        let oDate = new Date(sValue.replace(' ', 'T'));
        return isNaN(oDate.getTime()) ? null : oDate;
    }

    /**
     * Attaches the Start and End date pickers to one timeslot row.
     *
     * A native datetime-local control can't be given a border or a redesigned popup - it's the
     * browser's own OS-level chrome, not stylable via CSS. So Start and End are each a readonly
     * text field (".timeslot-*-picker", what the admin sees and clicks) paired with a hidden
     * field (".timeslot-*", what actually submits) driven by air-datepicker, the same library the
     * frontend single-product picker already uses. Readonly also closes off typing an
     * out-of-range value directly, which a bare min="" attribute never fully did.
     *
     * End can never precede Start: the End picker's minimum follows whatever Start is set to, and
     * an End already selected before that point is dragged forward with it.
     *
     * @param {Element|jQuery} elRow    The timeslot row.
     * @param {boolean} bIsNewRow True only for a row the admin just added in this session (the
     *        "Add Timeslot" and manual-add flows). Only those get a minDate of "now", so
     *        resubmitting a product that already has past timeslots on it is never blocked.
     * @returns {void}
     */
    /**
     * Scrolls a just-opened picker into view.
     *
     * air-datepicker only ever opens downwards, so on a Product Data box sitting at the bottom of
     * the edit screen the popup starts below the fold. It is rendered into <body>, which grows the
     * document, so bringing it into view is all that is needed.
     *
     * @param {AirDatepicker} oPicker   The picker that was just shown.
     * @param {boolean}        bFinished True once the show transition has completed.
     * @returns {void}
     */
    function tpfwKeepDatepickerOnScreen(oPicker, bFinished)
    {
        if(!bFinished || !oPicker || !oPicker.$datepicker) return;

        let oRect = oPicker.$datepicker.getBoundingClientRect();
        if(oRect.bottom > window.innerHeight || oRect.top < 0)
        {
            oPicker.$datepicker.scrollIntoView({block: 'nearest', behavior: 'smooth'});
        }
    }


    function tpfwInitTimeslotDatePicker(elRow, bIsNewRow)
    {
        let elRowJQ       = jQuery(elRow);
        let elStartPicker = elRowJQ.find('.timeslot-start-picker');
        let elStartHidden = elRowJQ.find('.timeslot-start');
        let elEndPicker   = elRowJQ.find('.timeslot-end-picker');
        let elEndHidden   = elRowJQ.find('.timeslot-end');

        // Rows are re-scanned after every add and after the children of a recurring rule are
        // loaded, so skip anything already carrying a picker instead of stacking a second one.
        if(elStartPicker.length < 1 || elEndPicker.length < 1 || elStartPicker.data('tpfwAirDatepicker')) return;

        let oStartDate = tpfwParseTimeslotStorageValue(elStartHidden.val());
        let oEndDate   = tpfwParseTimeslotStorageValue(elEndHidden.val());

        let oEndPicker = new AirDatepicker(elEndPicker[0],
        {
            // The Product Data metabox and its panel-wrap are both overflow:hidden, so a picker
            // rendered next to its input gets clipped whenever the box is the last one on the
            // page. Rendering into <body> lets it position freely and grow the document instead.
            container     : document.body,
            onShow        : function(bFinished) { tpfwKeepDatepickerOnScreen(oEndPicker, bFinished); },
            locale        : oDatepickerLocale,
            timepicker    : true,
            dateFormat    : 'dd MMM yyyy',
            timeFormat    : 'HH:mm',
            selectedDates : oEndDate ? [oEndDate] : undefined,
            minDate       : oStartDate || undefined,
            onSelect({date})
            {
                if(!date) return;
                elEndHidden.val(tpfwFormatTimeslotStorageValue(date)).trigger('change');
            }
        });
        elEndPicker.data('tpfwAirDatepicker', oEndPicker);

        let oStartPicker = new AirDatepicker(elStartPicker[0],
        {
            // The Product Data metabox and its panel-wrap are both overflow:hidden, so a picker
            // rendered next to its input gets clipped whenever the box is the last one on the
            // page. Rendering into <body> lets it position freely and grow the document instead.
            container     : document.body,
            onShow        : function(bFinished) { tpfwKeepDatepickerOnScreen(oStartPicker, bFinished); },
            locale        : oDatepickerLocale,
            timepicker    : true,
            dateFormat    : 'dd MMM yyyy',
            timeFormat    : 'HH:mm',
            selectedDates : oStartDate ? [oStartDate] : undefined,
            minDate       : bIsNewRow ? new Date() : undefined,
            onSelect({date})
            {
                if(!date) return;
                elStartHidden.val(tpfwFormatTimeslotStorageValue(date)).trigger('change');

                // Keep End at or after Start, and drag an already-chosen End forward if the new
                // Start has overtaken it.
                oEndPicker.update({minDate: date});
                let aEndSelected = oEndPicker.selectedDates;
                if(aEndSelected && aEndSelected.length && aEndSelected[0] < date)
                {
                    oEndPicker.selectDate(date);
                    elEndHidden.val(tpfwFormatTimeslotStorageValue(date)).trigger('change');
                }
            }
        });
        elStartPicker.data('tpfwAirDatepicker', oStartPicker);
    }

    // Existing rows, i.e. timeslots already saved on this product - false, so their pickers are
    // not given a "not before now" minimum they would already violate.
    jQuery('.timeslot-row-wrapper .timeslot-row').each(function()
    {
        tpfwInitTimeslotDatePicker(this, false);
    })

    // Adds an extra one-off timeslot underneath a recurring rule, for the case where the rule
    // covers most of the schedule but one date needs a slot it would not have generated.
    jQuery(document).on('click', '.timeslot-action-manual-add-timeslot-tickets', function()
    {
        let elChildWrapper = jQuery(this).closest('.recurring-timeslot-children-wrapper');
        jQuery(elChildWrapper).find('.recurring-timeslot-children-text').remove();                        
        let elTemplate          = jQuery('.timeslot-row-template').first();
        let elTemplateClonedRow = jQuery(elTemplate).clone();
        jQuery(elTemplateClonedRow).removeClass('timeslot-row-template').removeClass('template').addClass('timeslot-row')                                                                        
        jQuery(elTemplateClonedRow).find('.timeslot-recurring-id').val(jQuery(this).attr('data-attr-reccuring-parent-id')).trigger('change');
        jQuery(elTemplateClonedRow).insertBefore(jQuery(elChildWrapper).find('.timeslot-action-manual-add-timeslot-tickets'));
        jQuery(elChildWrapper).find('input').attr('disabled', false);
        // "Used" is a running count the server maintains - shown, never edited.
        jQuery(elChildWrapper).find('.timeslot-current-used').attr('disabled', true);
        tpfwInitTimeslotDatePicker(elTemplateClonedRow, true);
        relabel_timeslot_rows()
    })
    


    // Generates a recurring rule's timeslots now rather than waiting for the scheduled job that
    // normally rolls them forward - used when the rule has just been edited and the shop owner
    // wants to see and adjust what it produces before saving the product.
    jQuery(document).on('click', '.timeslot-action-force-create', function()
    {
        var oThis       = jQuery(this);
        var oThisRow    = jQuery(oThis).closest('.row');

        // An unsaved rule has no id yet, so there is nothing for the server to expand.
        if(jQuery(oThisRow).find('.timeslot-recurring-id').val() == "" || jQuery(oThisRow).find('.timeslot-recurring-id').val() == undefined)
        {
            return;
        }

        var data = {
            action: 'tpfw_ajax_force_recurring_timeslot_children',
            security: tpfwParamsTimeslotTicketWcProduct.aNonces.ajax_force_recurring_timeslot_children,
            recurring_timeslot_id: jQuery(oThisRow).find('.timeslot-recurring-id').val(),
        }

        jQuery(oThisRow).css('pointer-events', 'none');
        jQuery(oThisRow).fadeTo('fast', 0.2);
        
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
                // Drop whatever list was on screen and re-open it, so the newly created
                // timeslots are shown rather than the pre-expansion state.
                jQuery('.recurring-timeslot-children-wrapper').remove();
                jQuery(oThisRow).find('.timeslot-action-see-children').trigger('click');
            }
            else
            {
                alert(oResult.data.sMessage || aTranslations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(aTranslations.sActionFailed);
        })
        .always(function()
        {
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThisRow).fadeTo('450', 1);
        });                        
    })


    
    // Opens the Timeslot Tickets dashboard filtered to this row, in a new tab so the half-edited
    // product is not navigated away from. A row is either a plain timeslot or a recurring rule,
    // so whichever id it carries is the one to search on.
    jQuery(document).on('click', '.timeslot-action-see-tickets',function()
    {
        let sTimeslotID = "";
        if(jQuery(this).closest('.row').find('.timeslot-id').val() != "" && jQuery(this).closest('.row').find('.timeslot-id').val() != undefined)
        {
            sTimeslotID = jQuery(this).closest('.row').find('.timeslot-id').val();
        }
        else if(jQuery(this).closest('.row').find('.timeslot-recurring-id').val() != "" && jQuery(this).closest('.row').find('.timeslot-recurring-id').val() != undefined)
        {
            sTimeslotID = jQuery(this).closest('.row').find('.timeslot-recurring-id').val();                                
        }
        if(sTimeslotID == "" || sTimeslotID == undefined) return;
        let sURL = tpfwParamsTimeslotTicketWcProduct.sSiteURL+"/wp-admin/admin.php?page=tpfw-timeslot-tickets&s="+sTimeslotID;
        if(sURL == "" || sTimeslotID == sURL) return;
                                    
        window.open(sURL, '_blank').focus();                            
    })
    

        
    // Expands a recurring rule into the timeslots it has generated, fetched on demand - a rule
    // running weekly for a year is several hundred rows nobody wants rendered with the page.
    // Only one rule is ever expanded at a time, so opening one collapses any other.
    jQuery(document).on('click', '.timeslot-action-see-children', function()
    {
        var oThis       = jQuery(this);
        var oThisRow    = jQuery(oThis).closest('.row');

        // An unsaved rule has generated nothing yet.
        if(jQuery(oThisRow).find('.timeslot-recurring-id').val() == "" || jQuery(oThisRow).find('.timeslot-recurring-id').val() == undefined)
        {
            return;
        }

        var data = {
            action: 'tpfw_ajax_get_recurring_timeslot_children',
            security: tpfwParamsTimeslotTicketWcProduct.aNonces.ajax_get_recurring_timeslot_children,
            recurring_timeslot_id: jQuery(oThisRow).find('.timeslot-recurring-id').val(),
        }
                                                            
        jQuery(oThisRow).css('pointer-events', 'none');
        jQuery(oThisRow).fadeTo('fast', 0.2);
        
        jQuery.ajax({
            url: ajaxurl,
            data: data,
            dataType: 'JSON',
            method: 'POST',
        })
        .done(function(oResult)
        {                      
            jQuery('.timeslot-action-hide-children').hide();       
            jQuery('.timeslot-action-see-children').show();       
            jQuery(oThisRow).find('.timeslot-action-see-children').hide();
            jQuery(oThisRow).find('.timeslot-action-hide-children').show();
            if(oResult.success == true)
            {
                jQuery('.recurring-timeslot-children-wrapper').remove();
                // Nested inside the recurring row (its parent, flex-wrapped) rather than
                // inserted as a sibling after it - these timeslots are children of that
                // recurring rule, not unrelated rows next to it.
                let elChildrenWrapper = jQuery(oResult.data.sHTMLContent).hide().appendTo(oThisRow);
                jQuery(elChildrenWrapper).find('.timeslot-row').each(function()
                {
                    tpfwInitTimeslotDatePicker(this, false);
                })
                relabel_timeslot_rows()
                jQuery(elChildrenWrapper).slideDown(300);
            }
            else
            {
                // Put the button back, or the row is left offering to hide a list that never
                // opened.
                jQuery(oThisRow).find('.timeslot-action-see-children').show();
                jQuery(oThisRow).find('.timeslot-action-hide-children').hide();
                alert(oResult.data.sMessage || aTranslations.sActionFailed);
            }
        })
        .fail(function()
        {
            jQuery(oThisRow).find('.timeslot-action-see-children').show();
            jQuery(oThisRow).find('.timeslot-action-hide-children').hide();
            alert(aTranslations.sActionFailed);
        })
        .always(function()
        {
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThisRow).fadeTo('450', 1);
        });
    })
                


    // Collapses the expanded rule. The rows are removed, not just hidden, so they are re-fetched
    // fresh next time rather than showing a stale copy.
    if(jQuery('.timeslot-action-hide-children').length >= 1)
    {
        jQuery('.timeslot-action-hide-children').on('click', function()
        {
            jQuery('.recurring-timeslot-children-wrapper').slideUp(300, function()
            {
                jQuery(this).remove();
            });
            jQuery('.timeslot-action-see-children').show();
            jQuery('.timeslot-action-hide-children').hide();
        })
    }
    
    

    // Recurring and one-off timeslots are edited with different rows, so the two Add buttons are
    // mutually exclusive - the product is either on a schedule or it is a list of fixed dates.
    jQuery('#_tpfw_timeslot_ticket_recurring_enable').on('change', function()
    {
        if(jQuery('#_tpfw_timeslot_ticket_recurring_enable').is(':checked'))
        {                                                                     
            jQuery('#_tpfw_timeslot_ticket_recurring_future').closest('p').removeClass('hide')        
            jQuery('.timeslot-action-add').hide();
            jQuery('.timeslot-recurring-action-add').show()
        }
        else
        {                                                                    
            jQuery('#_tpfw_timeslot_ticket_recurring_future').closest('p').addClass('hide')                                                    
            jQuery('.timeslot-action-add').show();
            jQuery('.timeslot-recurring-action-add').hide()
        }
    })


    // Both ends of the sales window are hidden until it is switched on.
    jQuery('#_tpfw_timeslot_sales_timespan_enable').on('change', function()
    {
        if(jQuery('#_tpfw_timeslot_sales_timespan_enable').is(':checked'))
        {                                                                     
            jQuery('#_tpfw_timeslot_sales_timespan_start').closest('p').removeClass('hide')                                    
            jQuery('#_tpfw_timeslot_sales_timespan_end').closest('p').removeClass('hide')                                                                      
        }
        else
        {                                                                    
            jQuery('#_tpfw_timeslot_sales_timespan_start').closest('p').addClass('hide')                                                                                
            jQuery('#_tpfw_timeslot_sales_timespan_end').closest('p').addClass('hide')                                                                                                                                                            
        }
    })



    // Reservations hold a seat while the customer is still in checkout. The durations and the
    // two "which order status releases the hold" settings only apply when that is switched on.
    jQuery('#_tpfw_timeslot_ticket_reservation_enable').on('change', function()
    {
        if(jQuery('#_tpfw_timeslot_ticket_reservation_enable').is(':checked'))
        {                                            
            jQuery('#_tpfw_timeslot_ticket_reservation_duration').closest('p').removeClass('hide')
            jQuery('#_tpfw_timeslot_ticket_reservation_order_duration').closest('p').removeClass('hide')
            jQuery('#_tpfw_timeslot_ticket_reservation_status_delete').closest('p').removeClass('hide')
            jQuery('#_tpfw_timeslot_ticket_orderline_status_delete').closest('p').removeClass('hide')
        }
        else
        {                                                                    
            jQuery('#_tpfw_timeslot_ticket_reservation_duration').closest('p').addClass('hide')                        
            jQuery('#_tpfw_timeslot_ticket_reservation_order_duration').closest('p').addClass('hide')                        
            jQuery('#_tpfw_timeslot_ticket_reservation_status_delete').closest('p').addClass('hide')                        
            jQuery('#_tpfw_timeslot_ticket_orderline_status_delete').closest('p').addClass('hide')                        
        }
    });



    // Deletes a row. Two cases, hence the split: a recurring rule takes its generated timeslots
    // with it, a plain timeslot only takes itself. Either way the server also cancels the tickets
    // already sold against what is being deleted, which is what the confirmations are warning
    // about. A row that has never been saved has no id, so it is just dropped from the DOM.
    jQuery(document).on('click', '.timeslot-action-trash', function()
    {
        if(jQuery(this).closest('.row').hasClass('parent'))
        {
            let bResult = confirm(aTranslations.sConfirmCancelRecurringTimeslot);
            if (bResult !== true) 
            {
                return;
            } 

            let oThis                = jQuery(this);
            let oThisRow             = jQuery(oThis).closest('.row');
            let sRecurringTimeslotID = jQuery(this).closest('.row').find('.timeslot-recurring-id').val();

            if(sRecurringTimeslotID == "" || sRecurringTimeslotID == undefined || sRecurringTimeslotID == null)
            {
                jQuery(oThisRow).remove();
                relabel_timeslot_rows();  
                return;
            }
            
            let oThisRowChildren = jQuery('[data-attr-reccuring-parent-id="'+sRecurringTimeslotID+'"]');
            let data             = 
            {
                action               : 'tpfw_ajax_delete_recurring_timeslot_children',
                security             : tpfwParamsTimeslotTicketWcProduct.aNonces.ajax_delete_recurring_timeslot_children,
                recurring_timeslot_id: sRecurringTimeslotID,
            }

            jQuery(oThis).css('pointer-events', 'none');
            jQuery(oThis).fadeTo('fast', 0.2);
            jQuery(oThisRow).css('pointer-events', 'none');
            jQuery(oThisRow).fadeTo('fast', 0.2);
            jQuery(oThisRowChildren).fadeTo('fast', 0.2);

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
                    jQuery(oThisRow).remove();
                    jQuery(oThisRowChildren).remove();
                    relabel_timeslot_rows();
                }
                else
                {
                    alert(oResult.data.sMessage || aTranslations.sActionFailed);
                }
            })
            .fail(function()
            {
                alert(aTranslations.sActionFailed);
            })
            .always(function()
            {
                jQuery(oThis).css('pointer-events', 'auto');
                jQuery(oThis).fadeTo('450', 1);
                jQuery(oThisRow).css('pointer-events', 'auto');
                jQuery(oThisRow).fadeTo('450', 1);
                jQuery(oThisRowChildren).css('pointer-events', 'auto');
                jQuery(oThisRowChildren).fadeTo('450', 1);
            });
        }                
        else
        {
            let bResult = confirm(aTranslations.sConfirmCancelTimeslot);
            if (bResult !== true) 
            {
                return;
            }

            let oThis       = jQuery(this);
            let oThisRow    = jQuery(oThis).closest('.row');
            let sTimeslotID = jQuery(this).closest('.row').find('.timeslot-id').val();
            
            if(sTimeslotID == "" || sTimeslotID == undefined || sTimeslotID == null)
            {
                jQuery(oThisRow).remove();
                relabel_timeslot_rows();  
                return;
            }

            let data = 
            {
                action     : 'tpfw_ajax_delete_timeslot',
                security   : tpfwParamsTimeslotTicketWcProduct.aNonces.ajax_delete_timeslot,
                timeslot_id: sTimeslotID,
            }

            jQuery(oThis).css('pointer-events', 'none');
            jQuery(oThis).fadeTo('fast', 0.2);
            jQuery(oThisRow).css('pointer-events', 'none');
            jQuery(oThisRow).fadeTo('fast', 0.2);
            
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
                    jQuery(oThisRow).remove();
                    relabel_timeslot_rows();
                }
                else
                {
                    alert(oResult.data.sMessage || aTranslations.sActionFailed);
                }
            })
            .fail(function()
            {
                alert(aTranslations.sActionFailed);
            })
            .always(function()
            {
                jQuery(oThis).css('pointer-events', 'auto');
                jQuery(oThis).fadeTo('450', 1);
                jQuery(oThisRow).css('pointer-events', 'auto');
                jQuery(oThisRow).fadeTo('450', 1);
            });
        }                            
    });


    
    jQuery('.timeslot-recurring-action-add').on('click', function()
    {
        let elFirstRow        = jQuery('.timeslot-row-recurring-template').first();
        let elClonedRow       = jQuery(elFirstRow).clone();
        jQuery(elClonedRow).removeClass('timeslot-row-recurring-template').removeClass('template').addClass('timeslot-row-recurring')
        let elTimeslotWrapper = jQuery('.timeslot-row-wrapper');
        jQuery(elTimeslotWrapper).append(elClonedRow);                        
        jQuery('.timeslot-row-recurring').last().find('input').attr('disabled', false);                        
        jQuery('.timeslot-row-recurring').last().find('select').attr('disabled', false);                                                
        jQuery('.timeslot-row-recurring').last().find('.timeslot-recurring-current-used').attr('disabled', true);                   
        
        relabel_timeslot_rows();
    })



    jQuery('.timeslot-action-add').on('click', function()
    {
        let elFirstRow        = jQuery('.timeslot-row-template').first();
        let elClonedRow       = jQuery(elFirstRow).clone();
        // The template also doubles as the base for the recurring "manual add" flow below,
        // which legitimately wants the child (indented, soft-accent) styling - a plain new
        // top-level timeslot doesn't, or it renders with a near-invisible border instead of
        // the normal card look every other row has.
        jQuery(elClonedRow).removeClass('timeslot-row-template').removeClass('template').removeClass('recurring-timeslot-row-child').addClass('timeslot-row')
        let elTimeslotWrapper = jQuery('.timeslot-row-wrapper');
        jQuery(elTimeslotWrapper).append(elClonedRow);
        jQuery('.timeslot-row').last().find('input').attr('disabled', false);
        jQuery('.timeslot-row').last().find('.timeslot-current-used').attr('disabled', true);
        tpfwInitTimeslotDatePicker(jQuery('.timeslot-row').last(), true);
        relabel_timeslot_rows()
    })

    /**
     * Turns each "duration in seconds" hidden field into a number box plus a unit dropdown.
     *
     * The value is stored as plain seconds so the PHP side never has to know about units, but
     * asking a shop owner to type 604800 for a week is not reasonable, so the stored value is
     * split into the largest unit that divides it exactly and recombined on every edit.
     *
     * @returns {void}
     */
    function tpfwInitDurationFields()
    {
        // Week, day, hour, minute, second - largest first, so the field opens on the coarsest
        // unit the stored value divides into cleanly.
        let aUnits = [604800, 86400, 3600, 60, 1];

        jQuery('.tpfw-duration-field').each(function()
        {
            let elField  = jQuery(this);
            // Ticket/Timeslot/Pass/Guest Pass JS all load together on every product
            // edit screen and all touch this generic selector - guard against double-binding.
            if(elField.data('tpfwDurationInit')) return;
            elField.data('tpfwDurationInit', true);

            let elHidden = elField.find('.tpfw-duration-seconds');
            let elNumber = elField.find('.tpfw-duration-number');
            let elUnit   = elField.find('.tpfw-duration-unit');
            let iSeconds = parseInt(elHidden.val()) || 0;

            let iChosenUnit = 1;
            for(let i = 0; i < aUnits.length; i++)
            {
                if(iSeconds > 0 && iSeconds % aUnits[i] === 0)
                {
                    iChosenUnit = aUnits[i];
                    break;
                }
            }
            elUnit.val(iChosenUnit);
            elNumber.val(iSeconds > 0 ? (iSeconds / iChosenUnit) : '');

            let fnRecompute = function()
            {
                let iNumberVal = parseFloat(elNumber.val()) || 0;
                let iUnitVal   = parseInt(elUnit.val()) || 1;
                elHidden.val(Math.round(iNumberVal * iUnitVal));
            }

            elNumber.on('input change', fnRecompute);
            elUnit.on('change', fnRecompute);
        });
    }
    tpfwInitDurationFields();

    /**
     * Picks black or white text for a given background colour.
     *
     * Perceived-brightness weighting rather than a plain average, because the eye is far more
     * sensitive to green than to blue - a plain average calls a saturated blue "light" and puts
     * dark text on it.
     *
     * @param {string} sHex Background colour as #rrggbb (the leading # is optional).
     * @returns {string} '#1d2327' on light backgrounds, '#ffffff' otherwise - also the fallback
     *          for anything that is not a six-digit hex colour.
     */
    function tpfwGetContrastTextColor(sHex)
    {
        let oMatch = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(sHex || '');
        if(!oMatch) return '#ffffff';
        let iRed        = parseInt(oMatch[1], 16);
        let iGreen      = parseInt(oMatch[2], 16);
        let iBlue       = parseInt(oMatch[3], 16);
        let fLuminance  = (0.299 * iRed + 0.587 * iGreen + 0.114 * iBlue) / 255;
        return fLuminance > 0.6 ? '#1d2327' : '#ffffff';
    }

    /**
     * Repaints the live preview card from the current colour fields.
     *
     * Writes CSS custom properties rather than concrete rules, so the card's own stylesheet keeps
     * ownership of what each colour is actually used for.
     *
     * @param {string} sCardSelector       The preview card.
     * @param {string} sBackgroundSelector Hex field holding the card background.
     * @param {string} sForegroundSelector Hex field holding the card foreground.
     * @returns {void}
     */
    function tpfwUpdatePassCardColors(sCardSelector, sBackgroundSelector, sForegroundSelector)
    {
        let elCard        = jQuery(sCardSelector);
        if(elCard.length < 1) return;
        let sForeground   = jQuery(sForegroundSelector).val();
        elCard.css('--tpfw-pass-bg', jQuery(sBackgroundSelector).val());
        elCard.css('--tpfw-pass-fg', sForeground);
        // The header sits on the foreground colour, so it needs whichever of black/white stays
        // readable against it.
        elCard.css('--tpfw-pass-header-text', tpfwGetContrastTextColor(sForeground));
    }

    /**
     * Repaints the timeslot preview card. Called from every colour handler below and once on load.
     *
     * @returns {void}
     */
    function tpfwSyncTimeslotPassCard()
    {
        tpfwUpdatePassCardColors('.tpfw-timeslot-pass-card', '.tpfw-timeslot-qr-background-hexcolor', '.tpfw-timeslot-qr-foreground-hexcolor');
    }

    // Each colour row is a native colour input plus a hex text field writing the same value - the
    // text field is there so a brand colour can be pasted rather than eyeballed. Whichever is
    // edited updates the other and repaints the preview card. Three copies of the same two
    // handlers had to be kept in step by hand; one loop over the row keys does it, since the
    // classes are named tpfw-timeslot-qr-<key>-colorpicker/-hexcolor.
    ['label', 'background', 'foreground'].forEach(function(sKey)
    {
        var sPicker = '.tpfw-timeslot-qr-' + sKey + '-colorpicker';
        var sHex    = '.tpfw-timeslot-qr-' + sKey + '-hexcolor';

        jQuery(sPicker).on('change', function()
        {
            jQuery(sHex).val(jQuery(this).val());
            tpfwSyncTimeslotPassCard();
        });

        jQuery(sHex).on('change', function()
        {
            jQuery(sPicker).val(jQuery(this).val());
            tpfwSyncTimeslotPassCard();
        });
    });

    tpfwSyncTimeslotPassCard();

    // Asks the server for a fresh QR image using the colours currently in the fields. The whole
    // options panel is dimmed while it renders, since changing a field mid-render would produce a
    // preview that no longer matches what the panel shows.
    jQuery('.tpfw-timeslot-qr-preview').on('click', function()
    {
        var oThis            = jQuery(this);
        var oThisPageContent = jQuery(oThis).closest('.woocommerce_options_panel');

        var data =
        {
            action                          : 'tpfw_ajax_settings_preview_timeslot_qr',
            security                        : tpfwParamsTimeslotTicketWcProduct.aNonces.ajax_settings_preview_timeslot_qr,
            timeslot_qr_text                : jQuery('.tpfw-timeslot-qr-text').val(),
            timeslot_qr_hex_background_color: jQuery('.tpfw-timeslot-qr-background-hexcolor').val(),
            timeslot_qr_hex_foreground_color: jQuery('.tpfw-timeslot-qr-foreground-hexcolor').val(),
            timeslot_qr_hex_label_color     : jQuery('.tpfw-timeslot-qr-label-hexcolor').val(),
            timeslot_qr_image_id            : jQuery('.tpfw-timeslot-qr-logo-id').val(),
            post_id                         : parseInt(jQuery(this).attr('data-attr-postid')),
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
                // The file is overwritten in place, so the URL never changes - blanking the src
                // and appending a timestamp is what forces the browser past its cached copy.
                jQuery('.tpfw-timeslot-qr-preview-image').attr('src', "")
                jQuery('.tpfw-timeslot-qr-preview-image').attr('src', oResult.data.sTimeslotPreviewURL+'?' + new Date().getTime())
            }
            else
            {
                alert(oResult.data.sMessage || aTranslations.sPreviewFailed);
            }
        })
        .fail(function()
        {
            alert(aTranslations.sPreviewFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisPageContent).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisPageContent).fadeTo('450', 1);
        });
    })

    // Picks the logo shown in the middle of the QR code, through the standard WordPress media
    // modal rather than a bespoke uploader, so it can reuse images already in the library.
    jQuery(document).on('click', '.tpfw-timeslot-qr-upload', function()
    {
        const oCustomUploader = wp.media(
            {
                title: aTranslations.sInsertQRLogo,
                library : {
                    // Deliberately not scoped to this post: the same logo is normally reused
                    // across every timeslot product, so the whole image library is offered.
                    type : 'image'
                },
                button: {
                    text: aTranslations.sUseSelected,
                },
                multiple: false
            }
        )
        .on( 'select', function()
        {
            const oAttachment = oCustomUploader.state().get('selection').first().toJSON();
            jQuery('.tpfw-timeslot-qr-logo-id').val(oAttachment.id).trigger('change');
            jQuery('.tpfw-timeslot-qr-remove').show();
            jQuery('.tpfw-timeslot-qr-upload').hide();
            // Re-render the preview with the new logo. Deferred so the hidden field's change
            // event has settled before the preview reads it back.
            setTimeout(() =>
            {
                jQuery('.tpfw-timeslot-qr-preview').trigger('click')
            }, 200);
        })

        // Pre-select the logo already attached to this product, so re-opening the picker shows
        // the current choice rather than an empty library.
        oCustomUploader.on('open', function()
        {
            // iImageID was never declared anywhere, so this threw a ReferenceError every time
            // the picker opened and the pre-selection never happened. The id lives in the hidden
            // field the select handler above writes to.
            const iImageID = parseInt(jQuery('.tpfw-timeslot-qr-logo-id').val());

            if(iImageID)
            {
                const oSelection  = oCustomUploader.state().get('selection');
                const oAttachment = wp.media.attachment(iImageID);
                oAttachment.fetch();
                oSelection.add(oAttachment ? [oAttachment] : []);
            }
        })
        oCustomUploader.open()
    });

    // Clears the logo and re-renders the preview without it.
    jQuery(document).on('click', '.tpfw-timeslot-qr-remove', function()
    {
        jQuery('.tpfw-timeslot-qr-logo-id').val("").trigger('change');
        jQuery('.tpfw-timeslot-qr-remove').hide();
        jQuery('.tpfw-timeslot-qr-upload').show();
        setTimeout(() =>
        {
            jQuery('.tpfw-timeslot-qr-preview').trigger('click')
        }, 200);
    });

    // WooCommerce hides pricing for unknown product types, so it has to be forced back on -
    // both when the type dropdown changes and on initial load of an existing product.
    function tpfwShowTimeslotTicketPanels()
    {
        jQuery('.general_tab').show();
        jQuery('.pricing').show();
    }

    jQuery(document.body).on('woocommerce-product-type-change', function(event, type)
    {
        if(type == 'tpfw-timeslot-ticket')
        {
            tpfwShowTimeslotTicketPanels();
        }
    });

    if(jQuery('#product-type').val() == 'tpfw-timeslot-ticket')
    {
        tpfwShowTimeslotTicketPanels();
        jQuery('#inventory_product_data ._manage_stock_field').addClass('hide_if_tpfw-timeslot-ticket').hide();
    }
})