<!doctype html>
<html lang="hr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticketing Admin — Narudžbe</title>
    <link rel="stylesheet" href="{{ asset('assets/app.css') }}">
    <style>
        .admin-nav { max-width: 1200px; margin: 0 auto; padding: 14px 20px 0; display: flex; gap: 16px; }
        .admin-nav a { color: var(--muted); text-decoration: none; font-size: 0.95rem; }
        .admin-nav a.active { color: var(--accent); font-weight: 600; }
        .admin-wrap { max-width: 1200px; margin: 0 auto; padding: 20px; }
        .filters { display: flex; gap: 10px; margin-bottom: 16px; }
        .filters select { width: auto; }
        form.inline { display: inline; }
        .row-actions { display: flex; gap: 6px; }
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
    <a href="{{ route('ticketing.admin.orders') }}" class="active">Narudžbe</a>
    <a href="{{ route('ticketing.admin.logs') }}">Logovi</a>
</nav>

<main class="admin-wrap">
    @if (session('admin_status'))
        <p class="card" style="margin-bottom:16px; color: var(--success)">{{ session('admin_status') }}</p>
    @endif

    <form method="GET" class="filters">
        <select name="event_id" onchange="this.form.submit()">
            <option value="">Svi događaji</option>
            @foreach ($events as $event)
                <option value="{{ $event->id }}" @selected(request('event_id') == $event->id)>{{ $event->name }}</option>
            @endforeach
        </select>
        <select name="fiscalization_status" onchange="this.form.submit()">
            <option value="">Svi statusi fiskalizacije</option>
            @foreach ($statuses as $status)
                <option value="{{ $status->value }}" @selected(request('fiscalization_status') === $status->value)>{{ $status->value }}</option>
            @endforeach
        </select>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>#</th><th>Korisnik</th><th>Događaj</th><th>Kol.</th><th>Iznos</th>
                    <th>Status</th><th>Fiskalizacija</th><th>Plaćanje</th><th></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($orders as $order)
                    <tr>
                        <td>{{ $order->id }}</td>
                        <td>
                            {{ $order->user?->name ?? '—' }}
                            @if ($order->guest_token)
                                <br><span class="muted">gost @if($order->oib) · OIB {{ $order->oib }} @endif</span>
                            @endif
                        </td>
                        <td>{{ $order->event?->name ?? '—' }}</td>
                        <td>{{ $order->quantity }}</td>
                        <td>{{ number_format($order->total_price, 2) }} €</td>
                        <td>
                            <span class="badge badge-{{ $order->status->value === 'paid' ? 'paid' : 'failed' }}">{{ $order->status->value }}</span>
                        </td>
                        <td>
                            <span class="badge badge-{{ $order->fiscalization_status->value }}">{{ $order->fiscalization_status->value }}</span>
                            <span class="muted">({{ $order->fiscalization_attempts }})</span>
                        </td>
                        <td>
                            @if ($order->payment)
                                <span class="muted">{{ $order->payment->verified ? '✓' : '✗' }} {{ strtoupper($order->payment->method) }}</span>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td>
                            <div class="row-actions">
                                <form class="inline" method="POST" action="{{ route('ticketing.admin.orders.resend', $order) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm">Pošalji ponovno</button>
                                </form>
                                @if ($order->status->value !== 'cancelled')
                                    <form class="inline" method="POST" action="{{ route('ticketing.admin.orders.cancel', $order) }}" onsubmit="return confirm('Stornirati narudžbu #{{ $order->id }}?');">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-danger">Storniraj</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="muted">Nema narudžbi.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="pager">{{ $orders->links() }}</div>
</main>
</body>
</html>
