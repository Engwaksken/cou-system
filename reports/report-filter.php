<?php
declare(strict_types=1);

/*
 * The filter above a report: one row, and any choice reloads the report, so there is no Filter button.
 * Put class="report-filter" on the form inside <div class="filter-bar">, an optional .report-filter-label at its end,
 * and call report_filter_assets() after it. Reports with only two dates use report_date_filter().
 */

/** The start and end dates of a report. $note is shown at the end of the row. */
function report_date_filter(string $from, string $to, string $note = ''): void
{
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    ?>
    <div class="filter-bar mb-3">
        <form method="get" class="report-filter" autocomplete="off">
            <label for="rfFrom">From</label>
            <input type="date" id="rfFrom" name="from" value="<?= $e($from) ?>" class="form-control">
            <label for="rfTo">To</label>
            <input type="date" id="rfTo" name="to" value="<?= $e($to) ?>" class="form-control">
            <noscript><button class="btn btn-primary btn-sm">Show</button></noscript>
            <strong class="report-filter-label" role="status"><?= $e($note) ?></strong>
        </form>
    </div>
    <?php
    report_filter_assets();
}

function report_filter_assets(): void
{
    ?>
<style>
.filter-bar{background:#fff;border-radius:10px;padding:10px 16px;box-shadow:0 2px 8px rgba(0,0,0,.07)}
.report-filter{display:flex;align-items:center;gap:8px;margin:0}
.report-filter label{margin:0;font-weight:700;white-space:nowrap}
.report-filter .form-control{width:auto;min-width:0;height:40px;margin:0;padding:6px 10px}
.report-filter .report-filter-search{flex:1 1 180px}
.report-filter .btn{white-space:nowrap}
.report-filter-label{margin-left:auto;color:#4a1e8f;white-space:nowrap}
.report-filter.loading{opacity:.6}
@media (max-width:600px){
    .filter-bar{padding:10px}
    .report-filter{gap:6px}
    .report-filter .rf-wide,.report-filter-label{display:none}
    .report-filter .form-control{flex:1 1 0;padding:6px 4px}
    .report-filter:has(.report-filter-search){flex-wrap:wrap}
    .report-filter .report-filter-search{flex:1 1 100%;padding:6px 10px}
}
@media print{.filter-bar{display:none}}
</style>
<script>
document.querySelectorAll('.report-filter').forEach(function (form) {
    const values = function () { return new URLSearchParams(new FormData(form)).toString(); };
    const label = form.querySelector('.report-filter-label');
    const search = form.querySelector('input[type="search"]');
    const labelText = label ? label.textContent : '';
    const shown = values();
    let timer = 0;

    const reload = function (delay) {
        clearTimeout(timer);
        // A year that is still being typed reads as 0002 or 0020.
        const typing = Array.from(form.querySelectorAll('input[type="date"]')).some(function (d) { return d.value < '1950-01-01'; });
        if (typing || values() === shown) return;
        timer = setTimeout(function () {
            if (label) label.textContent = 'Loading…';
            form.classList.add('loading');
            if (search && document.activeElement === search) {
                try { sessionStorage.setItem('reportSearch', location.pathname); } catch (e) {}
            }
            form.submit();
        }, delay);
    };
    form.addEventListener('change', function (event) { reload(event.target.type === 'date' ? 700 : 0); });
    if (search) {
        search.addEventListener('input', function () { reload(700); });
        // Keep typing where the reload interrupted.
        try {
            if (sessionStorage.getItem('reportSearch') === location.pathname) {
                search.focus();
                search.setSelectionRange(search.value.length, search.value.length);
            }
            sessionStorage.removeItem('reportSearch');
        } catch (e) {}
    }
    // The browser's Back button can bring the page back as it was left.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        form.classList.remove('loading');
        if (label) label.textContent = labelText;
        form.reset();
    });
});
</script>
    <?php
}
