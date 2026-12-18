(() => {
    'use strict';
    const { __ } = window.wp.i18n;
    const locale = document.documentElement.lang || 'en';
    const number = new Intl.NumberFormat(locale, {maximumFractionDigits: 2});
    const percent = new Intl.NumberFormat(locale, {style: 'percent', maximumFractionDigits: 1});
    const fraction = (value, total) => number.format(value) + '/' + number.format(total) +
        (total ? ' (' + percent.format(value / total) + ')' : '');
    const get = key => document.getElementById('pz-' + key);
    const progress = get('progress');
    const count = Number(progress.dataset.count);
    const status = get('status');
    const form = document.querySelector('#pixelzwerg form');
    let running = false, paused = false, mode, cursor, offset, totals, errors, single, checked, loaded;
    const bytes = n => n >= 1073741824 ? number.format(n / 1073741824) + ' GiB' : number.format(n / 1048576) + ' MiB';
    function savings(stats) {
        return bytes(stats.saved) + (stats.bytes ? ' (' + percent.format(stats.saved / stats.bytes) + ')' : '');
    }

    let background = {}, pending = false, cleaning = false, timer;
    function controls() {
        const busy = running || paused || cleaning;
        get('cleanup').disabled = busy || pending || ['running', 'paused'].includes(background.status);
        get('scan').disabled = running || cleaning;
        get('write').disabled = get('single').disabled = running || cleaning || pending || background.status === 'running';
        get('bg-action').disabled = get('bg-cancel').disabled = busy || pending;
        get('bg-refresh').disabled = pending || cleaning;
        get('stop').disabled = !running && !paused;
        get('stop').textContent = paused ? __('Resume', 'pixelzwerg') : __('Pause', 'pixelzwerg');
        form.querySelectorAll('input').forEach(input => { input.disabled = busy; });
    }

    get('cleanup').onclick = async () => {
        if (!window.confirm(__('Permanently delete all Pixelzwerg variants and reset their status? Original images will be kept.', 'pixelzwerg'))) return;
        cleaning = true;
        controls();
        const output = get('cleanup-status');
        const messages = get('cleanup-errors');
        messages.replaceChildren();
        let lastId = 0, deleted = 0, failures = 0;
        try {
            while (true) {
                output.textContent = __('Cleanup in progress. Keep this tab open.', 'pixelzwerg') + ' · ' + __('Deleted files', 'pixelzwerg') + ' ' + number.format(deleted);
                const response = await fetch(window.ajaxurl, {
                    method: 'POST',
                    body: new URLSearchParams({
                        action: 'pixelzwerg_cleanup', _ajax_nonce: get('cleanup').dataset.nonce, cursor: lastId
                    })
                });
                if (!response.ok) throw new Error('HTTP ' + response.status + ' · ' + __('Reload the page and try again.', 'pixelzwerg'));
                const {success, data} = await response.json();
                if (!success) throw new Error(data || __('Cleanup failed.', 'pixelzwerg'));
                lastId = data.cursor;
                deleted += data.deleted;
                for (const message of data.errors) {
                    if (++failures > 30) continue;
                    const item = document.createElement('li');
                    item.textContent = message;
                    messages.append(item);
                }
                if (data.done) break;
            }
            output.textContent = [__('Complete', 'pixelzwerg'), __('Deleted files', 'pixelzwerg') + ' ' + number.format(deleted),
                __('Errors', 'pixelzwerg') + ' ' + failures].join(' · ');
            progress.value = 0;
            status.textContent = __('Scan again to update the totals.', 'pixelzwerg');
            get('check').textContent = '';
            get('errors').replaceChildren();
            document.querySelectorAll('#pixelzwerg dd').forEach(item => { item.textContent = '–'; });
            await backgroundRequest('status');
        } catch (error) {
            output.textContent = __('Stopped', 'pixelzwerg') + ' · ' + __('Deleted files', 'pixelzwerg') + ' ' + deleted + ' · ' + error.message;
        } finally {
            cleaning = false;
            controls();
        }
    };

    async function backgroundRequest(command) {
        if (pending) return;
        if (command === 'start' && !confirm(__('Optimize the entire library in the background? Check available storage first.', 'pixelzwerg'))) return;
        if (command === 'cancel' && !confirm(__('Discard saved progress? Generated files will be kept.', 'pixelzwerg'))) return;
        clearTimeout(timer);
        pending = true;
        controls();
        try {
            const response = await fetch(window.ajaxurl, {
                method: 'POST',
                body: new URLSearchParams({action: 'pixelzwerg_background', _ajax_nonce: progress.dataset.nonce, command})
            });
            if (!response.ok) throw new Error('HTTP ' + response.status + ' · ' + __('Reload the page and try again.', 'pixelzwerg'));
            const {success, data} = await response.json();
            if (!success) throw new Error(data || __('Could not load the status.', 'pixelzwerg'));
            background = data;
            const active = data.status === 'running';
            const stopped = data.status === 'paused';
            get('bg-action').textContent = active ? __('Pause background job', 'pixelzwerg') : stopped ? __('Resume', 'pixelzwerg') : __('Start in background', 'pixelzwerg');
            get('bg-cancel').hidden = !stopped;
            get('bg-progress').max = data.total || 1;
            get('bg-progress').value = data.status === 'done' ? data.total : data.completed || 0;
            const label = {running: __('Running', 'pixelzwerg'), paused: __('Paused', 'pixelzwerg'), done: __('Complete', 'pixelzwerg')}[data.status];
            get('bg-status').textContent = label
                ? [label, fraction(data.completed, data.total), __('Errors', 'pixelzwerg') + ' ' + data.errors].join(' · ')
                : __('No background job started.', 'pixelzwerg');
            const details = [
                __('New variants', 'pixelzwerg') + ' ' + number.format(data.created),
                __('Potential transfer savings', 'pixelzwerg') + ' ' + savings(data)
            ];
            if (data.webp_bytes !== undefined) {
                details.push('WebP ' + bytes(data.webp_bytes), 'AVIF ' + bytes(data.avif_bytes));
            }
            get('bg-details').textContent = label ? [...details, data.date].join(' · ') : '';
            const stale = active && (!data.scheduled || Date.now() / 1000 - data.updated > 600);
            get('bg-notice').textContent = stale ? __('No recent progress. Check WP-Cron or pause and resume the job.', 'pixelzwerg') : data.notice || '';
        } catch (e) {
            get('bg-notice').textContent = e.message;
        } finally {
            pending = false;
            controls();
            if (background.status === 'running') timer = setTimeout(() => backgroundRequest('status'), 20000);
        }
    }
    get('bg-action').onclick = () => backgroundRequest(({running: 'pause', paused: 'resume'})[background.status] || 'start');
    get('bg-refresh').onclick = () => backgroundRequest('status');
    get('bg-cancel').onclick = () => backgroundRequest('cancel');
    backgroundRequest('status');

    async function checkDelivery(urls, messages) {
        for (const url of urls) {
            checked++;
            const image = new Image();
            image.referrerPolicy = 'no-referrer';
            image.src = url;
            try {
                await image.decode();
                loaded++;
            } catch {
                messages.push(__('Browser could not load or decode this file', 'pixelzwerg') + ' · ' + url);
            }
        }
        get('check').textContent = checked
            ? __('Variants loaded in the browser', 'pixelzwerg') + ' ' + fraction(loaded, checked)
            : __('No eligible variants to test.', 'pixelzwerg');
    }

    async function run() {
        running = true;
        paused = false;
        controls();
        try {
            while (running) {
                status.textContent = (mode === 'convert' ? __('Optimizing', 'pixelzwerg') : __('Scanning', 'pixelzwerg')) + ' · ' + fraction(progress.value, single ? 1 : count);
                const response = await fetch(window.ajaxurl, {
                    method: 'POST',
                    body: new URLSearchParams({action: 'pixelzwerg_batch', _ajax_nonce: progress.dataset.nonce, mode, cursor, offset, single})
                });
                if (!response.ok) throw new Error('HTTP ' + response.status + ' · ' + __('Reload the page and try again.', 'pixelzwerg'));
                const {success, data} = await response.json();
                if (!success) throw new Error(data || __('Invalid server response', 'pixelzwerg'));
                if (data.done) {
                    status.textContent = [__('Complete', 'pixelzwerg'), __('Processed items', 'pixelzwerg') + ' ' + number.format(progress.value),
                        __('Errors', 'pixelzwerg') + ' ' + errors].join(' · ');
                    running = paused = false;
                    break;
                }
                cursor = data.cursor;
                offset = data.next;
                progress.value += data.completed;
                for (const key of Object.keys(totals)) {
                    totals[key] += data[key] ?? 0;
                    get(key).textContent = key.endsWith('bytes') ? bytes(totals[key]) : number.format(totals[key]);
                }
                get('saved').textContent = savings(totals);
                if (single) await checkDelivery(data.urls, data.errors);
                for (const message of data.errors) {
                    if (++errors > 30) continue;
                    const item = document.createElement('li');
                    item.textContent = message;
                    get('errors').append(item);
                }
                if (get('stop').dataset.pause) {
                    running = false;
                    paused = true;
                    status.textContent = __('Paused', 'pixelzwerg') + ' · ' + fraction(progress.value, single ? 1 : count);
                }
            }
        } catch (e) {
            status.textContent = __('Stopped', 'pixelzwerg') + ' · ' + e.message;
            running = false;
        } finally {
            delete get('stop').dataset.pause;
            controls();
        }
    }

    function start(action, id = 0) {
        if (!id && action === 'convert' && !window.confirm(__('Create additional files for the library? Check available storage first.', 'pixelzwerg'))) return;
        single = id;
        progress.max = single ? 1 : Math.max(1, count);
        mode = action;
        progress.value = cursor = offset = errors = checked = loaded = 0;
        get('check').textContent = '';
        totals = {webp_bytes: 0, avif_bytes: 0, files: 0, bytes: 0, ready: 0, created: 0, saved: 0, skipped: 0};
        get('errors').replaceChildren();
        document.querySelectorAll('#pixelzwerg dd').forEach(item => { item.textContent = '–'; });
        run();
    }
    get('scan').onclick = () => start('scan');
    get('single').onclick = () => {
        const picker = window.wp.media({
            title: __('Select a JPEG or PNG', 'pixelzwerg'),
            library: {type: ['image/jpeg', 'image/png']},
            button: {text: __('Create variants for this image', 'pixelzwerg')},
            multiple: false
        });
        picker.on('select', () => start('convert', picker.state().get('selection').first().id));
        picker.open();
    };
    get('write').onclick = () => start('convert');
    get('stop').onclick = () => {
        if (paused) return run();
        get('stop').dataset.pause = '1';
        get('stop').disabled = true;
    };
})();
