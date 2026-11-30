"use strict";

const meeting = document.querySelector("[data-meeting-form]");

if (meeting) {
    const start = meeting.elements.start;
    const end = meeting.elements.end;
    const options = meeting.querySelector("[data-duration-options]");
    const buttons = Array.from(options.querySelectorAll("button"));
    const durationText = meeting.querySelector("[data-duration-text]");
    const endError = meeting.querySelector("#meeting-end-error");
    let duration = 60;
    if (typeof window.flatpickr === "function") {
        for (const [field, label] of [[start, "Inicio"], [end, "Fin"]]) {
            const picker = window.flatpickr(field, {
                locale: "es",
                enableTime: true,
                time_24hr: true,
                altInput: true,
                altFormat: "d/m/Y · H:i",
                dateFormat: "Y-m-d\\TH:i",
                ariaDateFormat: "j F Y",
                minuteIncrement: 5,
                disableMobile: true,
                allowInput: false,
                monthSelectorType: "static",
                prevArrow: "‹",
                nextArrow: "›",
            });
            picker.altInput.setAttribute("aria-label", label);
            if (field === end) picker.altInput.setAttribute("aria-describedby", "meeting-end-error");
        }
    }
    const visibleEnd = end._flatpickr?.altInput || end;

    function validateEnd() {
        const invalid = Boolean(start.value && end.value && minutes(end.value) <= minutes(start.value));
        visibleEnd.setCustomValidity(invalid ? endError.textContent.trim() : "");
        endError.hidden = !invalid;
        if (invalid) {
            visibleEnd.setAttribute("aria-invalid", "true");
        } else {
            visibleEnd.removeAttribute("aria-invalid");
        }
    }

    function showDuration() {
        validateEnd();
        const actual = minutes(end.value) - minutes(start.value);
        const hours = Math.floor(actual / 60);
        const remainder = actual % 60;
        durationText.textContent = actual > 0
            ? [hours ? hours + " h" : "", remainder ? remainder + " min" : ""].filter(Boolean).join(" ")
            : "";
        for (const button of buttons) {
            button.setAttribute("aria-pressed", String(Number(button.dataset.minutes) === actual));
        }
    }

    // UTC arithmetic preserves the entered Lima wall time regardless of browser timezone.
    const minutes = (value) => Date.parse(value + "Z") / 60000;
    const currentDuration = minutes(end.value) - minutes(start.value);
    if (currentDuration > 0) duration = currentDuration;

    function updateEnd() {
        if (!start.value) return;
        const value = new Date((minutes(start.value) + duration) * 60000).toISOString().slice(0, 16);
        if (end._flatpickr) {
            end._flatpickr.setDate(value, false, "Y-m-d\\TH:i");
        } else {
            end.value = value;
        }
    }

    start.addEventListener("input", validateEnd);
    end.addEventListener("input", validateEnd);
    visibleEnd.addEventListener("invalid", (event) => {
        if (visibleEnd.validity.customError) {
            event.preventDefault();
            visibleEnd.focus();
        }
    });
    start.addEventListener("change", () => {
        updateEnd();
        showDuration();
    });
    end.addEventListener("change", () => {
        const difference = minutes(end.value) - minutes(start.value);
        if (difference > 0) duration = difference;
        showDuration();
    });
    meeting.addEventListener("invalid", (event) => {
        const group = event.target.closest("details");
        if (group) group.open = true;
    }, true);
    options.hidden = false;
    showDuration();
    for (const button of buttons) {
        button.addEventListener("click", () => {
            duration = Number(button.dataset.minutes);
            updateEnd();
            showDuration();
        });
    }
}

const copyMeet = document.querySelector("[data-copy-meet]");
if (copyMeet) {
    const field = document.querySelector("[data-meet-url]");
    const status = document.querySelector("[data-copy-status]");
    const label = copyMeet.querySelector("span");
    copyMeet.hidden = false;
    copyMeet.addEventListener("click", async () => {
        try {
            await navigator.clipboard.writeText(field.value);
            if (label) {
                label.textContent = "Copiado";
                window.setTimeout(() => { label.textContent = "Copiar"; }, 1800);
            }
            showToast("Enlace copiado.");
                status.textContent = "";
        } catch {
            field.focus();
            field.select();
            showToast("Enlace seleccionado. Cópialo desde el campo.", "warning");
                status.textContent = "";
        }
    });
}

