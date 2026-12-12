/*
 * The reconcile page's arithmetic and tick-off state, run in the browser so ticking is instant. The server repeats every
 * check (ReconcileWriter) and is the only thing that writes; nothing here is trusted.
 *
 * Amounts are integers in the account's smallest unit (cents), debit-positive ("raw"). Credit-natured accounts
 * (credit cards, loans) are shown and typed with the opposite sign, as GnuCash shows them.
 */
(function () {
    /** "1,234.50", "$12", "(5.00)", "-3.1" -> integer minor units, or null when it is not an amount (or has too many decimals). */
    function parseMinor(text, scale) {
        let s = String(text == null ? '' : text).trim().replace(/[  \s]/g, '').replace(/−/g, '-');
        if (s === '') return null;
        let neg = false;
        let m = /^\((.*)\)$/.exec(s);
        if (m) { neg = true; s = m[1]; }
        if (s[0] === '-') { neg = !neg; s = s.slice(1); } else if (s[0] === '+') { s = s.slice(1); }
        if (s.endsWith('-')) { neg = !neg; s = s.slice(0, -1); }
        s = s.replace(/^[$€£¥]/, '');
        if (s[0] === '-') { neg = !neg; s = s.slice(1); }
        if (!/^(\d{1,3}(,\d{3})+|\d+)?(\.\d+)?$/.test(s) || !/\d/.test(s)) return null;
        s = s.replace(/,/g, '');
        let [int, frac = ''] = s.split('.');
        if (frac.length > scale) { if (/[^0]/.test(frac.slice(scale))) return null; frac = frac.slice(0, scale); }
        if (int.replace(/^0+/, '').length > 12) return null;
        const v = Number(int + frac.padEnd(scale, '0'));
        return neg ? -v : v;
    }

    /** integer minor units -> "-1,234.50" */
    function format(minor, scale) {
        const neg = minor < 0;
        const digits = String(Math.abs(minor)).padStart(scale + 1, '0');
        const int = scale ? digits.slice(0, -scale) : digits;
        const frac = scale ? '.' + digits.slice(-scale) : '';
        return (neg ? '-' : '') + int.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + frac;
    }

    window.reconcileMath = { parseMinor, format };

    window.reconciler = function (cfg) {
        return {
            rows: cfg.rows,                 // [{g, d, n, desc, memo, a}]
            start: cfg.start,
            scale: cfg.scale,
            credit: cfg.credit,             // credit-natured: shown with the sign reversed
            date: cfg.date,
            ending: cfg.ending,
            checked: Object.assign({}, cfg.checked),
            busy: false,                    // a save is in flight
            sign() { return this.credit ? -1 : 1; },
            show(r) { return r.d <= this.date; },
            get debits() { return this.rows.filter(r => r.a > 0 && this.show(r)); },
            get credits() { return this.rows.filter(r => r.a < 0 && this.show(r)); },
            get tickedList() { return this.rows.filter(r => this.checked[r.g] && this.show(r)).map(r => r.g); },
            get tickedSum() { return this.rows.reduce((t, r) => t + (this.checked[r.g] && this.show(r) ? r.a : 0), 0); },
            get endingMinor() { const m = parseMinor(this.ending, this.scale); return m === null ? null : m * this.sign(); },
            get reconciledMinor() { return this.start + this.tickedSum; },
            get differenceMinor() { return this.endingMinor === null ? null : this.endingMinor - this.reconciledMinor; },
            money(raw) { return format(raw * this.sign(), this.scale); },
            abs(raw) { return format(Math.abs(raw), this.scale); },
            get canFinish() { return this.differenceMinor === 0 && this.tickedList.length > 0; },
            sumOf(list) { return list.reduce((t, r) => t + (this.checked[r.g] ? r.a : 0), 0); },
            countOf(list) { return list.filter(r => this.checked[r.g]).length; },
            tickAll(list, on) { for (const r of list) this.checked[r.g] = on; },
        };
    };

})();
