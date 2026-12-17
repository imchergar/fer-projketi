(() => {
    'use strict';

    const state = {
        token: localStorage.getItem('token') || null,
        me: null,
        usersPage: 1,
        usersSearch: '',
        ticketingAvailable: true,
    };

    // Mirrors App\Enums\UserRole's ranking - a plain "user" shouldn't even
    // see the admin-style Users tab, let alone fetch the list it shows.
    const ROLE_RANK = { user: 0, support: 1, operator: 2, master: 3 };
    function hasRole(minRole) {
        return (ROLE_RANK[state.me?.role] ?? -1) >= ROLE_RANK[minRole];
    }

    // ---------------------------------------------------------------------
    // API client
    // ---------------------------------------------------------------------
    async function api(path, { method = 'GET', body } = {}) {
        const headers = { Accept: 'application/json' };
        if (body !== undefined) headers['Content-Type'] = 'application/json';
        if (state.token) headers.Authorization = `Bearer ${state.token}`;

        const res = await fetch(`/api${path}`, {
            method,
            headers,
            body: body !== undefined ? JSON.stringify(body) : undefined,
        });

        if (res.status === 401) {
            logout(false);
            throw new ApiError('Sesija je istekla, prijavite se ponovno.', 401, null);
        }

        const isJson = (res.headers.get('content-type') || '').includes('application/json');
        const payload = isJson ? await res.json().catch(() => null) : null;

        if (!res.ok) {
            throw new ApiError(messageFromPayload(payload), res.status, payload);
        }

        return payload;
    }

    class ApiError extends Error {
        constructor(message, status, payload) {
            super(message);
            this.status = status;
            this.payload = payload;
        }
    }

    function messageFromPayload(payload) {
        if (!payload) return 'Nešto je pošlo po zlu. Pokušajte ponovno.';
        if (payload.errors) {
            // One line per field, not every message run together - several
            // validation failures at once (e.g. a guest checkout missing
            // both the company name and a valid OIB) read as a readable
            // list instead of one long sentence.
            const messages = Object.values(payload.errors).flat();
            return messages.length > 1 ? messages.map((m) => `• ${m}`).join('\n') : messages[0];
        }
        return payload.message || 'Nešto je pošlo po zlu. Pokušajte ponovno.';
    }

    // ---------------------------------------------------------------------
    // Toasts
    // ---------------------------------------------------------------------
    function toast(message, type = '') {
        const el = document.createElement('div');
        el.className = `toast ${type ? 'toast-' + type : ''}`;
        el.textContent = message;
        document.getElementById('toasts').appendChild(el);
        setTimeout(() => el.remove(), 4000);
    }

    // ---------------------------------------------------------------------
    // Modal
    // ---------------------------------------------------------------------
    const modalBackdrop = document.getElementById('modalBackdrop');
    const modalBox = document.getElementById('modalBox');

    function openModal(html) {
        modalBox.innerHTML = html;
        modalBackdrop.classList.remove('hidden');
    }
    function closeModal() {
        modalBackdrop.classList.add('hidden');
        modalBox.innerHTML = '';
    }
    modalBackdrop.addEventListener('click', (e) => {
        if (e.target === modalBackdrop) closeModal();
    });

    // ---------------------------------------------------------------------
    // Auth - events are public (see modules/Ticketing/routes/api.php), so
    // there is no full-page login gate: login is a modal, and only the
    // account-specific tabs (Korisnici, Moj profil) require it.
    // ---------------------------------------------------------------------
    function updateAuthUI() {
        const loggedIn = !!state.token;
        document.getElementById('loginBtn').classList.toggle('hidden', loggedIn);
        document.getElementById('logoutBtn').classList.toggle('hidden', !loggedIn);
        const nameEl = document.getElementById('whoName');
        nameEl.classList.toggle('hidden', !loggedIn);
        nameEl.textContent = loggedIn && state.me ? state.me.name : '';
        document.querySelectorAll('.auth-only').forEach((el) => el.classList.toggle('hidden', !loggedIn));
        // Independent of .auth-only: a logged-in plain customer still
        // shouldn't see operator-only controls (the Users tab, creating a
        // user) - the API itself rejects these for anyone below the
        // required role, this just keeps the UI from offering what it
        // would refuse anyway.
        document.querySelectorAll('.role-support').forEach((el) => el.classList.toggle('hidden', !loggedIn || !hasRole('support')));
        document.querySelectorAll('.role-master').forEach((el) => el.classList.toggle('hidden', !loggedIn || !hasRole('master')));
    }

    async function boot() {
        updateAuthUI();

        if (state.token) {
            try {
                state.me = (await api('/me')).data;
                updateAuthUI();
            } catch (e) {
                // api() already logged us out on a 401
            }
        }

        router();
    }

    // ---------------------------------------------------------------------
    // Router - /placanje, /placanje/uspjeh and /placanje/otkazano are real,
    // separately-navigated pages (see routes/web.php), not a modal, so the
    // payment step mirrors a redirect-based gateway (Stripe Checkout,
    // WSPay, CorvusPay): the browser is actually sent to a payment page,
    // then redirected to a done/cancelled page depending on outcome.
    // ---------------------------------------------------------------------
    function router() {
        const path = window.location.pathname.replace(/\/+$/, '') || '/';
        const params = new URLSearchParams(window.location.search);

        document.getElementById('homePage').classList.toggle('hidden', path !== '/');
        document.getElementById('paymentPage').classList.toggle('hidden', path === '/');
        ['paymentCheckout', 'paymentDone', 'paymentCancelled'].forEach((id) =>
            document.getElementById(id).classList.add('hidden'));

        if (path === '/') {
            detectTicketingModule();
            loadEvents();
            if (state.token) {
                if (hasRole('support')) loadUsers();
                loadProfile();
            }
            return;
        }

        if (path === '/placanje') {
            renderPaymentCheckout(params.get('event'), parseInt(params.get('quantity'), 10) || 1);
        } else if (path === '/placanje/uspjeh') {
            renderPaymentDone(params.get('order'), params.get('guest_token'));
        } else if (path === '/placanje/otkazano') {
            renderPaymentCancelled(params.get('reason'));
        }
    }

    function openLoginModal(onSuccess) {
        openModal(`
            <h2>Prijava</h2>
            <p class="muted">Demo korisnik: <code>demo@example.com</code> / <code>password</code></p>
            <form id="loginForm">
                <label>Email<input type="email" name="email" required autocomplete="username"></label>
                <label>Lozinka<input type="password" name="password" required autocomplete="current-password"></label>
                <p class="error hidden" id="loginError"></p>
                <div class="modal-actions">
                    <button type="button" class="btn" id="loginCancel">Odustani</button>
                    <button type="submit" class="btn btn-primary">Prijavi se</button>
                </div>
            </form>
        `);
        document.getElementById('loginCancel').addEventListener('click', closeModal);
        document.getElementById('loginForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const form = new FormData(e.target);
            const errorEl = document.getElementById('loginError');
            errorEl.classList.add('hidden');

            try {
                const res = await api('/login', {
                    method: 'POST',
                    body: { email: form.get('email'), password: form.get('password') },
                });
                state.token = res.data.token;
                state.me = res.data.user;
                localStorage.setItem('token', state.token);
                updateAuthUI();
                if (hasRole('support')) loadUsers();
                loadProfile();
                closeModal();
                toast(`Dobrodošli, ${state.me.name}.`, 'success');
                if (onSuccess) onSuccess();
            } catch (err) {
                errorEl.textContent = err.message;
                errorEl.classList.remove('hidden');
            }
        });
    }

    document.getElementById('loginBtn').addEventListener('click', () => openLoginModal());
    document.getElementById('logoutBtn').addEventListener('click', () => logout(true));

    async function logout(callApi) {
        if (callApi && state.token) {
            try { await api('/logout', { method: 'POST' }); } catch (e) { /* ignore */ }
        }
        state.token = null;
        state.me = null;
        localStorage.removeItem('token');
        updateAuthUI();
    }

    // ---------------------------------------------------------------------
    // Tabs
    // ---------------------------------------------------------------------
    document.querySelectorAll('.tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (btn.classList.contains('auth-only') && !state.token) {
                openLoginModal();
                return;
            }
            document.querySelectorAll('.tab-btn').forEach((b) => b.classList.remove('active'));
            document.querySelectorAll('.tab-panel').forEach((p) => p.classList.remove('active'));
            btn.classList.add('active');
            document.getElementById(`tab-${btn.dataset.tab}`).classList.add('active');
            if (btn.dataset.tab === 'events') loadEvents();
            if (btn.dataset.tab === 'profile') loadProfile();
        });
    });

    // Detect whether the Ticketing module is enabled on the backend right
    // now: it's a normal API 404 if the route simply isn't registered -
    // this UI degrades to a plain CRM when the module is switched off,
    // same as the API itself does.
    async function detectTicketingModule() {
        try {
            await api('/events?per_page=1');
            state.ticketingAvailable = true;
        } catch (e) {
            state.ticketingAvailable = e.status !== 404;
        }
        document.querySelector('[data-tab="events"]').classList.toggle('hidden', !state.ticketingAvailable);
    }

    // ---------------------------------------------------------------------
    // Users (CRM) - requires login
    // ---------------------------------------------------------------------
    const usersBody = document.getElementById('usersBody');
    const usersPager = document.getElementById('usersPager');

    async function loadUsers() {
        if (!state.token) return;
        usersBody.innerHTML = `<tr><td colspan="4" class="muted">Učitavanje…</td></tr>`;
        try {
            const res = await api(`/users?search=${encodeURIComponent(state.usersSearch)}&page=${state.usersPage}`);
            renderUsers(res);
        } catch (e) {
            usersBody.innerHTML = `<tr><td colspan="4" class="error">${escapeHtml(e.message)}</td></tr>`;
        }
    }

    function renderUsers(res) {
        if (!res.data.length) {
            usersBody.innerHTML = `<tr><td colspan="4" class="muted">Nema korisnika.</td></tr>`;
        } else {
            usersBody.innerHTML = res.data.map((u) => `
                <tr>
                    <td>${escapeHtml(u.name)}</td>
                    <td>${escapeHtml(u.email)}</td>
                    <td class="muted">${formatDate(u.created_at)}</td>
                    <td>
                        <button class="btn btn-sm" data-edit-user="${u.id}">Uredi</button>
                        <button class="btn btn-sm btn-danger" data-delete-user="${u.id}" data-name="${escapeHtml(u.name)}">Obriši</button>
                    </td>
                </tr>
            `).join('');
        }

        const meta = res.meta || {};
        usersPager.innerHTML = '';
        if (meta.last_page > 1) {
            usersPager.innerHTML = `
                <button class="btn btn-sm" id="prevPage" ${meta.current_page <= 1 ? 'disabled' : ''}>&larr; Prethodna</button>
                <span class="muted">Stranica ${meta.current_page} / ${meta.last_page}</span>
                <button class="btn btn-sm" id="nextPage" ${meta.current_page >= meta.last_page ? 'disabled' : ''}>Sljedeća &rarr;</button>
            `;
            document.getElementById('prevPage')?.addEventListener('click', () => { state.usersPage--; loadUsers(); });
            document.getElementById('nextPage')?.addEventListener('click', () => { state.usersPage++; loadUsers(); });
        }
    }

    let searchDebounce;
    document.getElementById('userSearch').addEventListener('input', (e) => {
        clearTimeout(searchDebounce);
        searchDebounce = setTimeout(() => {
            state.usersSearch = e.target.value;
            state.usersPage = 1;
            loadUsers();
        }, 300);
    });

    usersBody.addEventListener('click', (e) => {
        const editId = e.target.dataset.editUser;
        const delId = e.target.dataset.deleteUser;
        if (editId) openUserForm(editId);
        if (delId) deleteUser(delId, e.target.dataset.name);
    });

    document.getElementById('newUserBtn').addEventListener('click', () => openUserForm(null));

    function openUserForm(id) {
        const editing = !!id;
        openModal(`
            <h2>${editing ? 'Uredi korisnika' : 'Novi korisnik'}</h2>
            <form id="userForm">
                <label>Ime<input name="name" required></label>
                <label>Email<input name="email" type="email" required></label>
                <label>${editing ? 'Nova lozinka (ostavi prazno za bez promjene)' : 'Lozinka'}<input name="password" type="password" ${editing ? '' : 'required'}></label>
                <p class="error hidden" id="userFormError"></p>
                <div class="modal-actions">
                    <button type="button" class="btn" id="userFormCancel">Odustani</button>
                    <button type="submit" class="btn btn-primary">Spremi</button>
                </div>
            </form>
        `);
        document.getElementById('userFormCancel').addEventListener('click', closeModal);

        if (editing) {
            api(`/users/${id}`).then((res) => {
                const form = document.getElementById('userForm');
                form.name.value = res.data.name;
                form.email.value = res.data.email;
            });
        }

        document.getElementById('userForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const form = new FormData(e.target);
            const body = { name: form.get('name'), email: form.get('email') };
            if (form.get('password')) body.password = form.get('password');

            try {
                await api(editing ? `/users/${id}` : '/users', { method: editing ? 'PUT' : 'POST', body });
                closeModal();
                toast(editing ? 'Korisnik ažuriran.' : 'Korisnik kreiran.', 'success');
                loadUsers();
            } catch (err) {
                const el = document.getElementById('userFormError');
                el.textContent = err.message;
                el.classList.remove('hidden');
            }
        });
    }

    async function deleteUser(id, name) {
        if (!confirm(`Obrisati korisnika "${name}"? Ovo briše i sve njegove narudžbe/ulaznice.`)) return;
        try {
            await api(`/users/${id}`, { method: 'DELETE' });
            toast('Korisnik obrisan.', 'success');
            loadUsers();
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    // ---------------------------------------------------------------------
    // Events & purchase ("payment") - browsing is public, buying requires
    // login (handled by opening the login modal on click, same as tabs).
    // ---------------------------------------------------------------------
    const eventsGrid = document.getElementById('eventsGrid');

    async function loadEvents() {
        eventsGrid.innerHTML = `<p class="muted">Učitavanje…</p>`;
        try {
            const res = await api('/events?per_page=50');
            renderEvents(res.data);
        } catch (e) {
            eventsGrid.innerHTML = e.status === 404
                ? `<p class="muted">Modul Ulaznice je trenutno isključen.</p>`
                : `<p class="error">${escapeHtml(e.message)}</p>`;
        }
    }

    function renderEvents(events) {
        if (!events.length) {
            eventsGrid.innerHTML = `<p class="muted">Nema događaja. Dodaj jedan gumbom gore (potrebna prijava).</p>`;
            return;
        }
        eventsGrid.innerHTML = events.map((ev) => `
            <div class="card event-card">
                <h3>${escapeHtml(ev.name)}</h3>
                <div class="event-meta">${formatDate(ev.starts_at)}</div>
                <div class="event-price">${formatMoney(ev.price)}</div>
                <div class="event-meta">${ev.available_tickets} / ${ev.capacity} dostupno</div>
                ${ev.available_tickets > 0 ? `
                    <div class="event-buy">
                        <input type="number" min="1" max="${ev.available_tickets}" value="1" id="qty-${ev.id}">
                        <button class="btn btn-primary" data-buy="${ev.id}">Kupi</button>
                    </div>
                ` : `<div class="soldout-badge">Rasprodano</div>`}
            </div>
        `).join('');
    }

    eventsGrid.addEventListener('click', (e) => {
        const eventId = e.target.dataset.buy;
        if (!eventId) return;

        // Real browser navigation to a dedicated payment page - not a
        // modal - mirroring a redirect-based gateway. The checkout page
        // itself offers login/register/guest when not already signed in
        // (see renderGuestOrAuthChoice()), so no login gate here.
        const qty = parseInt(document.getElementById(`qty-${eventId}`).value, 10) || 1;
        window.location.href = `/placanje?event=${eventId}&quantity=${qty}`;
    });

    document.getElementById('newEventBtn').addEventListener('click', openEventForm);

    function openEventForm() {
        openModal(`
            <h2>Novi događaj</h2>
            <form id="eventForm">
                <label>Naziv<input name="name" required></label>
                <label>Datum i vrijeme<input name="starts_at" type="datetime-local" required></label>
                <label>Cijena (€)<input name="price" type="number" step="0.01" min="0" required></label>
                <label>Kapacitet<input name="capacity" type="number" min="1" required></label>
                <p class="error hidden" id="eventFormError"></p>
                <div class="modal-actions">
                    <button type="button" class="btn" id="eventFormCancel">Odustani</button>
                    <button type="submit" class="btn btn-primary">Kreiraj</button>
                </div>
            </form>
        `);
        document.getElementById('eventFormCancel').addEventListener('click', closeModal);
        document.getElementById('eventForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const form = new FormData(e.target);
            try {
                await api('/events', {
                    method: 'POST',
                    body: {
                        name: form.get('name'),
                        starts_at: new Date(form.get('starts_at')).toISOString(),
                        price: parseFloat(form.get('price')),
                        capacity: parseInt(form.get('capacity'), 10),
                    },
                });
                closeModal();
                toast('Događaj kreiran.', 'success');
                loadEvents();
            } catch (err) {
                const el = document.getElementById('eventFormError');
                el.textContent = err.message;
                el.classList.remove('hidden');
            }
        });
    }

    // ---------------------------------------------------------------------
    // Payment pages (/placanje, /placanje/uspjeh, /placanje/otkazano) -
    // real pages the browser navigates to, not a modal. Payment itself is
    // simulated server-side, but still produces a signed transaction
    // record (see README "Payment: a signed and verified transaction
    // record"); the done page polls the order so the
    // asynchronous fiscalization status is visible updating live.
    // ---------------------------------------------------------------------
    async function renderPaymentCheckout(eventId, quantity) {
        const container = document.getElementById('paymentCheckout');
        const body = document.getElementById('paymentCheckoutBody');
        container.classList.remove('hidden');

        if (!eventId) {
            window.location.href = '/placanje/otkazano?reason=' + encodeURIComponent('Nema odabranog događaja.');
            return;
        }

        body.innerHTML = `<p class="muted">Učitavanje…</p>`;

        let event;
        try {
            event = (await api(`/events/${eventId}`)).data;
        } catch (err) {
            window.location.href = '/placanje/otkazano?reason=' + encodeURIComponent(err.message);
            return;
        }

        const total = event.price * quantity;
        const summaryHtml = `
            <p class="muted">Narudžba za:</p>
            <p><strong>${escapeHtml(event.name)}</strong> &times; ${quantity}</p>
            <div class="receipt-total">${formatMoney(total)}</div>
        `;

        if (state.token) {
            renderAuthenticatedPay(body, eventId, quantity, summaryHtml, total);
        } else {
            renderGuestOrAuthChoice(body, eventId, quantity, summaryHtml, total);
        }
    }

    function renderAuthenticatedPay(body, eventId, quantity, summaryHtml, total) {
        body.innerHTML = `
            ${summaryHtml}
            <form id="payForm">
                ${cardFieldsHtml()}
                <button type="submit" class="btn btn-primary btn-block">Plati ${formatMoney(total)}</button>
                <button type="button" class="btn btn-block" id="payCancelBtn" style="margin-top:8px">Odustani</button>
            </form>
        `;
        wireCardInputFormatting(document.getElementById('payForm'));

        document.getElementById('payCancelBtn').addEventListener('click', () => {
            // User-initiated cancel before paying - nothing was ever
            // charged, so there's no order to reference.
            window.location.href = '/placanje/otkazano?reason=' + encodeURIComponent('Kupac je odustao od plaćanja.');
        });

        document.getElementById('payForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const card = cardFieldsFromForm(e.target);

            const confirmed = await runThreeDSecureStep(body, total);
            if (!confirmed) {
                window.location.href = '/placanje/otkazano?reason=' + encodeURIComponent('Kupac je zatvorio prozor autorizacije.');
                return;
            }
            runProcessingStep(body);

            try {
                await sleep(900);
                const res = await api(`/events/${eventId}/purchase`, { method: 'POST', body: { quantity, ...card } });
                window.location.href = '/placanje/uspjeh?order=' + res.data.id;
            } catch (err) {
                // Sold out, declined/expired/cancelled card, payment
                // verification failure, session expired, etc. - all land
                // on the cancelled page with their own reason.
                window.location.href = '/placanje/otkazano?reason=' + encodeURIComponent(err.message);
            }
        });
    }

    // Not logged in: offer the three real-world checkout paths - log in
    // (returning customer), register (new account), or continue as a
    // guest with just enough details to deliver the e-ticket and issue a
    // valid receipt (see modules/Ticketing/Http/Requests/GuestPurchaseTicketsRequest.php).
    function renderGuestOrAuthChoice(body, eventId, quantity, summaryHtml, total) {
        body.innerHTML = `
            ${summaryHtml}
            <div class="choice-tabs">
                <button type="button" class="choice-tab active" data-choice="guest">Nastavi kao gost</button>
                <button type="button" class="choice-tab" data-choice="login">Prijava</button>
                <button type="button" class="choice-tab" data-choice="register">Registracija</button>
            </div>
            <div id="choicePane"></div>
        `;

        const pane = document.getElementById('choicePane');
        const showGuest = () => {
            pane.innerHTML = guestFormHtml(total);
            wireGuestForm(body, eventId, quantity, total);
        };
        const showLogin = () => {
            pane.innerHTML = `
                <form id="inlineLoginForm">
                    <label>Email<input type="email" name="email" required autocomplete="username"></label>
                    <label>Lozinka<input type="password" name="password" required autocomplete="current-password"></label>
                    <p class="error hidden" id="inlineAuthError"></p>
                    <button type="submit" class="btn btn-primary btn-block">Prijavi se i plati</button>
                </form>
                <p class="muted">Demo korisnik: <code>demo@example.com</code> / <code>password</code></p>
            `;
            document.getElementById('inlineLoginForm').addEventListener('submit', (e) => {
                e.preventDefault();
                const form = new FormData(e.target);
                submitInlineAuth('/login', {
                    email: form.get('email'),
                    password: form.get('password'),
                }, body, eventId, quantity, summaryHtml, total);
            });
        };
        const showRegister = () => {
            pane.innerHTML = `
                <form id="inlineRegisterForm">
                    <label>Ime i prezime<input type="text" name="name" required></label>
                    <label>Email<input type="email" name="email" required autocomplete="email"></label>
                    <label>Lozinka<input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
                    <p class="error hidden" id="inlineAuthError"></p>
                    <button type="submit" class="btn btn-primary btn-block">Registriraj se i plati</button>
                </form>
            `;
            document.getElementById('inlineRegisterForm').addEventListener('submit', (e) => {
                e.preventDefault();
                const form = new FormData(e.target);
                submitInlineAuth('/register', {
                    name: form.get('name'),
                    email: form.get('email'),
                    password: form.get('password'),
                }, body, eventId, quantity, summaryHtml, total);
            });
        };

        body.querySelectorAll('.choice-tab').forEach((btn) => {
            btn.addEventListener('click', () => {
                body.querySelectorAll('.choice-tab').forEach((b) => b.classList.remove('active'));
                btn.classList.add('active');
                ({ guest: showGuest, login: showLogin, register: showRegister })[btn.dataset.choice]();
            });
        });

        showGuest();
    }

    async function submitInlineAuth(path, payload, body, eventId, quantity, summaryHtml, total) {
        const errorEl = document.getElementById('inlineAuthError');
        errorEl.classList.add('hidden');

        try {
            const res = await api(path, { method: 'POST', body: payload });
            state.token = res.data.token;
            state.me = res.data.user;
            localStorage.setItem('token', state.token);
            updateAuthUI();
            toast(`Dobrodošli, ${state.me.name}.`, 'success');
            renderAuthenticatedPay(body, eventId, quantity, summaryHtml, total);
        } catch (err) {
            errorEl.textContent = err.message;
            errorEl.classList.remove('hidden');
        }
    }

    function guestFormHtml(total) {
        return `
            <form id="guestForm">
                <div class="buyer-type-toggle">
                    <label><input type="radio" name="buyer_type" value="individual" checked> Fizička osoba</label>
                    <label><input type="radio" name="buyer_type" value="business"> Poslovni subjekt</label>
                </div>
                <label>Ime<input name="first_name" required></label>
                <label>Prezime<input name="last_name" required></label>
                <label>Email<input type="email" name="email" required></label>
                <label>Broj mobitela<input name="phone" required placeholder="+385 91 234 5678"></label>
                <label>Adresa stanovanja<input name="address" required placeholder="Ulica i broj, grad"></label>
                <div id="businessFields" class="hidden">
                    <label>Naziv tvrtke<input name="company_name"></label>
                    <label>OIB tvrtke<input name="oib" maxlength="11" placeholder="11 znamenki"></label>
                </div>
                ${cardFieldsHtml()}
                <button type="submit" class="btn btn-primary btn-block">Plati ${formatMoney(total)}</button>
            </form>
        `;
    }

    function wireGuestForm(body, eventId, quantity, total) {
        const form = document.getElementById('guestForm');
        const businessFields = document.getElementById('businessFields');
        wireCardInputFormatting(form);

        form.querySelectorAll('input[name="buyer_type"]').forEach((radio) => {
            radio.addEventListener('change', () => {
                const isBusiness = form.buyer_type.value === 'business';
                businessFields.classList.toggle('hidden', !isBusiness);
                form.company_name.required = isBusiness;
                form.oib.required = isBusiness;
            });
        });

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const data = new FormData(form);
            const card = cardFieldsFromForm(form);

            const confirmed = await runThreeDSecureStep(body, total);
            if (!confirmed) {
                window.location.href = '/placanje/otkazano?reason=' + encodeURIComponent('Kupac je zatvorio prozor autorizacije.');
                return;
            }
            runProcessingStep(body);

            try {
                await sleep(900);
                const res = await api(`/events/${eventId}/purchase-guest`, {
                    method: 'POST',
                    body: {
                        quantity,
                        buyer_type: data.get('buyer_type'),
                        first_name: data.get('first_name'),
                        last_name: data.get('last_name'),
                        email: data.get('email'),
                        phone: data.get('phone'),
                        address: data.get('address'),
                        company_name: data.get('company_name') || undefined,
                        oib: data.get('oib') || undefined,
                        ...card,
                    },
                });
                const order = res.data;
                window.location.href = `/placanje/uspjeh?order=${order.id}`
                    + (order.guest_token ? `&guest_token=${encodeURIComponent(order.guest_token)}` : '');
            } catch (err) {
                window.location.href = '/placanje/otkazano?reason=' + encodeURIComponent(err.message);
            }
        });
    }

    // ---------------------------------------------------------------------
    // Card entry + simulated 3D Secure / processing steps, shared by the
    // authenticated and guest checkout forms. Test card numbers are shown
    // directly on the form - the same idea as Stripe's/WSPay's published
    // test cards - so every outcome is reliably reproducible instead of
    // random (see Modules\Ticketing\Services\Payment\SimulatedPaymentGateway).
    // ---------------------------------------------------------------------
    function cardFieldsHtml() {
        return `
            <label>Ime i prezime na kartici<input name="card_name" required autocomplete="cc-name"></label>
            <label>Broj kartice<input name="card_number" inputmode="numeric" maxlength="19" required autocomplete="cc-number" placeholder="4242 4242 4242 4242"></label>
            <div class="card-row">
                <label>Vrijedi do<input name="card_expiry" inputmode="numeric" maxlength="5" required autocomplete="cc-exp" placeholder="MM/GG"></label>
                <label>CVV/CVC<input name="card_cvv" inputmode="numeric" maxlength="4" required autocomplete="cc-csc" placeholder="123"></label>
            </div>
            <div class="test-cards-hint">
                <strong>Testne kartice</strong>
                <div>✅ 4242 4242 4242 4242 — uspješno plaćanje</div>
                <div>❌ 4000 0000 0000 0002 — odbijena kartica</div>
                <div>📅 4000 0000 0000 0069 — istekla kartica</div>
                <div>🚫 4000 0000 0000 9995 — kupac otkazuje autorizaciju</div>
            </div>
        `;
    }

    function wireCardInputFormatting(form) {
        form.card_number.addEventListener('input', (e) => {
            const digits = e.target.value.replace(/\D/g, '').slice(0, 19);
            e.target.value = digits.replace(/(\d{4})(?=\d)/g, '$1 ');
        });
        form.card_expiry.addEventListener('input', (e) => {
            const digits = e.target.value.replace(/\D/g, '').slice(0, 4);
            e.target.value = digits.length > 2 ? `${digits.slice(0, 2)}/${digits.slice(2)}` : digits;
        });
        form.card_cvv.addEventListener('input', (e) => {
            e.target.value = e.target.value.replace(/\D/g, '').slice(0, 4);
        });
    }

    function cardFieldsFromForm(form) {
        const data = new FormData(form);
        return {
            card_name: data.get('card_name'),
            card_number: data.get('card_number'),
            card_expiry: data.get('card_expiry'),
            card_cvv: data.get('card_cvv'),
        };
    }

    // Mimics step 3 of a redirect-based gateway (WSPay/CorvusPay/Stripe):
    // a bank-hosted confirmation prompt. Resolves true if the "customer"
    // confirms, false if they back out - either way, nothing is charged
    // until this resolves and the actual purchase API call is made.
    function runThreeDSecureStep(container, total) {
        return new Promise((resolve) => {
            container.innerHTML = `
                <div class="threeds-box">
                    <div class="threeds-bank">🏦 Banka — potvrda plaćanja</div>
                    <p class="muted">Potvrdite plaćanje u svojoj bankovnoj aplikaciji (mToken)</p>
                    <div class="threeds-amount">${formatMoney(total)}</div>
                    <button type="button" class="btn btn-primary btn-block" id="threeDsConfirm">POTVRDI</button>
                    <button type="button" class="btn btn-block" id="threeDsCancel" style="margin-top:8px">Odustani</button>
                </div>
            `;
            document.getElementById('threeDsConfirm').addEventListener('click', () => resolve(true));
            document.getElementById('threeDsCancel').addEventListener('click', () => resolve(false));
        });
    }

    function runProcessingStep(container) {
        container.innerHTML = `
            <div class="processing-box">
                <div class="spinner-lg"></div>
                <p>Autorizacija transakcije u tijeku…</p>
                <p class="muted">Ne zatvarajte ovaj prozor.</p>
            </div>
        `;
    }

    function sleep(ms) {
        return new Promise((resolve) => setTimeout(resolve, ms));
    }

    async function renderPaymentDone(orderId, guestToken) {
        const container = document.getElementById('paymentDone');
        const body = document.getElementById('paymentDoneBody');
        container.classList.remove('hidden');

        if (!orderId) {
            window.location.href = '/';
            return;
        }

        let order;
        try {
            order = (await api(orderPath(orderId, guestToken))).data;
        } catch (err) {
            body.innerHTML = `<p class="error">${escapeHtml(err.message)}</p>`;
            return;
        }

        const p = order.payment;
        const b = order.buyer;
        const buyerEmail = b ? b.email : (state.me ? state.me.email : null);

        // Deliberately minimal: a customer wants to see what they bought
        // and that it worked - not a crypto audit trail. The signature,
        // full buyer record etc. are still on GET /api/orders/{id} and in
        // the admin panel for anyone who actually needs them.
        body.innerHTML = `
            <p class="muted">Narudžba #${order.id}</p>
            <div class="receipt-total">${formatMoney(order.total_price)}</div>
            ${buyerEmail ? `
                <p class="email-notice">📧 Ulaznice smo poslali na <strong>${escapeHtml(buyerEmail)}</strong>
                   (s barkodom za svaku ulaznicu - pokažite ga na ulazu).</p>
            ` : ''}
            ${p ? `<p class="muted" style="font-size:0.82rem">Transakcija: ${escapeHtml(p.transaction_id)}</p>` : ''}
            <div class="tickets-list">
                ${order.tickets.map((t) => `
                    <div class="ticket-card">
                        <img src="/api/tickets/${encodeURIComponent(t.code)}/barcode" alt="Barkod ${escapeHtml(t.code)}">
                        <div class="ticket-code">${escapeHtml(t.code)}</div>
                    </div>
                `).join('')}
            </div>
            <div class="receipt-status">
                <span id="fiscStatus">${fiscalizationBadge(order.fiscalization.status)}</span>
                <span class="muted" id="fiscHint">Fiskalni račun se izdaje u pozadini…</span>
            </div>
            ${guestToken ? `<p class="muted" style="margin-top:14px">Sačuvajte ovu poveznicu - vraća vas na ovu potvrdu: <br><code>${escapeHtml(window.location.href)}</code></p>` : ''}
        `;
        pollFiscalization(order.id, guestToken);
    }

    function renderPaymentCancelled(reason) {
        document.getElementById('paymentCancelled').classList.remove('hidden');
        document.getElementById('paymentCancelledBody').innerHTML = `
            <p class="muted">${reason ? escapeHtml(reason) : 'Plaćanje nije dovršeno.'}</p>
            <p class="muted">Ništa nije naplaćeno - nijedna ulaznica nije rezervirana.</p>
        `;
    }

    // A guest has no session, so ownership of their own order is proven by
    // a secret token in the URL instead (see OrderController::show) -
    // appended as a query param on every fetch of that order.
    function orderPath(orderId, guestToken) {
        return guestToken ? `/orders/${orderId}?guest_token=${encodeURIComponent(guestToken)}` : `/orders/${orderId}`;
    }

    async function pollFiscalization(orderId, guestToken, attempt = 0) {
        // Budget comfortably covers the worst case from config/ticketing.php:
        // backoff_seconds sums to 110s across 5 attempts, plus up to
        // request_timeout_seconds (8s) per attempt - ~70 * 3s gives headroom
        // above that before the UI gives up polling (the order itself is
        // unaffected either way; this only stops the live status update).
        if (attempt > 70) return;
        let order;
        try {
            const res = await api(orderPath(orderId, guestToken));
            order = res.data;
        } catch (e) {
            return;
        }

        const statusEl = document.getElementById('fiscStatus');
        if (!statusEl) return; // navigated away

        statusEl.innerHTML = fiscalizationBadge(order.fiscalization.status);

        if (order.fiscalization.status === 'success') {
            document.getElementById('fiscHint').textContent =
                `Potvrđeno — broj potvrde ${order.fiscalization.confirmation_number}.`;
        } else if (order.fiscalization.status === 'failed') {
            document.getElementById('fiscHint').textContent =
                'Fiskalizacija nije uspjela nakon više pokušaja.';
        } else {
            setTimeout(() => pollFiscalization(orderId, guestToken, attempt + 1), 3000);
        }
    }

    function fiscalizationBadge(status) {
        const labels = { pending: 'na čekanju', in_progress: 'u tijeku', success: 'uspješno', failed: 'neuspjelo' };
        return `<span class="badge badge-${status}">${labels[status] || status}</span>`;
    }

    // ---------------------------------------------------------------------
    // Profile - requires login
    // ---------------------------------------------------------------------
    document.getElementById('refreshProfileBtn').addEventListener('click', loadProfile);

    async function loadProfile() {
        if (!state.me) return;
        const card = document.getElementById('profileCard');
        card.innerHTML = `<p class="muted">Učitavanje…</p>`;
        try {
            const res = await api(`/users/${state.me.id}`);
            renderProfile(res.data);
        } catch (e) {
            card.innerHTML = `<p class="error">${escapeHtml(e.message)}</p>`;
        }
    }

    function renderProfile(profile) {
        document.getElementById('profileCard').innerHTML = `
            <p><strong>${escapeHtml(profile.name)}</strong></p>
            <p class="muted">${escapeHtml(profile.email)}</p>
            <p class="muted">Korisnik od ${formatDate(profile.created_at)}</p>
        `;

        const ordersSection = document.getElementById('ordersSection');
        const ticketing = profile.modules && profile.modules.ticketing;

        if (!ticketing) {
            ordersSection.classList.add('hidden');
            return;
        }
        ordersSection.classList.remove('hidden');

        const list = document.getElementById('ordersList');
        if (!ticketing.orders.length) {
            list.innerHTML = `<p class="muted">Još nema narudžbi.</p>`;
            return;
        }
        list.innerHTML = ticketing.orders.map((o) => `
            <div class="order-row">
                <strong>${escapeHtml(o.event)}</strong>
                <span class="muted">x${o.quantity}</span>
                <span>${formatMoney(o.total_price)}</span>
                ${fiscalizationBadge(o.fiscalization_status)}
                ${o.fiscalization_confirmation_number ? `<span class="muted">#${escapeHtml(o.fiscalization_confirmation_number)}</span>` : ''}
                ${o.payment ? `<span class="muted">${o.payment.method.toUpperCase()} •••• ${escapeHtml(o.payment.card_last4)} ${o.payment.verified ? '✓' : '✗'}</span>` : ''}
            </div>
        `).join('') + (ticketing.tickets.length ? `
            <div class="order-row">
                <span class="grow"><strong>Sve ulaznice:</strong></span>
                <div class="ticket-codes">${ticketing.tickets.map((t) => `${escapeHtml(t.event)} — ${t.code}`).join('<br>')}</div>
            </div>
        ` : '');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------
    function escapeHtml(str) {
        return String(str).replace(/[&<>"']/g, (c) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        }[c]));
    }
    function formatDate(iso) {
        if (!iso) return '-';
        return new Date(iso).toLocaleString('hr-HR', { dateStyle: 'medium', timeStyle: 'short' });
    }
    function formatMoney(n) {
        return new Intl.NumberFormat('hr-HR', { style: 'currency', currency: 'EUR' }).format(n);
    }

    boot();
})();
