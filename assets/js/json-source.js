/* Native JSON admin forms; source values only enter the DOM as text. */
(function () {
	'use strict';
	const { __, sprintf } = wp.i18n;
		class JsonOperationError extends Error {}
	function init(form) {
		const existing = form.dataset.jsonExisting !== '0';
		const status = form.querySelector('[data-json-status]');
		const body = form.querySelector('[data-json-map] tbody');
		const preview = form.querySelector('[data-json-preview]');
		const inspection = form.querySelector('[data-json-inspection]');
		const reload = form.querySelector('[data-json-reload]');
		reload.addEventListener('click', () => window.location.reload());
		let fields = JSON.parse(form.dataset.jsonFields);
		let busy = false;
		let generation = 0;
		const input = name => form.elements.namedItem(name);
		const invalidate = () => {
			generation++;
			input('json_proof').value = '';
			input('json_digest').value = '';
			form.querySelectorAll('[data-json-reviewed]').forEach(button => { button.disabled = true; });
		};
		function fieldControl(tag, value, onChange) {
			const element = document.createElement(tag);
			if (tag === 'input') element.type = 'text';
			element.value = value;
			element.addEventListener('input', () => { onChange(element.value); invalidate(); });
			return element;
		}
		function mapRows() {
			body.replaceChildren();
			fields.forEach((field, index) => {
				if (!existing) field.key = 'c' + (index + 1);
				const row = document.createElement('tr');
				const cell = node => { const td = document.createElement('td'); td.append(node); row.append(td); };
				cell(document.createTextNode(field.key));
				const label = fieldControl('input', field.label, value => { field.label = value; });
				label.setAttribute('aria-label', __('Column label', '404ops-data-tables'));
				label.readOnly = existing;
				cell(label);
				const path = fieldControl('input', field.path, value => { field.path = value; });
				path.setAttribute('aria-label', __('JSON field path', '404ops-data-tables'));
				cell(path);
				const type = fieldControl('select', field.type, value => { field.type = value; });
				[['text', __('Text', '404ops-data-tables')], ['number', __('Number', '404ops-data-tables')], ['currency', sprintf(__('Currency (%s)', '404ops-data-tables'), field.currency || 'USD')], ['date', __('Date', '404ops-data-tables')], ['time', __('Time', '404ops-data-tables')], ['url', __('URL', '404ops-data-tables')], ['image', __('Image URL', '404ops-data-tables')], ['email', __('Email', '404ops-data-tables')]].forEach(([value, text]) => {
					const option = document.createElement('option'); option.value = value; option.textContent = text; type.append(option);
				});
				type.value = field.type;
				type.disabled = existing;
				type.setAttribute('aria-label', __('Column type', '404ops-data-tables'));
				cell(type);
				const required = document.createElement('input'); required.type = 'checkbox'; required.checked = field.required;
				required.setAttribute('aria-label', __('Require this field', '404ops-data-tables'));
				required.addEventListener('change', () => { field.required = required.checked; invalidate(); });
				cell(required);
				const actions = document.createElement('span');
				if (!existing) {
					[[__('Up', '404ops-data-tables'), -1], [__('Down', '404ops-data-tables'), 1], [__('Remove', '404ops-data-tables'), 0]].forEach(([text, move]) => {
						const button = document.createElement('button'); button.type = 'button'; button.className = 'button'; button.textContent = text;
						button.disabled = move !== 0 && (index + move < 0 || index + move >= fields.length);
						button.addEventListener('click', () => {
							if (move === 0) fields.splice(index, 1);
							else [fields[index], fields[index + move]] = [fields[index + move], fields[index]];
							invalidate(); mapRows();
						}); actions.append(button);
					});
				} else actions.textContent = __('Kept', '404ops-data-tables');
				cell(actions); body.append(row);
			});
		}
		function add(path = '', label = '') {
			if (fields.length >= 100) { status.textContent = __('At most 100 mapped columns are supported.', '404ops-data-tables'); return; }
			fields.push({ key: '', label, path, type: 'text', currency: 'USD', required: false });
			invalidate(); mapRows();
		}
		form.querySelector('[data-json-add]')?.addEventListener('click', () => add());
		function showKind() {
			const isFile = input('json_kind').value === 'file';
			form.querySelector('[data-json-file-controls]').hidden = !isFile;
			form.querySelector('[data-json-url-controls]').hidden = isFile;
			input('json_file').disabled = !isFile;
			['json_url', 'json_next', 'json_paginated'].forEach(name => { input(name).disabled = isFile; });
			if (input('json_schedule')) { input('json_schedule').disabled = isFile; }
		}
		form.addEventListener('input', event => {
			if (event.target.type !== 'hidden') { invalidate(); preview.replaceChildren(); }
		});
		input('json_kind').addEventListener('change', showKind);
		form.addEventListener('submit', event => { event.preventDefault(); });
		form.querySelectorAll('[data-json-operation]').forEach(button => button.addEventListener('click', async () => {
			if (busy) return;
			busy = true;
			const operation = button.dataset.jsonOperation;
			const requestGeneration = generation;
			const disabled = new Map();
			input('json_fields').value = JSON.stringify(fields);
			const data = new FormData(form);
			data.set('json_operation', operation);
			form.querySelectorAll('input,select,button').forEach(control => { disabled.set(control, control.disabled); control.disabled = true; });
			status.textContent = __('Working… Keep this page open.', '404ops-data-tables');
			const controller = new AbortController();
			const timer = setTimeout(() => controller.abort(), 90000);
			try {
				// The hidden WordPress action field shadows HTMLFormElement.action.
				const response = await fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', redirect: 'error', signal: controller.signal });
				if ((response.headers.get('content-type') || '').split(';')[0].trim().toLowerCase() !== 'application/json') throw new TypeError();
				const payload = await response.json();
				if (!payload || typeof payload.success !== 'boolean' || !payload.data || typeof payload.data !== 'object' || Array.isArray(payload.data)) throw new TypeError();
				if (!response.ok || !payload.success) {
					if (payload.data?.reload) reload.hidden = false;
					throw new JsonOperationError(typeof payload.data.message === 'string' ? payload.data.message : __('The JSON operation failed. Preview again.', '404ops-data-tables'));
				}
				if (requestGeneration !== generation) throw new JsonOperationError(__('Settings changed. Preview again.', '404ops-data-tables'));
				const result = payload.data;
				if (result.redirect) { window.location.assign(result.redirect); return; }
				if (result.inspection) {
					inspection.replaceChildren();
					result.inspection.paths.forEach(candidate => {
						const line = document.createElement('p'); const code = document.createElement('code'); code.textContent = candidate.path; line.append(code);
						line.append(document.createTextNode(' — ' + candidate.kinds.join(', ') + ': ' + candidate.samples.join(' | ')));
						if (!existing) { const addButton = document.createElement('button'); addButton.type = 'button'; addButton.className = 'button'; addButton.textContent = __('Add column', '404ops-data-tables'); addButton.addEventListener('click', () => add(candidate.path, candidate.path.split('/').pop().replace(/~1/g, '/').replace(/~0/g, '~'))); line.append(addButton); }
						inspection.append(line);
					});
					status.textContent = result.inspection.truncated ? __('First-page inspection is limited. Review the paths, then preview the mapped table.', '404ops-data-tables') : __('First-page inspection complete. Map fields, then preview the table.', '404ops-data-tables');
				} else if (result.proof) {
					input('json_proof').value = result.proof; input('json_digest').value = result.digest;
					preview.replaceChildren();
					const table = document.createElement('table'); table.className = 'widefat striped'; const head = document.createElement('tr');
					result.columns.forEach(column => { const th = document.createElement('th'); th.scope = 'col'; th.textContent = column.label; head.append(th); });
					const thead = document.createElement('thead'); thead.append(head); table.append(thead); const tbody = document.createElement('tbody');
					result.rows.forEach(row => { const tr = document.createElement('tr'); row.forEach(value => { const td = document.createElement('td'); td.textContent = value; tr.append(td); }); tbody.append(tr); });
					table.append(tbody); preview.append(table);
					status.textContent = sprintf(__('Validated %1$d rows across all configured pages. Showing the first %2$d. This preview expires in 15 minutes.', '404ops-data-tables'), result.total, result.rows.length);
					if (result.cells_clipped) status.textContent += ' ' + __('Long cells are shortened in this preview; complete values are validated and imported.', '404ops-data-tables');
				} else if (result.state) {
					input('json_state').value = result.state; invalidate(); status.textContent = result.message;
				}
			} catch (error) {
				invalidate();
				if (!(error instanceof JsonOperationError)) reload.hidden = false;
				status.textContent = error.name === 'AbortError' ? __('The request timed out. Reload and check the Tables list before retrying; a submitted change may have completed.', '404ops-data-tables') : error instanceof JsonOperationError ? error.message : __('WordPress did not return a usable JSON response. Reload this page, sign in again if asked, and reselect your file. Check the Tables list before repeating a submitted change; it may have completed.', '404ops-data-tables');
			} finally {
				clearTimeout(timer); busy = false;
				disabled.forEach((wasDisabled, control) => { control.disabled = wasDisabled; });
				form.querySelectorAll('[data-json-reviewed]').forEach(control => { control.disabled = !input('json_proof').value; });
				showKind();
			}
		}));
		mapRows(); showKind();
	}
	document.querySelectorAll('[data-json-form]').forEach(init);
}());