if (meeting) {
    const source = meeting.elements.attendees;
    const entry = meeting.querySelector("#guest-email");
    const list = meeting.querySelector("[data-guest-list]");
    const status = meeting.querySelector("[data-guest-status]");
    const empty = meeting.querySelector("[data-guest-empty]");
    const guests = new Set(source.value.split(/[,;\r\n]+/).map((email) => email.trim().toLowerCase()).filter(Boolean));

    function renderGuests() {
        source.value = Array.from(guests).join(", ");
        empty.hidden = guests.size > 0;
        list.replaceChildren();
        for (const email of guests) {
            const row = document.createElement("li");
            const name = document.createElement("span");
            name.textContent = email;
            const remove = document.createElement("button");
            remove.type = "button";
            remove.className = "button button-outline";
            remove.textContent = "Quitar";
            remove.setAttribute("aria-label", "Quitar a " + email);
            remove.addEventListener("click", () => {
                guests.delete(email);
                renderGuests();
                entry.focus();
                showToast("Invitado eliminado.");
                status.textContent = "";
            });
            row.append(name, remove);
            list.append(row);
        }
    }

    function addGuest() {
        const email = entry.value.trim().toLowerCase();
        if (!email) return true;
        if (!entry.reportValidity()) return false;
        if (guests.has(email)) {
            entry.value = "";
            status.textContent = "Este invitado ya está en la lista";
            return true;
        }
        if (guests.size >= 50) {
            status.textContent = "Puedes agregar hasta 50 invitados.";
            return false;
        }
        guests.add(email);
        entry.value = "";
        showToast("Invitado añadido.");
                status.textContent = "";
        renderGuests();
        return true;
    }

    meeting.querySelector("[data-guest-fallback]").hidden = true;
    meeting.querySelector("[data-guest-controls]").hidden = false;
    meeting.querySelector("[data-add-guest]").addEventListener("click", () => {
        addGuest();
        entry.focus();
    });
    entry.addEventListener("keydown", (event) => {
        if (event.key === "Enter") {
            event.preventDefault();
            addGuest();
        }
    });
    meeting.addEventListener("submit", (event) => {
        if (!addGuest()) event.preventDefault();
    });
    renderGuests();
}

const agenda = document.querySelector("[data-agenda]");
if (agenda) {
    const status = agenda.querySelector("[data-agenda-status]");
    const form = agenda.querySelector("[data-agenda-server-search]");
    const search = form?.elements.agenda_q;
    const results = agenda.querySelector("[data-agenda-results]");
    let timer;
    let pending;

    async function refreshAgenda() {
        const request = new AbortController();
        pending = request;
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form)).toString();
        const fetchUrl = new URL(url);
        fetchUrl.searchParams.set("agenda_live", "1");
        results.setAttribute("aria-busy", "true");
        status.textContent = "Buscando reuniones…";
        try {
            const response = await fetch(fetchUrl, { signal: request.signal, cache: "no-store" });
            if (!response.ok) throw new Error("Agenda no disponible");
            const page = new DOMParser().parseFromString(await response.text(), "text/html");
            const fresh = page.querySelector("[data-agenda-results]");
            if (request.signal.aborted) return;
            if (!fresh) throw new Error("Agenda no disponible");

            results.replaceChildren(...fresh.childNodes);
            for (const selector of [".meetings-count", ".next-meeting-pill"]) {
                const current = agenda.querySelector(selector);
                const replacement = page.querySelector(selector);
                if (current && replacement) current.replaceWith(replacement);
                else if (current) current.remove();
                else if (replacement) agenda.querySelector(".meetings-card-top").append(replacement);
            }
            attachConfirmControls(results);
            for (const filter of form.querySelectorAll("[data-filter]")) {
                const destination = new URL(filter.href);
                destination.searchParams.set("agenda_q", search.value);
                filter.href = destination.href;
            }
            url.hash = window.location.hash;
            history.replaceState(null, "", url);
            status.textContent = results.querySelector("[data-agenda-showing]")?.textContent.trim()
                || results.querySelector("[data-agenda-empty] p")?.textContent.trim() || "";
        } catch {
            if (!request.signal.aborted) showToast("No pudimos actualizar la búsqueda. Presiona Enter para reintentar.", "warning");
        } finally {
            if (pending === request) results.removeAttribute("aria-busy");
        }
    }

    search?.addEventListener("input", () => {
        clearTimeout(timer);
        pending?.abort();
        timer = setTimeout(refreshAgenda, 300);
    });

    agenda.addEventListener("click", async (event) => {
        const button = event.target.closest("[data-copy-url]");
        if (!button) return;
        try {
            await navigator.clipboard.writeText(button.dataset.copyUrl);
            button.classList.add("is-copied");
            window.setTimeout(() => button.classList.remove("is-copied"), 1500);
            showToast("Enlace copiado.");
        } catch {
            button.closest("[data-agenda-row]").querySelector("[data-meet-link]")?.focus();
            showToast("Copia el enlace desde la reunión.", "warning");
        }
    });
}

