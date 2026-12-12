/* Keep order summary cards in sync with the shared table's visible rows. */
(function () {
    function update(table) {
        var type = table.dataset.orderTable;
        if (!type) return;
        var summary = document.querySelector('[data-order-stats="' + type + '"]');
        if (!summary) return;

        var totals = {};
        var visible = 0;
        var rows = Array.from(table.querySelectorAll('tbody tr[data-order-values]'));
        rows.forEach(function (row) {
            if (row.hidden) return;
            visible++;
            var values = JSON.parse(row.dataset.orderValues);
            Object.keys(values).forEach(function (key) {
                totals[key] = (totals[key] || 0) + values[key];
            });
        });
        summary.querySelectorAll('[data-order-stat]').forEach(function (field) {
            var value = totals[field.dataset.orderStat] || 0;
            field.textContent = field.dataset.orderFormat === 'money'
                ? value.toLocaleString('nl-NL', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
                : String(value);
        });
        summary.querySelector('[data-order-open]').hidden = !(totals.open_amount > 0.005);

        var root = table.closest('[data-avpvh-sortable]');
        var inputs = Array.from(root.querySelectorAll('.avpvh-filter-control, .avpvh-table-search'));
        var toggles = Array.from(table.querySelectorAll('.avpvh-checklist-toggle'));
        var filtered = summary.dataset.overviewFiltered === '1' || visible < rows.length
            || inputs.some(function (input) { return input.value.trim() !== ''; })
            || toggles.some(function (toggle) { return toggle.textContent !== (root.dataset.i18nAll || 'Alle'); });
        summary.classList.toggle('is-filtered', filtered);
        summary.querySelector('[data-order-stats-scope]').textContent = filtered
            ? 'Gefilterde bestellingen — ' + visible + ' zichtbaar. De blokken tellen alleen deze selectie mee.'
            : 'Alle bestellingen — ' + visible + ' zichtbaar. De blokken tonen het totaal.';
    }

    document.addEventListener('avpvh-table-filtered', function (event) { update(event.target); });
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('table[data-order-table]').forEach(update);
    });
}());
