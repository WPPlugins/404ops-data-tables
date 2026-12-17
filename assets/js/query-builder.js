/* global wp */
/**
 * The visual query builder (dt#19 P03, second slice).
 *
 * Draws tables / joins / columns / filters / sort / limit from the server's
 * schema (GET query-builder/schema) and sends a STRUCTURED definition to the
 * preview, create and save routes. It never composes SQL: the "SQL" panel
 * shows the statement the SERVER compiled and ran. Every choice here is a
 * convenience -- the server re-proves each table, column, operator and value
 * against the live schema and the privacy policy.
 *
 * Since 3.28.0 (dt#29): multi-column join keys, column summaries (count,
 * sum, average, minimum, maximum) with group-by and summary filters, sorting
 * by a summary, bounded IN / EXISTS subquery filters and -- where the Pro
 * add-on serves live tables -- "serve live to visitors". All of it is still
 * structured JSON; none of it is SQL.
 */
(function () {
  'use strict';
  const { __, sprintf } = wp.i18n;
  
  const operatorLabels = {
    eq: __('equals', '404ops-data-tables'), ne: __('does not equal', '404ops-data-tables'),
    lt: __('is less than', '404ops-data-tables'), lte: __('is at most', '404ops-data-tables'),
    gt: __('is greater than', '404ops-data-tables'), gte: __('is at least', '404ops-data-tables'),
    contains: __('contains', '404ops-data-tables'), not_contains: __('does not contain', '404ops-data-tables'),
    starts: __('starts with', '404ops-data-tables'), ends: __('ends with', '404ops-data-tables'),
    in: __('is one of (comma-separated)', '404ops-data-tables'),
    is_empty: __('is empty', '404ops-data-tables'), not_empty: __('is not empty', '404ops-data-tables'),
    in_sub: __('is in a column of another table…', '404ops-data-tables'), not_in_sub: __('is not in a column of another table…', '404ops-data-tables'),
    exists: __('has a matching row in another table…', '404ops-data-tables'), not_exists: __('has no matching row in another table…', '404ops-data-tables'),
  };
  const unary = ['is_empty', 'not_empty'];
  const subOps = ['in_sub', 'not_in_sub', 'exists', 'not_exists'];
  const aggregateLabels = {
    count: __('Count', '404ops-data-tables'), count_distinct: __('Count distinct', '404ops-data-tables'), sum: __('Sum', '404ops-data-tables'),
    avg: __('Average', '404ops-data-tables'), min: __('Minimum', '404ops-data-tables'), max: __('Maximum', '404ops-data-tables'),
  };
  const numericFamilies = ['integer', 'decimal'];

  function element(tag, attributes, children) {
    const node = document.createElement(tag);
    Object.entries(attributes || {}).forEach(([key, value]) => {
      if (value === null || value === undefined || value === false) return;
      if (key === 'text') node.textContent = value;
      else if (key === 'on') Object.entries(value).forEach(([event, handler]) => node.addEventListener(event, handler));
      else node.setAttribute(key, value === true ? '' : String(value));
    });
    (children || []).forEach(child => child && node.appendChild(child));
    return node;
  }

  function option(value, text, selected) {
    const node = element('option', { value, text });
    if (selected) node.selected = true;
    return node;
  }

  function initialize(root) {
    let schema = null;
    let byName = {};
    let busy = false;
    let newName = '';
    const tableId = parseInt(root.dataset.tableId || '0', 10) || 0;
    let state = { tables: [], columns: [], where: { match: 'all', groups: [] }, having: { match: 'all', conditions: [] }, order: [], limit: 100 };
    // Serve live (dt#29): 0 = a stored snapshot, otherwise the page cache in seconds.
    let liveTtl = parseInt(root.dataset.live || '0', 10) || 0;

    const status = element('p', { role: 'status', 'aria-live': 'polite', 'data-testid': 'csv-tables-qb-status' });
    const error = element('p', { role: 'alert', class: 'o4dt-qb-error', 'data-testid': 'csv-tables-qb-error', hidden: true });
    const form = element('div', { class: 'o4dt-qb-form' });
    const results = element('div', { class: 'o4dt-qb-results', 'data-testid': 'csv-tables-qb-results', tabindex: '0', role: 'region', 'aria-label': __('Preview rows', '404ops-data-tables') });
    root.append(status, error, form, results);

    function showError(message) {
      error.textContent = message || '';
      error.hidden = !message;
    }

    async function request(url, body) {
      const response = await fetch(url, {
        method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
        headers: { 'X-WP-Nonce': root.dataset.nonce, 'Content-Type': 'application/json' },
        body: body ? JSON.stringify(body) : undefined,
      });
      let json = null;
      try { json = await response.json(); } catch (_) { json = null; }
      if (!response.ok) {
        throw new Error(json && json.message ? json.message : __('The request failed. Reload the page and try again.', '404ops-data-tables'));
      }
      return json;
    }

    function info(name) { return byName[name] || { label: name, columns: [], column: {} }; }
    function tableLabel(index) {
      const name = state.tables[index] ? state.tables[index].name : '';
      return sprintf(/* translators: 1: position in the query, 2: table name. */ __('%1$d. %2$s', '404ops-data-tables'), index + 1, info(name).label);
    }
    function columnOf(t, c) { return state.tables[t] ? info(state.tables[t].name).column[c] : undefined; }
    function usable(t) { return (state.tables[t] ? info(state.tables[t].name).columns : []).filter(col => col.class !== 'secret'); }

    function suggestions(index) {
      const target = state.tables[index] ? state.tables[index].name : '';
      const out = [];
      const seen = {};
      for (let t = 0; t < index; t++) {
        const earlier = state.tables[t].name;
        schema.relations.forEach(relation => {
          let on = null;
          if (relation.to === target && relation.from === earlier) on = { t, c: relation.from_column, to: relation.to_column };
          else if (relation.from === target && relation.to === earlier) on = { t, c: relation.to_column, to: relation.from_column };
          if (on && !seen[on.t + ':' + on.c + ':' + on.to]) {
            seen[on.t + ':' + on.c + ':' + on.to] = true;
            out.push(on);
          }
        });
      }
      return out;
    }

    // Drop every reference to tables at or after `from` (a changed or removed table).
    function forget(from) {
      state.columns = state.columns.filter(column => column.t < from);
      state.order = state.order.filter(sort => sort.col !== undefined || sort.t < from);
      pruneOutputRefs();
      state.where.groups = state.where.groups.map(group => ({ match: group.match, conditions: group.conditions.filter(condition => condition.t < from) })).filter(group => group.conditions.length);
    }

    // Output-position references (HAVING, sort by a summary) must point at an
    // aggregate column that still exists.
    function pruneOutputRefs() {
      state.having.conditions = state.having.conditions.filter(condition => state.columns[condition.col] && state.columns[condition.col].agg);
      state.order = state.order.filter(sort => sort.col === undefined || (state.columns[sort.col] && state.columns[sort.col].agg));
    }

    function aggregating() { return state.columns.some(column => column.agg || column.group); }

    function plainValue(condition) {
      if (condition.op === 'in') return String(condition.value).split(',').map(part => part.trim()).filter(Boolean);
      return unary.includes(condition.op) ? '' : condition.value;
    }

    function definition() {
      const out = {
        tables: state.tables.map((table, index) => {
          if (index === 0) return { name: table.name };
          const on = table.on ? { t: table.on.t, c: table.on.c, to: table.on.to } : table.on;
          if (on && table.on.and && table.on.and.length) on.and = table.on.and.map(pair => ({ c: pair.c, to: pair.to }));
          return { name: table.name, join: table.join, on };
        }),
        columns: state.columns.map(column => (column.agg ? { t: column.t, c: column.c, label: column.label || '', agg: column.agg } : { t: column.t, c: column.c, label: column.label || '' })),
        where: {
          match: state.where.match,
          groups: state.where.groups.map(group => ({
            match: group.match,
            conditions: group.conditions.map(condition => (subOps.includes(condition.op)
              ? { t: condition.t, c: condition.c, op: condition.op, sub: {
                table: condition.sub.table, column: condition.sub.column,
                where: { match: condition.sub.match || 'all', conditions: condition.sub.conditions.map(inner => ({ c: inner.c, op: inner.op, value: plainValue(inner) })) },
              } }
              : { t: condition.t, c: condition.c, op: condition.op, value: plainValue(condition) })),
          })),
        },
        order: state.order.map(sort => (sort.col !== undefined ? { col: sort.col, dir: sort.dir } : { t: sort.t, c: sort.c, dir: sort.dir })),
        limit: parseInt(state.limit, 10) || 1,
      };
      if (aggregating()) {
        const group = state.columns.filter(column => !column.agg && column.group).map(column => ({ t: column.t, c: column.c }));
        if (group.length) out.group = group;
        if (state.having.conditions.length) {
          out.having = { match: state.having.match, conditions: state.having.conditions.map(condition => ({ col: condition.col, op: condition.op, value: condition.value })) };
        }
      }
      return out;
    }

    function columnChoices(selected, testid, label, onChange) {
      const select = element('select', { 'data-testid': testid, 'aria-label': label, on: { change: onChange } });
      state.tables.forEach((table, t) => {
        const group = element('optgroup', { label: tableLabel(t) });
        usable(t).forEach(col => group.appendChild(option(t + ':' + col.name, col.name + (col.class === 'personal' ? ' — ' + __('personal data', '404ops-data-tables') : ''), selected === t + ':' + col.name)));
        select.appendChild(group);
      });
      return select;
    }

    function parseRef(value) {
      const at = value.indexOf(':');
      return { t: parseInt(value.slice(0, at), 10), c: value.slice(at + 1) };
    }

    function renderTables() {
      const section = element('fieldset', { class: 'o4dt-qb-section' }, [element('legend', { text: __('1. Tables', '404ops-data-tables') })]);
      const base = element('select', { id: 'o4dt-qb-base', 'data-testid': 'csv-tables-qb-base', on: { change: event => {
        state.tables = event.target.value ? [{ name: event.target.value, join: '', on: null }] : [];
        forget(0);
        render();
      } } }, [option('', __('— choose a table —', '404ops-data-tables'), !state.tables.length)]);
      schema.tables.forEach(table => base.appendChild(option(table.name, table.label, state.tables[0] && state.tables[0].name === table.name)));
      section.appendChild(element('p', {}, [element('label', { for: 'o4dt-qb-base', text: __('Start from', '404ops-data-tables') + ' ' }), base]));

      state.tables.forEach((table, index) => {
        if (index === 0) return;
        const row = element('div', { class: 'o4dt-qb-join', 'data-testid': 'csv-tables-qb-join-' + index });
        const pick = element('select', { 'data-testid': 'csv-tables-qb-join-table-' + index, 'aria-label': sprintf(/* translators: %d: position of the table in the query. */ __('Table %d', '404ops-data-tables'), index + 1), on: { change: event => {
          state.tables = state.tables.slice(0, index + 1);
          state.tables[index] = { name: event.target.value, join: table.join, on: null };
          forget(index);
          const suggested = suggestions(index);
          state.tables[index].on = suggested.length ? suggested[0] : null;
          render();
        } } });
        schema.tables.forEach(candidate => pick.appendChild(option(candidate.name, candidate.label, candidate.name === table.name)));
        const type = element('select', { 'data-testid': 'csv-tables-qb-join-type-' + index, 'aria-label': sprintf(/* translators: %d: position of the table in the query. */ __('Join type for table %d', '404ops-data-tables'), index + 1), on: { change: event => { table.join = event.target.value; } } }, [
          option('inner', __('Inner join: only rows with a match', '404ops-data-tables'), table.join === 'inner'),
          option('left', __('Left join: keep rows without a match', '404ops-data-tables'), table.join === 'left'),
        ]);
        const suggested = suggestions(index);
        const suggest = element('select', { 'data-testid': 'csv-tables-qb-join-suggest-' + index, 'aria-label': sprintf(/* translators: %d: position of the table in the query. */ __('Suggested keys for table %d', '404ops-data-tables'), index + 1), on: { change: event => {
          if (event.target.value === '') return;
          table.on = suggested[parseInt(event.target.value, 10)];
          render();
        } } }, [option('', suggested.length ? __('Suggested keys…', '404ops-data-tables') : __('No known relation', '404ops-data-tables'), true)]);
        suggested.forEach((on, n) => suggest.appendChild(option(String(n), tableLabel(on.t) + '.' + on.c + ' = ' + on.to)));

        const left = columnChoices(table.on ? table.on.t + ':' + table.on.c : '', 'csv-tables-qb-join-left-' + index, sprintf(/* translators: %d: position of the table in the query. */ __('Join column from an earlier table, for table %d', '404ops-data-tables'), index + 1), event => {
          const ref = parseRef(event.target.value);
          const and = table.on && table.on.t === ref.t ? table.on.and : undefined;
          table.on = { t: ref.t, c: ref.c, to: table.on ? table.on.to : (usable(index)[0] || {}).name };
          if (and) table.on.and = and;
          render();
        });
        // Only EARLIER tables may be joined on.
        Array.from(left.querySelectorAll('optgroup')).forEach((group, t) => { if (t >= index) group.remove(); });
        if (!table.on) left.insertBefore(option('', __('— join on —', '404ops-data-tables'), true), left.firstChild);
        const right = element('select', { 'data-testid': 'csv-tables-qb-join-right-' + index, 'aria-label': sprintf(/* translators: %d: position of the table in the query. */ __('Join column of table %d', '404ops-data-tables'), index + 1), on: { change: event => {
          if (table.on) table.on.to = event.target.value;
        } } });
        usable(index).forEach(col => right.appendChild(option(col.name, col.name, table.on && table.on.to === col.name)));

        // More key pairs on the SAME earlier table (a multi-column join key).
        const extra = element('span', { class: 'o4dt-qb-join-keys' });
        ((table.on && table.on.and) || []).forEach((pair, k) => {
          const from = element('select', { 'data-testid': 'csv-tables-qb-join-and-left-' + index + '-' + k, 'aria-label': sprintf(/* translators: 1: key pair number, 2: position of the table in the query. */ __('Key %1$d column from the earlier table, for table %2$d', '404ops-data-tables'), k + 2, index + 1), on: { change: event => { pair.c = event.target.value; } } });
          usable(table.on.t).forEach(col => from.appendChild(option(col.name, col.name, pair.c === col.name)));
          const to = element('select', { 'data-testid': 'csv-tables-qb-join-and-right-' + index + '-' + k, 'aria-label': sprintf(/* translators: 1: key pair number, 2: position of the table in the query. */ __('Key %1$d column of table %2$d', '404ops-data-tables'), k + 2, index + 1), on: { change: event => { pair.to = event.target.value; } } });
          usable(index).forEach(col => to.appendChild(option(col.name, col.name, pair.to === col.name)));
          const drop = element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-join-and-remove-' + index + '-' + k, text: __('Remove key', '404ops-data-tables'), on: { click: () => { table.on.and.splice(k, 1); render(); } } });
          extra.append(element('span', { text: ' ' + __('and', '404ops-data-tables') + ' ' }), from, element('span', { text: ' = ' }), to, drop);
        });
        const addKey = element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-join-and-add-' + index, text: __('Add a key column pair', '404ops-data-tables'),
          disabled: !table.on || ((table.on.and || []).length >= (schema.limits.join_keys || 3) - 1),
          on: { click: () => {
            table.on.and = table.on.and || [];
            table.on.and.push({ c: (usable(table.on.t)[0] || {}).name, to: (usable(index)[0] || {}).name });
            render();
          } } });
        extra.appendChild(addKey);

        const remove = element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-remove-join-' + index, text: __('Remove this table and any after it', '404ops-data-tables'), on: { click: () => {
          state.tables = state.tables.slice(0, index);
          forget(index);
          render();
        } } });
        row.append(pick, type, suggest, element('span', { text: ' ' + __('on', '404ops-data-tables') + ' ' }), left, element('span', { text: ' = ' }), right, extra, remove);
        if (!table.on) row.appendChild(element('p', { class: 'o4dt-qb-warning', text: __('Choose the columns this table joins on. A table without a join condition is refused, because it would pair every row with every row.', '404ops-data-tables') }));
        section.appendChild(row);
      });

      section.appendChild(element('p', {}, [element('button', {
        type: 'button', class: 'button', 'data-testid': 'csv-tables-qb-add-join', text: __('Join another table', '404ops-data-tables'),
        disabled: !state.tables.length || state.tables.length >= schema.limits.tables,
        on: { click: () => {
          const index = state.tables.length;
          state.tables.push({ name: schema.tables[0].name, join: 'left', on: null });
          const suggestedTarget = schema.relations.find(relation => relation.from === state.tables[0].name);
          if (suggestedTarget) state.tables[index].name = suggestedTarget.to;
          const suggested = suggestions(index);
          state.tables[index].on = suggested.length ? suggested[0] : null;
          render();
        } },
      })]));
      return section;
    }

    function renderColumns() {
      const section = element('fieldset', { class: 'o4dt-qb-section' }, [element('legend', { text: __('2. Columns', '404ops-data-tables') })]);
      state.tables.forEach((table, t) => {
        const box = element('div', { class: 'o4dt-qb-columns' }, [element('p', {}, [element('strong', { text: tableLabel(t) })])]);
        info(table.name).columns.forEach(col => {
          const id = 'o4dt-qb-col-' + t + '-' + col.name;
          const checked = state.columns.some(column => column.t === t && column.c === col.name);
          const input = element('input', { type: 'checkbox', id, 'data-testid': 'csv-tables-qb-col-' + t + '-' + col.name, disabled: col.class === 'secret', on: { change: event => {
            if (event.target.checked) state.columns.push({ t, c: col.name, label: '', group: aggregating() });
            else {
              const gone = state.columns.findIndex(column => column.t === t && column.c === col.name);
              state.columns.splice(gone, 1);
              // Output positions after the removed column move up by one.
              const shift = ref => (ref > gone ? ref - 1 : ref);
              state.having.conditions = state.having.conditions.filter(condition => condition.col !== gone).map(condition => Object.assign(condition, { col: shift(condition.col) }));
              state.order = state.order.filter(sort => sort.col !== gone).map(sort => (sort.col !== undefined ? Object.assign(sort, { col: shift(sort.col) }) : sort));
              pruneOutputRefs();
            }
            render();
          } } });
          input.checked = checked;
          const badge = col.class === 'secret' ? element('span', { class: 'o4dt-qb-badge o4dt-qb-secret', text: __('secret — locked', '404ops-data-tables') })
            : (col.class === 'personal' ? element('span', { class: 'o4dt-qb-badge o4dt-qb-personal', 'data-testid': 'csv-tables-qb-personal-' + t + '-' + col.name, text: __('personal data', '404ops-data-tables') }) : null);
          box.appendChild(element('label', { for: id, class: 'o4dt-qb-column' }, [input, element('span', { text: ' ' + col.name + ' ' }), element('code', { text: col.type }), badge ? element('span', { text: ' ' }) : null, badge]));
        });
        section.appendChild(box);
      });

      if (state.columns.length) {
        const list = element('ol', { class: 'o4dt-qb-selected' });
        state.columns.forEach((column, n) => {
          const col = columnOf(column.t, column.c) || {};
          const agg = element('select', { 'data-testid': 'csv-tables-qb-agg-' + n, 'aria-label': sprintf(/* translators: %s: column name. */ __('Summary for %s', '404ops-data-tables'), column.c), on: { change: event => {
            column.agg = event.target.value || undefined;
            // Once anything is summarised, every plain column must be grouped:
            // tick them for the administrator instead of failing the preview.
            if (column.agg) state.columns.forEach(other => { if (!other.agg) other.group = true; });
            pruneOutputRefs();
            render();
          } } }, [option('', __('No summary', '404ops-data-tables'), !column.agg)]);
          (schema.aggregates || []).forEach(name => {
            if ((name === 'sum' || name === 'avg') && !numericFamilies.includes(col.family)) return;
            agg.appendChild(option(name, aggregateLabels[name] || name, column.agg === name));
          });
          const groupId = 'o4dt-qb-group-by-' + n;
          const group = column.agg ? null : element('label', { for: groupId }, [
            element('input', { type: 'checkbox', id: groupId, 'data-testid': 'csv-tables-qb-group-by-' + n, on: { change: event => { column.group = event.target.checked; render(); } } }),
            element('span', { text: ' ' + __('group by', '404ops-data-tables') }),
          ]);
          if (group) group.querySelector('input').checked = !!column.group;
          const personal = col.class === 'personal' && !(column.agg === 'count' || column.agg === 'count_distinct');
          list.appendChild(element('li', {}, [
            element('span', { text: tableLabel(column.t) + '.' + column.c + ' ' }),
            element('input', { type: 'text', maxlength: '100', value: column.label || '', placeholder: column.c, 'data-testid': 'csv-tables-qb-label-' + n, 'aria-label': sprintf(/* translators: %s: column name. */ __('Label for %s', '404ops-data-tables'), column.c), on: { input: event => { column.label = event.target.value; } } }),
            element('span', { text: ' ' }), agg, group ? element('span', { text: ' ' }) : null, group,
            personal ? element('span', { class: 'o4dt-qb-badge o4dt-qb-personal', text: __('personal data: imported hidden', '404ops-data-tables') }) : null,
          ]));
        });
        section.append(element('p', { text: __('Selected columns, in table order. Leave a label blank to use the column name. To summarise, choose a summary for a column and group by the others (a count reveals no value; a minimum or maximum of a personal column is still personal).', '404ops-data-tables') }), list);
      }
      if (state.columns.some(column => column.agg)) section.appendChild(renderHaving());
      return section;
    }

    function aggregateColumns() {
      return state.columns.map((column, n) => ({ column, n })).filter(entry => entry.column.agg);
    }

    function renderHaving() {
      const box = element('div', { class: 'o4dt-qb-group', 'data-testid': 'csv-tables-qb-having' }, [
        element('p', {}, [element('strong', { text: __('Filter the summaries', '404ops-data-tables') })]),
        element('select', { 'data-testid': 'csv-tables-qb-having-match', 'aria-label': __('How summary filters combine', '404ops-data-tables'), on: { change: event => { state.having.match = event.target.value; } } }, [
          option('all', __('All of these', '404ops-data-tables'), state.having.match === 'all'),
          option('any', __('Any of these', '404ops-data-tables'), state.having.match === 'any'),
        ]),
      ]);
      state.having.conditions.forEach((condition, k) => {
        const column = element('select', { 'data-testid': 'csv-tables-qb-having-column-' + k, 'aria-label': __('Summary to filter', '404ops-data-tables'), on: { change: event => { condition.col = parseInt(event.target.value, 10); } } });
        aggregateColumns().forEach(entry => column.appendChild(option(String(entry.n), (aggregateLabels[entry.column.agg] || entry.column.agg) + ' ' + entry.column.c, condition.col === entry.n)));
        const op = element('select', { 'data-testid': 'csv-tables-qb-having-op-' + k, 'aria-label': __('Summary comparison', '404ops-data-tables'), on: { change: event => { condition.op = event.target.value; } } });
        (schema.having || []).forEach(name => op.appendChild(option(name, operatorLabels[name] || name, condition.op === name)));
        const value = element('input', { type: 'text', maxlength: '191', value: condition.value, 'data-testid': 'csv-tables-qb-having-value-' + k, 'aria-label': __('Summary value', '404ops-data-tables'), on: { input: event => { condition.value = event.target.value; } } });
        const remove = element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-having-remove-' + k, text: __('Remove', '404ops-data-tables'), on: { click: () => { state.having.conditions.splice(k, 1); render(); } } });
        box.appendChild(element('div', { class: 'o4dt-qb-condition' }, [column, op, value, remove]));
      });
      box.appendChild(element('button', { type: 'button', class: 'button', 'data-testid': 'csv-tables-qb-having-add', text: __('Add summary filter', '404ops-data-tables'), disabled: state.having.conditions.length >= schema.limits.conditions, on: { click: () => {
        const first = aggregateColumns()[0];
        if (first) state.having.conditions.push({ col: first.n, op: 'gt', value: '' });
        render();
      } } }));
      return box;
    }

    function renderFilters() {
      const section = element('fieldset', { class: 'o4dt-qb-section' }, [element('legend', { text: __('3. Filters', '404ops-data-tables') })]);
      if (state.where.groups.length > 1) {
        section.appendChild(element('p', {}, [element('select', { 'data-testid': 'csv-tables-qb-where-match', 'aria-label': __('How groups combine', '404ops-data-tables'), on: { change: event => { state.where.match = event.target.value; } } }, [
          option('all', __('Rows must match every group', '404ops-data-tables'), state.where.match === 'all'),
          option('any', __('Rows must match at least one group', '404ops-data-tables'), state.where.match === 'any'),
        ])]));
      }
      state.where.groups.forEach((group, g) => {
        const box = element('div', { class: 'o4dt-qb-group', 'data-testid': 'csv-tables-qb-group-' + g }, [element('select', { 'data-testid': 'csv-tables-qb-group-match-' + g, 'aria-label': sprintf(/* translators: %d: filter group number. */ __('How the conditions of group %d combine', '404ops-data-tables'), g + 1), on: { change: event => { group.match = event.target.value; } } }, [
          option('all', __('All of these', '404ops-data-tables'), group.match === 'all'),
          option('any', __('Any of these', '404ops-data-tables'), group.match === 'any'),
        ])]);
        group.conditions.forEach((condition, k) => {
          const col = columnOf(condition.t, condition.c) || { family: 'text' };
          const ops = schema.operators[col.family] || schema.operators.text;
          if (!ops.includes(condition.op) && !subOps.includes(condition.op)) condition.op = ops[0];
          const column = columnChoices(condition.t + ':' + condition.c, 'csv-tables-qb-cond-column-' + g + '-' + k, __('Filter column', '404ops-data-tables'), event => {
            const ref = parseRef(event.target.value);
            condition.t = ref.t; condition.c = ref.c;
            render();
          });
          const op = element('select', { 'data-testid': 'csv-tables-qb-cond-op-' + g + '-' + k, 'aria-label': __('Filter comparison', '404ops-data-tables'), on: { change: event => {
            condition.op = event.target.value;
            if (subOps.includes(condition.op) && !condition.sub) condition.sub = firstSubquery(col.family);
            render();
          } } });
          ops.forEach(name => op.appendChild(option(name, operatorLabels[name] || name, condition.op === name)));
          const subsUsed = state.where.groups.reduce((total, candidate) => total + candidate.conditions.filter(other => subOps.includes(other.op)).length, 0);
          (schema.subqueries || []).forEach(name => {
            if (subsUsed >= (schema.limits.subqueries || 3) && !subOps.includes(condition.op)) return;
            op.appendChild(option(name, operatorLabels[name] || name, condition.op === name));
          });
          const value = subOps.includes(condition.op) ? renderSubquery(condition, g, k) : (unary.includes(condition.op) ? null : element('input', { type: 'text', maxlength: '191', value: condition.value, 'data-testid': 'csv-tables-qb-cond-value-' + g + '-' + k, 'aria-label': __('Filter value', '404ops-data-tables'), on: { input: event => { condition.value = event.target.value; } } }));
          const remove = element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-cond-remove-' + g + '-' + k, text: __('Remove', '404ops-data-tables'), on: { click: () => {
            group.conditions.splice(k, 1);
            state.where.groups = state.where.groups.filter(candidate => candidate.conditions.length);
            render();
          } } });
          box.appendChild(element('div', { class: 'o4dt-qb-condition' }, [column, op, value, remove]));
        });
        box.appendChild(element('button', { type: 'button', class: 'button', 'data-testid': 'csv-tables-qb-add-condition-' + g, text: __('Add condition', '404ops-data-tables'), disabled: group.conditions.length >= schema.limits.conditions, on: { click: () => {
          group.conditions.push(firstCondition());
          render();
        } } }));
        section.appendChild(box);
      });
      section.appendChild(element('p', {}, [element('button', {
        type: 'button', class: 'button', 'data-testid': 'csv-tables-qb-add-group', text: __('Add filter group', '404ops-data-tables'),
        disabled: !state.tables.length || state.where.groups.length >= schema.limits.groups,
        on: { click: () => { state.where.groups.push({ match: 'all', conditions: [firstCondition()] }); render(); } },
      })]));
      return section;
    }

    function columnsOfTable(name) { return info(name).columns.filter(col => col.class !== 'secret'); }

    function firstSubquery(family) {
      const table = schema.tables[0] ? schema.tables[0].name : '';
      const match = columnsOfTable(table).find(col => col.family === family) || columnsOfTable(table)[0] || { name: '' };
      return { table, column: match.name, match: 'all', conditions: [] };
    }

    // One bounded subquery: ONE other table, the column it is compared on,
    // and a few plain conditions on that table -- never another subquery.
    function renderSubquery(condition, g, k) {
      const sub = condition.sub;
      const id = g + '-' + k;
      const box = element('span', { class: 'o4dt-qb-subquery', 'data-testid': 'csv-tables-qb-sub-' + id });
      const table = element('select', { 'data-testid': 'csv-tables-qb-sub-table-' + id, 'aria-label': __('Subquery table', '404ops-data-tables'), on: { change: event => {
        sub.table = event.target.value;
        sub.column = (columnsOfTable(sub.table)[0] || {}).name;
        sub.conditions = [];
        render();
      } } });
      schema.tables.forEach(candidate => table.appendChild(option(candidate.name, candidate.label, candidate.name === sub.table)));
      const column = element('select', { 'data-testid': 'csv-tables-qb-sub-column-' + id, 'aria-label': __('Subquery column', '404ops-data-tables'), on: { change: event => { sub.column = event.target.value; } } });
      columnsOfTable(sub.table).forEach(col => column.appendChild(option(col.name, col.name, col.name === sub.column)));
      box.append(element('span', { text: ' ' }), table, element('span', { text: '.' }), column);
      sub.conditions.forEach((inner, n) => {
        const innerCol = info(sub.table).column[inner.c] || { family: 'text' };
        const innerOps = schema.operators[innerCol.family] || schema.operators.text;
        if (!innerOps.includes(inner.op)) inner.op = innerOps[0];
        const pick = element('select', { 'data-testid': 'csv-tables-qb-sub-cond-column-' + id + '-' + n, 'aria-label': __('Subquery filter column', '404ops-data-tables'), on: { change: event => { inner.c = event.target.value; render(); } } });
        columnsOfTable(sub.table).forEach(col => pick.appendChild(option(col.name, col.name, col.name === inner.c)));
        const innerOp = element('select', { 'data-testid': 'csv-tables-qb-sub-cond-op-' + id + '-' + n, 'aria-label': __('Subquery filter comparison', '404ops-data-tables'), on: { change: event => { inner.op = event.target.value; render(); } } });
        innerOps.forEach(name => innerOp.appendChild(option(name, operatorLabels[name] || name, inner.op === name)));
        const innerValue = unary.includes(inner.op) ? null : element('input', { type: 'text', maxlength: '191', value: inner.value, 'data-testid': 'csv-tables-qb-sub-cond-value-' + id + '-' + n, 'aria-label': __('Subquery filter value', '404ops-data-tables'), on: { input: event => { inner.value = event.target.value; } } });
        const drop = element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-sub-cond-remove-' + id + '-' + n, text: __('Remove', '404ops-data-tables'), on: { click: () => { sub.conditions.splice(n, 1); render(); } } });
        box.append(element('span', { text: ' ' + __('where', '404ops-data-tables') + ' ' }), pick, innerOp, innerValue, drop);
      });
      box.appendChild(element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-sub-cond-add-' + id, text: __('Add subquery condition', '404ops-data-tables'), disabled: sub.conditions.length >= (schema.limits.sub_conds || 5), on: { click: () => {
        const first = columnsOfTable(sub.table)[0] || { name: '', family: 'text' };
        sub.conditions.push({ c: first.name, op: (schema.operators[first.family] || ['eq'])[0], value: '' });
        render();
      } } }));
      return box;
    }

    function firstCondition() {
      const col = usable(0)[0] || { name: '', family: 'text' };
      return { t: 0, c: col.name, op: (schema.operators[col.family] || ['eq'])[0], value: '' };
    }

    function renderOrder() {
      const section = element('fieldset', { class: 'o4dt-qb-section' }, [element('legend', { text: __('4. Sort and limit', '404ops-data-tables') })]);
      state.order.forEach((sort, n) => {
        const choices = columnChoices(sort.col !== undefined ? 'col:' + sort.col : sort.t + ':' + sort.c, 'csv-tables-qb-sort-column-' + n, __('Sort column', '404ops-data-tables'), event => {
          if (event.target.value.indexOf('col:') === 0) {
            sort.col = parseInt(event.target.value.slice(4), 10);
            delete sort.t; delete sort.c;
            return;
          }
          const ref = parseRef(event.target.value);
          delete sort.col;
          sort.t = ref.t; sort.c = ref.c;
        });
        if (aggregateColumns().length) {
          const summaries = element('optgroup', { label: __('Summaries', '404ops-data-tables') });
          aggregateColumns().forEach(entry => summaries.appendChild(option('col:' + entry.n, (aggregateLabels[entry.column.agg] || entry.column.agg) + ' ' + entry.column.c, sort.col === entry.n)));
          choices.appendChild(summaries);
        }
        section.appendChild(element('div', { class: 'o4dt-qb-sort' }, [
          choices,
          element('select', { 'data-testid': 'csv-tables-qb-sort-dir-' + n, 'aria-label': __('Sort direction', '404ops-data-tables'), on: { change: event => { sort.dir = event.target.value; } } }, [
            option('asc', __('Ascending', '404ops-data-tables'), sort.dir === 'asc'), option('desc', __('Descending', '404ops-data-tables'), sort.dir === 'desc'),
          ]),
          element('button', { type: 'button', class: 'button-link', 'data-testid': 'csv-tables-qb-sort-remove-' + n, text: __('Remove', '404ops-data-tables'), on: { click: () => { state.order.splice(n, 1); render(); } } }),
        ]));
      });
      section.appendChild(element('p', {}, [element('button', {
        type: 'button', class: 'button', 'data-testid': 'csv-tables-qb-add-sort', text: __('Add sort column', '404ops-data-tables'),
        disabled: !state.tables.length || state.order.length >= schema.limits.order,
        on: { click: () => { const col = usable(0)[0]; if (col) { state.order.push({ t: 0, c: col.name, dir: 'asc' }); render(); } } },
      })]));
      section.appendChild(element('p', {}, [
        element('label', { for: 'o4dt-qb-limit', text: sprintf(/* translators: %d: the maximum number of rows. */ __('Maximum rows (1–%d)', '404ops-data-tables'), schema.limits.rows) + ' ' }),
        element('input', { id: 'o4dt-qb-limit', type: 'number', min: '1', max: String(schema.limits.rows), value: String(state.limit), class: 'small-text', 'data-testid': 'csv-tables-qb-limit', on: { input: event => { state.limit = event.target.value; } } }),
      ]));
      return section;
    }

    function renderActions() {
      const section = element('div', { class: 'o4dt-qb-actions' });
      const ready = state.tables.length && state.columns.length;
      section.appendChild(element('p', {}, [element('button', { type: 'button', class: 'button', 'data-testid': 'csv-tables-qb-preview', text: sprintf(/* translators: %d: number of preview rows. */ __('Preview the first %d rows', '404ops-data-tables'), schema.limits.preview), disabled: !ready || busy, on: { click: preview } })]));
      if (schema.live && schema.live.available) {
        const liveBox = element('input', { type: 'checkbox', id: 'o4dt-qb-live', 'data-testid': 'csv-tables-qb-live', on: { change: event => { liveTtl = event.target.checked ? schema.live.default : 0; render(); } } });
        liveBox.checked = liveTtl > 0;
        const ttl = element('select', { 'data-testid': 'csv-tables-qb-live-ttl', 'aria-label': __('Keep each page for', '404ops-data-tables'), disabled: liveTtl === 0, on: { change: event => { liveTtl = parseInt(event.target.value, 10); } } });
        schema.live.ttls.forEach(seconds => ttl.appendChild(option(String(seconds), sprintf(/* translators: %d: minutes. */ __('%d min', '404ops-data-tables'), seconds / 60), liveTtl === seconds)));
        section.appendChild(element('p', {}, [
          liveBox, element('label', { for: 'o4dt-qb-live', text: ' ' + __('Serve live to visitors: run the query when the table is viewed, keeping each page for', '404ops-data-tables') + ' ' }), ttl,
        ]));
      }
      const name = element('input', { id: 'o4dt-qb-name', type: 'text', class: 'regular-text', maxlength: '191', 'data-testid': 'csv-tables-qb-name', value: newName, placeholder: __('Site query', '404ops-data-tables'), on: { input: event => { newName = event.target.value; } } });
      section.appendChild(element('p', {}, [
        element('label', { for: 'o4dt-qb-name', text: __('New table name', '404ops-data-tables') + ' ' }), name, element('span', { text: ' ' }),
        element('button', { type: 'button', class: 'button button-primary', 'data-testid': 'csv-tables-qb-create', text: __('Create a new table', '404ops-data-tables'), disabled: !ready || busy, on: { click: () => create(newName) } }),
      ]));
      if (tableId) {
        section.appendChild(element('p', {}, [element('button', { type: 'button', class: 'button', 'data-testid': 'csv-tables-qb-save', text: sprintf(/* translators: %s: table name. */ __('Save to "%s"', '404ops-data-tables'), root.dataset.tableName || ''), disabled: !ready || busy, on: { click: save } })]));
      }
      return section;
    }

    function render() {
      const focused = document.activeElement && root.contains(document.activeElement) ? document.activeElement.getAttribute('data-testid') : null;
      form.replaceChildren(renderTables());
      if (state.tables.length) form.append(renderColumns(), renderFilters(), renderOrder());
      form.appendChild(renderActions());
      if (focused) {
        const again = root.querySelector('[data-testid="' + focused + '"]');
        if (again) again.focus();
      }
    }

    function setBusy(value, message) {
      busy = value;
      root.setAttribute('aria-busy', String(value));
      if (message !== undefined) status.textContent = message;
      render();
    }

    function showRows(body) {
      results.replaceChildren();
      const table = element('table', { class: 'widefat striped' });
      const head = element('tr');
      body.columns.forEach(column => head.appendChild(element('th', { scope: 'col' }, [
        element('span', { text: column.label }),
        column.personal ? element('span', { class: 'o4dt-qb-badge o4dt-qb-personal', text: ' ' + __('personal data', '404ops-data-tables') }) : null,
      ])));
      table.appendChild(element('thead', {}, [head]));
      const rows = element('tbody');
      body.rows.forEach(row => rows.appendChild(element('tr', {}, row.map(cell => element('td', { text: cell })))));
      table.appendChild(rows);
      results.append(table, element('details', {}, [
        element('summary', { text: __('SQL the server ran', '404ops-data-tables') }),
        element('pre', { class: 'o4dt-qb-sql', 'data-testid': 'csv-tables-qb-sql', text: body.sql }),
      ]));
    }

    async function preview() {
      showError('');
      setBusy(true, __('Running the preview…', '404ops-data-tables'));
      try {
        const body = await request(root.dataset.previewUrl, { definition: definition() });
        showRows(body);
        setBusy(false, sprintf(/* translators: %d: number of rows. */ __('Preview: %d rows.', '404ops-data-tables'), body.rows.length));
      } catch (failure) {
        showError(failure.message);
        setBusy(false, '');
      }
    }

    function done(body, text) {
      const link = element('a', { href: body.edit_url, 'data-testid': 'csv-tables-qb-open', text: __('Open the table', '404ops-data-tables') });
      status.replaceChildren(element('span', { text: text + ' ' }), link);
    }

    async function create(name) {
      showError('');
      setBusy(true, __('Creating the table…', '404ops-data-tables'));
      try {
        const payload = { definition: definition(), name };
        if (schema.live && schema.live.available) payload.live = { enabled: liveTtl > 0, ttl: liveTtl || schema.live.default };
        const body = await request(root.dataset.createUrl, payload);
        busy = false;
        root.setAttribute('aria-busy', 'false');
        render();
        let text = sprintf(/* translators: %d: number of rows. */ __('Table created with %d rows.', '404ops-data-tables'), body.rows);
        if (body.live) text += ' ' + __('Visitors are served the query live.', '404ops-data-tables');
        if (body.hidden.length) text += ' ' + sprintf(/* translators: %s: comma-separated column labels. */ __('Hidden because they hold personal data: %s.', '404ops-data-tables'), body.hidden.join(', '));
        done(body, text);
      } catch (failure) {
        showError(failure.message);
        setBusy(false, '');
      }
    }

    async function save() {
      showError('');
      setBusy(true, __('Saving the query…', '404ops-data-tables'));
      try {
        const payload = { definition: definition() };
        if (schema.live && schema.live.available) payload.live = { enabled: liveTtl > 0, ttl: liveTtl || schema.live.default };
        const body = await request(root.dataset.saveUrl, payload);
        busy = false;
        root.setAttribute('aria-busy', 'false');
        render();
        let text = sprintf(/* translators: %d: number of rows. */ __('Saved: the table now has %d rows.', '404ops-data-tables'), body.rows);
        if (body.visible_personal.length) text += ' ' + sprintf(/* translators: %s: comma-separated column labels. */ __('Unavailable to visitors while these personal-data columns are visible: %s.', '404ops-data-tables'), body.visible_personal.join(', '));
        done(body, text);
      } catch (failure) {
        showError(failure.message);
        setBusy(false, '');
      }
    }

    function load(saved) {
      const grouped = {};
      (saved.group || []).forEach(ref => { grouped[ref.t + ':' + ref.c] = true; });
      const text = value => (Array.isArray(value) ? value.join(', ') : value);
      state = {
        tables: saved.tables.map(table => ({ name: table.name, join: table.join || 'left', on: table.on || null })),
        columns: saved.columns.map(column => ({ t: column.t, c: column.c, label: column.label || '', agg: column.agg || undefined, group: !column.agg && !!grouped[column.t + ':' + column.c] })),
        where: {
          match: saved.where && saved.where.match || 'all',
          groups: (saved.where && saved.where.groups || []).map(group => ({ match: group.match, conditions: group.conditions.map(condition => (condition.sub
            ? { t: condition.t, c: condition.c, op: condition.op, value: '', sub: { table: condition.sub.table, column: condition.sub.column, match: condition.sub.where && condition.sub.where.match || 'all', conditions: (condition.sub.where && condition.sub.where.conditions || []).map(inner => ({ c: inner.c, op: inner.op, value: text(inner.value) })) } }
            : { t: condition.t, c: condition.c, op: condition.op, value: text(condition.value) })) })),
        },
        having: { match: saved.having && saved.having.match || 'all', conditions: (saved.having && saved.having.conditions || []).map(condition => ({ col: condition.col, op: condition.op, value: condition.value })) },
        order: (saved.order || []).map(sort => (sort.col !== undefined ? { col: sort.col, dir: sort.dir } : { t: sort.t, c: sort.c, dir: sort.dir })),
        limit: saved.limit || 100,
      };
    }

    (async () => {
      status.textContent = __('Loading the site\'s tables…', '404ops-data-tables');
      try {
        schema = await request(root.dataset.schemaUrl, null);
      } catch (failure) {
        status.textContent = '';
        showError(failure.message);
        return;
      }
      schema.tables.forEach(table => {
        const column = {};
        table.columns.forEach(col => { column[col.name] = col; });
        byName[table.name] = { label: table.label, columns: table.columns, column };
      });
      if (root.dataset.definition) {
        try { load(JSON.parse(root.dataset.definition)); } catch (_) { showError(__('The saved query could not be read.', '404ops-data-tables')); }
      }
      status.textContent = schema.tables.length ? '' : __('No tables of this site can be queried.', '404ops-data-tables');
      root.dataset.ready = '1';
      render();
    })();
  }

  document.querySelectorAll('[data-testid="csv-tables-query-builder"]').forEach(initialize);
}());