const instantForm = document.querySelector("[data-instant-form]");
if (instantForm) {
    const button = instantForm.querySelector('button[value="create_link"]');
    const status = instantForm.querySelector("[data-instant-status]");
    const initialLabel = button.textContent;
    const initialStatus = status.textContent;
    let submitting = false;

    instantForm.addEventListener("submit", (event) => {
        if (submitting) {
            event.preventDefault();
            return;
        }
        submitting = true;
        // Keep the submitter enabled so its action is included in the POST.
        button.setAttribute("aria-disabled", "true");
        button.textContent = "Creando enlace…";
        status.hidden = false;
        status.textContent = "Creando enlace…";
    });
    window.addEventListener("pageshow", () => {
        submitting = false;
        button.removeAttribute("aria-disabled");
        button.textContent = initialLabel;
        status.textContent = initialStatus;
        status.hidden = true;
    });
}

const editorAgenda = document.querySelector("[data-editor-agenda]");
if (editorAgenda && typeof editorAgenda.showModal === "function") {
    const trigger = document.querySelector("[data-open-editor-agenda]");
    const search = editorAgenda.querySelector("[data-drawer-search]");
    const list = editorAgenda.querySelector("[data-drawer-events]");
    const status = editorAgenda.querySelector("[data-drawer-status]");
    const count = trigger.querySelector("[data-drawer-count]");
    const retry = editorAgenda.querySelector("[data-drawer-retry]");
    let meetings = null;
    let loading = false;

    function renderAgenda() {
        if (!meetings) return;
        const term = search.value.trim().toLowerCase();
        const matches = meetings.filter(({ title }) => title.toLowerCase().includes(term));
        list.replaceChildren();
        for (const item of matches) {
            const row = document.createElement("li");
            const title = document.createElement("strong");
            const time = document.createElement("p");
            title.textContent = item.title;
            time.textContent = item.time_range + " · " + item.state;
            row.append(title, time);
            const actions = document.createElement("div");
            actions.className = "actions";
            for (const [url, label] of [[item.meet, "Abrir en Meet"], [item.edit, "Editar"], [item.edit ? item.calendar : null, "Ver en Calendar"]]) {
                if (!url) continue;
                const link = document.createElement("a");
                link.href = url;
                link.textContent = label;
                actions.append(link);
            }
            if (actions.childElementCount) row.append(actions);
            list.append(row);
        }
        status.textContent = matches.length ? "" : "No hay reuniones para mostrar.";
    }

    async function loadAgenda() {
        if (meetings !== null || loading) return;
        loading = true;
        retry.disabled = true;
        status.textContent = "Cargando reuniones…";
        try {
            const response = await fetch(editorAgenda.dataset.agendaUrl, { headers: { Accept: "application/json" } });
            if (!response.ok) throw new Error("Agenda no disponible");
            meetings = await response.json();
            count.textContent = meetings.length;
            count.hidden = false;
            if (document.activeElement === retry) search.focus();
            retry.hidden = true;
            renderAgenda();
        } catch {
            meetings = null;
            status.textContent = "No se pudo cargar la agenda.";
            retry.hidden = false;
        } finally {
            loading = false;
            retry.disabled = false;
        }
    }

    trigger.firstChild.textContent = "Ver reuniones de la semana ";
    trigger.addEventListener("click", (event) => {
        event.preventDefault();
        editorAgenda.showModal();
        loadAgenda();
    });
    retry.addEventListener("click", loadAgenda);
    search.addEventListener("input", renderAgenda);
}


if (meeting) {
    const description = meeting.elements.description;
    const count = meeting.querySelector("[data-description-count]");
    function updateCount() {
        count.textContent = description.value.length + " / " + description.maxLength;
    }
    description.addEventListener("input", updateCount);
    updateCount();

    const meetToggle = meeting.elements.with_meet;
    if (meetToggle) {
        const hint = meeting.querySelector("[data-meet-hint]");
        const tag = meeting.querySelector("[data-meet-tag]");
        function showMeetOption() {
            hint.textContent = meetToggle.checked
                ? "Enlace automático al guardar."
                : "Se guardará el evento sin videoconferencia.";
            tag.hidden = !meetToggle.checked;
        }
        meetToggle.addEventListener("change", showMeetOption);
        showMeetOption();
    }
}

