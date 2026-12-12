// Accordion for the parent accounts in statement tables.
// Without this script every row is simply visible, which is also how it prints.
(function () {
    'use strict';

    var controllers = [];

    function setup(table) {
        var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr[id]'));
        var expanded = {};
        var hasParents = false;

        rows.forEach(function (row) {
            if (row.querySelector('.stmt-toggle')) {
                hasParents = true;
                // Default view: the section's top account is open, everything beneath it starts closed.
                expanded[row.id] = !row.dataset.parent;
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

        function setAll(open) {
            Object.keys(expanded).forEach(function (id) { expanded[id] = open; });
            apply();
        }

        table.addEventListener('click', function (e) {
            if (e.target.closest('a')) { return; }          // links still navigate
            var row = e.target.closest('tr[id]');
            if (!row || !(row.id in expanded)) { return; }
            expanded[row.id] = !expanded[row.id];
            apply();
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
