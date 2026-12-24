/*
 * Table row actions behind a three-dot button. Every table with an "Actions" column gets it, also rows drawn later.
 * The page's own buttons, links and forms are moved into the menu inside the same cell, so their handlers keep working.
 */
(function () {
    'use strict';

    const CONTROL = 'button, a[href], input[type="submit"]';
    const FIELD = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="checkbox"]), select, textarea';
    // Names for icons that have no text or title of their own.
    const ICONS = { eye: 'View', edit: 'Edit', pen: 'Edit', pencil: 'Edit', trash: 'Delete', download: 'Download', print: 'Print', envelope: 'Email', file: 'Open file', upload: 'Publish', check: 'Approve', times: 'Remove', xmark: 'Remove', plus: 'Add' };
    let open = null;

    function close(focusToggle) {
        if (!open) return;
        const { menu, toggle } = open;
        open = null;
        menu.classList.remove('open');
        if (menu.hidePopover && menu.isConnected && menu.matches(':popover-open')) menu.hidePopover();
        toggle.setAttribute('aria-expanded', 'false');
        if (focusToggle) toggle.focus();
    }

    const items = (menu) => [...menu.querySelectorAll(CONTROL)].filter((el) => !el.disabled && el.getClientRects().length);

    function show(menu, toggle) {
        close();
        open = { menu, toggle };
        menu.classList.add('open');
        // The top layer keeps the menu above dialogs and outside the table's scrolling area.
        if (menu.showPopover) menu.showPopover();
        toggle.setAttribute('aria-expanded', 'true');
        const at = toggle.getBoundingClientRect();
        const below = innerHeight - at.bottom - 12;
        const above = at.top - 12;
        const up = menu.offsetHeight > below && above > below;
        menu.style.maxHeight = Math.max(120, up ? above : below) + 'px';
        menu.style.left = Math.max(8, Math.min(at.right - menu.offsetWidth, innerWidth - menu.offsetWidth - 8)) + 'px';
        menu.style.top = (up ? at.top - menu.offsetHeight - 4 : at.bottom + 4) + 'px';
        items(menu)[0]?.focus({ preventScroll: true });
    }

    function label(control) {
        if (control.matches('input') || /[\p{L}\p{N}]/u.test(control.textContent)) return;
        const icon = Object.keys(ICONS).find((name) => control.querySelector(`[class*="fa-${name}"]`));
        const text = document.createElement('span');
        text.textContent = control.title || control.getAttribute('aria-label') || ICONS[icon] || 'Open';
        control.append(text);
    }

    function convert(cell) {
        if (cell.querySelector('.row-menu')) return;
        const controls = [...cell.querySelectorAll(CONTROL)];
        // Rows that are filled in on the page keep their buttons in view.
        if (!controls.length || cell.parentElement.querySelector(FIELD)) return;
        controls.forEach(label);

        const wrap = document.createElement('div');
        wrap.className = 'row-menu';
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'row-menu-toggle';
        toggle.title = 'Actions';
        toggle.setAttribute('aria-label', 'Actions');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.innerHTML = '<i class="fas fa-ellipsis-v" aria-hidden="true"></i>';
        const menu = document.createElement('div');
        menu.className = 'row-menu-list';
        if (menu.showPopover) menu.popover = 'manual';
        menu.append(...[...cell.children].filter((el) => el.matches(CONTROL) || el.querySelector(CONTROL)));
        wrap.append(toggle, menu);
        cell.append(wrap);

        toggle.addEventListener('click', () => (open?.menu === menu ? close() : show(menu, toggle)));
        // After the page's own handlers have run.
        menu.addEventListener('click', (event) => { if (event.target.closest(CONTROL)) setTimeout(close); });
    }

    function scanTable(table) {
        const head = table.tHead?.rows[table.tHead.rows.length - 1];
        if (!head) return;
        const columns = [...head.cells].filter((th) => /^(actions?|options?|manage)?$/i.test(th.textContent.trim()) && !th.querySelector('input'));
        for (const th of columns) {
            // Counted from the right: Delete selected adds a column on the left, first to the heading and then to the rows.
            const fromEnd = head.cells.length - th.cellIndex;
            for (const body of table.tBodies) for (const row of body.rows) {
                const cell = row.cells[row.cells.length - fromEnd];
                if (cell && !cell.hasAttribute('colspan')) convert(cell);
            }
        }
    }

    const scan = () => document.querySelectorAll('table').forEach(scanTable);
    let waiting = false;
    scan();
    // Runs before the next paint, so the separate buttons do not flash.
    new MutationObserver(() => {
        if (open && !open.menu.isConnected) open = null;
        if (waiting) return;
        waiting = true;
        queueMicrotask(() => { waiting = false; scan(); });
    }).observe(document.body, { childList: true, subtree: true });

    document.addEventListener('pointerdown', (event) => { if (open && !open.toggle.parentElement.contains(event.target)) close(); }, true);
    document.addEventListener('scroll', (event) => { if (open && !open.menu.contains(event.target)) close(); }, true);
    window.addEventListener('resize', () => close());
    document.addEventListener('keydown', (event) => {
        if (!open) return;
        if (event.key === 'Tab') return close(true);
        if (event.key === 'Escape') {
            event.stopImmediatePropagation();
            event.preventDefault();
            return close(true);
        }
        const step = { ArrowDown: 1, ArrowUp: -1 }[event.key];
        if (!step) return;
        event.preventDefault();
        const list = items(open.menu);
        list[(list.indexOf(document.activeElement) + step + list.length) % list.length]?.focus();
    }, true);
})();
