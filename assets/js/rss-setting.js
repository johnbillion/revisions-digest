/**
 * Revisions Digest RSS feed setting on Settings > Reading.
 *
 * Shows the feed URL and its notes while the feed checkbox is ticked.
 *
 * @package
 */

(function () {
	'use strict';

	const checkbox = document.getElementById('revisions_digest_rss_enabled');
	const details = document.getElementById('revisions-digest-rss-details');

	if (!checkbox || !details) {
		return;
	}

	/**
	 * Show the feed details only while the feed is ticked.
	 */
	function update() {
		details.hidden = !checkbox.checked;
	}

	checkbox.addEventListener('change', update);
	update();
})();
