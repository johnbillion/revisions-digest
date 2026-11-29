/**
 * Revisions Digest network dashboard widget.
 *
 * Sites without a cached digest are asked to build one on the site itself.
 * This checks back on them every few seconds, one request at a time, and
 * swaps each placeholder for the site's summary once it is ready.
 *
 * @package
 */

(function () {
	'use strict';

	const data = window.revisionsDigestNetwork;
	const INTERVAL = 5000;
	const MAX_ROUNDS = 12;

	/**
	 * Show the empty message when no site has anything to show.
	 *
	 * @param {Element} widget Widget container.
	 */
	function updateEmptyState(widget) {
		const empty = widget.querySelector('.revisions-digest-empty');
		if (empty) {
			empty.hidden =
				widget.querySelector('.revisions-digest-network-site') !== null;
		}
	}

	/**
	 * Set the status line of a pending site.
	 *
	 * @param {Element} placeholder Pending site element.
	 * @param {string}  text        Message.
	 * @param {string}  className   Class to add to the element.
	 */
	function setStatus(placeholder, text, className) {
		placeholder.classList.remove('is-pending');
		placeholder.classList.add(className);
		const spinner = placeholder.querySelector('.spinner');
		if (spinner) {
			spinner.remove();
		}
		const status = placeholder.querySelector(
			'.revisions-digest-network-status-text'
		);
		if (status) {
			status.textContent = text;
		}
	}

	/**
	 * Check on one pending site.
	 *
	 * @param {Element} placeholder Pending site element.
	 * @return {Promise<boolean>} Whether the site is still pending.
	 */
	function checkSite(placeholder) {
		const body = new window.FormData();
		body.append('action', data.action);
		body.append('nonce', data.nonce);
		body.append('site_id', placeholder.dataset.siteId);

		return window
			.fetch(data.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body,
			})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error('failed');
				}
				if (json.data.status === 'pending') {
					return true;
				}
				const template = document.createElement('template');
				template.innerHTML = json.data.html;
				placeholder.replaceWith(template.content);
				return false;
			})
			.catch(function () {
				setStatus(placeholder, data.i18n.error, 'is-error');
				return false;
			});
	}

	/**
	 * Check every pending site in turn, then try again later if any remain.
	 *
	 * @param {Element} widget Widget container.
	 * @param {number}  round  How many rounds have run.
	 */
	function poll(widget, round) {
		const pending = Array.prototype.slice.call(
			widget.querySelectorAll('.revisions-digest-network-site.is-pending')
		);

		if (!pending.length) {
			updateEmptyState(widget);
			return;
		}

		if (round >= MAX_ROUNDS) {
			pending.forEach(function (placeholder) {
				setStatus(placeholder, data.i18n.notReady, 'is-waiting');
			});
			updateEmptyState(widget);
			return;
		}

		pending
			.reduce(function (chain, placeholder) {
				return chain.then(function () {
					return checkSite(placeholder);
				});
			}, Promise.resolve())
			.then(function () {
				updateEmptyState(widget);
				window.setTimeout(function () {
					poll(widget, round + 1);
				}, INTERVAL);
			});
	}

	/**
	 * Start checking on pending sites.
	 */
	function init() {
		const widget = document.querySelector('.revisions-digest-network');
		if (!widget || !data) {
			return;
		}

		window.setTimeout(function () {
			poll(widget, 0);
		}, INTERVAL);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
