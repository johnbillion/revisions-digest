/**
 * Revisions Digest full-page screen.
 *
 * Reads the digest from the REST endpoint and renders filters, side-by-side
 * diffs and pagination with WordPress components. Plain JavaScript, so there
 * is no build step.
 *
 * @package
 */

(function () {
	'use strict';

	const {
		createElement: el,
		Fragment,
		useState,
		useEffect,
		useRef,
	} = wp.element;
	const {
		Button,
		Card,
		CardBody,
		CardHeader,
		Notice,
		SelectControl,
		Spinner,
		ToggleControl,
	} = wp.components;
	const { __, _n, sprintf } = wp.i18n;
	const { speak } = wp.a11y;
	const { addQueryArgs, getQueryArgs } = wp.url;
	const { decodeEntities } = wp.htmlEntities;

	const config = window.revisionsDigestScreen || {};

	// Two diff columns are too narrow to read on a phone, so small screens start with one.
	const DEFAULT_SPLIT_VIEW = window.matchMedia
		? window.matchMedia('(min-width: 783px)').matches
		: true;
	const ROUTE = 'revisions-digest/v1/digest';

	/**
	 * Get the values of a list of options.
	 *
	 * @param {Array} options Options with a `value`.
	 * @return {Array} The values.
	 */
	function valuesOf(options) {
		return (options || []).map(function (option) {
			return option.value;
		});
	}

	/**
	 * Read the filters from the current URL, falling back to the defaults.
	 *
	 * @return {Object} Filter state.
	 */
	function getStateFromUrl() {
		const args = getQueryArgs(window.location.href);
		const periods = valuesOf(config.periods);
		const groupings = valuesOf(config.groupings);
		const postTypes = valuesOf(config.postTypes);
		const author = parseInt(args.changed_by, 10);
		const page = parseInt(args.paged, 10);
		const defaultPeriod =
			(config.defaults && config.defaults.period) || 'week';

		return {
			period: periods.includes(args.period) ? args.period : defaultPeriod,
			postType: postTypes.includes(args.content_type)
				? args.content_type
				: '',
			author: author > 0 ? author : 0,
			mine: args.mine === '1',
			groupBy: groupings.includes(args.group_by) ? args.group_by : 'post',
			splitView:
				args.split === '1' ||
				(args.split !== '0' && DEFAULT_SPLIT_VIEW),
			page: page > 0 ? page : 1,
		};
	}

	/**
	 * Write the filters to the URL, so the view can be bookmarked and shared.
	 *
	 * @param {Object}  state   Filter state.
	 * @param {boolean} replace Whether to replace the history entry instead of adding one.
	 */
	function setUrlFromState(state, replace) {
		const url = addQueryArgs(window.location.pathname, {
			page: getQueryArgs(window.location.href).page,
			period: state.period,
			content_type: state.postType || undefined,
			changed_by: state.author || undefined,
			mine: state.mine ? '1' : undefined,
			group_by: 'post' === state.groupBy ? undefined : state.groupBy,
			split:
				state.splitView === DEFAULT_SPLIT_VIEW
					? undefined
					: (state.splitView && '1') || '0',
			paged: state.page > 1 ? state.page : undefined,
		});

		if (url === window.location.pathname + window.location.search) {
			return;
		}

		if (replace) {
			window.history.replaceState(state, '', url);
		} else {
			window.history.pushState(state, '', url);
		}
	}

	/**
	 * Get a readable message from a failed request.
	 *
	 * With `parse: false`, apiFetch rejects with the raw Response for an HTTP
	 * error, so the server's message has to be read from its body.
	 *
	 * @param {*} err The rejection value.
	 * @return {Promise<string>} The message.
	 */
	function getErrorMessage(err) {
		const fallback = __(
			'An error occurred while fetching data.',
			'revisions-digest'
		);

		if (err && typeof err.json === 'function') {
			return err
				.json()
				.then(function (body) {
					return (body && body.message) || fallback;
				})
				.catch(function () {
					return fallback;
				});
		}

		return Promise.resolve((err && err.message) || fallback);
	}

	/**
	 * Get the note for changes the digest left out because a query hit its limit.
	 *
	 * @param {*} omitted The response's `omitted` count.
	 * @return {string} The note, or an empty string when nothing was left out.
	 */
	function getOmittedText(omitted) {
		const count = parseInt(omitted, 10);
		if (!count || count < 1) {
			return '';
		}

		return sprintf(
			/* translators: %s: number of changes */
			_n(
				'Up to %s more change is not shown.',
				'Up to %s more changes are not shown.',
				count,
				'revisions-digest'
			),
			count.toLocaleString()
		);
	}

	/**
	 * Format a list of author names.
	 *
	 * @param {Array} names Author names.
	 * @return {string} The names as one translated list.
	 */
	function formatAuthorList(names) {
		if (names.length < 2) {
			return names.join('');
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
	 * A diff table for one field of a change.
	 *
	 * @param {Object}  props           Component props.
	 * @param {string}  props.label     Name of the field.
	 * @param {string}  props.html      Rendered diff rows from the server.
	 * @param {boolean} props.splitView Whether the rows have before and after columns.
	 * @param {number}  props.level     Heading level.
	 * @return {Element} The diff.
	 */
	function DiffSection(props) {
		const header = props.splitView
			? el(
					'thead',
					null,
					el(
						'tr',
						{ className: 'diff-sub-title' },
						el(
							'th',
							{ scope: 'col' },
							__('Before', 'revisions-digest')
						),
						el(
							'th',
							{ scope: 'col' },
							__('After', 'revisions-digest')
						)
					)
				)
			: null;

		return el(
			'div',
			{ className: 'revisions-digest-screen-diff' },
			el('h' + props.level, null, props.label),
			el(
				'table',
				{ className: props.splitView ? 'diff is-split-view' : 'diff' },
				header,
				// Rows rendered by WP_Text_Diff_Renderer_Table, which escapes the content.
				el('tbody', { dangerouslySetInnerHTML: { __html: props.html } })
			)
		);
	}

	/**
	 * One entry in the digest.
	 *
	 * @param {Object}  props           Component props.
	 * @param {Object}  props.change    Change from the REST response.
	 * @param {boolean} props.splitView Whether the diffs are side by side.
	 * @param {number}  props.level     Heading level of the entry title.
	 * @return {Element} The entry.
	 */
	function ChangeCard(props) {
		const change = props.change;
		const title =
			decodeEntities(change.post_title) ||
			__('(no title)', 'revisions-digest');
		const names = (change.authors || []).map(function (author) {
			return decodeEntities(author.display_name);
		});

		let summary;
		if (names.length && 'added' === change.type) {
			summary = sprintf(
				/* translators: %s: list of author names */
				__('New content by %s', 'revisions-digest'),
				formatAuthorList(names)
			);
		} else if (names.length && 'removed' === change.type) {
			summary = sprintf(
				/* translators: %s: list of author names */
				__('Removed content by %s', 'revisions-digest'),
				formatAuthorList(names)
			);
		} else if (names.length) {
			summary = sprintf(
				/* translators: %s: list of author names */
				__('Changed by %s', 'revisions-digest'),
				formatAuthorList(names)
			);
		} else if ('added' === change.type) {
			summary = __('New content', 'revisions-digest');
		} else if ('removed' === change.type) {
			summary = __('Removed content', 'revisions-digest');
		} else {
			summary = __('View changes', 'revisions-digest');
		}

		let status = null;
		if ('added' === change.type) {
			status = __(
				'New content published in this period.',
				'revisions-digest'
			);
		} else if ('removed' === change.type) {
			status = __('Content removed in this period.', 'revisions-digest');
		}

		// A block diff has one column even when the other diffs are side by side.
		const contentSplit = props.splitView && 'blocks' !== change.diff_format;
		const sections = [
			[
				__('Title', 'revisions-digest'),
				change.title_rendered,
				props.splitView,
			],
			[
				__('Excerpt', 'revisions-digest'),
				change.excerpt_rendered,
				props.splitView,
			],
			[__('Content', 'revisions-digest'), change.rendered, contentSplit],
		].filter(function (section) {
			return !!section[1];
		});

		return el(
			Card,
			{ className: 'revisions-digest-screen-entry', as: 'article' },
			el(
				CardHeader,
				{ className: 'revisions-digest-screen-entry-head' },
				el(
					'div',
					{ className: 'revisions-digest-screen-entry-header' },
					el(
						'h' + props.level,
						{ className: 'revisions-digest-screen-entry-title' },
						change.post_url
							? el('a', { href: change.post_url }, title)
							: title
					),
					el(
						'p',
						{ className: 'revisions-digest-screen-meta' },
						summary,
						change.time_ago
							? el(
									'time',
									{
										className: 'revisions-digest-time',
										// The REST date is GMT without an offset.
										dateTime: change.modified_gmt
											? change.modified_gmt + '+00:00'
											: undefined,
									},
									change.time_ago
								)
							: null
					)
				),
				el(
					'div',
					{ className: 'revisions-digest-screen-actions' },
					el(ReviewButton, { change, title }),
					change.revision_url
						? el(
								Button,
								{
									variant: 'secondary',
									size: 'compact',
									href: change.revision_url,
								},
								__('Revisions', 'revisions-digest')
							)
						: null,
					change.edit_url
						? el(
								Button,
								{
									variant: 'secondary',
									size: 'compact',
									href: change.edit_url,
								},
								__('Edit', 'revisions-digest')
							)
						: null
				)
			),
			el(
				CardBody,
				null,
				status
					? el('p', { className: 'revisions-digest-status' }, status)
					: null,
				// Model output, labelled as AI-generated. React escapes the text.
				change.ai_summary
					? el(
							'p',
							{ className: 'revisions-digest-ai-summary' },
							el(
								'strong',
								null,
								__('AI-generated summary:', 'revisions-digest')
							),
							' ',
							change.ai_summary
						)
					: null,
				sections.map(function (section) {
					return el(DiffSection, {
						key: section[0],
						label: section[0],
						html: section[1],
						splitView: section[2],
						level: props.level + 1,
					});
				}),
				el(MetaChanges, {
					changes: change.meta_changes,
					level: props.level + 1,
				})
			)
		);
	}

	/**
	 * Term, featured image and custom field changes, to match
	 * Meta_Changes::render_html() in PHP.
	 *
	 * @param {Object} props         Component props.
	 * @param {Array}  props.changes Changes from the REST response.
	 * @param {number} props.level   Heading level.
	 * @return {Element|null} The list, or null when there are none.
	 */
	function MetaChanges(props) {
		if (!Array.isArray(props.changes) || props.changes.length === 0) {
			return null;
		}

		return el(
			'div',
			{ className: 'revisions-digest-screen-meta-changes' },
			el(
				'h' + props.level,
				null,
				__('Terms, featured image and fields', 'revisions-digest')
			),
			el(
				'ul',
				{ className: 'revisions-digest-meta-changes' },
				props.changes.map(function (metaChange, index) {
					return el(
						'li',
						{ key: index },
						el('strong', null, metaChange.label + ':'),
						' ',
						metaChange.description
					);
				})
			)
		);
	}

	/**
	 * Button that marks a change reviewed or not reviewed for the current user.
	 *
	 * The screen lists every change, reviewed or not, so marking only changes
	 * the button. Hiding reviewed changes is left to the dashboard widget.
	 *
	 * @param {Object} props        Component props.
	 * @param {Object} props.change Change from the REST response.
	 * @param {string} props.title  Decoded post title, for screen readers.
	 * @return {Element|null} The button, or null when the change cannot be marked.
	 */
	function ReviewButton(props) {
		const change = props.change;
		const [reviewed, setReviewed] = useState(!!change.reviewed);
		const [busy, setBusy] = useState(false);

		// A new response can bring a new key or state for the same post.
		useEffect(
			function () {
				setReviewed(!!change.reviewed);
			},
			[change.review_key, change.reviewed]
		);

		if (!change.review_key) {
			return null;
		}

		function onClick() {
			if (busy) {
				return;
			}

			const next = !reviewed;
			setBusy(true);

			wp.apiFetch({
				path: 'revisions-digest/v1/reviewed',
				method: 'POST',
				data: {
					post_id: change.post_id,
					key: change.review_key,
					reviewed: next,
				},
			})
				.then(function () {
					setReviewed(next);
					speak(
						next
							? __('Marked reviewed.', 'revisions-digest')
							: __('Marked not reviewed.', 'revisions-digest')
					);
				})
				.catch(function (err) {
					speak(
						(err && err.message) ||
							__(
								'The change could not be marked.',
								'revisions-digest'
							),
						'assertive'
					);
				})
				.finally(function () {
					setBusy(false);
				});
		}

		return el(
			Button,
			{
				variant: 'secondary',
				size: 'compact',
				className: 'revisions-digest-review-button',
				'aria-disabled': busy,
				onClick,
			},
			reviewed
				? __('Mark not reviewed', 'revisions-digest')
				: __('Mark reviewed', 'revisions-digest'),
			el('span', { className: 'screen-reader-text' }, ': ' + props.title)
		);
	}

	/**
	 * Previous and next page controls.
	 *
	 * @param {Object}   props            Component props.
	 * @param {number}   props.page       Current page.
	 * @param {number}   props.totalPages Number of pages.
	 * @param {Function} props.onChange   Called with the page to show.
	 * @return {Element|null} The controls, or null for a single page.
	 */
	function Pagination(props) {
		if (props.totalPages < 2) {
			return null;
		}

		/**
		 * A button that goes to a page.
		 *
		 * @param {string} key    Element key.
		 * @param {number} target Page to go to.
		 * @param {string} symbol Visible label.
		 * @param {string} label  Accessible label.
		 * @return {Element} The button.
		 */
		function pageButton(key, target, symbol, label) {
			const current =
				target === props.page ||
				target < 1 ||
				target > props.totalPages;
			return el(
				Button,
				{
					key,
					variant: 'secondary',
					size: 'compact',
					label,
					showTooltip: false,
					disabled: current,
					accessibleWhenDisabled: true,
					onClick() {
						props.onChange(target);
					},
				},
				symbol
			);
		}

		return el(
			'nav',
			{
				className: 'revisions-digest-screen-pagination',
				'aria-label': __('Pages of changes', 'revisions-digest'),
			},
			pageButton('first', 1, '«', __('First page', 'revisions-digest')),
			pageButton(
				'prev',
				props.page - 1,
				'‹',
				__('Previous page', 'revisions-digest')
			),
			el(
				'span',
				{ className: 'revisions-digest-screen-page-of' },
				sprintf(
					/* translators: 1: current page number, 2: total number of pages */
					__('Page %1$d of %2$d', 'revisions-digest'),
					props.page,
					props.totalPages
				)
			),
			pageButton(
				'next',
				props.page + 1,
				'›',
				__('Next page', 'revisions-digest')
			),
			pageButton(
				'last',
				props.totalPages,
				'»',
				__('Last page', 'revisions-digest')
			)
		);
	}

	/**
	 * The whole screen: filters, results and pagination.
	 *
	 * @return {Element} The screen.
	 */
	function Screen() {
		const [state, setState] = useState(getStateFromUrl);
		const [result, setResult] = useState(null);
		const [authors, setAuthors] = useState([]);
		const [loading, setLoading] = useState(true);
		const [error, setError] = useState('');
		const headingRef = useRef(null);
		const focusAfterLoad = useRef(false);
		const quietLoad = useRef(false);
		const requestId = useRef(0);

		// Follow the browser's back and forward buttons.
		useEffect(function () {
			function onPopState() {
				setState(getStateFromUrl());
			}
			window.addEventListener('popstate', onPopState);
			return function () {
				window.removeEventListener('popstate', onPopState);
			};
		}, []);

		useEffect(
			function () {
				const id = ++requestId.current;
				setLoading(true);
				setError('');

				wp.apiFetch({
					path: addQueryArgs(ROUTE, {
						period: state.period,
						group_by: state.groupBy,
						post_type: state.postType || undefined,
						author: state.author || undefined,
						mine: state.mine || undefined,
						split_view: state.splitView,
						page: state.page,
						per_page: config.perPage || 10,
					}),
					parse: false,
				})
					.then(function (response) {
						return response.json().then(function (data) {
							return {
								data,
								total:
									parseInt(
										response.headers.get('X-WP-Total'),
										10
									) || 0,
								totalPages:
									parseInt(
										response.headers.get('X-WP-TotalPages'),
										10
									) || 0,
							};
						});
					})
					.then(function (next) {
						if (id !== requestId.current) {
							return;
						}

						// A page past the end, eg. after content was removed: show the last one.
						if (
							next.totalPages > 0 &&
							state.page > next.totalPages
						) {
							updateState({ page: next.totalPages }, true);
							return;
						}

						setResult(next);
						setAuthors(next.data.authors || []);
						setLoading(false);

						// Switching the diff layout does not change the results, so say nothing.
						const quiet = quietLoad.current;
						quietLoad.current = false;

						const omittedText = getOmittedText(next.data.omitted);

						if (quiet) {
							// Nothing to announce.
						} else if (next.total === 0) {
							speak(
								[
									__('No changes found.', 'revisions-digest'),
									omittedText,
								].join(' ')
							);
						} else {
							speak(
								[
									sprintf(
										/* translators: 1: number of changes, 2: current page, 3: number of pages */
										_n(
											'%1$d change found. Page %2$d of %3$d.',
											'%1$d changes found. Page %2$d of %3$d.',
											next.total,
											'revisions-digest'
										),
										next.total,
										state.page,
										Math.max(1, next.totalPages)
									),
									omittedText,
								].join(' ')
							);
						}

						if (focusAfterLoad.current && headingRef.current) {
							focusAfterLoad.current = false;
							headingRef.current.focus();
						}
					})
					.catch(function (err) {
						return getErrorMessage(err).then(function (message) {
							if (id !== requestId.current) {
								return;
							}
							// The old count and pages no longer match what was asked for.
							setResult(null);
							setLoading(false);
							setError(message);
							speak(message, 'assertive');
							quietLoad.current = false;

							if (focusAfterLoad.current && headingRef.current) {
								headingRef.current.focus();
							}
							focusAfterLoad.current = false;
						});
					});
			},
			// eslint-disable-next-line react-hooks/exhaustive-deps
			[
				state.period,
				state.postType,
				state.author,
				state.mine,
				state.groupBy,
				state.splitView,
				state.page,
			]
		);

		/**
		 * Change some filters, going back to the first page unless the page is set.
		 *
		 * @param {Object}  changes Filter values to change.
		 * @param {boolean} replace Whether to replace the history entry.
		 */
		function updateState(changes, replace) {
			const next = Object.assign({}, state, { page: 1 }, changes);
			setUrlFromState(next, replace);
			setState(next);
		}

		function onPageChange(page) {
			focusAfterLoad.current = true;
			updateState({ page });
		}

		const authorOptions = [
			{ value: '0', label: __('All authors', 'revisions-digest') },
		].concat(
			authors.map(function (author) {
				return {
					value: String(author.id),
					label: decodeEntities(author.display_name),
				};
			})
		);
		// Keep a chosen author listed even when they have no changes in this period.
		if (
			state.author &&
			!authors.some(function (author) {
				return author.id === state.author;
			})
		) {
			authorOptions.push({
				value: String(state.author),
				/* translators: %d: user ID */
				label: sprintf(__('User %d', 'revisions-digest'), state.author),
			});
		}

		const filters = el(
			'div',
			{
				className: 'revisions-digest-screen-filters',
				role: 'search',
				'aria-label': __('Filter changes', 'revisions-digest'),
			},
			el(SelectControl, {
				label: __('Period', 'revisions-digest'),
				value: state.period,
				options: config.periods || [],
				onChange(period) {
					updateState({ period });
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			}),
			el(SelectControl, {
				label: __('Content type', 'revisions-digest'),
				value: state.postType,
				options: [
					{ value: '', label: __('All types', 'revisions-digest') },
				].concat(config.postTypes || []),
				onChange(postType) {
					updateState({ postType });
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			}),
			el(SelectControl, {
				label: __('Author', 'revisions-digest'),
				value: String(state.author),
				options: authorOptions,
				onChange(author) {
					updateState({ author: parseInt(author, 10) || 0 });
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			}),
			el(ToggleControl, {
				label: __('My content', 'revisions-digest'),
				help: __(
					'Only changes other people made to posts you wrote.',
					'revisions-digest'
				),
				checked: state.mine,
				onChange(mine) {
					updateState({ mine });
				},
				__nextHasNoMarginBottom: true,
			}),
			el(SelectControl, {
				label: __('Group by', 'revisions-digest'),
				value: state.groupBy,
				options: config.groupings || [],
				onChange(groupBy) {
					updateState({ groupBy });
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			}),
			el(ToggleControl, {
				label: __('Side by side', 'revisions-digest'),
				checked: state.splitView,
				onChange(splitView) {
					quietLoad.current = true;
					updateState({ splitView, page: state.page }, true);
				},
				__nextHasNoMarginBottom: true,
			})
		);

		let body;
		if (error) {
			body = el(Notice, { status: 'error', isDismissible: false }, error);
		} else if (!result) {
			body = null;
		} else if (result.total === 0) {
			body = el(
				'p',
				{ className: 'revisions-digest-empty' },
				state.postType || state.author || state.mine
					? __('No changes match these filters.', 'revisions-digest')
					: __(
							'There have been no content changes in this period.',
							'revisions-digest'
						)
			);
		} else {
			const grouped = 'post' !== state.groupBy;
			const items = [];
			let lastGroup = null;

			result.data.changes.forEach(function (change) {
				if (grouped && change.group !== lastGroup) {
					lastGroup = change.group;
					items.push(
						el(
							'h3',
							{
								key: 'group-' + change.group,
								className: 'revisions-digest-screen-group',
							},
							decodeEntities(change.group_label || change.group)
						)
					);
				}
				items.push(
					el(ChangeCard, {
						key: change.post_id,
						change,
						splitView: !!result.data.split_view,
						level: grouped ? 4 : 3,
					})
				);
			});

			body = el(Fragment, null, items);
		}

		const omittedText =
			result && !error ? getOmittedText(result.data.omitted) : '';
		const omittedNotice = omittedText
			? el(
					Notice,
					{
						status: 'info',
						isDismissible: false,
						className: 'revisions-digest-screen-omitted',
					},
					omittedText
				)
			: null;

		const summary = result
			? sprintf(
					/* translators: %d: number of changes */
					_n(
						'%d change',
						'%d changes',
						result.total,
						'revisions-digest'
					),
					result.total
				)
			: __('Changes', 'revisions-digest');

		return el(
			Fragment,
			null,
			filters,
			el(
				'div',
				{
					className: 'revisions-digest-screen-results',
					'aria-busy': loading ? 'true' : 'false',
				},
				el(
					'div',
					{ className: 'revisions-digest-screen-summary' },
					el('h2', { ref: headingRef, tabIndex: -1 }, summary),
					loading ? el(Spinner, null) : null
				),
				omittedNotice,
				body,
				result
					? el(Pagination, {
							page: state.page,
							totalPages: result.totalPages,
							onChange: onPageChange,
						})
					: null
			)
		);
	}

	/**
	 * Mount the screen.
	 */
	function init() {
		const root = document.getElementById('revisions-digest-screen-root');
		if (!root) {
			return;
		}

		if (wp.element.createRoot) {
			wp.element.createRoot(root).render(el(Screen));
		} else {
			wp.element.render(el(Screen), root);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
