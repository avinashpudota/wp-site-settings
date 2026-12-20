(function () {
	'use strict';

	// 1. SMTP encryption -> default port sync.
	var encryptionInputs = document.querySelectorAll('input[name="avinash_site_settings[smtp_encryption]"]');
	var portInput = document.getElementById('avinash-smtp-port');

	if (encryptionInputs.length && portInput) {
		encryptionInputs.forEach(function (input) {
			input.addEventListener('change', function () {
				if (!input.checked) {
					return;
				}
				if (input.value === 'ssl' && (portInput.value === '' || portInput.value === '587' || portInput.value === '25')) {
					portInput.value = '465';
				}
				if (input.value === 'tls' && (portInput.value === '' || portInput.value === '465' || portInput.value === '25')) {
					portInput.value = '587';
				}
			});
		});
	}

	// 2. Password visibility toggles.
	document.querySelectorAll('[data-avinash-toggle-password]').forEach(function (button) {
		button.addEventListener('click', function () {
			var targetId = button.getAttribute('data-avinash-toggle-password');
			var field = targetId ? document.getElementById(targetId) : null;
			var icon = button.querySelector('.dashicons');

			if (!field) {
				return;
			}

			var show = field.type === 'password';
			field.type = show ? 'text' : 'password';
			button.setAttribute('aria-pressed', show ? 'true' : 'false');

			if (icon) {
				icon.classList.toggle('dashicons-visibility', !show);
				icon.classList.toggle('dashicons-hidden', show);
			}
		});
	});

	// 3. Dynamic Custom Functions snippet manager.
	var list = document.querySelector('[data-avinash-functions-list]');
	var template = document.querySelector('[data-avinash-function-template]');
	var addButton = document.querySelector('[data-avinash-add-function]');
	var isDirty = false;
	var unsavedPill = document.querySelector('[data-avinash-unsaved]');

	function markDirty() {
		if (!isDirty) {
			isDirty = true;
			if (unsavedPill) {
				unsavedPill.hidden = false;
			}
		}
	}

	if (list && template && addButton) {
		var functionIndex = list.querySelectorAll('[data-avinash-function-item]').length;

		function nextIndex() {
			functionIndex += 1;
			return 'new_' + functionIndex;
		}

		function bindRemove(button) {
			button.addEventListener('click', function () {
				var item = button.closest('[data-avinash-function-item]');
				if (!item) {
					return;
				}
				item.remove();
				markDirty();

				if (!list.querySelector('[data-avinash-function-item]')) {
					addFunction();
				}
			});
		}

		function addFunction() {
			var html = template.innerHTML.replace(/__INDEX__/g, nextIndex());
			var wrapper = document.createElement('div');
			wrapper.innerHTML = html.trim();

			if (!wrapper.firstElementChild) {
				return;
			}

			list.appendChild(wrapper.firstElementChild);

			var newItem = list.lastElementChild;
			var titleInput = newItem ? newItem.querySelector('input[type="text"]') : null;
			var removeButton = newItem ? newItem.querySelector('[data-avinash-remove-function]') : null;

			if (removeButton) {
				bindRemove(removeButton);
			}
			if (titleInput) {
				titleInput.focus();
			}
			markDirty();
		}

		addButton.addEventListener('click', addFunction);
		list.querySelectorAll('[data-avinash-remove-function]').forEach(bindRemove);
	}

	// 4. Tab-key indentation in code textareas (delegated for dynamic snippets).
	document.addEventListener('keydown', function (event) {
		var target = event.target;
		if (event.key === 'Tab' && target && target.matches && target.matches('textarea[data-avinash-code-editor]')) {
			event.preventDefault();
			var start = target.selectionStart;
			var end = target.selectionEnd;
			var value = target.value;
			target.value = value.substring(0, start) + '    ' + value.substring(end);
			target.selectionStart = start + 4;
			target.selectionEnd = start + 4;
			markDirty();
		}

		// Ctrl+S / Cmd+S shortcut to save active settings form.
		if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
			var settingsForm = document.getElementById('avinash-settings-form');
			if (settingsForm) {
				event.preventDefault();
				isDirty = false;
				if (typeof settingsForm.requestSubmit === 'function') {
					settingsForm.requestSubmit();
				} else {
					settingsForm.submit();
				}
			}
		}
	});

	// 5. Dirty form tracking & beforeunload guard.
	var trackedForm = document.querySelector('[data-avinash-track-dirty]');
	if (trackedForm) {
		trackedForm.addEventListener('input', markDirty);
		trackedForm.addEventListener('change', markDirty);
		trackedForm.addEventListener('submit', function () {
			isDirty = false;
		});

		window.addEventListener('beforeunload', function (event) {
			if (!isDirty) {
				return;
			}
			event.preventDefault();
			event.returnValue = '';
		});
	}

	// 6. Confirmations on destructive actions and busy state on submits.
	document.querySelectorAll('form').forEach(function (form) {
		form.addEventListener('submit', function (event) {
			var confirmMessage = form.getAttribute('data-avinash-confirm');
			if (confirmMessage && !window.confirm(confirmMessage)) {
				event.preventDefault();
				return;
			}

			var submitter = event.submitter || form.querySelector('button[type="submit"]');
			if (submitter && !submitter.classList.contains('avinash-link-button')) {
				submitter.classList.add('is-busy');
			}
		});
	});

	// 7. Instant table filtering (DB tables & cached static files).
	document.querySelectorAll('[data-avinash-table-filter]').forEach(function (input) {
		var tableId = input.getAttribute('data-avinash-table-filter');
		var table = tableId ? document.getElementById(tableId) : null;
		if (!table || !table.tBodies.length) {
			return;
		}

		input.addEventListener('input', function () {
			var needle = input.value.trim().toLowerCase();
			var rows = table.tBodies[0].rows;
			for (var i = 0; i < rows.length; i += 1) {
				var text = (rows[i].textContent || '').toLowerCase();
				rows[i].hidden = needle !== '' && text.indexOf(needle) === -1;
			}
		});
	});

	// 8. Bring inline test email result clearly into view.
	var testResult = document.getElementById('avinash-test-email-result');
	if (testResult && typeof testResult.scrollIntoView === 'function') {
		testResult.scrollIntoView({ behavior: 'smooth', block: 'center' });
	}
})();
