// Accordion for the parent accounts in statement tables.
// Without this script every row is simply visible, which is also how it prints.
(function () {
    'use strict';

    var controllers = [];
    // What was last opened or closed is remembered in this browser. One shared map for all statement pages (ids are account ids),
    // so a parent opened on the income statement is still open the next time, and the balance sheet's choices are kept too.
    var memory = window.openState ? window.openState.store('gnucash-php.statements.v1') : null;
    var saved = memory ? memory.read() : Object.create(null);

    function setup(table) {
        var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr[id]'));
        var expanded = {};
        var hasParents = false;

        rows.forEach(function (row) {
            if (row.querySelector('.stmt-toggle')) {
                hasParents = true;
                // Default view: the section's top account is open, everything beneath it starts closed. A remembered choice wins.
                var fallback = !row.dataset.parent;
                expanded[row.id] = window.openState ? window.openState.resolve(saved, row.id, fallback) : fallback;
            }
        });
        if (!hasParents) { return; }

        function apply() {
            var visible = {};
            rows.forEach(function (row) {
                var p = row.dataset.parent;
                var show = !p || !(p in visible) || (visible[p] && expanded[p]);
                visible[row.id] = show;
                row.classList.toggle('is-hidden', !show);
                var btn = row.querySelector('.stmt-toggle');
                if (btn) { btn.setAttribute('aria-expanded', String(!!expanded[row.id])); }
            });
        }

        function remember() {
            if (!memory) { return; }
            Object.keys(expanded).forEach(function (id) { saved[id] = expanded[id] ? 1 : 0; });
            memory.write(saved);
        }

        function setAll(open) {
            Object.keys(expanded).forEach(function (id) { expanded[id] = open; });
            apply();
            remember();
        }

        table.addEventListener('click', function (e) {
            if (e.target.closest('a')) { return; }          // links still navigate
            var row = e.target.closest('tr[id]');
            if (!row || !(row.id in expanded)) { return; }
            expanded[row.id] = !expanded[row.id];
            apply();
            remember();
        });

        controllers.push({ setAll: setAll });
        apply();
    }

    document.querySelectorAll('table[data-collapsible]').forEach(setup);

    if (controllers.length) {
        document.querySelectorAll('.statement-tools').forEach(function (box) { box.hidden = false; });
        document.querySelectorAll('[data-statement-action]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var open = btn.dataset.statementAction === 'expand';
                controllers.forEach(function (c) { c.setAll(open); });
            });
        });
    }
})();
