/**
 * Turns the raw text decoded from a QR code into a check-in target, or null.
 *
 * This is the scanner's security boundary: without it the page would fetch whatever URL any
 * random QR code in the wild happens to contain. Kept in its own file so tests can exercise
 * it in Node - the rest of scanner.js needs a camera and a DOM.
 *
 * The scheme is deliberately ignored on both sides. QR codes carry whatever get_rest_url()
 * returned when the ticket was issued, so a site that later moved to https still has http
 * codes in circulation. Host and path must still match exactly.
 */
(function (root, factory) {
	if (typeof module === 'object' && module.exports) { module.exports = factory(); }
	else { root.TPFW_parseCheckinURL = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	/**
	 * @param {string} sCheckinBase Check-in endpoint URL the QR codes are built from.
	 * @param {string} sText        Raw text decoded from the QR code.
	 * @returns {{sNanoID: string, bGuest: boolean}|null} Null when the code is not ours.
	 */
	return function parseCheckinURL(sCheckinBase, sText) {
		if (!sCheckinBase || !sText) { return null; }

		var sBase = String(sCheckinBase).replace(/^https?:\/\//, '');
		var rx    = new RegExp('^' + sBase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(\\w+)(/guest)?/?$');
		var m     = rx.exec(String(sText).trim().replace(/^https?:\/\//, ''));

		return m ? { sNanoID: m[1], bGuest: !!m[2] } : null;
	};
}));
