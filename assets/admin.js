/* NIVA Guard: settings page */
(() => {
    const I18N = window.NIVAWPG_I18N || {};
    const form = document.getElementById('nhg-form');

    if (!form) {
        return;
    }

    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
    const num = (n) => (I18N.digits ? String(n).replace(/\d/g, (d) => I18N.digits[d]) : String(n));
    const fill = (text, ...values) => {
        let next = 0;

        return text.replace(/%(?:(\d)\$)?s/g, (all, at) => values[at ? at - 1 : next++]);
    };
    const press = (buttons, active) => buttons.forEach((b) => {
        b.classList.toggle('on', b === active);
        b.setAttribute('aria-pressed', b === active);
    });

    /* Tabs. The open one is kept in the address, and is sent along when saving. */
    const tabs = $$('.nhg-tab');
    const earlier = {known: 'links', seen: 'links', offline: 'links', manual: 'links', brk: 'more', deep: 'more'}; // Tabs of 2.6.5 and older, in saved links

    function openTab(name, focus) {
        const tab = tabs.find((b) => b.dataset.tab === (earlier[name] || name));

        if (!tab) {
            return;
        }

        tabs.forEach((b) => {
            b.classList.toggle('on', b === tab);
            b.setAttribute('aria-selected', b === tab);
            b.tabIndex = b === tab ? 0 : -1;
            document.getElementById(b.getAttribute('aria-controls')).classList.toggle('on', b === tab);
        });
        $('#nhg-tab-field').value = tab.dataset.tab;
        tab.parentNode.scrollLeft += tab.getBoundingClientRect().left + tab.offsetWidth / 2 - window.innerWidth / 2;
        history.replaceState(null, '', '#tab=' + tab.dataset.tab);

        if (focus) {
            tab.focus({preventScroll: true});
        }
    }

    tabs.forEach((b, i) => {
        b.addEventListener('click', () => openTab(b.dataset.tab));
        b.addEventListener('keydown', (e) => {
            const forward = getComputedStyle(form).direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
            const to = {Home: 0, End: tabs.length - 1, ArrowLeft: i - 1, ArrowRight: i - 1, [forward]: i + 1}[e.key];

            if (to !== undefined) {
                e.preventDefault();
                openTab(tabs[(to + tabs.length) % tabs.length].dataset.tab, true);
            }
        });
    });

    const fromAddress = () => {
        const m = location.hash.match(/^#tab=(\w+)/);

        if (m) {
            openTab(m[1]);
        }
    };

    fromAddress();
    window.addEventListener('hashchange', fromAddress);

    /* Connections: scope, type, who waited, search, and 50 rows at a time */
    const rows = $$('#nhg-links tbody tr');
    const search = $('#nhg-q');
    const who = $('#nhg-who');
    const scopes = $$('.nhg-seg [data-scope]');
    const types = $$('.nhg-filters [data-type]');
    const PAGE = 50;
    let limit = PAGE;

    const matching = () => {
        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        const all = $('.nhg-seg [data-scope].on').dataset.scope === 'all';
        const type = $('.nhg-filters [data-type].on').dataset.type;

        return rows.filter((tr) => (all || tr.dataset.rel === '1')
            && (!who.value || tr.dataset[who.value] !== undefined)
            && words.every((w) => tr.dataset.q.includes(w))
            && (!type || (type === '__seen' && tr.dataset.seen === '1') || (type === '__on' && $('input:checked', tr)) || tr.dataset.type === type));
    };

    function filter() {
        const found = matching();
        const shown = new Set(found.slice(0, limit));

        rows.forEach((tr) => tr.classList.toggle('nhg-hid', !shown.has(tr)));
        $('#nhg-count').textContent = fill(I18N.items, num(found.length));
        $('#nhg-nothing').hidden = found.length > 0;
        $('#nhg-morebar').hidden = found.length <= limit;
        $('#nhg-more').textContent = fill(I18N.more, num(Math.max(0, found.length - limit)));
    }

    function refilter() {
        limit = PAGE;
        filter();
    }

    const order = rows.slice();
    who.addEventListener('change', () => { // The addresses this group waited for longest come first
        const time = (tr) => +(tr.dataset[who.value] || -1);
        rows.splice(0, rows.length, ...(who.value ? order.slice().sort((a, b) => time(b) - time(a)) : order));
        $('#nhg-links tbody').append(...rows);
        refilter();
    });
    search.addEventListener('input', refilter);
    [scopes, types].forEach((group) => group.forEach((b) => b.addEventListener('click', () => {
        press(group, b);
        refilter();
    })));
    $('#nhg-more').addEventListener('click', () => {
        const next = matching()[limit];
        limit += PAGE;
        filter();

        if (next) { // The keyboard continues at the first new row
            $('input', next).focus({preventScroll: true});
        }
    });
    filter();

    $$('[data-open]').forEach((b) => b.addEventListener('click', () => {
        openTab(b.dataset.open, true);
        window.scrollTo(0, 0);
    }));
    $$('[data-find]').forEach((b) => b.addEventListener('click', () => {
        press(scopes, scopes.find((s) => s.dataset.scope === 'all'));
        press(types, types[0]);
        search.value = b.dataset.find;
        who.value = b.closest('[data-group]').dataset.group;
        who.dispatchEvent(new Event('change'));
        openTab('links');
        search.focus();
    }));

    /* Overview: the report of everyone or of one group */
    const groups = $$('.nhg-whoseg [data-who]');
    groups.forEach((b) => b.addEventListener('click', () => {
        press(groups, b);
        $$('[data-group]').forEach((part) => {
            part.hidden = part.dataset.group !== b.dataset.who;
        });
    }));

    /* Overview: the numbers of one day, above its column */
    const plot = $('.nhg-plot');

    if (plot) {
        const tip = document.createElement('div');
        tip.className = 'nhg-tip';
        tip.hidden = true;
        plot.append(tip);
        plot.addEventListener('pointerover', (e) => {
            const day = e.target.closest('li');
            tip.hidden = !day;

            if (day) {
                tip.textContent = day.dataset.tip;
                tip.style.left = Math.max(0, Math.min(plot.offsetWidth - tip.offsetWidth, day.offsetLeft + (day.offsetWidth - tip.offsetWidth) / 2)) + 'px';
            }
        });
        plot.addEventListener('pointerleave', () => {
            tip.hidden = true;
        });
    }

    const chips = $$('#nhg-offline .nhg-chip');
    $('#nhg-q2').addEventListener('input', (e) => chips.forEach((c) => c.classList.toggle('nhg-hid', !c.dataset.q.includes(e.target.value.trim().toLowerCase()))));
    $$('input[type=search]').forEach((i) => i.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault(); // Searching never saves the settings
        }
    }));

    /* Unsaved changes */
    const trial = $('#nhg-try');
    const fields = Array.from(form.elements).filter((el) => el.name && !trial.contains(el) && !['hidden', 'submit', 'button'].includes(el.type));
    const value = (el) => (el.type === 'checkbox' ? el.checked : el.value);
    const initial = fields.map(value);
    let changes = 0;
    let saving = false;

    function track() {
        const note = $('#nhg-dirty');
        changes = fields.filter((el, i) => value(el) !== initial[i]).length;
        note.textContent = changes ? fill(I18N.unsaved, num(changes)) : I18N.noChange;
        note.classList.toggle('on', changes > 0);
        trial.hidden = !fields.some((el, i) => (el.id === 'nhg-custom' ? el.value.trim() && el.value !== initial[i] : el.matches('.nhg-block, .nhg-off') && el.checked && !initial[i])); // Only new blocks can be on trial
    }

    form.addEventListener('input', track);
    form.addEventListener('submit', () => {
        saving = true;
    });
    window.addEventListener('beforeunload', (e) => {
        if (changes && !saving) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    /* Ask before something is closed that a shop, a login or a license may need */
    const risks = {license: I18N.riskLicense, service: I18N.riskService, pay: I18N.riskPay};
    form.addEventListener('change', (e) => {
        const el = e.target;
        let question = '';

        if (el.checked && el.classList.contains('nhg-block')) {
            question = risks[el.dataset.type];
        } else if (el.checked && el.classList.contains('nhg-off') && el.dataset.risk) {
            question = fill(el.dataset.risk === 'pay' ? I18N.offPay : I18N.offLicense, el.dataset.name);
        }

        if (question && !window.confirm(question)) {
            el.checked = false;
        }

        track();
    });
    $$('[data-confirm]').forEach((b) => b.addEventListener('click', (e) => {
        if (!window.confirm(b.dataset.confirm)) {
            e.preventDefault();
        }
    }));

    const tick = (selector, on) => {
        const boxes = matching().map((tr) => $(selector, tr)).filter((el) => el && el.checked !== on);
        boxes.forEach((el) => {
            el.checked = on;
        });
        track();

        return boxes.length;
    };

    $('#nhg-recommend').addEventListener('click', () => {
        const n = tick('.nhg-block[data-rec="1"]', true);
        $('#nhg-count').textContent = fill(I18N.recommended, num(n));
    });
    $('#nhg-none').addEventListener('click', () => {
        tick('.nhg-block', false);
        filter();
    });

    /* Copy buttons */
    $$('.nhg-copy').forEach((b) => {
        const label = b.textContent;

        b.addEventListener('click', async () => {
            const box = document.getElementById(b.dataset.target);
            const text = b.dataset.part === 'cmd' ? box.dataset.cmd : box.value;

            try {
                await navigator.clipboard.writeText(text);
            } catch (e) { // Not available on http://
                const helper = document.createElement('textarea');
                helper.value = text;
                document.body.appendChild(helper);
                helper.select();
                document.execCommand('copy');
                helper.remove();
                b.focus();
            }

            b.textContent = I18N.copied;
            setTimeout(() => {
                b.textContent = label;
            }, 2500);
        });
    });

    /* Cron line: the schedule follows the chosen interval */
    const every = $('#nhg-cron-every');

    if (every) {
        every.addEventListener('change', () => $$('.nhg-cronline').forEach((t) => {
            t.value = every.selectedOptions[0].dataset.sched + ' ' + t.dataset.cmd;
        }));
    }

    /* Number with plus, minus and presets */
    $$('.nhg-stepper').forEach((box) => {
        const input = $('input', box);
        const presets = $$('[data-val]', box);
        const show = () => press(presets, presets.find((p) => p.dataset.val === input.value));
        const set = (v) => {
            input.value = Math.max(+box.dataset.min, Math.min(+box.dataset.max, parseInt(v, 10) || +box.dataset.min));
            show();
            track();
        };

        $$('[data-step]', box).forEach((b) => b.addEventListener('click', () => set(+input.value + +b.dataset.step)));
        presets.forEach((p) => p.addEventListener('click', () => set(p.dataset.val)));
        input.addEventListener('change', () => set(input.value));
        show();
    });

    /* Code scan: short steps, so a large site does not run into the time limit of the server */
    const scan = $('#nhg-scan');
    let running = false;

    $('#nhg-do-scan').addEventListener('submit', async (e) => {
        e.preventDefault();
        const text = $('#nhg-scantext');
        scan.disabled = true;
        $('#nhg-scanbar').hidden = false;
        text.textContent = fill(I18N.scanning, num(0), num(0), '…');

        try {
            for (let done = false; !done;) {
                const body = new URLSearchParams({action: 'nivawpg_scan', _ajax_nonce: I18N.nonce});

                if (!running) {
                    body.set('start', '1');
                }

                const answer = await (await fetch(I18N.ajax, {method: 'POST', credentials: 'same-origin', body})).json();

                if (!answer.success) {
                    throw new Error('scan');
                }

                const p = answer.data;
                running = true;
                done = p.done;
                $('#nhg-scanbar progress').value = p.total ? 100 * p.checked / p.total : 100;
                text.textContent = fill(I18N.scanning, num(p.files), num(p.checked), num(p.total));
            }

            location.href = I18N.done;
        } catch (err) {
            text.textContent = I18N.scanFailed;
            scan.disabled = false;
        }
    });

    /* Messages: good news fades out, problems stay. A reload does not show them again. */
    setTimeout(() => $$('.nhg-flash.good').forEach((el) => {
        el.style.opacity = 0;
        setTimeout(() => el.remove(), 400);
    }), 6000);

    const address = new URL(location.href);
    ['saved', 'cleared', 'purged', 'loader', 'scanned', 'brk', 'cron', 'srv', 'trial', 'limit'].forEach((k) => address.searchParams.delete(k));
    history.replaceState(null, '', address);
})();
