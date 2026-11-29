/**
 * Revisions Digest Dashboard Widget JavaScript
 *
 * @package
 */

(function () {
	'use strict';

	const { __, _n, sprintf } = wp.i18n;

	const STORAGE_KEY = 'revisions_digest_period';
	// WordPress user setting that remembers "My content", read by the server too.
	const MINE_SETTING = 'rdmine';
	let widget = null;
	let resultsContainer = null;
	let loadingContainer = null;
	let errorContainer = null;
	let periodButtons = null;
	let mineToggle = null;
	let mine = false;
	let showReviewedInput = null;

	/**
	 * Initialize the widget.
	 */
	function init() {
		widget = document.querySelector('.revisions-digest-widget');
		if (!widget) {
			return;
		}

		resultsContainer = widget.querySelector('.revisions-digest-results');
		loadingContainer = widget.querySelector('.revisions-digest-loading');
		errorContainer = widget.querySelector('.revisions-digest-error');
		periodButtons = widget.querySelectorAll('.revisions-digest-period-btn');
		showReviewedInput = widget.querySelector(
			'.revisions-digest-show-reviewed'
		);

		resultsContainer.addEventListener('click', onReviewClick);
		if (showReviewedInput) {
			showReviewedInput.addEventListener('change', syncReviewed);
		}

		mineToggle = widget.querySelector('.revisions-digest-mine-toggle');

		// Set up event listeners for period buttons.
		periodButtons.forEach(function (button) {
			button.addEventListener('click', onPeriodClick);
		});

		// The server already rendered the results for the remembered choice.
		if (mineToggle) {
			mine = mineToggle.checked;
			mineToggle.addEventListener('change', onMineChange);
		}

		// Restore saved period preference from sessionStorage.
		const savedPeriod = sessionStorage.getItem(STORAGE_KEY);
		if (savedPeriod) {
			const savedButton = widget.querySelector(
				'.revisions-digest-period-btn[data-period="' +
					savedPeriod +
					'"]'
			);
			if (savedButton && !savedButton.classList.contains('active')) {
				setActivePeriod(savedPeriod);
				fetchDigest(savedPeriod);
			}
		}
	}

	/**
	 * Get the period of the active button.
	 *
	 * @return {string} The period value.
	 */
	function getActivePeriod() {
		const active = widget.querySelector(
			'.revisions-digest-period-btn.active'
		);
		return active ? active.getAttribute('data-period') : 'week';
	}

	/**
	 * Handle a change of the "My content" checkbox.
	 */
	function onMineChange() {
		mine = mineToggle.checked;
		if (typeof window.setUserSetting === 'function') {
			window.setUserSetting(MINE_SETTING, mine ? '1' : '0');
		}

		// Keep the link to the Content Changes screen on the same view.
		const viewAll = widget.querySelector('.revisions-digest-view-all a');
		if (viewAll) {
			const url = new URL(viewAll.href);
			if (mine) {
				url.searchParams.set('mine', '1');
			} else {
				url.searchParams.delete('mine');
			}
			viewAll.href = url.toString();
		}
		fetchDigest(getActivePeriod());
	}

	/**
	 * Handle period button click.
	 *
	 * @param {Event} event Click event.
	 */
	function onPeriodClick(event) {
		const button = event.currentTarget;

		if (button.classList.contains('active')) {
			return;
		}

		const period = button.getAttribute('data-period');
		setActivePeriod(period);
		sessionStorage.setItem(STORAGE_KEY, period);
		fetchDigest(period);
	}

	/**
	 * Set the active period button.
	 *
	 * @param {string} period The period value.
	 */
	function setActivePeriod(period) {
		periodButtons.forEach(function (btn) {
			btn.classList.remove('active');
		});

		const activeButton = widget.querySelector(
			'.revisions-digest-period-btn[data-period="' + period + '"]'
		);
		if (activeButton) {
			activeButton.classList.add('active');
		}

		// The full-page screen opens on the period the widget shows.
		const viewAll = widget.querySelector('.revisions-digest-view-all a');
		if (viewAll) {
			const url = new URL(viewAll.href);
			url.searchParams.set('period', period);
			viewAll.href = url.toString();
		}
	}

	/**
	 * Fetch digest data from REST API.
	 *
	 * @param {string} period The period to fetch.
	 */
	function fetchDigest(period) {
		showLoading();

		wp.apiFetch({
			path:
				'revisions-digest/v1/digest?per_page=' +
				getWidgetLimit() +
				'&period=' +
				encodeURIComponent(period) +
				(mine ? '&mine=1' : ''),
		})
			.then(function (response) {
				hideLoading();
				renderResults(response);
			})
			.catch(function (error) {
				hideLoading();
				showError(
					error.message ||
						__(
							'An error occurred while fetching data.',
							'revisions-digest'
						)
				);
			});
	}

	/**
	 * Show loading state.
	 */
	function showLoading() {
		loadingContainer.style.display = 'flex';
		resultsContainer.style.display = 'none';
		errorContainer.style.display = 'none';
	}

	/**
	 * Hide loading state.
	 */
	function hideLoading() {
		loadingContainer.style.display = 'none';
	}

	/**
	 * Show error message.
	 *
	 * @param {string} message Error message.
	 */
	function showError(message) {
		errorContainer.textContent = message;
		errorContainer.style.display = 'block';
		resultsContainer.style.display = 'none';
	}

	/**
	 * Render results from API response.
	 *
	 * @param {Object} response API response.
	 */
	function renderResults(response) {
		resultsContainer.style.display = 'block';
		errorContainer.style.display = 'none';

		if (!response.changes || response.changes.length === 0) {
			resultsContainer.innerHTML =
				'<p class="revisions-digest-empty">' +
				escapeHtml(
					mine
						? __(
								'Nobody else has changed your content in this period.',
								'revisions-digest'
							)
						: __(
								'There have been no content changes in this period.',
								'revisions-digest'
							)
				) +
				'</p>' +
				renderOmittedNotice(countNotShown(response));
			syncReviewed();
			return;
		}

		let html = '';

		response.changes.forEach(function (change) {
			html += getBlockOpenTag(change);
			html += '<h3>';
			if (change.post_url) {
				html +=
					'<a href="' +
					escapeHtml(change.post_url) +
					'">' +
					escapeHtml(decodeEntities(change.post_title)) +
					'</a>';
			} else {
				html += escapeHtml(decodeEntities(change.post_title));
			}
			if (change.edit_url) {
				html +=
					' <a href="' +
					escapeHtml(change.edit_url) +
					'" class="revisions-digest-edit-link">' +
					escapeHtml(__('Edit', 'revisions-digest')) +
					'</a>';
			}
			if (change.revision_url) {
				html +=
					' <a href="' +
					escapeHtml(change.revision_url) +
					'" class="revisions-digest-edit-link revisions-digest-revision-link">' +
					escapeHtml(__('Revisions', 'revisions-digest')) +
					'</a>';
			}
			html += getReviewButtonHtml(change);
			html += '</h3>';

			const added = change.lines_added || 0;
			const removed = change.lines_removed || 0;
			const diffstatParts = [];

			if (added > 0) {
				diffstatParts.push(
					'<span class="revisions-digest-added">' +
						escapeHtml(
							sprintf(
								/* translators: %s: number of lines added */
								_n(
									'%s line added',
									'%s lines added',
									added,
									'revisions-digest'
								),
								formatNumber(added)
							)
						) +
						'</span>'
				);
			}

			if (removed > 0) {
				diffstatParts.push(
					'<span class="revisions-digest-removed">' +
						escapeHtml(
							sprintf(
								/* translators: %s: number of lines removed */
								_n(
									'%s line removed',
									'%s lines removed',
									removed,
									'revisions-digest'
								),
								formatNumber(removed)
							)
						) +
						'</span>'
				);
			}

			if (diffstatParts.length > 0) {
				html +=
					'<p class="revisions-digest-diffstat">' +
					diffstatParts.join(' ') +
					'</p>';
			}

			// Model output: always escaped, and labelled as AI-generated.
			if (change.ai_summary) {
				html +=
					'<p class="revisions-digest-ai-summary"><strong>' +
					escapeHtml(
						__('AI-generated summary:', 'revisions-digest')
					) +
					'</strong> ' +
					escapeHtml(change.ai_summary) +
					'</p>';
			}

			// Authors and collapsible diff
			const authorNames = change.authors.map(function (author) {
				// Names arrive entity-encoded; decode so they are not escaped twice.
				return decodeEntities(author.display_name);
			});
			const summaryText = escapeHtml(
				getSummaryText(change.type, authorNames)
			);

			html += '<details class="revisions-digest-details">';
			html += '<summary>' + summaryText;
			if (change.time_ago) {
				html += ' <time class="revisions-digest-time"';
				if (change.modified_gmt) {
					// The REST date is GMT without an offset; add one so the value is unambiguous.
					html +=
						' datetime="' +
						escapeHtml(change.modified_gmt + '+00:00') +
						'"';
				}
				html += '>' + escapeHtml(change.time_ago) + '</time>';
			}
			html += '</summary>';

			const statusText = getStatusText(change.type);
			if (statusText) {
				html +=
					'<p class="revisions-digest-status">' +
					escapeHtml(statusText) +
					'</p>';
			}

			if (change.title_rendered) {
				html +=
					'<h4>' +
					escapeHtml(__('Title', 'revisions-digest')) +
					'</h4>';
				html +=
					'<table class="diff">' + change.title_rendered + '</table>';
			}
			if (change.excerpt_rendered) {
				html +=
					'<h4>' +
					escapeHtml(__('Excerpt', 'revisions-digest')) +
					'</h4>';
				html +=
					'<table class="diff">' +
					change.excerpt_rendered +
					'</table>';
			}
			if (change.rendered) {
				html +=
					'<h4>' +
					escapeHtml(__('Content', 'revisions-digest')) +
					'</h4>';
				html += '<table class="diff">' + change.rendered + '</table>';
			}
			html += renderMetaChanges(change.meta_changes);

			html += '</details>';
			html += '</div>';
		});

		html += renderOmittedNotice(countNotShown(response));

		resultsContainer.innerHTML = html;
		syncReviewed();
	}

	/**
	 * Get the opening tag of an entry, carrying its review state.
	 *
	 * @param {Object} change Change from the REST response.
	 * @return {string} Opening div tag.
	 */
	function getBlockOpenTag(change) {
		if (!change.review_key) {
			return '<div class="activity-block" data-digest-entry>';
		}

		return (
			'<div class="activity-block' +
			(change.reviewed ? ' is-reviewed' : '') +
			'" data-digest-entry data-post-id="' +
			escapeHtml(String(change.post_id)) +
			'" data-review-key="' +
			escapeHtml(change.review_key) +
			'">'
		);
	}

	/**
	 * Get the label of an entry's review button.
	 *
	 * @param {boolean} reviewed Whether the entry is marked reviewed.
	 * @return {string} Button label.
	 */
	function getReviewButtonLabel(reviewed) {
		return reviewed
			? __('Mark not reviewed', 'revisions-digest')
			: __('Mark reviewed', 'revisions-digest');
	}

	/**
	 * Get the button that marks an entry reviewed or not reviewed.
	 *
	 * @param {Object} change Change from the REST response.
	 * @return {string} Button markup with a leading space, or an empty string.
	 */
	function getReviewButtonHtml(change) {
		if (!change.review_key) {
			return '';
		}

		return (
			' <button type="button" class="button-link revisions-digest-review-button">' +
			escapeHtml(getReviewButtonLabel(!!change.reviewed)) +
			'<span class="screen-reader-text">: ' +
			escapeHtml(decodeEntities(change.post_title)) +
			'</span></button>'
		);
	}

	/**
	 * Mark an entry reviewed or not reviewed when its button is clicked.
	 *
	 * @param {Event} event Click event.
	 */
	function onReviewClick(event) {
		const button = event.target.closest('.revisions-digest-review-button');
		if (!button || button.getAttribute('aria-disabled') === 'true') {
			return;
		}

		const block = button.closest('[data-digest-entry]');
		const reviewed = !block.classList.contains('is-reviewed');

		// aria-disabled rather than disabled, so the button keeps focus.
		button.setAttribute('aria-disabled', 'true');

		wp.apiFetch({
			path: 'revisions-digest/v1/reviewed',
			method: 'POST',
			data: {
				post_id: parseInt(block.getAttribute('data-post-id'), 10),
				key: block.getAttribute('data-review-key'),
				reviewed,
			},
		})
			.then(function () {
				block.classList.toggle('is-reviewed', reviewed);
				button.firstChild.textContent = getReviewButtonLabel(reviewed);

				const hidden =
					reviewed &&
					!(showReviewedInput && showReviewedInput.checked);
				if (hidden) {
					moveFocusFrom(block);
				}
				syncReviewed();

				let message = __('Marked not reviewed.', 'revisions-digest');
				if (hidden) {
					message = __(
						'Marked reviewed and hidden.',
						'revisions-digest'
					);
				} else if (reviewed) {
					message = __('Marked reviewed.', 'revisions-digest');
				}
				speak(message);
			})
			.catch(function (error) {
				speak(
					error.message ||
						__(
							'The change could not be marked.',
							'revisions-digest'
						),
					'assertive'
				);
			})
			.finally(function () {
				button.removeAttribute('aria-disabled');
			});
	}

	/**
	 * Move focus off an entry that is about to be hidden.
	 *
	 * Goes to the next visible entry's review button, then the previous one,
	 * then the "show reviewed" toggle.
	 *
	 * @param {Element} block The entry being hidden.
	 */
	function moveFocusFrom(block) {
		const isVisible = function (element) {
			return (
				element &&
				element.hasAttribute('data-digest-entry') &&
				!element.classList.contains('is-reviewed')
			);
		};

		let target = block.nextElementSibling;
		while (target && !isVisible(target)) {
			target = target.nextElementSibling;
		}
		if (!target) {
			target = block.previousElementSibling;
			while (target && !isVisible(target)) {
				target = target.previousElementSibling;
			}
		}

		const button =
			target && target.querySelector('.revisions-digest-review-button');
		if (button) {
			button.focus();
		} else if (showReviewedInput) {
			// The toggle is shown by syncReviewed(), which runs right after.
			showReviewedInput.closest('p').hidden = false;
			showReviewedInput.focus();
		}
	}

	/**
	 * Update the "show reviewed" toggle and the notice shown when every
	 * entry is hidden. Entries themselves are shown and hidden by CSS.
	 */
	function syncReviewed() {
		if (!showReviewedInput) {
			return;
		}

		// Only digest entries: the subscription form is an .activity-block too.
		const blocks = resultsContainer.querySelectorAll('[data-digest-entry]');
		const reviewed = resultsContainer.querySelectorAll(
			'[data-digest-entry].is-reviewed'
		).length;
		// With changes left out of the list, not every change has been seen.
		const allShown = !resultsContainer.querySelector(
			'.revisions-digest-omitted'
		);

		showReviewedInput.closest('p').hidden = reviewed === 0;
		widget.querySelector('.revisions-digest-reviewed-label').textContent =
			sprintf(
				/* translators: %s: number of changes marked reviewed */
				_n(
					'Show %s reviewed change',
					'Show %s reviewed changes',
					reviewed,
					'revisions-digest'
				),
				formatNumber(reviewed)
			);
		widget.querySelector('.revisions-digest-all-reviewed').hidden = !(
			reviewed > 0 &&
			reviewed === blocks.length &&
			allShown &&
			!showReviewedInput.checked
		);
	}

	/**
	 * Announce a message to screen readers.
	 *
	 * @param {string} message      Message.
	 * @param {string} [politeness] 'polite' or 'assertive'.
	 */
	function speak(message, politeness) {
		if (wp.a11y && wp.a11y.speak) {
			wp.a11y.speak(message, politeness || 'polite');
		}
	}

	/**
	 * Render term, featured image and custom field changes, to match
	 * Meta_Changes::render_html() in PHP.
	 *
	 * @param {Array} metaChanges Changes from the REST response.
	 * @return {string} HTML, or an empty string when there are none.
	 */
	function renderMetaChanges(metaChanges) {
		if (!Array.isArray(metaChanges) || metaChanges.length === 0) {
			return '';
		}

		let items = '';
		metaChanges.forEach(function (metaChange) {
			items +=
				'<li><strong>' +
				escapeHtml(metaChange.label) +
				':</strong> ' +
				escapeHtml(metaChange.description) +
				'</li>';
		});

		return (
			'<h4>' +
			escapeHtml(
				__('Terms, featured image and fields', 'revisions-digest')
			) +
			'</h4><ul class="revisions-digest-meta-changes">' +
			items +
			'</ul>'
		);
	}

	/**
	 * Get the maximum number of changes the widget shows.
	 *
	 * @return {number} The limit set by the server, or 20 without one. Never
	 *                  more than 100, the most the REST endpoint returns.
	 */
	function getWidgetLimit() {
		const data = window.revisionsDigestData || {};
		const limit = parseInt(data.widgetLimit, 10);

		return limit > 0 ? Math.min(limit, 100) : 20;
	}

	/**
	 * Count the changes that are not shown: those past the widget limit,
	 * plus those the digest left out.
	 *
	 * @param {Object} response API response.
	 * @return {number} Number of changes not shown.
	 */
	function countNotShown(response) {
		const shown = response.changes ? response.changes.length : 0;
		const total = parseInt(response.total, 10) || 0;
		const omitted = parseInt(response.omitted, 10) || 0;

		return Math.max(0, total - shown) + omitted;
	}

	/**
	 * Render the notice shown when the digest leaves changes out.
	 *
	 * @param {number} omitted Number of changes not shown.
	 * @return {string} Notice HTML, or an empty string when nothing was left out.
	 */
	function renderOmittedNotice(omitted) {
		const count = parseInt(omitted, 10);
		if (!count || count < 1) {
			return '';
		}

		const text = sprintf(
			/* translators: %s: number of changes */
			_n(
				'Up to %s more change is not shown.',
				'Up to %s more changes are not shown.',
				count,
				'revisions-digest'
			),
			formatNumber(count)
		);

		return (
			'<p class="revisions-digest-omitted">' + escapeHtml(text) + '</p>'
		);
	}

	/**
	 * Format a number for the admin locale, to match number_format_i18n().
	 *
	 * @param {number} number Number to format.
	 * @return {string} Formatted number.
	 */
	function formatNumber(number) {
		try {
			return number.toLocaleString(
				document.documentElement.lang || undefined
			);
		} catch (e) {
			return String(number);
		}
	}

	/**
	 * Get the summary line naming who is behind a change.
	 *
	 * Only edits are "changed by" someone; added and removed entries name the
	 * post author. Matches get_change_byline() in PHP.
	 *
	 * @param {string}   type        Change type: modified, added or removed.
	 * @param {string[]} authorNames Author display names.
	 * @return {string} Unescaped summary text.
	 */
	function getSummaryText(type, authorNames) {
		if (authorNames.length === 0) {
			if ('added' === type) {
				return __('New content', 'revisions-digest');
			}
			if ('removed' === type) {
				return __('Removed content', 'revisions-digest');
			}
			return __('View changes', 'revisions-digest');
		}

		const list = formatAuthorList(authorNames);

		if ('added' === type) {
			/* translators: %s: list of author names */
			return sprintf(__('New content by %s', 'revisions-digest'), list);
		}
		if ('removed' === type) {
			return sprintf(
				/* translators: %s: list of author names */
				__('Removed content by %s', 'revisions-digest'),
				list
			);
		}
		/* translators: %s: list of author names */
		return sprintf(__('Changed by %s', 'revisions-digest'), list);
	}

	/**
	 * Get the status line for added and removed entries.
	 *
	 * @param {string} type Change type: modified, added or removed.
	 * @return {string} Unescaped status text, or an empty string for edits.
	 */
	function getStatusText(type) {
		if ('added' === type) {
			return __(
				'New content published in this period.',
				'revisions-digest'
			);
		}
		if ('removed' === type) {
			return __('Content removed in this period.', 'revisions-digest');
		}
		return '';
	}

	/**
	 * Format a list of author names.
	 *
	 * @param {Array} names Array of author names.
	 * @return {string} Formatted string.
	 */
	function formatAuthorList(names) {
		if (names.length === 0) {
			return '';
		}
		if (names.length === 1) {
			return names[0];
		}
		if (names.length === 2) {
			return sprintf(
				/* translators: 1: first author name, 2: second author name */
				__('%1$s and %2$s', 'revisions-digest'),
				names[0],
				names[1]
			);
		}
		return sprintf(
			/* translators: 1: comma-separated list of author names, 2: last author name */
			__('%1$s, and %2$s', 'revisions-digest'),
			names.slice(0, -1).reduce(function (list, name) {
				return sprintf(
					/* translators: 1: author names so far, 2: next author name */
					__('%1$s, %2$s', 'revisions-digest'),
					list,
					name
				);
			}),
			names[names.length - 1]
		);
	}

	/**
	 * Decode the HTML entities in a string.
	 *
	 * The REST API returns the rendered title, entities included. A textarea
	 * holds text only, so entities are decoded and any tags stay as text.
	 *
	 * @param {string} html Text that may contain HTML entities.
	 * @return {string} The text with entities decoded.
	 */
	function decodeEntities(html) {
		if (!html) {
			return '';
		}
		const textarea = document.createElement('textarea');
		textarea.innerHTML = html;
		return textarea.value;
	}

	/**
	 * Escape HTML special characters, including quotes so the result is
	 * safe inside a quoted attribute value.
	 *
	 * @param {string} text Text to escape.
	 * @return {string} Escaped text.
	 */
	function escapeHtml(text) {
		if (!text) {
			return '';
		}
		const div = document.createElement('div');
		div.textContent = text;
		return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#039;');
	}

	// Initialize when DOM is ready.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
