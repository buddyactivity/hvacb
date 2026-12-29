/* Swaps the word "technician" in the booking form for the business's own team word. */
(function () {
	'use strict';
	var c = window.HVACB_ASSIGN;
	if (!c || !c.word || c.word.toLowerCase() === 'technician') { return; }
	var test = /technician/i, any = /technician(s?)/gi, queued = false;
	function swap(text) {
		return text.replace(any, function (m, s) {
			var w = c.word, plural = s && c.wordPlural ? c.wordPlural : w;
			var out = s ? plural : w;
			return m.charAt(0) === m.charAt(0).toUpperCase() ? out : out.toLowerCase();
		});
	}
	function walk(n) {
		if (n.nodeType === 3) {
			if (test.test(n.nodeValue)) { n.nodeValue = swap(n.nodeValue); }
		} else if (n.nodeType === 1 && n.tagName !== 'SCRIPT' && n.tagName !== 'STYLE') {
			for (var i = 0; i < n.childNodes.length; i++) { walk(n.childNodes[i]); }
		}
	}
	function run() { queued = false; var root = document.getElementById('hvacb-sheet') || document.body; walk(root); }
	function later() { if (!queued) { queued = true; (window.requestAnimationFrame || setTimeout)(run); } }
	new MutationObserver(later).observe(document.body, { childList: true, subtree: true, characterData: true });
	later();
})();
