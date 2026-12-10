// ===== Careers openings (careers.html) =====
// Location chips and the search box narrow the openings list; both apply together.
// All numbers (the "open roles" total and the count on each chip) are counted from the jobs on the
// page, so adding, removing or commenting out a job keeps them right - no numbers to edit by hand.
// A job is counted under every location in its data-loc (e.g. data-loc="pune mumbai").
// A chip whose location has no openings at all is hidden.
(function () {
    var list = document.getElementById('career-jobs');
    var search = document.getElementById('career-search');
    var count = document.getElementById('career-count');
    var empty = document.getElementById('career-empty');
    if (!list || !search) return;

    var jobs = Array.prototype.slice.call(list.querySelectorAll('.career-job'));
    var chips = Array.prototype.slice.call(document.querySelectorAll('.career-chip'));
    var filter = 'all';

    function locations(job) {
        return (job.dataset.loc || '').split(/\s+/).filter(Boolean);
    }

    function inLocation(job, loc) {
        return loc === 'all' || locations(job).indexOf(loc) !== -1;
    }

    function matchesSearch(job, q) {
        return !q || (job.dataset.search || '').indexOf(q) !== -1;
    }

    function chipCount(chip) {
        var small = chip.querySelector('small');
        if (!small) {
            small = document.createElement('small');
            chip.appendChild(document.createTextNode(' '));
            chip.appendChild(small);
        }
        return small;
    }

    // Chips with no openings at all are hidden (shown again as soon as a job has that location)
    chips.forEach(function (chip) {
        var loc = chip.dataset.filter;
        chip.hidden = loc !== 'all' && !jobs.some(function (job) { return inLocation(job, loc); });
    });

    function apply() {
        var q = search.value.trim().toLowerCase();

        // Chip counts follow the search text, so each chip shows what clicking it would list
        chips.forEach(function (chip) {
            var loc = chip.dataset.filter;
            chipCount(chip).textContent = jobs.filter(function (job) {
                return inLocation(job, loc) && matchesSearch(job, q);
            }).length;
        });

        var shown = 0;
        jobs.forEach(function (job) {
            var ok = inLocation(job, filter) && matchesSearch(job, q);
            job.hidden = !ok;
            if (ok) shown++;
        });
        count.textContent = shown;
        if (empty) empty.hidden = shown !== 0;
    }

    chips.forEach(function (chip) {
        chip.addEventListener('click', function () {
            chips.forEach(function (c) {
                c.classList.toggle('active', c === chip);
                c.setAttribute('aria-pressed', c === chip ? 'true' : 'false');
            });
            filter = chip.dataset.filter;
            apply();
        });
    });
    search.addEventListener('input', apply);

    apply();
})();
