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
        <div id="who" class="who hidden">
            <span id="whoName"></span>
            <button id="logoutBtn" class="btn btn-ghost">Odjava</button>
        </div>
    </div>
</header>

<main class="container">

    {{-- --- LOGIN --- --}}
    <section id="loginView" class="login-wrap">
        <form id="loginForm" class="card login-card">
            <h1>Prijava</h1>
            <p class="muted">Demo korisnik: <code>demo@example.com</code> / <code>password</code></p>
            <label>Email<input type="email" name="email" required autocomplete="username"></label>
            <label>Lozinka<input type="password" name="password" required autocomplete="current-password"></label>
            <button type="submit" class="btn btn-primary btn-block">Prijavi se</button>
            <p id="loginError" class="error hidden"></p>
        </form>
    </section>

    {{-- --- APP --- --}}
    <section id="appView" class="hidden">
        <nav class="tabs">
            <button class="tab-btn active" data-tab="users">Korisnici</button>
            <button class="tab-btn" data-tab="events" id="eventsTabBtn">Događaji &amp; kupnja</button>
            <button class="tab-btn" data-tab="profile">Moj profil</button>
        </nav>

        {{-- USERS TAB --}}
        <section id="tab-users" class="tab-panel active">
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

        {{-- EVENTS TAB --}}
        <section id="tab-events" class="tab-panel">
            <div class="panel-head">
                <h2>Događaji</h2>
                <button id="newEventBtn" class="btn btn-primary">+ Novi događaj</button>
            </div>
            <div id="eventsGrid" class="events-grid"></div>
        </section>

        {{-- PROFILE TAB --}}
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
    </section>
</main>

{{-- --- MODALS --- --}}
<div id="modalBackdrop" class="modal-backdrop hidden">
    <div id="modalBox" class="modal"></div>
</div>

<script src="{{ asset('assets/app.js') }}"></script>
</body>
</html>
