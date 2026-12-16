<!doctype html>
<html lang="hr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticketing Admin — Logovi</title>
    <link rel="stylesheet" href="{{ asset('assets/app.css') }}">
    <style>
        .admin-nav { max-width: 1200px; margin: 0 auto; padding: 14px 20px 0; display: flex; gap: 16px; }
        .admin-nav a { color: var(--muted); text-decoration: none; font-size: 0.95rem; }
        .admin-nav a.active { color: var(--accent); font-weight: 600; }
        .admin-wrap { max-width: 1200px; margin: 0 auto; padding: 20px; }
        .log-row-error { background: var(--danger-bg); }
        .log-row-error td { color: var(--danger); }
        .log-path { font-family: monospace; font-size: 0.82rem; }
        .log-error-msg { font-size: 0.78rem; color: var(--danger); max-width: 320px; white-space: normal; }
        .filters { margin-bottom: 16px; display: flex; align-items: center; gap: 18px; flex-wrap: wrap; }
        .filters label { display: inline-flex; align-items: center; gap: 6px; font-size: 0.9rem; color: var(--text); }
        .filters input[type="checkbox"] { width: auto; }
        .filters input[type="search"] { width: 320px; max-width: 100%; }
        .log-id { font-family: monospace; font-size: 0.78rem; color: var(--muted); }
        .log-detail-row td { background: var(--bg); padding: 0; }
        .log-detail { padding: 10px 16px 16px; }
        .log-detail summary { cursor: pointer; font-size: 0.82rem; color: var(--accent); user-select: none; }
        .log-detail-body { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 10px; }
        .log-detail-body pre {
            background: var(--surface); border: 1px solid var(--border); border-radius: 8px;
            padding: 10px 12px; font-size: 0.78rem; max-height: 340px; overflow: auto;
            white-space: pre-wrap; word-break: break-word; margin: 0;
        }
        .log-detail-body h4 { margin: 0 0 6px; font-size: 0.75rem; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
        @media (max-width: 760px) { .log-detail-body { grid-template-columns: 1fr; } }
        .log-detail-meta {
            display: flex; flex-wrap: wrap; gap: 6px 18px; margin-bottom: 10px;
            font-size: 0.78rem; color: var(--muted);
        }
        .log-detail-meta code {
            background: var(--surface); border: 1px solid var(--border); border-radius: 5px;
            padding: 1px 6px; color: var(--text); font-size: 0.78rem; user-select: all;
        }
        /* JSON beautifier - plain log text stays untouched (not valid JSON),
           only bodies that parse as JSON get re-rendered through this. */
        .json-key { color: var(--accent-dark); font-weight: 600; }
        .json-string { color: var(--success); }
        .json-number { color: var(--info); }
        .json-boolean { color: var(--warn); font-weight: 600; }
        .json-null { color: var(--muted); font-style: italic; }
    </style>
</head>
<body>
<header class="topbar">
    <div class="topbar-inner">
        <span class="brand">CRM <span class="brand-accent">Ticketing</span> <span class="muted" style="font-weight:400">— Admin</span></span>
    </div>
</header>
<nav class="admin-nav">
    <a href="{{ route('ticketing.admin.dashboard') }}">Pregled</a>
    <a href="{{ route('ticketing.admin.orders') }}">Narudžbe</a>
    <a href="{{ route('ticketing.admin.logs') }}" class="active">Logovi</a>
</nav>

<main class="admin-wrap">
    <form method="GET" class="filters">
        <input type="search" name="q" value="{{ $search }}" placeholder="Pretraži po ID-u, putanji, IP-u, sadržaju request/response...">
        <label>
            <input type="checkbox" name="errors_only" value="1" onchange="this.form.submit()" @checked(request()->boolean('errors_only'))>
            Prikaži samo greške (status ≥ 400)
        </label>
        <button type="submit" class="btn btn-sm">Pretraži</button>
        @if ($search !== '' || request()->boolean('errors_only'))
            <a href="{{ route('ticketing.admin.logs') }}" class="muted">Poništi filtere</a>
        @endif
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Vrijeme</th><th>ID zahtjeva</th><th>Metoda</th><th>Putanja</th><th>Status</th><th>Trajanje</th><th>IP</th><th>Greška</th></tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr class="{{ $log->isError() ? 'log-row-error' : '' }}">
                        <td class="muted">{{ $log->created_at->format('d.m.Y. H:i:s') }}</td>
                        <td class="log-id" title="{{ $log->request_id }}">{{ $log->request_id ? \Illuminate\Support\Str::limit($log->request_id, 8, '…') : '—' }}</td>
                        <td>{{ $log->method }}</td>
                        <td class="log-path">{{ $log->path }}</td>
                        <td><span class="badge badge-{{ $log->isError() ? 'failed' : 'success' }}">{{ $log->status_code }}</span></td>
                        <td class="muted">{{ $log->duration_ms }} ms</td>
                        <td class="muted">{{ $log->ip_address }}</td>
                        <td class="log-error-msg">{{ $log->error_message }}</td>
                    </tr>
                    <tr class="log-detail-row {{ $log->isError() ? 'log-row-error' : '' }}">
                        <td colspan="8">
                            <details class="log-detail">
                                <summary>Prikaži puni request / response</summary>
                                <div class="log-detail-meta">
                                    <span>ID zahtjeva: <code>{{ $log->request_id ?: '—' }}</code></span>
                                    <span>Trajanje: <code>{{ $log->duration_ms }} ms</code></span>
                                </div>
                                <div class="log-detail-body">
                                    <div>
                                        <h4>Request</h4>
                                        <pre class="json-pretty">{{ $log->request_body ? json_encode($log->request_body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '(prazno tijelo)' }}</pre>
                                    </div>
                                    <div>
                                        <h4>Response</h4>
                                        <pre class="json-pretty">{{ $log->response_body ?: '(prazno tijelo)' }}</pre>
                                    </div>
                                </div>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="muted">Nema zabilježenih zahtjeva.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="pager">{{ $logs->links() }}</div>
</main>

<script>
    // JSON beautifier for the request/response panels: a body that parses
    // as JSON is re-rendered pretty-printed and colorized; anything that
    // isn't valid JSON (an SVG barcode, an empty body, a plain-text error)
    // is left exactly as the server sent it. Values are HTML-escaped before
    // being wrapped in spans, so this is safe even though the log content
    // itself is untrusted (user emails, addresses, etc. can end up in it).
    function syntaxHighlightJson(json) {
        const escaped = json
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');

        return escaped.replace(
            /("(\\u[a-zA-Z0-9]{4}|\\[^u]|[^\\"])*"(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d*)?(?:[eE][+-]?\d+)?)/g,
            (match) => {
                let cls = 'json-number';
                if (/^"/.test(match)) {
                    cls = /:$/.test(match) ? 'json-key' : 'json-string';
                } else if (/true|false/.test(match)) {
                    cls = 'json-boolean';
                } else if (/null/.test(match)) {
                    cls = 'json-null';
                }
                return '<span class="' + cls + '">' + match + '</span>';
            },
        );
    }

    document.querySelectorAll('pre.json-pretty').forEach((el) => {
        const raw = el.textContent;

        try {
            const parsed = JSON.parse(raw);
            el.innerHTML = syntaxHighlightJson(JSON.stringify(parsed, null, 2));
        } catch {
            // Not JSON - leave the original escaped text as-is.
        }
    });
</script>
</body>
</html>
