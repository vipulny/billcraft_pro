// Display aliases never carry credentials or replace server authorization.
function portalRoute(kind) {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    return kind + Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
}

// Rotate even on reload and legacy bookmarks without another HTTP request.
(() => {
    if (!/^https?:$/.test(location.protocol)) return;
    const legacy = location.pathname.endsWith('/go.php');
    const oldRoute = new URLSearchParams(location.search).get('r') || '';
    const kind = legacy ? (/^a[a-f0-9]{32}$/.test(oldRoute) ? 'a' : 'w') : document.currentScript?.dataset.route;
    if (!kind) return;
    const next = new URL(portalRoute(kind), location.href);
    for (const [key, value] of new URLSearchParams(location.search)) {
        if (key !== 'r') next.searchParams.append(key, value);
    }
    next.hash = location.hash;
    if (legacy) return location.replace(next.href);
    history.replaceState(history.state, '', next.href);
})();