/** Five-row client pagination for the existing server-rendered administrative lists. */
function renderAdminPager(container, page, totalPages, changePage) {
    if (!container) return;
    container.replaceChildren();
    container.hidden = totalPages <= 1;
    if (totalPages <= 1) return;
    const add = (label, target, ariaLabel, disabled = false) => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "pager-btn";
        button.textContent = label;
        button.dataset.page = String(target);
        button.disabled = disabled;
        button.setAttribute("aria-label", ariaLabel);
        if (target === page && /^\d+$/.test(label)) button.setAttribute("aria-current", "page");
        button.addEventListener("click", () => {
            changePage(target);
            container.querySelector(`[data-page="${target}"][aria-current="page"]`)?.focus();
        });
        container.append(button);
    };
    add("‹", page - 1, "Página anterior", page === 1);
    for (let n = 1; n <= totalPages; n++) {
        if (n === 1 || n === totalPages || Math.abs(n - page) <= 1 || totalPages <= 7) {
            add(String(n), n, `Página ${n}`);
        } else if (n === page - 2 || n === page + 2) {
            const dots = document.createElement("span");
            dots.textContent = "…";
            container.append(dots);
        }
    }
    add("›", page + 1, "Página siguiente", page === totalPages);
}

const adminWorkspace = document.querySelector("[data-admin-workspace]");
if (adminWorkspace) {
    const nav = adminWorkspace.querySelector("[data-admin-tabs]");
    const tabs = Array.from(nav.querySelectorAll("[data-admin-tab]"));
    nav.setAttribute("role", "tablist");
    const activate = (selected, focus = false) => {
        for (const tab of tabs) {
            const active = tab === selected;
            tab.setAttribute("role", "tab");
            tab.setAttribute("aria-selected", String(active));
            tab.setAttribute("aria-controls", tab.dataset.adminTab);
            tab.tabIndex = active ? 0 : -1;
            const panel = document.getElementById(tab.dataset.adminTab);
            panel.hidden = !active;
            panel.setAttribute("role", "tabpanel");
            panel.setAttribute("aria-labelledby", tab.id);
        }
        if (focus) selected.focus();
    };
    const fromHash = () => activate(tabs.find((tab) => `#${tab.dataset.adminTab}` === location.hash) || tabs[0]);
    for (const [index, tab] of tabs.entries()) {
        tab.addEventListener("click", (event) => {
            event.preventDefault();
            history.replaceState(null, "", tab.getAttribute("href"));
            activate(tab);
        });
        tab.addEventListener("keydown", (event) => {
            let target;
            if (event.key === "ArrowRight") target = tabs[(index + 1) % tabs.length];
            if (event.key === "ArrowLeft") target = tabs[(index + tabs.length - 1) % tabs.length];
            if (event.key === "Home") target = tabs[0];
            if (event.key === "End") target = tabs[tabs.length - 1];
            if (target) {
                event.preventDefault();
                history.replaceState(null, "", target.getAttribute("href"));
                activate(target, true);
            }
        });
    }
    window.addEventListener("hashchange", fromHash);
    fromHash();
}

