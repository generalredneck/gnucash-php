// The account tree in the sidebar: opens and closes branches, remembers the choice, and offers Expand all / Collapse all.
// The open state lives in a data-open attribute that CSS acts on, so this script runs right after the tree is parsed and the
// remembered state shows from the first paint. Without the script the server's default view (top level open) is simply what you see.
(function () {
    'use strict';

    var tree = document.querySelector('[data-tree]');
    if (!tree || !window.openState) { return; }

    var state = window.openState.store('gnucash-php.sidebar.v1');
    var saved = state.read();
    var branches = Array.prototype.slice.call(tree.querySelectorAll('li[data-has-children]'));

    function set(li, open) {
        li.dataset.open = open ? '1' : '0';
        var button = li.querySelector(':scope > .row > .twisty');
        if (button) { button.setAttribute('aria-expanded', String(open)); }
    }

    // The path to the account being viewed is always open, so it is never hidden; everything else is as it was left.
    branches.forEach(function (li) {
        var open = li.dataset.reveal === '1' || window.openState.resolve(saved, li.dataset.guid, li.dataset.open === '1');
        set(li, open);
    });

    tree.addEventListener('click', function (e) {
        var button = e.target.closest('.twisty[data-tree-toggle]');
        var li = button && button.closest('li[data-has-children]');
        if (!li) { return; }
        var open = li.dataset.open !== '1';
        set(li, open);
        saved[li.dataset.guid] = open ? 1 : 0;
        state.write(saved);
    });

    function setAll(open) {
        saved = Object.create(null);                       // forget entries for accounts that no longer exist
        branches.forEach(function (li) { set(li, open); saved[li.dataset.guid] = open ? 1 : 0; });
        state.write(saved);
    }

    document.querySelectorAll('[data-tree-all]').forEach(function (button) {
        button.addEventListener('click', function () { setAll(button.dataset.treeAll === 'expand'); });
    });
    document.querySelectorAll('.tree-tools').forEach(function (box) { box.hidden = false; });
})();
