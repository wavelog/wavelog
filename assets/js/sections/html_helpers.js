// HTML helpers without dependencies, also loaded by the contest logger (no jQuery there)

/**
 * Escape a value for insertion into HTML.
 * Needed wherever markup is built as a string instead of via .text(), e.g.
 * DataTables cells, which are rendered through innerHTML.
 *
 * @param {*} value Value to escape
 * @returns {*} Escaped string, or the value unchanged if null/undefined
 */
function escapeHtml(value) {
	if (value === null || value === undefined) return value;
	return String(value).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'})[c]);
}

/**
 * In some cases gettext-translated strings are still htmlencoded in the frontend. Use this function to decode them.
 * @param {string} text - The text to decode
 * @returns {string} Decoded text
 */
function decodeHtml(html) {
    const txt = document.createElement('textarea');
    txt.innerHTML = html;
    return txt.value;
}