const adminSessions = document.querySelector("[data-admin-sessions]");
if (adminSessions?.querySelector("[data-admin-search]")) {
    const filters = adminSessions.querySelector("[data-admin-filters]");
    const search = adminSessions.querySelector("[data-admin-search]");
    const state = adminSessions.querySelector("[data-admin-state]");
    const owner = adminSessions.querySelector("[data-admin-owner]");
    const status = adminSessions.querySelector("[data-admin-status]");
    const rows = Array.from(adminSessions.querySelectorAll("[data-admin-row]"));
    const empty = adminSessions.querySelector("[data-admin-empty]");
    const pager = adminSessions.querySelector("[data-admin-pager]");
    const stateTabs = adminSessions.querySelector("[data-admin-state-tabs]");
    const normalize = (text) => text.toLowerCase().normalize("NFD").replace(/\p{Diacritic}/gu, "");
    let page = 1;
    function filterSessions() {
        const term = normalize(search.value.trim());
        const matched = rows.filter((row) => normalize(row.dataset.search).includes(term)
            && (!state.value || row.dataset.state === state.value || (state.value === "Programada" && row.dataset.state === "En horario")) && (!owner.value || row.dataset.owner === owner.value));
        const totalPages = Math.max(1, Math.ceil(matched.length / 5));
        page = Math.min(page, totalPages);
        rows.forEach((row) => { row.hidden = true; });
        const offset = (page - 1) * 5;
        matched.slice(offset, offset + 5).forEach((row) => { row.hidden = false; });
        for (const group of adminSessions.querySelectorAll("[data-admin-group]")) {
            group.hidden = !group.querySelector("[data-admin-row]:not([hidden])");
        }
        empty.hidden = matched.length > 0;
        status.textContent = matched.length ? `Mostrando ${offset + 1}–${Math.min(offset + 5, matched.length)} de ${matched.length} sesiones.` : "0 sesiones para estos filtros.";
        for (const button of stateTabs.querySelectorAll("button")) button.setAttribute("aria-pressed", String(button.dataset.adminStateFilter === state.value));
        renderAdminPager(pager, page, totalPages, (next) => { page = next; filterSessions(); });
    }
    filters.hidden = false;
    stateTabs.hidden = false;
    state.closest("label").hidden = true;
    for (const control of [search, state, owner]) control.addEventListener(control === search ? "input" : "change", () => { page = 1; filterSessions(); });
    for (const button of stateTabs.querySelectorAll("button")) button.addEventListener("click", () => { state.value = button.dataset.adminStateFilter; page = 1; filterSessions(); });
    adminSessions.querySelector("[data-admin-clear]").addEventListener("click", () => {
        search.value = ""; state.value = ""; owner.value = ""; page = 1; filterSessions(); search.focus();
    });
    for (const button of adminSessions.querySelectorAll("[data-admin-copy]")) {
        button.hidden = false;
        button.addEventListener("click", async () => {
            try { await navigator.clipboard.writeText(button.dataset.adminCopy); showToast("Enlace copiado.");
                status.textContent = ""; }
            catch { button.closest("[data-admin-row]").querySelector(".session-link")?.focus(); showToast("Copia el enlace desde Abrir en Meet.", "warning");
                status.textContent = ""; }
        });
    }
    filterSessions();
}

for (const list of document.querySelectorAll("[data-editorial-list]")) {
    const rows = Array.from(list.querySelectorAll("[data-editorial-row]"));
    const groups = Array.from(list.querySelectorAll("[data-editorial-group]"));
    const search = list.querySelector("[data-editorial-search]");
    const category = list.querySelector("[data-editorial-category]");
    const catButtons = Array.from(list.querySelectorAll("[data-editorial-cat-btn]"));
    const status = list.querySelector("[data-editorial-status]");
    const empty = list.querySelector("[data-editorial-empty]");
    const pager = list.querySelector("[data-editorial-pager]");
    let selectedCat = "";
    let page = 1;
    function renderList() {
        const term = (search?.value || "").trim().toLowerCase();
        const activeCat = category ? category.value : selectedCat;
        const matched = rows.filter((row) => row.dataset.search.toLowerCase().includes(term) && (!activeCat || row.dataset.category === activeCat));
        const totalPages = Math.max(1, Math.ceil(matched.length / 5));
        page = Math.min(page, totalPages);
        rows.forEach((row) => { row.hidden = true; });
        const offset = (page - 1) * 5;
        matched.slice(offset, offset + 5).forEach((row) => { row.hidden = false; });
        for (const group of groups) {
            group.hidden = !group.querySelector("[data-editorial-row]:not([hidden])");
        }
        empty.hidden = matched.length > 0;
        const end = Math.min(offset + 5, matched.length);
        status.textContent = matched.length ? `${offset + 1}–${end} de ${matched.length}` : "0 resultados";
        for (const btn of catButtons) {
            btn.setAttribute("aria-pressed", String(btn.dataset.editorialCatBtn === selectedCat));
        }
        renderAdminPager(pager, page, totalPages, (next) => { page = next; renderList(); });
    }
    const controls = list.querySelector("[data-editorial-controls]");
    if (controls) controls.hidden = false;
    search?.addEventListener("input", () => { page = 1; renderList(); });
    category?.addEventListener("change", () => { page = 1; renderList(); });
    for (const btn of catButtons) {
        btn.addEventListener("click", () => {
            selectedCat = btn.dataset.editorialCatBtn;
            page = 1;
            renderList();
        });
    }
    for (const toggle of list.querySelectorAll("[data-audit-toggle]")) {
        toggle.addEventListener("click", () => {
            const panel = toggle.closest("[data-editorial-row]")?.querySelector("[data-audit-detail]");
            if (!panel) return;
            const open = panel.hidden;
            panel.hidden = !open;
            toggle.setAttribute("aria-expanded", String(open));
        });
    }
    for (const copyBtn of list.querySelectorAll("[data-audit-copy]")) {
        copyBtn.addEventListener("click", async () => {
            try {
                await navigator.clipboard.writeText(copyBtn.dataset.auditCopy);
                showToast("Solicitud copiada.");
            } catch {
                showToast("No se pudo copiar la solicitud.", "warning");
            }
        });
    }
    renderList();
}

