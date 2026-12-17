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
        .channel-tabs { display: flex; gap: 6px; margin-bottom: 14px; }
        .channel-tabs a {
            padding: 6px 14px; border-radius: 999px; font-size: 0.85rem; text-decoration: none;
            color: var(--muted); border: 1px solid var(--border);
        }
        .channel-tabs a.active { color: #fff; background: var(--accent); border-color: var(--accent); }
        .filters { margin-bottom: 16px; display: flex; align-items: center; gap: 18px; flex-wrap: wrap; }
        .filters label { display: inline-flex; align-items: center; gap: 6px; font-size: 0.9rem; color: var(--text); }
        .filters input[type="checkbox"] { width: auto; }
        .filters input[type="search"] { width: 280px; max-width: 100%; }
        .filters input[type="date"] { width: auto; }
        .date-chips { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .date-chips a {
            font-size: 0.76rem; color: var(--muted); text-decoration: none; padding: 2px 8px;
            border: 1px solid var(--border); border-radius: 6px; font-family: monospace;
        }
        .date-chips a.active { color: var(--accent); border-color: var(--accent); font-weight: 600; }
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
        .log-notice {
            background: var(--surface); border: 1px solid var(--border); border-radius: 8px;
            padding: 8px 14px; font-size: 0.82rem; color: var(--muted); margin-bottom: 14px;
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
    <div class="channel-tabs">
        <a href="{{ route('ticketing.admin.logs', array_merge(request()->only(['date', 'q', 'errors_only']), ['channel' => 'api_requests'])) }}"
           class="{{ $channel === 'api_requests' ? 'active' : '' }}">Opći API pozivi</a>
        <a href="{{ route('ticketing.admin.logs', array_merge(request()->only(['date', 'q', 'errors_only']), ['channel' => 'payments'])) }}"
           class="{{ $channel === 'payments' ? 'active' : '' }}">Plaćanja</a>
    </div>

    @if (! empty($availableDates))
        <div class="date-chips">
            @foreach ($availableDates as $available)
                <a href="{{ route('ticketing.admin.logs', array_merge(request()->only(['channel', 'q', 'errors_only']), ['date' => $available])) }}"
                   class="{{ $available === $date ? 'active' : '' }}">{{ $available }}</a>
            @endforeach
        </div>
    @endif

    <form method="GET" class="filters">
        <input type="hidden" name="channel" value="{{ $channel }}">
        <label>
            Dan:
            <input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()">
        </label>
        <input type="search" name="q" value="{{ $search }}" placeholder="Pretraži po ID-u, putanji, IP-u, sadržaju request/response...">
        <label>
            <input type="checkbox" name="errors_only" value="1" onchange="this.form.submit()" @checked(request()->boolean('errors_only'))>
            Prikaži samo greške (status ≥ 400)
        </label>
        <button type="submit" class="btn btn-sm">Pretraži</button>
        @if ($search !== '' || request()->boolean('errors_only'))
            <a href="{{ route('ticketing.admin.logs', ['channel' => $channel, 'date' => $date]) }}" class="muted">Poništi filtere</a>
        @endif
    </form>

    @if (! $result['exists'])
        <div class="log-notice">Za {{ $date }} ne postoji datoteka s logovima za ovaj kanal.</div>
    @elseif ($result['truncated'])
        <div class="log-notice">
            Datoteka za ovaj dan je prevelika da se u potpunosti pretraži odjednom - prikazani su rezultati iz
            najnovijeg dijela datoteke koji je obrađen. Suzite pretragu (npr. po ID-u zahtjeva) za precizniji rezultat.
        </div>
    @endif

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Vrijeme</th><th>ID zahtjeva</th><th>Metoda</th><th>Putanja</th><th>Status</th><th>Trajanje</th><th>IP</th><th>Greška</th></tr>
            </thead>
            <tbody>
                @forelse ($result['entries'] as $log)
                    @php $isError = ($log['status_code'] ?? 0) >= 400; @endphp
                    <tr class="{{ $isError ? 'log-row-error' : '' }}">
                        <td class="muted">{{ \Illuminate\Support\Carbon::parse($log['logged_at'] ?? $log['created_at'] ?? null)->format('d.m.Y. H:i:s') }}</td>
                        <td class="log-id" title="{{ $log['request_id'] ?? '' }}">{{ ! empty($log['request_id']) ? \Illuminate\Support\Str::limit($log['request_id'], 8, '…') : '—' }}</td>
                        <td>{{ $log['method'] ?? '—' }}</td>
                        <td class="log-path">{{ $log['path'] ?? '—' }}</td>
                        <td><span class="badge badge-{{ $isError ? 'failed' : 'success' }}">{{ $log['status_code'] ?? '—' }}</span></td>
                        <td class="muted">{{ $log['duration_ms'] ?? '—' }} ms</td>
                        <td class="muted">{{ $log['ip_address'] ?? '—' }}</td>
                        <td class="log-error-msg">{{ $log['error_message'] ?? '' }}</td>
                    </tr>
                    <tr class="log-detail-row {{ $isError ? 'log-row-error' : '' }}">
                        <td colspan="8">
                            <details class="log-detail">
                                <summary>Prikaži puni request / response</summary>
                                <div class="log-detail-meta">
                                    <span>ID zahtjeva: <code>{{ $log['request_id'] ?? '—' }}</code></span>
                                    <span>Trajanje: <code>{{ $log['duration_ms'] ?? '—' }} ms</code></span>
                                </div>
                                <div class="log-detail-body">
                                    <div>
                                        <h4>Request</h4>
                                        <pre class="json-pretty">{{ ! empty($log['request_body']) ? json_encode($log['request_body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '(prazno tijelo)' }}</pre>
                                    </div>
                                    <div>
                                        <h4>Response</h4>
                                        <pre class="json-pretty">{{ $log['response_body'] ?? '(prazno tijelo)' }}</pre>
                                    </div>
                                </div>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="muted">Nema zabilježenih zahtjeva za odabrani dan i filtere.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($result['last_page'] > 1)
        <div class="pager">
            @for ($p = 1; $p <= $result['last_page']; $p++)
                <a href="{{ route('ticketing.admin.logs', array_merge(request()->only(['channel', 'date', 'q', 'errors_only']), ['page' => $p])) }}"
                   class="{{ $p === $result['page'] ? 'active' : '' }}">{{ $p }}</a>
            @endfor
        </div>
    @endif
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
