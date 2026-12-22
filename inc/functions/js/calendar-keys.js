/**
 * Keyboard and screen reader support for the two product page calendars and the slot pickers.
 *
 * air-datepicker draws its days and month arrows as plain divs and only listens to the keyboard
 * on its text field, which is hidden here. This gives them a role, a name and a tab stop: Tab
 * reaches the month arrows and one day, the arrow keys walk between days (into the next month
 * too), Enter and Space choose.
 *
 * @param {AirDatepicker} oPicker The calendar, inline or popup.
 * @param {{sGroup: string, sPrev: string, sNext: string}} oText Names for the calendar and its month arrows.
 * @returns {void}
 */
window.tpfwCalendarKeys = function(oPicker, oText)
{
    const elRoot = oPicker.$datepicker;
    const oNames = oPicker.locale;
    let oFocused = null;

    /**
     * The date a day cell stands for.
     *
     * @param {HTMLElement} elDay Day cell.
     * @returns {Date}
     */
    function dateOf(elDay)
    {
        return new Date(elDay.dataset.year, elDay.dataset.month, elDay.dataset.date);
    }

    /**
     * Marks up whatever the library has drawn; safe to run again at any time.
     *
     * @returns {void}
     */
    function markUp()
    {
        elRoot.querySelectorAll('.air-datepicker-nav--action').forEach(function(elArrow)
        {
            elArrow.setAttribute('role', 'button');
            elArrow.setAttribute('tabindex', '0');
            elArrow.setAttribute('aria-label', elArrow.dataset.action === 'prev' ? oText.sPrev : oText.sNext);
            elArrow.setAttribute('aria-disabled', elArrow.classList.contains('-disabled-'));
        });

        const aDays = Array.from(elRoot.querySelectorAll('.air-datepicker-cell.-day-'));
        aDays.forEach(function(elDay)
        {
            const oDate = dateOf(elDay);
            elDay.setAttribute('role', 'button');
            elDay.setAttribute('tabindex', '-1');
            elDay.setAttribute('aria-label', oNames.days[oDate.getDay()] + ' ' + oDate.getDate() + ' ' + oNames.months[oDate.getMonth()] + ' ' + oDate.getFullYear());
            elDay.setAttribute('aria-disabled', elDay.classList.contains('-disabled-'));
            elDay.setAttribute('aria-pressed', elDay.classList.contains('-selected-'));
            if(elDay.classList.contains('-current-')) elDay.setAttribute('aria-current', 'date');
        });

        // Read out the month after an arrow is pressed. Not there while a popup is closed.
        elRoot.querySelector('.air-datepicker-nav--title')?.setAttribute('aria-live', 'polite');

        // One tab stop: the day last walked to, else the chosen one, else the first that can be chosen.
        const elStop = aDays.find(function(elDay) { return oFocused && +dateOf(elDay) === +oFocused; })
            || elRoot.querySelector('.-day-.-selected-')
            || elRoot.querySelector('.-day-:not(.-disabled-):not(.-other-month-)')
            || aDays[0];
        if(elStop) elStop.setAttribute('tabindex', '0');
    }

    /**
     * Moves focus to a day, turning the page when it is in another month.
     *
     * @param {Date} oDate Day to go to.
     * @returns {void}
     */
    function focusDay(oDate)
    {
        const iMonths = (oDate.getFullYear() - oPicker.viewDate.getFullYear()) * 12 + oDate.getMonth() - oPicker.viewDate.getMonth();
        if(iMonths !== 0)
        {
            // The library greys the month arrow out at the first and last month on sale.
            if(elRoot.querySelector('[data-action="' + (iMonths < 0 ? 'prev' : 'next') + '"]').classList.contains('-disabled-')) return;
            oPicker.setViewDate(new Date(oDate.getFullYear(), oDate.getMonth(), 1));
        }
        oFocused = oDate;
        markUp();
        elRoot.querySelector('.-day-[tabindex="0"]').focus();
    }

    elRoot.addEventListener('keydown', function(oEvent)
    {
        const elTarget = oEvent.target.closest('.air-datepicker-nav--action, .air-datepicker-cell.-day-');
        if(!elTarget) return;

        const bDay = elTarget.classList.contains('-day-');
        if(oEvent.key === 'Enter' || oEvent.key === ' ')
        {
            oEvent.preventDefault();
            const oDate = bDay ? dateOf(elTarget) : null;
            elTarget.click();
            // Choosing a day of the neighbouring month redraws the page under the focus.
            if(bDay) focusDay(oDate);
            // At the first and last month on sale the arrow is hidden while it holds the focus.
            else if(elTarget.classList.contains('-disabled-'))
            {
                markUp();
                elRoot.querySelector('.-day-[tabindex="0"]')?.focus();
            }
            return;
        }

        const iSide = getComputedStyle(elRoot).direction === 'rtl' ? -1 : 1;
        const iStep = { ArrowLeft: -iSide, ArrowRight: iSide, ArrowUp: -7, ArrowDown: 7 }[oEvent.key];
        if(!bDay || !iStep) return;

        oEvent.preventDefault();
        const oTo = dateOf(elTarget);
        oTo.setDate(oTo.getDate() + iStep);
        focusDay(oTo);
    });

    elRoot.setAttribute('role', 'group');
    elRoot.setAttribute('aria-label', oText.sGroup);
    markUp();
    // The library redraws the days and swaps classes on its own; attributes set above are not watched.
    new MutationObserver(markUp).observe(elRoot, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
};
