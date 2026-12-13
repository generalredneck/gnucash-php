// Remembers which accordions a person opened, in this browser only (localStorage).
// It stores nothing but ids and 0/1, validates everything it reads back, and quietly does nothing where storage is blocked.
(function (root) {
    'use strict';

    var MAX_ENTRIES = 5000;
    var ID = /^[A-Za-z0-9_-]{1,80}$/;

    // A clean id -> 0|1 map from whatever was in storage. Null-prototype, so no key can collide with Object.prototype.
    function clean(raw) {
        var out = Object.create(null);
        var n = 0;
        if (!raw || typeof raw !== 'object' || Array.isArray(raw)) { return out; }
        Object.keys(raw).forEach(function (k) {
            if (n >= MAX_ENTRIES || !ID.test(k) || (raw[k] !== 0 && raw[k] !== 1)) { return; }
            out[k] = raw[k];
            n++;
        });
        return out;
    }

    function parse(text) {
        try { return clean(JSON.parse(text)); } catch (e) { return clean(null); }
    }

    function serialize(map) {
        return JSON.stringify(clean(map));
    }

    // What the person chose for this id, or the fallback when they never chose.
    function resolve(map, id, fallback) {
        return id in map ? map[id] === 1 : !!fallback;
    }

    function store(key) {
        var ls = null;
        try { ls = root.localStorage; ls.getItem(key); } catch (e) { ls = null; }     // blocked, or storage disabled
        return {
            read: function () {
                try { return ls ? parse(ls.getItem(key)) : clean(null); } catch (e) { return clean(null); }
            },
            write: function (map) {
                try { if (ls) { ls.setItem(key, serialize(map)); } } catch (e) { /* full or blocked: the accordion still works, it just forgets */ }
            }
        };
    }

    root.openState = { clean: clean, parse: parse, serialize: serialize, resolve: resolve, store: store };
})(typeof window !== 'undefined' ? window : globalThis);
