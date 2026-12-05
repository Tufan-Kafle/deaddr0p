const themeButton = document.getElementById('themeBtn');
const savedTheme = document.cookie.split(';').map(cookie => cookie.trim());

function applyTheme(dark) {
    document.body.classList.toggle('dark-theme', dark);
    themeButton.textContent = dark ? 'Switch to light mode' : 'Switch to dark mode';
}

applyTheme(savedTheme.includes('savedTheme=dark'));

themeButton.addEventListener('click', function () {
    const dark = !document.body.classList.contains('dark-theme');
    applyTheme(dark);

    const theme = dark ? 'dark' : 'light';
    const secure = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `savedTheme=${theme}; Max-Age=2592000; Path=/; SameSite=Lax${secure}`;
});

const copyButton = document.getElementById('copyLink');

if (copyButton) {
    const shareInput = document.getElementById('shareUrl');
    const copyStatus = document.getElementById('copyStatus');
    let resetCopyLabel;

    copyButton.addEventListener('click', async function () {
        clearTimeout(resetCopyLabel);
        copyButton.textContent = 'Copy Link';
        copyStatus.textContent = '';

        if (navigator.clipboard && navigator.clipboard.writeText) {
            try {
                await navigator.clipboard.writeText(shareInput.value);
                copyButton.textContent = 'Copied!';
                copyStatus.textContent = 'Share link copied.';
                resetCopyLabel = setTimeout(function () {
                    copyButton.textContent = 'Copy Link';
                }, 2000);
                return;
            } catch {
                // Clipboard permission may be denied.
            }
        }

        shareInput.focus();
        shareInput.select();
        copyStatus.textContent = 'Press Ctrl+C or Command+C to copy the selected link.';
    });
}

const liveDashboard = document.getElementById('liveDashboard');

