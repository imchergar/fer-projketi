<!doctype html>
<html lang="hr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CRM Ticketing</title>
    <link rel="stylesheet" href="{{ asset('assets/app.css') }}">
</head>
<body>

<div id="toasts" class="toasts"></div>

<header class="topbar">
    <div class="topbar-inner">
        <span class="brand">CRM <span class="brand-accent">Ticketing</span></span>
        <div class="who">
            <span id="whoName" class="hidden"></span>
            <button id="loginBtn" class="btn btn-primary btn-sm">Prijava</button>
            <button id="logoutBtn" class="btn btn-ghost btn-sm hidden">Odjava</button>
        </div>
    </div>
</header>

<main class="container">
    <nav class="tabs">
        <button class="tab-btn active" data-tab="events">Događaji &amp; kupnja</button>
        <button class="tab-btn auth-only hidden" data-tab="users">Korisnici</button>
        <button class="tab-btn auth-only hidden" data-tab="profile">Moj profil</button>
    </nav>

    {{-- EVENTS TAB - public, no login required to browse --}}
    <section id="tab-events" class="tab-panel active">
        <div class="panel-head">
            <h2>Događaji</h2>
            <button id="newEventBtn" class="btn btn-primary auth-only hidden">+ Novi događaj</button>
        </div>
        <div id="eventsGrid" class="events-grid"></div>
    </section>

    {{-- USERS TAB (CRM) - requires login --}}
    <section id="tab-users" class="tab-panel">
        <div class="panel-head">
            <input id="userSearch" type="search" placeholder="Pretraži po imenu ili emailu…" class="input-search">
            <button id="newUserBtn" class="btn btn-primary">+ Novi korisnik</button>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr><th>Ime</th><th>Email</th><th>Kreiran</th><th></th></tr>
                </thead>
                <tbody id="usersBody"></tbody>
            </table>
        </div>
        <div id="usersPager" class="pager"></div>
    </section>

    {{-- PROFILE TAB - requires login --}}
    <section id="tab-profile" class="tab-panel">
        <div class="panel-head">
            <h2>Moj profil</h2>
            <button id="refreshProfileBtn" class="btn btn-ghost">Osvježi</button>
        </div>
        <div id="profileCard" class="card"></div>

        <div id="ordersSection">
            <h3>Moje narudžbe</h3>
            <div id="ordersList" class="orders-list"></div>
        </div>
    </section>
</main>

{{-- --- MODALS (login included) --- --}}
<div id="modalBackdrop" class="modal-backdrop hidden">
    <div id="modalBox" class="modal"></div>
</div>

<script src="{{ asset('assets/app.js') }}"></script>
</body>
</html>
