/* global wp */
(function () {
  'use strict';
  const { __, sprintf } = wp.i18n;
    const labels = {
    eq: __('Equals', '404ops-data-tables'), prefix: __('Starts with', '404ops-data-tables'),
    gt: __('Greater than', '404ops-data-tables'), gte: __('At least', '404ops-data-tables'),
    lt: __('Less than', '404ops-data-tables'), lte: __('At most', '404ops-data-tables'),
  };

  function initialize(root) {
    const find = name => root.querySelector('[data-query-' + name + ']');
    const status = find('status');
    const error = find('error');
    const controls = find('controls');
    const prepare = find('prepare');
    const pause = find('pause');
    const filters = find('filters');
    let columns = [];
    let generation = '';
    let token = '';
    let state = 'absent';
    let page = 1;
    let pages = 0;
    let preparing = false;
    let pauseRequested = false;
    let loading = false;
    let requestId = 0;
    let applied = null;
    let pendingChanges = false;

    function showError(message) {
      error.textContent = message;
      error.hidden = !message;
    }

    function buttons() {
      controls.disabled = state !== 'ready' || loading || preparing;
      prepare.disabled = loading || preparing || state === 'ready';
      pause.hidden = !preparing;
      find('previous').disabled = state !== 'ready' || loading || preparing || pendingChanges || page <= 1;
      find('next').disabled = state !== 'ready' || loading || preparing || pendingChanges || page >= pages;
      find('add').disabled = filters.children.length >= 8 || !columns.some(column => column.filterable);
      root.setAttribute('aria-busy', String(loading || preparing));
    }

    async function request(path, options = {}) {
      const endpoint = new URL(path.startsWith('/query?') ? root.dataset.queryUrl : root.dataset.indexUrl);
      const queryAt = path.indexOf('?');
      if (queryAt >= 0) {
        new URLSearchParams(path.slice(queryAt + 1)).forEach((value, key) => endpoint.searchParams.set(key, value));
      }
      const response = await fetch(endpoint, {
        credentials: 'same-origin', cache: 'no-store', ...options,
        headers: { 'X-WP-Nonce': root.dataset.nonce, 'Content-Type': 'application/json' },
      });
      let body;
      try { body = await response.json(); } catch (_) { body = null; }
      if (!response.ok) {
        const failure = new Error(body && body.message ? body.message : __('The table request failed. Try again.', '404ops-data-tables'));
        failure.status = response.status;
        throw failure;
      }
      return body;
    }

    function option(value, text) {
      const node = document.createElement('option');
      node.value = value;
      node.textContent = text;
      return node;
    }

    function setStatus(value) {
      state = value.state;
      token = value.token || '';
      generation = value.generation || '';
      const nextColumns = value.supported_columns || [];
      if (JSON.stringify(columns) !== JSON.stringify(nextColumns)) {
        columns = nextColumns;
        applied = null;
        pendingChanges = false;
        filters.replaceChildren();
        find('sort').replaceChildren(option('', __('Original row order', '404ops-data-tables')));
        columns.filter(column => column.sortable).forEach(column => find('sort').append(option(column.key, column.label)));
      }
      if (state === 'ready') {
        status.textContent = sprintf(__('Ready to query %s rows.', '404ops-data-tables'), Number(value.total_rows || 0).toLocaleString());
      } else if (state === 'building') {
        status.textContent = value.build_phase === 'facets' ? sprintf(__('Prepared facet summaries for %1$s of %2$s columns.', '404ops-data-tables'), Number(value.facet_columns_done || 0), Number(value.facet_columns_total || 0)) : sprintf(__('Prepared %1$s of %2$s rows.', '404ops-data-tables'), Number(value.rows_done || 0).toLocaleString(), Number(value.total_rows || 0).toLocaleString());
      } else {
        status.textContent = state === 'dirty'
          ? __('The table changed. Prepare it again to query the latest data.', '404ops-data-tables')
          : __('Prepare this table before filtering and sorting. You can pause and resume preparation.', '404ops-data-tables');
      }
      prepare.textContent = state === 'building' ? __('Resume preparation', '404ops-data-tables') : __('Prepare table', '404ops-data-tables');
      if (state === 'failed') showError(value.reason || __('Preparation failed. Try again.', '404ops-data-tables'));
      buttons();
    }

    async function refreshStatus() {
      const value = await request('/query-index');
      setStatus(value);
      return value;
    }

    function addFilter() {
      if (filters.children.length >= 8 || !columns.some(column => column.filterable)) return;
      const row = document.createElement('div');
      row.className = 'ops404-query-filter';
      const column = document.createElement('select');
      column.setAttribute('aria-label', __('Filter column', '404ops-data-tables'));
      columns.filter(item => item.filterable).forEach(item => column.append(option(item.key, item.label)));
      const operator = document.createElement('select');
      operator.setAttribute('aria-label', __('Filter comparison', '404ops-data-tables'));
      const value = document.createElement('input');
      value.type = 'text';
      value.maxLength = 191;
      value.setAttribute('aria-label', __('Filter value', '404ops-data-tables'));
      function operators() {
        const selected = columns.find(item => item.key === column.value);
        operator.replaceChildren(...selected.operators.map(item => option(item, labels[item] || item)));
        value.placeholder = selected.type === 'date' ? 'YYYY-MM-DD' : selected.type === 'time' ? 'HH:MM:SS' : '';
      }
      column.addEventListener('change', operators);
      operators();
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'button';
      remove.textContent = __('Remove filter', '404ops-data-tables');
      remove.addEventListener('click', () => {
        row.remove(); criteriaChanged(); find('add').focus();
      });
      row.append(column, operator, value, remove);
      filters.append(row);
      column.focus();
      criteriaChanged();
    }

    function criteria() {
      return {
        per_page: find('size').value, sort: find('sort').value, direction: find('direction').value,
        filters: Array.from(filters.children).map(row => {
          const selects = row.querySelectorAll('select');
          return { column: selects[0].value, operator: selects[1].value, value: row.querySelector('input').value };
        }),
      };
    }

    function criteriaChanged() {
      pendingChanges = applied !== null && JSON.stringify(criteria()) !== JSON.stringify(applied);
      if (pendingChanges) status.textContent = __('Apply your changes before moving to another result page.', '404ops-data-tables');
      buttons();
    }

    function render(result) {
      page = result.page;
      pages = result.total_pages;
      generation = result.generation;
      const table = document.createElement('table');
      table.className = 'widefat striped';
      const caption = document.createElement('caption');
      caption.textContent = __('Query results', '404ops-data-tables');
      table.append(caption);
      const head = document.createElement('thead');
      const heading = document.createElement('tr');
      columns.forEach(column => {
        const th = document.createElement('th'); th.scope = 'col'; th.textContent = column.label;
        heading.append(th);
      });
      head.append(heading); table.append(head);
      const body = document.createElement('tbody');
      result.rows.forEach(item => {
        const row = document.createElement('tr');
        row.dataset.rowId = String(item.id);
        columns.forEach(column => {
          const cell = document.createElement('td'); cell.textContent = item.data[column.key] ?? '';
          row.append(cell);
        });
        body.append(row);
      });
      table.append(body);
      find('results').replaceChildren(table);
      status.textContent = sprintf(__('%1$s matching rows. Showing %2$s on this page.', '404ops-data-tables'), Number(result.total).toLocaleString(), result.rows.length);
      find('page').textContent = pages ? sprintf(__('Page %1$s of %2$s', '404ops-data-tables'), page, pages) : __('No matching rows', '404ops-data-tables');
    }

    async function loadPage(nextPage, applyChanges = false) {
      if (state !== 'ready' || preparing) return;
      if (applyChanges || applied === null) applied = criteria();
      pendingChanges = false;
      const id = ++requestId;
      loading = true; showError(''); buttons();
      const params = new URLSearchParams({
        page: String(nextPage), per_page: applied.per_page, sort: applied.sort,
        direction: applied.direction, generation,
      });
      applied.filters.forEach((filter, index) => {
        params.set(`filters[${index}][column]`, filter.column);
        params.set(`filters[${index}][operator]`, filter.operator);
        params.set(`filters[${index}][value]`, filter.value);
      });
      try {
        const result = await request('/query?' + params.toString());
        if (id === requestId) render(result);
      } catch (failure) {
        if (id !== requestId) return;
        showError(failure.message);
        if (failure.status === 409) {
          find('results').replaceChildren(); find('page').textContent = ''; pages = 0;
          await refreshStatus().catch(() => { state = 'dirty'; });
        }
      } finally {
        if (id === requestId) { loading = false; buttons(); }
      }
    }

    prepare.addEventListener('click', async () => {
      if (preparing || loading) return;
      preparing = true; pauseRequested = false; pause.disabled = false; showError(''); buttons();
      try {
        let value = await request('/query-index', {
          method: 'POST', body: JSON.stringify(state === 'building' && token ? { operation: 'advance', token } : { operation: 'start' }),
        });
        setStatus(value);
        while (!pauseRequested && value.state === 'building') {
          value = await request('/query-index', { method: 'POST', body: JSON.stringify({ operation: 'advance', token: value.token }) });
          setStatus(value);
        }
      } catch (failure) {
        showError(failure.message);
        await refreshStatus().catch(() => { state = 'failed'; });
      } finally {
        preparing = false; buttons();
      }
      if (state === 'ready') await loadPage(1, true);
    });
    pause.addEventListener('click', () => {
      pauseRequested = true;
      pause.disabled = true;
      status.textContent = __('Pausing after the current batch…', '404ops-data-tables');
    });
    find('add').addEventListener('click', addFilter);
    find('apply').addEventListener('click', () => loadPage(1, true));
    find('clear').addEventListener('click', () => { filters.replaceChildren(); loadPage(1, true); });
    find('previous').addEventListener('click', () => loadPage(page - 1));
    find('next').addEventListener('click', () => loadPage(page + 1));
    controls.addEventListener('keydown', event => {
      if (event.key === 'Enter' && event.target.tagName === 'INPUT') { event.preventDefault(); loadPage(1, true); }
    });
    controls.addEventListener('input', criteriaChanged);
    controls.addEventListener('change', criteriaChanged);
    refreshStatus().then(() => { if (state === 'ready') return loadPage(1); }).catch(failure => {
      showError(failure.message); state = 'failed'; buttons();
    });
  }

  document.querySelectorAll('[data-testid="csv-tables-query"]').forEach(initialize);
}());