if (meeting) {
    const save = meeting.querySelector(".editor-save[name=action]");
    const saveLabel = save?.textContent;
    let submitting = false;
    meeting.addEventListener("submit", (event) => {
        if (submitting) {
            event.preventDefault();
            return;
        }
        if (!event.defaultPrevented && event.submitter) {
            submitting = true;
            event.submitter.textContent = "Guardando…";
            event.submitter.setAttribute("aria-disabled", "true");
        }
    });
    window.addEventListener("pageshow", () => {
        submitting = false;
        if (save) {
            save.textContent = saveLabel;
            save.removeAttribute("aria-disabled");
        }
    });
}

const confirmation = document.querySelector("[data-confirmation]");
if (confirmation?.dataset.confirmation === "pending") {
    const message = confirmation.querySelector("[data-confirmation-message]");
    const refresh = confirmation.querySelector("[data-confirmation-refresh]");
    let attempts = 0;
    async function pollMeet() {
        attempts += 1;
        try {
            const response = await fetch(confirmation.dataset.confirmationUrl, {
                headers: {Accept: "application/json"},
                signal: AbortSignal.timeout(6000),
            });
            if (!response.ok) throw new Error("Meet no disponible");
            const {state, url} = await response.json();
            if (state === "ready" && /^https:\/\/meet\.google\.com\/[a-z0-9-]+$/i.test(url)) {
                confirmation.querySelector("[data-meet-url]").value = url;
                confirmation.querySelector("[data-confirmation-open]").href = url;
                confirmation.querySelector("[data-confirmation-actions]").hidden = false;
                if (refresh) refresh.hidden = true;
                message.textContent = "Guardada en tu agenda con enlace de Meet";
                return;
            }
            if (state === "failed" || state === "off") {
                if (refresh) refresh.hidden = true;
                message.textContent = state === "failed"
                    ? "Guardada en tu agenda. Google no pudo generar el enlace."
                    : "Guardada en tu agenda sin videoconferencia";
                return;
            }
        } catch {
            // The event is saved. The manual refresh remains available.
        }
        if (attempts < 5) window.setTimeout(pollMeet, 3000);
    }
    window.setTimeout(pollMeet, 3000);
}

for (const form of document.querySelectorAll("[data-access-form]")) {
    let sending = false;
    let activeButton = null;
    let initialLabel = "";
    form.addEventListener("submit", (event) => {
        if (sending) {
            event.preventDefault();
            return;
        }
        if (event.defaultPrevented || !event.submitter) return;
        sending = true;
        activeButton = event.submitter;
        initialLabel = activeButton.textContent;
        // The enabled submitter keeps action=add_user/revoke_user in the request.
        activeButton.setAttribute("aria-disabled", "true");
        activeButton.textContent = activeButton.value === "add_user" ? "Autorizando…" : "Revocando…";
        form.setAttribute("aria-busy", "true");
    });
    window.addEventListener("pageshow", () => {
        sending = false;
        form.removeAttribute("aria-busy");
        if (activeButton) {
            activeButton.textContent = initialLabel;
            activeButton.removeAttribute("aria-disabled");
        }
    });
}



