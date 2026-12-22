// Phone menu (partials/mobile-menu.blade.php): opens the full-screen grid of
// buttons, moves between sections, searches, and on phones makes the top
// hamburger open this grid instead of the sidebar.
(function () {
    var panel = document.getElementById('mm-panel');
    if (!panel) return;

    var phone = window.matchMedia('(max-width: 767.98px)');
    var title = panel.querySelector('#mm-title');
    var back = panel.querySelector('[data-mm-back]');
    var search = panel.querySelector('[data-mm-search]');
    var results = panel.querySelector('[data-mm-results]');
    var empty = panel.querySelector('[data-mm-empty]');
    var root = panel.querySelector('[data-mm-level="root"]');
    var toggles = document.querySelectorAll('[data-mm-toggle]');
    var stack = [];

    function levels() { return panel.querySelectorAll('[data-mm-level], [data-mm-results]'); }

    function show(level) {
        levels().forEach(function (el) { el.hidden = el !== level; });
        title.textContent = level.getAttribute('data-title') || 'Menu';
        back.hidden = stack.length === 0;
        panel.querySelector('.mm-body').scrollTop = 0;
    }

    function open() {
        stack = [];
        if (search) search.value = '';
        show(root);
        panel.hidden = false;
        document.body.classList.add('mm-open');
        toggles.forEach(function (t) { t.setAttribute('aria-expanded', 'true'); });
        panel.querySelector('[data-mm-close]').focus();
    }

    function close() {
        panel.hidden = true;
        document.body.classList.remove('mm-open');
        toggles.forEach(function (t) { t.setAttribute('aria-expanded', 'false'); });
    }

    toggles.forEach(function (t) {
        t.addEventListener('click', function () { panel.hidden ? open() : close(); });
    });
    panel.querySelector('[data-mm-close]').addEventListener('click', close);

    back.addEventListener('click', function () {
        if (search && search.value) { search.value = ''; stack = []; show(root); return; }
        stack.pop();
        show(stack.length ? stack[stack.length - 1] : root);
    });

    panel.addEventListener('click', function (e) {
        var tile = e.target.closest('[data-mm-open]');
        if (!tile) return;
        var level = document.getElementById(tile.getAttribute('data-mm-open'));
        if (level) { stack.push(level); show(level); }
    });

    if (search) {
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            if (!q) { stack = []; show(root); return; }
            var found = 0;
            results.querySelectorAll('[data-mm-text]').forEach(function (tile) {
                var hit = tile.getAttribute('data-mm-text').indexOf(q) !== -1;
                tile.hidden = !hit;
                if (hit) found++;
            });
            empty.hidden = found > 0;
            stack = [results];
            results.setAttribute('data-title', 'Search');
            show(results);
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !panel.hidden) close();
    });

    // On phones the top hamburger opens this menu rather than the sidebar.
    window.addEventListener('click', function (e) {
        if (!phone.matches || !e.target.closest('[data-widget="pushmenu"]')) return;
        e.preventDefault();
        e.stopPropagation();
        panel.hidden ? open() : close();
    }, true);

    // Leaving the phone layout (rotating a tablet) closes the menu.
    var onChange = function () { if (!phone.matches) close(); };
    phone.addEventListener ? phone.addEventListener('change', onChange) : phone.addListener(onChange);

    // A page restored with the browser's Back button opens with the menu closed.
    window.addEventListener('pageshow', function (e) { if (e.persisted) close(); });
})();
