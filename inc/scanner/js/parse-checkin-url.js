/**
 * Turns the raw text decoded from a QR code into a check-in target, or null.
 *
 * This is the scanner's security boundary: without it the page would fetch whatever URL any
 * random QR code in the wild happens to contain. Kept in its own file so tests can exercise
 * it in Node - the rest of scanner.js needs a camera and a DOM.
 *
 * The scheme is deliberately ignored on both sides. QR codes carry whatever get_rest_url()
 * returned when the ticket was issued, so a site that later moved to https still has http
 * codes in circulation. Host and path must still match one of the bases exactly; the page
 * passes every form WordPress writes for this site (TPFW_Scanner::get_checkin_bases()).
 */
(function (root, factory) {
	if (typeof module === 'object' && module.exports) { module.exports = factory(); }
	else { root.TPFW_parseCheckinURL = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	/**
	 * Untrusted: sText - anything can be printed as a QR code. It is compared as raw text, never
	 * decoded, with the server's own bases, and only a \w+ id is taken out of it.
	 *
	 * @param {string|string[]} mCheckinBases Check-in endpoint URLs the QR codes may be built from.
	 * @param {string}          sText         Raw text decoded from the QR code.
	 * @returns {{sNanoID: string, bGuest: boolean}|null} Null when the code is not ours.
	 */
	return function parseCheckinURL(mCheckinBases, sText) {
		if (!sText) { return null; }

		var sCode  = String(sText).trim().replace(/^https?:\/\//, '');
		var aBases = [].concat(mCheckinBases);
		for (var i = 0; i < aBases.length; i++) {
			var sBase = String(aBases[i] || '').replace(/^https?:\/\//, '');
			if (!sBase) { continue; }   // an empty base would accept any bare word

			var rx = new RegExp('^' + sBase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(\\w+)(/guest)?/?$');
			var m  = rx.exec(sCode);
			if (m) { return { sNanoID: m[1], bGuest: !!m[2] }; }
		}
		return null;
	};
}));
