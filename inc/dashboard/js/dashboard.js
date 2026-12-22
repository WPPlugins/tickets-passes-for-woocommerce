/**
 * Row actions shared by the Tickets, Timeslot Tickets and Passes dashboards.
 *
 * Every action button carries data-kind (checkin/resend/reset/cancel) and data-action (the
 * admin-ajax action), so this one file serves all three screens without knowing their names.
 * Handlers are delegated from document because the table is re-rendered by filter/paging
 * reloads. After a successful request the row is patched in place and a 'tpfw:row-action'
 * event is triggered on document, which the Passes screen uses to cascade to guest rows.
 */
jQuery(document).ready(function()
{
    var oParams = window.tpfwParamsDashboard || { aNonces: {}, translations: {} };
    var T       = oParams.translations;

    /**
     * Writes HTML into one cell of a row, whether or not that row wraps its cells in
     * .tpfw-row-inner (guest pass rows do, so they can slide open and closed).
     *
     * @param {jQuery} oRow   The <tr>.
     * @param {string} sClass Class on the target cell, without the leading dot.
     * @param {string} sHtml  Markup to write.
     * @returns {void}
     */
    function setCellHtml(oRow, sClass, sHtml)
    {
        var oCell  = oRow.find('td.' + sClass + ', th.' + sClass);
        var oInner = oCell.find('.tpfw-row-inner');
        (oInner.length ? oInner : oCell).html(sHtml);
    }

    /**
     * Why a request got no usable answer: WordPress answers a dead nonce with a bare 403, and only
     * a reload helps then.
     *
     * @param {object} oXHR Failed request.
     * @returns {string}
     */
    function failText(oXHR)
    {
        return oXHR && oXHR.status === 403 ? T.sSessionExpired : T.sActionFailed;
    }

    /**
     * Applies the DOM changes a successful action implies.
     *
     * @param {string} sKind   Action kind.
     * @param {jQuery} oButton Button that was pressed.
     * @param {jQuery} oRow    Its row.
     * @param {object} oData   oResult.data from the server.
     * @returns {void}
     */
    function applyResult(sKind, oButton, oRow, oData)
    {
        var oActions = oButton.closest('.tpfw-actions');

        if(sKind === 'resend')
        {
            var sLabel = oButton.text();
            oButton.text(T.sResent);
            setTimeout(function() { oButton.text(sLabel); }, 2500);
        }
        else if(sKind === 'cancel')
        {
            setCellHtml(oRow, 'column-status', oData.sNewStatus);
            oActions.find('[data-kind="cancel"], [data-kind="resend"], [data-kind="checkin"], [data-kind="download"], [data-kind="transfer"]').hide();
        }
        else if(sKind === 'reset')
        {
            setCellHtml(oRow, 'column-status', oData.sNewStatus);
            oActions.find('[data-kind="cancel"], [data-kind="resend"], [data-kind="reset"], [data-kind="download"], [data-kind="transfer"]').show();
            // Offered only when the door would accept a check-in now.
            oActions.find('[data-kind="checkin"]').toggle(oData.bCheckin);
            var sUses = oData.sNewUses || ('0 / ' + oActions.find('[data-kind="checkin"]').attr('data-attr-maxuses'));
            setCellHtml(oRow, 'column-checkins', sUses);
            setCellHtml(oRow, 'column-uses', sUses);
        }
        else if(sKind === 'transfer')
        {
            setCellHtml(oRow, 'column-user_id', oData.sNewUserHtml);
            oActions.find('.tpfw-row-action').attr('data-attr-userid', oData.iNewUserID);
            var sTransferLabel = oButton.text();
            oButton.text(T.sTransferred);
            setTimeout(function() { oButton.text(sTransferLabel); }, 2500);
            // The row has moved even so; the server's sentence says that and why the email failed.
            if(oData.bEmailed === false) { alert(oData.sMessage); }
        }
        else if(sKind === 'checkin')
        {
            if(oData.sNewStatus) { setCellHtml(oRow, 'column-status', oData.sNewStatus); }
            setCellHtml(oRow, 'column-checkins', oData.sNewUses);
            setCellHtml(oRow, 'column-uses', oData.sNewUses);
            if(oData.bMaxUsesReached) { oActions.find('[data-kind="checkin"]').hide(); }
        }

        jQuery(document).trigger('tpfw:row-action', [sKind, oButton, oRow, oData]);
    }

    /**
     * Posts one row action and patches the row from the answer.
     *
     * @param {jQuery} oButton Button that was pressed.
     * @param {object} oExtra  Extra POST fields beyond the button's data attributes.
     * @param {function} [fnDone] Called with (bSuccess, oResult) after the row is patched.
     * @returns {void}
     */
    function runAction(oButton, oExtra, fnDone)
    {
        var oRow    = oButton.closest('tr');
        var sKind   = oButton.attr('data-kind');
        var sAction = oButton.attr('data-action');

        var data = jQuery.extend({
            action  : 'tpfw_' + sAction,
            security: oParams.aNonces[sAction],
        }, oExtra || {});
        jQuery.each(oButton[0].attributes, function(i, oAttr)
        {
            // data-attr-nanoid -> nano_id, data-attr-orderlineid -> orderline_id, etc.
            if(oAttr.name.indexOf('data-attr-') !== 0) return;
            var sKey = oAttr.name.substring(10);
            var aMap = { nanoid: 'nano_id', orderid: 'order_id', orderlineid: 'orderline_id', userid: 'user_id', maxuses: 'max_uses', rowid: 'row_id' };
            data[aMap[sKey] || sKey] = oAttr.value;
        });

        // aria-disabled rather than disabled: a disabled button drops the keyboard focus. The click
        // handler refuses both marks.
        oRow.attr('aria-busy', 'true').fadeTo('fast', 0.2);
        oButton.attr('aria-disabled', 'true').fadeTo('fast', 0.2);

        jQuery.ajax({ url: ajaxurl, data: data, dataType: 'JSON', method: 'POST' })
        .done(function(oResult)
        {
            if(oResult.success == true)
            {
                var bHadFocus = document.activeElement === oButton[0];
                applyResult(sKind, oButton, oRow, oResult.data || {});
                if(bHadFocus && !oButton.is(':visible')) { oRow.find('.tpfw-row-action:visible').first().trigger('focus'); }
                if(window.wp && wp.a11y && oResult.data && oResult.data.sMessage) { wp.a11y.speak(oResult.data.sMessage); }
            }
            else if(!fnDone)
            {
                alert((oResult.data && oResult.data.sMessage) || T.sActionFailed);
            }
            if(fnDone) { fnDone(oResult.success == true, oResult); }
        })
        .fail(function(oXHR)
        {
            if(fnDone) { fnDone(false, { data: { sMessage: failText(oXHR) } }); }
            else       { alert(failText(oXHR)); }
        })
        .always(function()
        {
            oRow.removeAttr('aria-busy').fadeTo('450', 1);
            // A button hidden by a successful cancel/check-in must not be faded back in; and a
            // check-in writes to a stats row that briefly locks, so its button stays disabled a
            // moment longer.
            // ponytail: fixed 2s cooldown, switch to polling row-lock state if 2s ever proves too short/long.
            var bHidden = oButton.css('display') === 'none';
            var iDelay  = sKind === 'checkin' ? 2000 : 0;
            setTimeout(function()
            {
                oButton.removeAttr('aria-disabled');
                if(!bHidden && oButton.css('display') !== 'none') { oButton.fadeTo('450', 1); }
                else                                              { oButton.stop(true).css('opacity', ''); }
            }, iDelay);
        });
    }

    var oPendingTransfer = null;

    jQuery(document).on('click', '.tpfw-row-action', function()
    {
        var oButton = jQuery(this);
        var sKind   = oButton.attr('data-kind');
        if(oButton.attr('aria-disabled') === 'true' || oButton.closest('tr').attr('aria-busy') === 'true') return;

        // Transfer needs a recipient first: open the dialog and let its submit run the action.
        if(sKind === 'transfer')
        {
            var elDialog = document.getElementById('tpfw-transfer-dialog');
            if(!elDialog || typeof elDialog.showModal !== 'function') { return; }
            oPendingTransfer = oButton;
            jQuery(elDialog).find('.tpfw-dialog-error').prop('hidden', true).text('');
            jQuery('#tpfw-transfer-recipient').val('');
            elDialog.showModal();
            return;
        }

        var aConfirm = { cancel: T.sConfirmCancel, reset: T.sConfirmReset, 'delete-image': T.sConfirmDeleteImage };
        if(aConfirm[sKind] && !confirm(aConfirm[sKind])) return;

        runAction(oButton);
    });

    jQuery(document).on('click', '#tpfw-transfer-dialog button[value="cancel"]', function()
    {
        document.getElementById('tpfw-transfer-dialog').close();
    });

    jQuery(document).on('submit', '#tpfw-transfer-form', function(e)
    {
        e.preventDefault();
        if(!oPendingTransfer) return;
        var elDialog = document.getElementById('tpfw-transfer-dialog');
        var oError   = jQuery(elDialog).find('.tpfw-dialog-error');
        var oSubmit  = jQuery(this).find('button[type="submit"]').prop('disabled', true);

        runAction(oPendingTransfer, { recipient: jQuery('#tpfw-transfer-recipient').val() }, function(bSuccess, oResult)
        {
            oSubmit.prop('disabled', false);
            if(bSuccess)
            {
                elDialog.close();
                oPendingTransfer = null;
                return;
            }
            // The dialog stays open with the reason, so a typo can be corrected in place.
            oError.text((oResult && oResult.data && oResult.data.sMessage) || T.sActionFailed).prop('hidden', false);
        });
    });

    // Bulk actions run server side on submit; only the confirmation lives here.
    jQuery(document).on('submit', '.tpfw-dashboard-table', function(e)
    {
        // Filter and search submit the same form; the server ignores the bulk selects for them.
        var elSubmitter = e.originalEvent && e.originalEvent.submitter;
        if(elSubmitter && !/^doaction2?$/.test(elSubmitter.id)) return true;
        // WP_List_Table falls back to the bottom bar's action2 when the top select is -1.
        var oForm   = jQuery(this);
        var sAction = oForm.find('select[name="action"]').val();
        if(!sAction || sAction === '-1') sAction = oForm.find('select[name="action2"]').val();
        if(sAction && sAction !== '-1' && !confirm(T.sConfirmBulk)) return false;
        return true;
    });
});