const savedLinksPanel = document.querySelector("[data-saved-links]");
if (savedLinksPanel) {
    const feedback = savedLinksPanel.querySelector("[data-saved-copy-status]");
    const rows = Array.from(savedLinksPanel.querySelectorAll("[data-saved-row]"));
    const searchForm = savedLinksPanel.querySelector("[data-saved-search-form]");
    const searchInput = savedLinksPanel.querySelector("[data-saved-search]");
    const filterEmpty = savedLinksPanel.querySelector("[data-saved-filter-empty]");
    const showing = savedLinksPanel.querySelector("[data-saved-showing]");
    const clearMenu = savedLinksPanel.querySelector("[data-saved-clear]");
    const totalCount = Number(savedLinksPanel.dataset.savedTotal || rows.length);
    const serverQuery = (savedLinksPanel.dataset.savedQuery || "").trim();
    const initialShowing = showing?.textContent || "";

    if (searchInput && searchForm) {
        let debounceTimer = null;
        searchInput.addEventListener("input", () => {
            const term = searchInput.value.trim().toLowerCase();
            if (serverQuery === "" && totalCount <= 5) {
                let visible = 0;
                for (const row of rows) {
                    const matches = term === "" || (row.dataset.savedCode || "").includes(term);
                    row.hidden = !matches;
                    if (matches) visible += 1;
                }
                if (filterEmpty) filterEmpty.hidden = rows.length === 0 || visible > 0;
                if (showing) {
                    showing.textContent = term === ""
                        ? initialShowing
                        : `Mostrando ${visible} de ${totalCount}`;
                }
                return;
            }
            window.clearTimeout(debounceTimer);
            debounceTimer = window.setTimeout(() => {
                if (term === "") {
                    window.location.href = "/#saved-links-heading";
                } else {
                    searchForm.submit();
                }
            }, 350);
        });
    }
    if (clearMenu) {
        document.addEventListener("click", (event) => {
            if (!clearMenu.contains(event.target)) clearMenu.open = false;
        });
        clearMenu.addEventListener("keydown", (event) => {
            if (event.key === "Escape" && clearMenu.open) {
                clearMenu.open = false;
                clearMenu.querySelector("summary").focus();
                event.preventDefault();
            }
        });
    }
    for (const button of savedLinksPanel.querySelectorAll("[data-saved-copy]")) {
        button.hidden = false;
        button.addEventListener("click", async () => {
            const label = button.querySelector("span");
            try {
                await navigator.clipboard.writeText(button.dataset.savedCopy);
                if (label) {
                    label.textContent = "Copiado";
                    window.setTimeout(() => { label.textContent = "Copiar"; }, 1800);
                }
                showToast("Enlace copiado.");
                feedback.textContent = "";
            } catch {
                button.closest("li").querySelector("[data-saved-url]")?.focus();
                showToast("No se pudo copiar. Usa el botón de abrir enlace para copiar su dirección.", "warning");
                feedback.textContent = "";
            }
        });
    }
}

const accountMenu = document.querySelector("[data-account-menu]");
if (accountMenu) {
    document.addEventListener("click", (event) => {
        if (!accountMenu.contains(event.target)) accountMenu.open = false;
    });
    accountMenu.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && accountMenu.open) {
            accountMenu.open = false;
            accountMenu.querySelector("summary").focus();
            event.preventDefault();
        }
    });
}


// Tabs enhance the existing OAuth forms; without JS both access options remain available.
const loginTabs = document.querySelector("[data-login-tabs]");
if (loginTabs) {
    const tabs = Array.from(loginTabs.querySelectorAll('[role="tab"]'));
    const selectLoginTab = (selected, focus = false) => {
        for (const tab of tabs) {
            const active = tab === selected;
            tab.setAttribute("aria-selected", String(active));
            tab.tabIndex = active ? 0 : -1;
            const panel = document.getElementById(tab.getAttribute("aria-controls"));
            panel.hidden = !active;
            panel.setAttribute("role", "tabpanel");
            panel.setAttribute("aria-labelledby", tab.id);
        }
        if (focus) selected.focus();
    };
    for (const [index, tab] of tabs.entries()) {
        tab.addEventListener("click", () => selectLoginTab(tab));
        tab.addEventListener("keydown", (event) => {
            let target;
            if (event.key === "ArrowRight") target = tabs[(index + 1) % tabs.length];
            if (event.key === "ArrowLeft") target = tabs[(index + tabs.length - 1) % tabs.length];
            if (event.key === "Home") target = tabs[0];
            if (event.key === "End") target = tabs[tabs.length - 1];
            if (target) {
                event.preventDefault();
                selectLoginTab(target, true);
            }
        });
    }
    selectLoginTab(tabs[0]);
    loginTabs.hidden = false;
}


const instantCopy = document.querySelector("[data-instant-copy]");
if (instantCopy) {
    instantCopy.addEventListener("click", async () => {
        const input = document.querySelector("[data-instant-url]");
        const status = document.querySelector("[data-instant-copy-status]");
        try {
            await navigator.clipboard.writeText(input.value);
            instantCopy.textContent = "Copiado";
            showToast("Enlace copiado.");
                status.textContent = "";
        } catch {
            input.focus();
            input.select();
            showToast("Enlace seleccionado. Usa la opción Copiar de tu dispositivo.", "warning");
                status.textContent = "";
        }
    });
}


