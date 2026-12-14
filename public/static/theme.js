/*
 * Colour theme. The server writes data-theme="system|light|dark" on <html> from the person's setting. With «system» this resolves it
 * from the device (prefers-color-scheme) into data-theme-applied, which is what the styles look at (assets/styles/dark.css), and keeps
 * it up to date if the device changes theme. It is loaded in the head, without deferring, so the first paint already has the right
 * theme (no flash of the light one), and it is a file of its own, not an inline script (the Content-Security-Policy).
 */
(function () {
    var root = document.documentElement;
    var query = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function apply() {
        var theme = root.getAttribute('data-theme');
        var applied = theme === 'dark' || (theme === 'system' && query !== null && query.matches) ? 'dark' : 'light';
        root.setAttribute('data-theme-applied', applied);
    }

    apply();
    if (query !== null) {
        if (query.addEventListener) {
            query.addEventListener('change', apply);
        } else if (query.addListener) {
            query.addListener(apply);
        }
    }
}());
