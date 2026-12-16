<!doctype html>
<html lang="hr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticketing Admin</title>
    <link rel="stylesheet" href="{{ asset('assets/app.css') }}">
    <style>
        .admin-nav { max-width: 1100px; margin: 0 auto; padding: 14px 20px 0; display: flex; gap: 16px; }
        .admin-nav a { color: var(--muted); text-decoration: none; font-size: 0.95rem; }
        .admin-nav a.active { color: var(--accent); font-weight: 600; }
        .admin-wrap { max-width: 1100px; margin: 0 auto; padding: 20px; }
        .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin-bottom: 24px; }
        .stat-card { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; }
        .stat-card .num { font-size: 1.6rem; font-weight: 700; }
        .stat-card .label { font-size: 0.8rem; color: var(--muted); }
        .fisc-mini { display: flex; gap: 6px; flex-wrap: wrap; font-size: 0.75rem; }
    </style>
</head>
<body>
<header class="topbar">
    <div class="topbar-inner">
        <span class="brand">CRM <span class="brand-accent">Ticketing</span> <span class="muted" style="font-weight:400">— Admin</span></span>
    </div>
</header>
<nav class="admin-nav">
    <a href="{{ route('ticketing.admin.dashboard') }}" class="active">Pregled</a>
    <a href="{{ route('ticketing.admin.orders') }}">Narudžbe</a>
    <a href="{{ route('ticketing.admin.logs') }}">Logovi</a>
</nav>

<main class="admin-wrap">
    @if (session('admin_status'))
        <p class="card" style="margin-bottom:16px; color: var(--success)">{{ session('admin_status') }}</p>
    @endif

    <div class="stat-grid">
        <div class="stat-card"><div class="num">{{ $overview->events_count }}</div><div class="label">Događaja</div></div>
        <div class="stat-card"><div class="num">{{ $overview->orders_count }}</div><div class="label">Plaćenih narudžbi</div></div>
        <div class="stat-card"><div class="num">{{ number_format($overview->revenue, 2) }} €</div><div class="label">Prihod</div></div>
        <div class="stat-card"><div class="num">{{ $overview->tickets_sold }}</div><div class="label">Prodanih ulaznica</div></div>
        <div class="stat-card"><div class="num" style="color:var(--success)">{{ $overview->fiscalization_success }}</div><div class="label">Fiskalizirano</div></div>
        <div class="stat-card"><div class="num" style="color:var(--warn)">{{ $overview->fiscalization_pending }}</div><div class="label">U obradi</div></div>
        <div class="stat-card"><div class="num" style="color:var(--danger)">{{ $overview->fiscalization_failed }}</div><div class="label">Neuspjelo (poremećaji)</div></div>
        <div class="stat-card"><div class="num">{{ $overview->avg_fiscalization_attempts }}</div><div class="label">Prosj. pokušaja/narudžbi</div></div>
    </div>

    <h2>Po događaju</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Događaj</th><th>Kapacitet</th><th>Narudžbe</th><th>Prihod</th><th>Fiskalizacija</th></tr>
            </thead>
            <tbody>
                @forelse ($events as $row)
                    <tr>
                        <td>{{ $row->event->name }}</td>
                        <td class="muted">{{ $row->event->tickets_sold }} / {{ $row->event->capacity }}</td>
                        <td>{{ $row->orders_count }}</td>
                        <td>{{ number_format($row->revenue, 2) }} €</td>
                        <td>
                            <div class="fisc-mini">
                                <span class="badge badge-success">✓ {{ $row->fiscalization['success'] ?? 0 }}</span>
                                <span class="badge badge-pending">… {{ ($row->fiscalization['pending'] ?? 0) + ($row->fiscalization['in_progress'] ?? 0) }}</span>
                                <span class="badge badge-failed">✗ {{ $row->fiscalization['failed'] ?? 0 }}</span>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="muted">Nema događaja.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