if (liveDashboard) {
    const sentGrid = document.getElementById('sentDrops');
    const receivedGrid = document.getElementById('receivedDrops');
    const activityList = document.getElementById('activityList');
    const liveStatus = document.getElementById('liveStatus');
    const revokeNotice = document.getElementById('revokeNotice');
    let pollInFlight = false;
    let refreshQueued = false;
    let sessionExpired = false;
    let pendingRevocations = 0;
    let version = 0;

    function textElement(tag, text, className = '') {
        const element = document.createElement(tag);
        element.textContent = text;
        element.className = className;
        return element;
    }

    function updateDropStatus(card, drop, sent) {
        if (card.dataset.status === drop.status) {
            return;
        }

        const hadStatus = Boolean(card.dataset.status);
        card.dataset.status = drop.status;
        const pill = card.querySelector('.status-pill');
        pill.textContent = drop.status;
        pill.className = 'status-pill status-' + drop.status;
        card.querySelector('.btn-revoke, .open-drop')?.remove();
        card.querySelector('.burn-receipt')?.remove();

        if (drop.status === 'burned' && drop.redeemed_at) {
            card.append(textElement('p', 'Burned at ' + drop.redeemed_at, 'burn-receipt'));
        } else if (drop.status === 'active' && sent) {
            const button = textElement('button', 'Revoke', 'btn-revoke');
            button.type = 'button';
            button.dataset.noteId = drop.id;
            card.append(button);
        } else if (drop.status === 'active') {
            const link = textElement('a', 'Open Drop', 'open-drop');
            link.href = 'view.php?id=' + encodeURIComponent(drop.id);
            card.append(link);
        }

        if (hadStatus) {
            card.classList.add('drop-updated');
            setTimeout(function () {
                card.classList.remove('drop-updated');
            }, 1200);
        }
    }

    function makeDropCard(drop, sent) {
        const card = textElement('article', '', 'drop-card');
        card.dataset.noteId = drop.id;
        const heading = textElement('div', '', 'drop-card-heading');
        heading.append(textElement('h3', drop.title), textElement('span', '', 'status-pill'));
        const target = sent
            ? (drop.recipient_username ? 'Inbox: @' + drop.recipient_username : 'Share Link')
            : 'From @' + drop.sender_username;
        card.append(heading, textElement('p', target));

        if (drop.attachment_name !== null) {
            const bytes = drop.attachment_size;
            let size = bytes + ' B';
            if (bytes >= 1024 ** 2) {
                size = (bytes / 1024 ** 2).toFixed(1) + ' MB';
            } else if (bytes >= 1024) {
                size = (bytes / 1024).toFixed(1) + ' KB';
            }
            card.append(textElement('p', drop.attachment_name + ' · ' + size, 'attachment-badge'));
        }

        const dates = document.createElement('dl');
        dates.append(textElement('dt', 'Expiration'), textElement('dd', drop.expires_at ?? 'No expiration'),
            textElement('dt', 'Created'), textElement('dd', drop.created_at));
        card.append(dates);
        return card;
    }

    function updateDropGrid(grid, drops, sent) {
        const cards = new Map(Array.from(grid.children, card => [card.dataset.noteId, card]));
        drops.forEach(function (drop, index) {
            const id = String(drop.id);
            const card = cards.get(id) || makeDropCard(drop, sent);
            updateDropStatus(card, drop, sent);
            if (grid.children[index] !== card) {
                grid.insertBefore(card, grid.children[index] || null);
            }
            cards.delete(id);
        });
        cards.forEach(card => card.remove());
        document.getElementById(sent ? 'sentEmpty' : 'receivedEmpty').hidden = drops.length > 0;
    }

    function updateActivity(events) {
        const rows = events.map(function (event) {
            const row = textElement('li', '', 'activity-row');
            const badge = textElement('span', event.event_type, 'event-badge event-' + event.event_type.toLowerCase());
            const actor = event.actor_username === 'Link Recipient' ? 'Link Recipient' : '@' + event.actor_username;
            const timestamp = textElement('time', event.created_at);
            timestamp.dateTime = event.created_at.replace(' ', 'T');
            row.append(badge, textElement('strong', event.note_title), textElement('span', actor), timestamp);
            return row;
        });
        activityList.replaceChildren(...rows);
        document.getElementById('activityEmpty').hidden = rows.length > 0;
    }

    function stopLiveUpdates() {
        sessionExpired = true;
        clearInterval(pollTimer);
        liveStatus.textContent = 'Session expired. Sign in to resume live updates.';
    }

    async function refreshDashboard() {
        if (sessionExpired || document.hidden || pollInFlight || pendingRevocations > 0) {
            return;
        }

        pollInFlight = true;
        refreshQueued = false;
        const requestVersion = version;
        try {
            const response = await fetch('api_status.php', { cache: 'no-store' });
            if (requestVersion !== version || sessionExpired) {
                return;
            }
            if (response.status === 401) {
                stopLiveUpdates();
                return;
            }
            const data = await response.json();
            if (requestVersion !== version || sessionExpired) {
                return;
            }
            if (!response.ok || !data.ok || !Array.isArray(data.sent)
                || !Array.isArray(data.received) || !Array.isArray(data.activity)) {
                throw new Error('Status refresh failed.');
            }
            updateDropGrid(sentGrid, data.sent, true);
            updateDropGrid(receivedGrid, data.received, false);
            updateActivity(data.activity);
            if (liveStatus.textContent !== 'Live updates active') {
                liveStatus.textContent = 'Live updates active';
            }
        } catch {
            if (requestVersion === version && !sessionExpired) {
                liveStatus.textContent = 'Live updates unavailable. Retrying…';
            }
        } finally {
            pollInFlight = false;
            if (refreshQueued) {
                refreshDashboard();
            }
        }
    }

    sentGrid.addEventListener('click', async function (event) {
        const button = event.target.closest('.btn-revoke');
        if (!button || button.disabled || sessionExpired || !window.confirm('Revoke this drop?')) {
            return;
        }

        const card = button.closest('.drop-card');
        button.disabled = true;
        revokeNotice.textContent = '';
        pendingRevocations++;
        version++;
        try {
            const body = new URLSearchParams({
                note_id: button.dataset.noteId,
                csrf_token: liveDashboard.dataset.csrfToken
            });
            const response = await fetch('api_revoke.php', { method: 'POST', body });
            if (response.status === 401) {
                stopLiveUpdates();
            }
            const data = await response.json();
            if (response.ok && data.ok) {
                updateDropStatus(card, data, true);
                revokeNotice.textContent = 'Drop revoked.';
            } else {
                revokeNotice.textContent = data.error || 'The drop could not be revoked.';
            }
        } catch {
            revokeNotice.textContent = 'The revocation could not be confirmed.';
        } finally {
            version++;
            pendingRevocations--;
            button.disabled = false;
            refreshQueued = true;
            refreshDashboard();
        }
    });

    const pollTimer = setInterval(refreshDashboard, 5000);
    document.addEventListener('visibilitychange', refreshDashboard);
    refreshDashboard();
}