/** One notification surface for server feedback and client-side action results. */
const toast = document.querySelector("[data-toast]");
let toastTimer;
let toastRemaining = 0;
let toastStarted = 0;
let toastReturnFocus = null;

function pauseToast() {
    if (toastTimer) {
        clearTimeout(toastTimer);
        toastTimer = undefined;
        toastRemaining = Math.max(0, toastRemaining - (performance.now() - toastStarted));
    }
}

function closeToast() {
    if (!toast) return;
    pauseToast();
    const restoreFocus = toast.contains(document.activeElement);
    toast.hidden = true;
    if (restoreFocus) {
        if (toastReturnFocus?.isConnected && !toast.contains(toastReturnFocus)) {
            toastReturnFocus.focus({preventScroll: true});
        } else {
            const target = document.querySelector("main h1, .site-header .brand");
            if (target) { target.setAttribute("tabindex", "-1"); target.focus({preventScroll: true}); }
        }
    }
}

function resumeToast() {
    if (!toast || toast.hidden || !toastRemaining || document.hidden || toast.matches(":hover") || toast.contains(document.activeElement)) return;
    toastStarted = performance.now();
    toastTimer = window.setTimeout(closeToast, toastRemaining);
}

/** Errors stay until dismissed and cannot be replaced by a lower-priority success. */
function showToast(message, type = "success") {
    if (!toast || !message) return;
    if (!toast.hidden && toast.dataset.toastType === "error" && type !== "error") return;
    pauseToast();
    toastReturnFocus = toast.contains(document.activeElement) ? toastReturnFocus : document.activeElement;
    toast.dataset.toastType = ["success", "info", "warning", "error"].includes(type) ? type : "info";
    toast.setAttribute("role", type === "error" ? "alert" : "status");
    toast.setAttribute("aria-live", type === "error" ? "assertive" : "polite");
    toast.querySelector("[data-toast-icon]").textContent = type === "success" ? "✓" : type === "info" ? "i" : "!";
    toast.hidden = false;
    toast.querySelector("[data-toast-message]").textContent = message;
    toastRemaining = type === "error" || type === "warning" ? 0 : 5000;
    resumeToast();
}

if (toast) {
    const close = toast.querySelector("[data-toast-close]");
    close.hidden = false;
    close.addEventListener("click", closeToast);
    toast.addEventListener("mouseenter", pauseToast);
    toast.addEventListener("mouseleave", resumeToast);
    toast.addEventListener("focusin", pauseToast);
    toast.addEventListener("focusout", () => window.setTimeout(resumeToast, 0));
    toast.addEventListener("keydown", (event) => {
        if (event.key === "Escape") { event.preventDefault(); closeToast(); }
    });
    document.addEventListener("visibilitychange", () => document.hidden ? pauseToast() : resumeToast());
    if (!toast.hidden) {
        toastReturnFocus = document.activeElement;
        toastRemaining = ["success", "info"].includes(toast.dataset.toastType) ? 5000 : 0;
        resumeToast();
    }
}

const confirmMenuSelector = "[data-row-confirm], .revoke-access";
document.addEventListener("click", (event) => {
    for (const menu of document.querySelectorAll(confirmMenuSelector)) {
        if (menu.open && !menu.contains(event.target)) menu.open = false;
    }
});

function attachConfirmControls(root) {
    for (const menu of root.querySelectorAll(confirmMenuSelector)) {
        menu.addEventListener("toggle", () => {
            if (!menu.open) return;
            for (const other of document.querySelectorAll(confirmMenuSelector)) {
                if (other !== menu && other.open) other.open = false;
            }
        });
        menu.addEventListener("keydown", (event) => {
            if (event.key === "Escape" && menu.open) {
                menu.open = false;
                menu.querySelector("summary")?.focus();
                event.preventDefault();
            }
        });
    }
    for (const form of root.querySelectorAll("[data-confirm-form]")) {
        let sending = false;
        form.addEventListener("submit", (event) => {
            if (sending) {
                event.preventDefault();
                return;
            }
            if (event.defaultPrevented || !event.submitter) return;
            sending = true;
            event.submitter.setAttribute("aria-disabled", "true");
            event.submitter.textContent = "Procesando…";
        });
    }
}

attachConfirmControls(document);
