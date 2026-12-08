/**
 * Revisions Digest private feed URL on the profile screen.
 *
 * Shows the offered feed URL while the user has chosen to make one, and
 * copies it with the same ClipboardJS setup core uses for application
 * passwords.
 *
 * @package
 */

/* global ClipboardJS */

(function () {
	'use strict';

	const panel = document.getElementById('revisions-digest-new-feed-key');
	const inputs = document.querySelectorAll(
		'input[name="revisions_digest_feed_key"]'
	);

	if (!panel || !inputs.length) {
		return;
	}

	/**
	 * Show the offered URL only while making a new one is chosen.
	 */
	function update() {
		panel.hidden = !Array.prototype.some.call(
			inputs,
			(input) => input.checked && input.value === 'regenerate'
		);
	}

	inputs.forEach((input) => input.addEventListener('change', update));
	update();

	const success = panel.querySelector('.copy-to-clipboard-container .success');
	const clipboard = new ClipboardJS(
		'#revisions-digest-new-feed-key .copy-button'
	);
	let successTimeout;

	clipboard.on('success', (event) => {
		event.clearSelection();

		clearTimeout(successTimeout);
		success.classList.remove('hidden');
		successTimeout = setTimeout(() => {
			success.classList.add('hidden');
		}, 3000);

		wp.a11y.speak(
			wp.i18n.__(
				'The private feed URL has been copied to your clipboard.',
				'revisions-digest'
			)
		);
	});
})();
