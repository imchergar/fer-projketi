(() => {
    'use strict';

    const state = {
        token: localStorage.getItem('token') || null,
        me: null,
        usersPage: 1,
        usersSearch: '',
        ticketingAvailable: true,
    };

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
        if (!payload) return 'Nešto je pošlo po zlu.';
        if (payload.errors) {
            return Object.values(payload.errors).flat().join(' ');
        }
        return payload.message || 'Nešto je pošlo po zlu.';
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
    }

    async function boot() {
        updateAuthUI();
        await detectTicketingModule();
        loadEvents();

        if (!state.token) return;

        try {
            state.me = (await api('/me')).data;
            updateAuthUI();
            loadUsers();
            loadProfile();
        } catch (e) {
            // api() already logged us out on a 401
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
                loadUsers();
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

        if (!state.token) {
            openLoginModal();
            toast('Prijavite se da biste kupili ulaznice.');
            return;
        }

        const qty = parseInt(document.getElementById(`qty-${eventId}`).value, 10) || 1;
        openCheckout(eventId, qty);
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

    // "Payment" UI: a checkout modal that calls the purchase endpoint
    // (payment itself is simulated server-side, but produces a signed
    // transaction record - see showReceipt) and then polls the order so
    // the asynchronous fiscalization status is visible updating live,
    // right in front of the person testing it.
    function openCheckout(eventId, quantity) {
        openModal(`
            <h2>Kupnja ulaznica</h2>
            <p>Količina: <strong>${quantity}</strong></p>
            <div id="checkoutBody">
                <button type="button" class="btn btn-primary btn-block" id="payBtn">Plati (simulirano)</button>
                <p class="error hidden" id="checkoutError"></p>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn" id="checkoutClose">Zatvori</button>
            </div>
        `);
        document.getElementById('checkoutClose').addEventListener('click', closeModal);
        document.getElementById('payBtn').addEventListener('click', async (e) => {
            e.target.disabled = true;
            e.target.textContent = 'Obrada…';
            try {
                const res = await api(`/events/${eventId}/purchase`, { method: 'POST', body: { quantity } });
                showReceipt(res.data);
                loadEvents();
                loadProfile();
            } catch (err) {
                const el = document.getElementById('checkoutError');
                el.textContent = err.message;
                el.classList.remove('hidden');
                e.target.disabled = false;
                e.target.textContent = 'Plati (simulirano)';
            }
        });
    }

    function showReceipt(order) {
        const p = order.payment;
        document.getElementById('checkoutBody').innerHTML = `
            <p class="muted">Narudžba #${order.id} — plaćanje uspješno (simulirano).</p>
            <div class="receipt-total">${formatMoney(order.total_price)}</div>
            ${p ? `
                <div class="payment-box">
                    <div>${p.method.toUpperCase()} •••• ${escapeHtml(p.card_last4)}</div>
                    <div class="muted">Transakcija: ${escapeHtml(p.transaction_id)}</div>
                    <div class="${p.verified ? 'verified-ok' : 'verified-fail'}">
                        ${p.verified ? '✓ Potpis transakcije verificiran (HMAC-SHA256)' : '✗ Potpis NIJE valjan'}
                    </div>
                </div>
            ` : ''}
            <div class="ticket-codes">${order.tickets.map((t) => t.code).join(', ')}</div>
            <div class="receipt-status">
                <span id="fiscStatus">${fiscalizationBadge(order.fiscalization.status)}</span>
                <span class="muted" id="fiscHint">Prijava vanjskom fiskalnom servisu je u tijeku u pozadini…</span>
            </div>
        `;
        pollFiscalization(order.id);
    }

    async function pollFiscalization(orderId, attempt = 0) {
        // Budget comfortably covers the worst case from config/ticketing.php:
        // backoff_seconds sums to 110s across 5 attempts, plus up to
        // request_timeout_seconds (8s) per attempt - ~70 * 3s gives headroom
        // above that before the UI gives up polling (the order itself is
        // unaffected either way; this only stops the live status update).
        if (attempt > 70) return;
        let order;
        try {
            const res = await api(`/orders/${orderId}`);
            order = res.data;
        } catch (e) {
            return;
        }

        const statusEl = document.getElementById('fiscStatus');
        if (!statusEl) return; // modal was closed

        statusEl.innerHTML = fiscalizationBadge(order.fiscalization.status);

        if (order.fiscalization.status === 'success') {
            document.getElementById('fiscHint').textContent =
                `Potvrđeno — broj potvrde ${order.fiscalization.confirmation_number}.`;
        } else if (order.fiscalization.status === 'failed') {
            document.getElementById('fiscHint').textContent =
                'Fiskalizacija nije uspjela nakon više pokušaja.';
        } else {
            setTimeout(() => pollFiscalization(orderId, attempt + 1), 3000);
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
