/* Member pages: Amen, share, prayers, search and the phone tab bar. Loaded by includes/footer.php for members. */
(function () {
    'use strict';

    const flash = (button, text) => {
        const label = button.querySelector('span') || button;
        if (button.dataset.label === undefined) button.dataset.label = label.textContent;
        label.textContent = text;
        clearTimeout(button.flashTimer);
        button.flashTimer = setTimeout(() => { label.textContent = button.dataset.label; }, 2200);
    };

    const sayAmen = async (button) => {
        if (button.dataset.busy) return;
        button.dataset.busy = '1';
        try {
            const body = new URLSearchParams({ type: button.dataset.amen, key: button.dataset.key, csrf_token: button.dataset.token });
            const response = await fetch(button.dataset.url, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await response.json();
            if (!data.success) throw new Error(data.message);
            // The same item can be on the page twice.
            document.querySelectorAll('[data-amen]').forEach((other) => {
                if (other.dataset.amen !== button.dataset.amen || other.dataset.key !== button.dataset.key) return;
                other.setAttribute('aria-pressed', String(data.mine));
                const count = other.querySelector('[data-amen-count]');
                count.textContent = data.count.toLocaleString();
                count.hidden = data.count === 0;
            });
        } catch (error) {
            flash(button, 'Try again');
        } finally {
            delete button.dataset.busy;
        }
    };

    const dialog = document.getElementById('prayerDialog');
    let currentPrayer = '';
    const openPrayer = (key) => {
        const template = [...document.querySelectorAll('template[data-prayer]')].find((t) => t.dataset.prayer === key);
        if (!dialog || !template) return;
        currentPrayer = key;
        document.getElementById('prayerDialogBody').replaceChildren(template.content.cloneNode(true));
        dialog.showModal();
        dialog.scrollTop = 0;
    };

    // The form for a testimony or prayer request. What was typed stays when it is closed by mistake.
    const fellowshipForm = document.getElementById('fellowshipForm');
    if (fellowshipForm) {
        document.querySelector('[data-open-form]')?.addEventListener('click', () => fellowshipForm.showModal());
        fellowshipForm.addEventListener('click', (event) => {
            if (event.target === fellowshipForm || event.target.closest('[data-close-form]')) fellowshipForm.close();
        });
        // Something was wrong with what was sent, so show the form again with the message.
        if (fellowshipForm.hasAttribute('data-open-now')) fellowshipForm.showModal();
    }

    // Share choices. Built once, and shown over an open prayer too.
    let shareBox = null;
    let shareText = '';
    const openShare = (text) => {
        shareText = text;
        if (!shareBox) {
            shareBox = document.createElement('dialog');
            shareBox.className = 'mf-share';
            shareBox.setAttribute('aria-labelledby', 'shareTitle');
            shareBox.innerHTML = `<h2 id="shareTitle">Share</h2><div class="mf-share-list">
                <a data-to="whatsapp" target="_blank" rel="noopener"><i class="fab fa-whatsapp" aria-hidden="true"></i><span>WhatsApp</span></a>
                <a data-to="telegram" target="_blank" rel="noopener"><i class="fab fa-telegram" aria-hidden="true"></i><span>Telegram</span></a>
                <a data-to="sms"><i class="fas fa-comment-sms" aria-hidden="true"></i><span>SMS</span></a>
                <a data-to="email"><i class="fas fa-envelope" aria-hidden="true"></i><span>Email</span></a>
                <button type="button" data-share-copy><i class="fas fa-copy" aria-hidden="true"></i><span>Copy</span></button>
                <button type="button" data-share-more><i class="fas fa-ellipsis" aria-hidden="true"></i><span>More apps</span></button>
            </div><button type="button" class="mf-share-close" data-share-close>Close</button>`;
            shareBox.querySelector('[data-share-more]').hidden = !navigator.share;
            shareBox.addEventListener('click', (event) => {
                const choice = event.target.closest('a, button');
                if (!choice) { if (event.target === shareBox) shareBox.close(); return; }
                if (choice.hasAttribute('data-share-copy')) {
                    if (!navigator.clipboard) return flash(choice, 'Could not copy');
                    navigator.clipboard.writeText(shareText).then(() => flash(choice, 'Copied'), () => flash(choice, 'Could not copy'));
                    return;
                }
                if (choice.hasAttribute('data-share-more')) navigator.share({ text: shareText }).catch(() => {});
                shareBox.close();
            });
            document.body.append(shareBox);
        }
        const encoded = encodeURIComponent(text);
        const links = {
            whatsapp: `https://wa.me/?text=${encoded}`,
            telegram: `https://t.me/share/url?url=${encodeURIComponent(location.origin)}&text=${encoded}`,
            sms: `sms:?&body=${encoded}`,
            email: `mailto:?subject=${encodeURIComponent(text.split('\n')[0].slice(0, 120))}&body=${encodeURIComponent(text.replace(/\r?\n/g, '\r\n'))}`,
        };
        shareBox.querySelectorAll('[data-to]').forEach((link) => { link.href = links[link.dataset.to]; });
        shareBox.showModal();
    };

    document.addEventListener('click', (event) => {
        const target = event.target.closest('[data-amen],[data-share],[data-pray],[data-close-prayer],[data-finish-prayer],[data-prayer-filter],[data-open-menu],[data-more]');
        if (!target) return;

        if (target.dataset.amen) sayAmen(target);
        else if (target.dataset.share) {
            event.preventDefault();
            openShare(target.dataset.share);
        } else if (target.dataset.pray) openPrayer(target.dataset.pray);
        else if (target.hasAttribute('data-close-prayer')) dialog.close();
        else if (target.hasAttribute('data-finish-prayer')) {
            const amen = [...document.querySelectorAll('[data-amen="prayer"]')].find((b) => b.dataset.key === currentPrayer);
            if (amen && amen.getAttribute('aria-pressed') !== 'true') sayAmen(amen);
            dialog.close();
        } else if (target.dataset.prayerFilter !== undefined) {
            document.querySelectorAll('[data-prayer-filter]').forEach((chip) => {
                chip.classList.toggle('active', chip === target);
                chip.setAttribute('aria-pressed', String(chip === target));
            });
            document.querySelectorAll('.mp-card').forEach((card) => { card.hidden = target.dataset.prayerFilter !== '' && card.dataset.category !== target.dataset.prayerFilter; });
        } else if (target.hasAttribute('data-open-menu')) {
            event.stopPropagation();
            document.getElementById('sidebarToggle')?.click();
        } else if (target.hasAttribute('data-more')) {
            target.previousElementSibling.classList.remove('clamped');
            target.remove();
        }
    });

    // Long summaries are folded behind "Read more".
    document.querySelectorAll('[data-clamp]').forEach((text) => {
        text.classList.add('clamped');
        if (text.scrollHeight <= text.clientHeight + 4) return text.classList.remove('clamped');
        const more = document.createElement('button');
        more.type = 'button';
        more.className = 'mf-more';
        more.dataset.more = '';
        more.textContent = 'Read more';
        text.after(more);
    });

    document.querySelector('[data-feed-search]')?.addEventListener('input', (event) => {
        const query = event.target.value.trim().toLowerCase();
        let shown = 0;
        document.querySelectorAll('.mf-post[data-search], .nb-note[data-search]').forEach((post) => {
            post.hidden = !post.dataset.search.includes(query);
            if (!post.hidden) shown++;
        });
        document.querySelector('[data-no-match]').hidden = shown > 0;
    });

    // A link such as prayers?pray=morning opens that prayer.
    const linkedPrayer = new URLSearchParams(location.search).get('pray');
    if (linkedPrayer) openPrayer(linkedPrayer);

    // Prayer time popup. The server decides when it is time, so every phone and tab agrees.
    const reminder = document.getElementById('prayerReminder');
    if (reminder) {
        let status = JSON.parse(reminder.dataset.status);
        let timer = 0;
        const ask = async (answer) => {
            const options = answer ? { method: 'POST', body: new URLSearchParams({ answer, csrf_token: reminder.dataset.token }) } : {};
            const response = await fetch(reminder.dataset.url, { ...options, cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await response.json();
            if (!data.success) throw new Error(data.message);
            status = data.reminder;
        };
        const alertInBackground = async () => {
            if (!document.hidden || !('Notification' in window) || Notification.permission !== 'granted' || !navigator.serviceWorker) return;
            const registration = await navigator.serviceWorker.ready;
            registration.showNotification('It is time to pray', { body: status.prayer.title, icon: '/assets/img/pwa-192.png', tag: 'prayer-time', data: { url: `${reminder.dataset.page}?pray=${encodeURIComponent(status.prayer.key)}` } });
        };
        const check = () => {
            clearTimeout(timer);
            if (!status) return;
            if (!status.due) {
                if (reminder.open) reminder.close();
                if (status.next_in !== null) timer = setTimeout(refresh, (status.next_in + 1) * 1000);
                return;
            }
            if (reminder.open) return;
            alertInBackground();
            // Do not interrupt typing, or a window that is already open.
            if (document.activeElement?.matches('input, textarea, select') || document.querySelector('dialog[open], .notebook-modal.open')) {
                timer = setTimeout(check, 30000);
                return;
            }
            reminder.querySelector('[data-prayer-title]').textContent = status.prayer.title;
            reminder.showModal();
        };
        const refresh = () => ask().then(check, () => { timer = setTimeout(refresh, 60000); });
        const answer = async (value) => {
            reminder.close();
            try { await ask(value); check(); } catch (error) { timer = setTimeout(refresh, 60000); }
        };
        reminder.addEventListener('click', async (event) => {
            const choice = event.target.closest('[data-reminder]')?.dataset.reminder;
            if (!choice) return;
            if (choice !== 'pray') return answer(choice);
            const page = `${reminder.dataset.page}?pray=${encodeURIComponent(status.prayer.key)}`;
            await answer('done');
            location.href = page;
        });
        reminder.addEventListener('cancel', (event) => { event.preventDefault(); answer('done'); });
        // Phones pause timers while the page is in the background.
        document.addEventListener('visibilitychange', () => { if (!document.hidden && !reminder.open) refresh(); });
        check();
    }

    // Notification settings page.
    const times = document.querySelector('[data-times]');
    if (times) {
        const add = times.querySelector('[data-add-time]');
        const template = times.querySelector('.nt-time').cloneNode(true);
        const update = () => { add.hidden = times.querySelectorAll('.nt-time').length >= Number(times.dataset.max); };
        times.addEventListener('click', (event) => {
            if (event.target.closest('[data-remove-time]')) event.target.closest('.nt-time').remove();
            else if (event.target.closest('[data-add-time]')) {
                const time = template.cloneNode(true);
                time.querySelector('input').value = '';
                add.before(time);
                time.querySelector('input').focus();
            }
            update();
        });
        update();
    }
    const browserAlerts = document.querySelector('[data-browser-alerts]');
    if (browserAlerts && 'Notification' in window && navigator.serviceWorker && Notification.permission === 'default') {
        browserAlerts.hidden = false;
        browserAlerts.querySelector('button').addEventListener('click', async () => {
            const answer = await Notification.requestPermission();
            browserAlerts.textContent = answer === 'granted' ? 'Alerts are on in this browser.' : 'Alerts are off. You can allow them in your browser settings.';
        });
    }
})();
