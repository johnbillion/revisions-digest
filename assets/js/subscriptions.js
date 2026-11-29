/**
 * Revisions Digest Subscription Management
 *
 * @package
 */

/* global revisionsDigestSubscriptions */

(function () {
	'use strict';

	const nonce = revisionsDigestSubscriptions.nonce;
	const ajaxurl = revisionsDigestSubscriptions.ajaxurl;
	const frequencyLabels = revisionsDigestSubscriptions.frequencyLabels;
	const i18n = revisionsDigestSubscriptions.i18n;
	// Set when the user may only subscribe their own address.
	const lockedEmail = revisionsDigestSubscriptions.lockedEmail || '';

	function showMessage(container, message, type) {
		let msgEl = container.querySelector('.revisions-digest-message');
		if (!msgEl) {
			msgEl = document.createElement('div');
			msgEl.className = 'revisions-digest-message';
			container.appendChild(msgEl);
		}
		msgEl.textContent = message;
		msgEl.className = 'revisions-digest-message ' + type;
		msgEl.style.display = 'block';
		setTimeout(function () {
			msgEl.style.display = 'none';
		}, 5000);
	}

	// Escapes quotes too, so the result is safe inside a quoted attribute value.
	function escapeHtml(text) {
		const div = document.createElement('div');
		div.textContent = text;
		return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#039;');
	}

	// Add the scope fields of a form to the request.
	function appendScope(form, formData) {
		if (!form.querySelector('input[name="scope_fields"]')) {
			return;
		}
		formData.append('scope_fields', '1');
		form.querySelectorAll('input[name="post_types[]"]:checked').forEach(
			function (input) {
				formData.append('post_types[]', input.value);
			}
		);
		const authors = form.querySelector('select[name="authors[]"]');
		if (authors) {
			Array.prototype.forEach.call(
				authors.selectedOptions,
				function (option) {
					formData.append('authors[]', option.value);
				}
			);
		}
		['post_ids', 'term_ids'].forEach(function (name) {
			const input = form.querySelector('input[name="' + name + '"]');
			if (input) {
				formData.append(name, input.value);
			}
		});
		const mine = form.querySelector('input[name="mine"]');
		if (mine && mine.checked) {
			formData.append('mine', '1');
		}
	}

	// Fill the scope fields of a form from a stored scope.
	function fillScope(form, scope) {
		scope = scope || {};
		const postTypes = scope.post_types || [];
		const authorIds = (scope.authors || []).map(String);
		form.querySelectorAll('input[name="post_types[]"]').forEach(
			function (input) {
				input.checked = postTypes.indexOf(input.value) !== -1;
			}
		);
		const authors = form.querySelector('select[name="authors[]"]');
		if (authors) {
			Array.prototype.forEach.call(authors.options, function (option) {
				option.selected = authorIds.indexOf(option.value) !== -1;
			});
		}
		['post_ids', 'term_ids'].forEach(function (name) {
			const input = form.querySelector('input[name="' + name + '"]');
			if (input) {
				input.value = (scope[name] || []).join(', ');
			}
		});
		const mine = form.querySelector('input[name="mine"]');
		if (mine) {
			mine.checked = !!scope.mine;
		}
		const details = form.querySelector('.revisions-digest-scope');
		if (details) {
			details.open =
				!!scope.mine ||
				postTypes.length > 0 ||
				authorIds.length > 0 ||
				(scope.post_ids || []).length > 0 ||
				(scope.term_ids || []).length > 0;
		}
	}

	// Add subscription form.
	const addForm = document.getElementById(
		'revisions-digest-add-subscription'
	);
	if (addForm) {
		addForm.addEventListener('submit', function (e) {
			e.preventDefault();
			const email = document.getElementById(
				'revisions-digest-email'
			).value;
			const frequency = document.getElementById(
				'revisions-digest-frequency'
			).value;

			const formData = new FormData();
			formData.append('action', 'revisions_digest_add_subscription');
			formData.append('nonce', nonce);
			formData.append('email', email);
			formData.append('frequency', frequency);
			appendScope(addForm, formData);

			fetch(ajaxurl, {
				method: 'POST',
				body: formData,
			})
				.then(function (response) {
					return response.json();
				})
				.then(function (data) {
					if (data.success) {
						showMessage(addForm, data.data.message, 'success');
						fillScope(addForm, {});
						let list = document.getElementById(
							'revisions-digest-subscription-list'
						);
						if (!list) {
							const h4 = document.createElement('h4');
							h4.textContent = i18n.currentSubscriptions;
							addForm.parentNode.appendChild(h4);
							list = document.createElement('ul');
							list.id = 'revisions-digest-subscription-list';
							addForm.parentNode.appendChild(list);
						}
						list.classList.remove('hidden');
						const li = document.createElement('li');
						li.setAttribute('data-id', data.data.id);
						li.innerHTML =
							'<span class="subscription-email">' +
							escapeHtml(data.data.email) +
							'</span> ' +
							'<span class="subscription-frequency">(' +
							escapeHtml(
								frequencyLabels[data.data.frequency] ||
									data.data.frequency
							) +
							')</span> ' +
							'<span class="subscription-scope">' +
							escapeHtml(data.data.scope_summary || '') +
							'</span> ' +
							'<span class="subscription-actions">' +
							'<a href="#" class="edit-subscription" data-id="' +
							escapeHtml(data.data.id) +
							'" data-email="' +
							escapeHtml(data.data.email) +
							'" data-frequency="' +
							escapeHtml(data.data.frequency) +
							'" data-scope="' +
							escapeHtml(JSON.stringify(data.data.scope || {})) +
							'">' +
							escapeHtml(i18n.edit) +
							'</a> | ' +
							'<a href="#" class="delete-subscription" data-id="' +
							escapeHtml(data.data.id) +
							'">' +
							escapeHtml(i18n.deleteLabel) +
							'</a> | ' +
							'<a href="#" class="test-subscription" data-id="' +
							escapeHtml(data.data.id) +
							'">' +
							escapeHtml(i18n.sendTest || 'Send Test') +
							'</a>' +
							'</span>';
						list.appendChild(li);
						bindDeleteHandlers();
						bindEditHandlers();
						bindTestHandlers();
					} else {
						showMessage(addForm, data.data.message, 'error');
					}
				})
				.catch(function () {
					showMessage(addForm, i18n.errorOccurred, 'error');
				});
		});
	}

	// Delete handlers.
	function bindDeleteHandlers() {
		const deleteLinks = document.querySelectorAll('.delete-subscription');
		deleteLinks.forEach(function (link) {
			link.onclick = function (e) {
				e.preventDefault();
				// eslint-disable-next-line no-alert
				if (!confirm(i18n.confirmDelete)) {
					return;
				}
				const id = this.getAttribute('data-id');
				const li = this.closest('li');

				const formData = new FormData();
				formData.append(
					'action',
					'revisions_digest_delete_subscription'
				);
				formData.append('nonce', nonce);
				formData.append('id', id);

				fetch(ajaxurl, {
					method: 'POST',
					body: formData,
				})
					.then(function (response) {
						return response.json();
					})
					.then(function (data) {
						if (data.success) {
							li.remove();
						} else {
							// eslint-disable-next-line no-alert
							alert(data.data.message);
						}
					})
					.catch(function () {
						// eslint-disable-next-line no-alert
						alert(i18n.errorOccurred);
					});
			};
		});
	}

	// Edit handlers.
	function bindEditHandlers() {
		const editLinks = document.querySelectorAll('.edit-subscription');
		editLinks.forEach(function (link) {
			link.onclick = function (e) {
				e.preventDefault();
				const id = this.getAttribute('data-id');
				const email = lockedEmail || this.getAttribute('data-email');
				const frequency = this.getAttribute('data-frequency');

				document.getElementById('edit-subscription-id').value = id;
				document.getElementById('edit-subscription-email').value =
					email;
				document.getElementById('edit-subscription-frequency').value =
					frequency;
				let scope = {};
				try {
					scope = JSON.parse(this.getAttribute('data-scope') || '{}');
				} catch (err) {
					scope = {};
				}
				fillScope(
					document.getElementById('revisions-digest-edit-form'),
					scope
				);

				const modal = document.getElementById(
					'revisions-digest-edit-modal'
				);
				modal.style.display = 'block';
			};
		});
	}

	// Edit form submission.
	const editForm = document.getElementById('revisions-digest-edit-form');
	if (editForm) {
		editForm.addEventListener('submit', function (e) {
			e.preventDefault();
			const id = document.getElementById('edit-subscription-id').value;
			const email = document.getElementById(
				'edit-subscription-email'
			).value;
			const frequency = document.getElementById(
				'edit-subscription-frequency'
			).value;

			const formData = new FormData();
			formData.append('action', 'revisions_digest_update_subscription');
			formData.append('nonce', nonce);
			formData.append('id', id);
			// A locked address is resolved by the server, so do not submit it.
			if (!lockedEmail) {
				formData.append('email', email);
			}
			formData.append('frequency', frequency);
			appendScope(editForm, formData);

			fetch(ajaxurl, {
				method: 'POST',
				body: formData,
			})
				.then(function (response) {
					return response.json();
				})
				.then(function (data) {
					if (data.success) {
						// Show the values the server stored.
						const storedEmail = data.data.email || email;
						const storedFrequency =
							data.data.frequency || frequency;
						const li = document.querySelector(
							'li[data-id="' + id + '"]'
						);
						if (li) {
							li.querySelector(
								'.subscription-email'
							).textContent = storedEmail;
							li.querySelector(
								'.subscription-frequency'
							).textContent =
								'(' +
								(frequencyLabels[storedFrequency] ||
									storedFrequency) +
								')';
							li.querySelector('.edit-subscription').setAttribute(
								'data-email',
								storedEmail
							);
							li.querySelector('.edit-subscription').setAttribute(
								'data-frequency',
								storedFrequency
							);
							li.querySelector('.edit-subscription').setAttribute(
								'data-scope',
								JSON.stringify(data.data.scope || {})
							);
							const scopeEl = li.querySelector(
								'.subscription-scope'
							);
							if (scopeEl) {
								scopeEl.textContent =
									data.data.scope_summary || '';
							}
						}
						document.getElementById(
							'revisions-digest-edit-modal'
						).style.display = 'none';
					} else {
						// eslint-disable-next-line no-alert
						alert(data.data.message);
					}
				})
				.catch(function () {
					// eslint-disable-next-line no-alert
					alert(i18n.errorOccurred);
				});
		});
	}

	// Cancel edit.
	const cancelBtn = document.querySelector('.cancel-edit');
	if (cancelBtn) {
		cancelBtn.addEventListener('click', function () {
			document.getElementById(
				'revisions-digest-edit-modal'
			).style.display = 'none';
		});
	}

	// Send test email handlers.
	function bindTestHandlers() {
		const testLinks = document.querySelectorAll('.test-subscription');
		testLinks.forEach(function (link) {
			link.onclick = function (e) {
				e.preventDefault();
				const id = this.getAttribute('data-id');
				const btn = this;
				btn.textContent = i18n.sending || 'Sending...';

				const formData = new FormData();
				formData.append('action', 'revisions_digest_send_test_email');
				formData.append('nonce', nonce);
				formData.append('id', id);

				fetch(ajaxurl, {
					method: 'POST',
					body: formData,
				})
					.then(function (response) {
						return response.json();
					})
					.then(function (data) {
						btn.textContent = i18n.sendTest || 'Send Test';
						if (data.success) {
							btn.textContent = i18n.sent || 'Sent!';
							setTimeout(function () {
								btn.textContent = i18n.sendTest || 'Send Test';
							}, 3000);
						} else {
							// eslint-disable-next-line no-alert
							alert(data.data.message);
						}
					})
					.catch(function () {
						btn.textContent = i18n.sendTest || 'Send Test';
						// eslint-disable-next-line no-alert
						alert(i18n.errorOccurred);
					});
			};
		});
	}

	// Initial binding.
	bindDeleteHandlers();
	bindEditHandlers();
	bindTestHandlers();
})();
