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
        .filters { margin-bottom: 16px; }
        .filters label { display: inline-flex; align-items: center; gap: 6px; font-size: 0.9rem; color: var(--text); }
        .filters input { width: auto; }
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
        <label>
            <input type="checkbox" name="errors_only" value="1" onchange="this.form.submit()" @checked(request()->boolean('errors_only'))>
            Prikaži samo greške (status ≥ 400)
        </label>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Vrijeme</th><th>Metoda</th><th>Putanja</th><th>Status</th><th>Trajanje</th><th>IP</th><th>Greška</th></tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr class="{{ $log->isError() ? 'log-row-error' : '' }}">
                        <td class="muted">{{ $log->created_at->format('d.m. H:i:s') }}</td>
                        <td>{{ $log->method }}</td>
                        <td class="log-path">{{ $log->path }}</td>
                        <td><span class="badge badge-{{ $log->isError() ? 'failed' : 'success' }}">{{ $log->status_code }}</span></td>
                        <td class="muted">{{ $log->duration_ms }} ms</td>
                        <td class="muted">{{ $log->ip_address }}</td>
                        <td class="log-error-msg">{{ $log->error_message }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="muted">Nema zabilježenih zahtjeva.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="pager">{{ $logs->links() }}</div>
</main>
</body>
</html>
