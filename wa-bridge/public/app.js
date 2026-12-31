const state = {
  wa: { status: 'connecting', qrDataUrl: null, account: null, lastError: null },
  config: {},
  chats: [],
  batches: { active: [], history: [] },
  logs: [],
  chatFilter: 'all',
  chatQuery: '',
  logScope: 'all',
};

const el = (id) => document.getElementById(id);

function escapeHtml(s) {
  return String(s ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

// Theme
const savedTheme = localStorage.getItem('wa_bridge_theme') || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
document.documentElement.dataset.theme = savedTheme;
el('themeIcon').textContent = savedTheme === 'dark' ? '☀' : '☾';
el('themeToggle').addEventListener('click', () => {
  const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
  document.documentElement.dataset.theme = next;
  localStorage.setItem('wa_bridge_theme', next);
  el('themeIcon').textContent = next === 'dark' ? '☀' : '☾';
});

function renderStatus() {
  const { status, qrDataUrl, account, lastError } = state.wa;
  const pill = el('statusPill');
  const label = el('statusLabel');
  const stage = el('qrStage');

  pill.className = 'pill ' + (status === 'connected' ? 'pill-ok' : status === 'qr' || status === 'connecting' ? 'pill-warn' : 'pill-err');
  label.textContent = status === 'connected' ? 'Connected' : status === 'qr' ? 'Scan QR' : status === 'connecting' ? 'Connecting…' : 'Disconnected';

  el('metricWa').textContent = status === 'connected' ? 'Online' : status === 'qr' ? 'Waiting for Scan' : status === 'connecting' ? 'Connecting' : 'Offline';
  el('metricWaSub').textContent = account?.phone ? `+${account.phone}` : (lastError || 'Linked Devices session');

  if (status === 'connected') {
    stage.innerHTML = `
      <div class="connected-box">
        <div class="connected-badge">✓</div>
        <div class="connected-name">${escapeHtml(account?.name || 'WhatsApp Linked')}</div>
        <div class="connected-phone">+${escapeHtml(account?.phone || '')}</div>
        <div class="muted">Listening passively to allowlisted chats.</div>
      </div>`;
  } else if (status === 'qr' && qrDataUrl) {
    stage.innerHTML = `<img src="${qrDataUrl}" alt="WhatsApp Linked Device QR Code" />`;
  } else {
    stage.innerHTML = `
      <div class="qr-placeholder">
        <div class="spinner"></div>
        <p class="muted">${escapeHtml(lastError || 'Preparing secure session…')}</p>
      </div>`;
  }
}

function renderMetrics() {
  const c = state.config || {};
  el('metricCms').textContent = c.cmsConfigured ? 'Connected' : 'Not set';
  el('metricCmsSub').textContent = c.cmsUrl || 'WordPress REST API';
  el('metricAi').textContent = c.aiConfigured ? 'Ready' : 'Fallback';
  el('metricAiSub').textContent = c.aiGatewayModel || 'Product extraction';
  el('metricTg').textContent = c.telegramConfigured ? 'Active' : 'Optional';
  el('metricTgSub').textContent = c.telegramConfigured
    ? (c.requireTelegramApproval ? 'Approval required' : 'Instant alerts')
    : 'Configure in Settings';
  el('batchWindowBadge').textContent = `${c.batchWindowSeconds || 45}s window`;
}

function renderChats() {
  const list = el('chatList');
  let items = state.chats || [];
  if (state.chatFilter === 'groups') items = items.filter((c) => c.isGroup);
  if (state.chatFilter === 'allowed') items = items.filter((c) => c.allowed);

  // Include allowlisted JIDs not yet discovered
  const seen = new Set(items.map((c) => c.jid));
  if (state.chatFilter !== 'groups') {
    for (const jid of state.config.allowlist || []) {
      if (!seen.has(jid)) {
        items.unshift({ jid, name: jid.split('@')[0], isGroup: jid.endsWith('@g.us'), allowed: true });
      }
    }
  }

  const vendorTags = state.config?.vendorTags || {};
  const q = String(state.chatQuery || '').trim().toLowerCase();
  if (q) {
    items = items.filter((c) => {
      const name = String(c.name || '').toLowerCase();
      const jid = String(c.jid || '').toLowerCase();
      const tag = String(vendorTags[c.jid] || '').toLowerCase();
      return name.includes(q) || jid.includes(q) || tag.includes(q);
    });
  }

  if (!items.length) {
    list.innerHTML = `<div class="empty-state">${
      q
        ? `No chats matching "${escapeHtml(state.chatQuery)}".`
        : state.wa.status === 'connected'
          ? 'No matching chats yet. Send a message in a supplier chat to see it appear.'
          : 'Connect WhatsApp to load groups and active chats.'
    }</div>`;
    return;
  }

  list.innerHTML = items
    .map(
      (c) => `
      <div class="chat-row">
        <div style="flex:1;min-width:0;">
          <div class="chat-name">${c.isGroup ? '👥 ' : '👤 '}${escapeHtml(c.name)}${c.isCommunityAnnounce ? ' <span class="badge" style="font-size:10px;padding:1px 5px;margin-left:4px;">Announcements</span>' : c.isCommunity ? ' <span class="badge" style="font-size:10px;padding:1px 5px;margin-left:4px;opacity:0.7;">Community</span>' : ''}</div>
          <div class="chat-jid">${escapeHtml(c.jid)}</div>
          ${c.allowed ? `<input class="input vendor-tag-input" type="text" data-jid="${escapeHtml(c.jid)}" value="${escapeHtml(vendorTags[c.jid] || '')}" placeholder="Vendor ID / SKU tag (optional)" style="margin-top:6px;padding:4px 8px;font-size:12px;max-width:220px;" />` : ''}
        </div>
        <input class="switch chat-toggle" type="checkbox" data-jid="${escapeHtml(c.jid)}" ${c.allowed ? 'checked' : ''} aria-label="Allow ${escapeHtml(c.name)}" />
      </div>`
    )
    .join('');

  list.querySelectorAll('.chat-toggle').forEach((input) => {
    input.addEventListener('change', async () => {
      const jid = input.dataset.jid;
      const res = await fetch('api/allowlist/toggle', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ jid }),
      });
      const data = await res.json().catch(() => ({}));
      if (data?.config) state.config = data.config;
      if (data?.chats) {
        state.chats = data.chats;
        renderChats();
      }
    });
  });

  list.querySelectorAll('.vendor-tag-input').forEach((input) => {
    const saveTag = async () => {
      const jid = input.dataset.jid;
      const tag = input.value.trim();
      const res = await fetch('api/allowlist/vendor-tag', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ jid, tag }),
      });
      const data = await res.json().catch(() => ({}));
      if (data?.config) {
        state.config = data.config;
      }
    };
    input.addEventListener('blur', saveTag);
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        input.blur();
      }
    });
  });
}

function renderBatches() {
  const active = state.batches?.active || [];
  const box = el('batchList');
  if (!active.length) {
    box.innerHTML = `<div class="empty-state">Waiting for incoming supplier messages…</div>`;
  } else {
    const now = Date.now();
    box.innerHTML = active
      .map((b) => {
        const secs = Math.max(0, Math.ceil((b.flushAt - now) / 1000));
        return `
        <div class="batch-row">
          <div>
            <div class="batch-title">#${escapeHtml(b.ref)} · ${escapeHtml(b.chatName)}</div>
            <div class="batch-meta">${b.imagesCount} img · ${b.videosCount} vid · ${b.textCount} text · ${b.processing ? 'syncing…' : `auto-sync in ${secs}s`}</div>
          </div>
          <div class="batch-actions">
            <button class="btn btn-primary btn-sm flush-btn" data-jid="${escapeHtml(b.chatJid)}" ${b.processing ? 'disabled' : ''}>Sync Now</button>
            <button class="btn btn-danger btn-sm discard-btn" data-jid="${escapeHtml(b.chatJid)}" ${b.processing ? 'disabled' : ''}>Skip</button>
          </div>
        </div>`;
      })
      .join('');

    box.querySelectorAll('.flush-btn').forEach((btn) =>
      btn.addEventListener('click', () =>
        fetch('api/batches/flush', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ chatJid: btn.dataset.jid }),
        })
      )
    );
    box.querySelectorAll('.discard-btn').forEach((btn) =>
      btn.addEventListener('click', () =>
        fetch('api/batches/discard', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ chatJid: btn.dataset.jid }),
        })
      )
    );
  }

  const history = state.batches?.history || [];
  const body = el('historyBody');
  if (!history.length) {
    body.innerHTML = `<tr><td colspan="6" class="empty-row">No products processed yet.</td></tr>`;
  } else {
    body.innerHTML = history
      .map(
        (h) => `
        <tr>
          <td class="mono">#${escapeHtml(h.ref)}</td>
          <td>${escapeHtml(h.title || '—')}</td>
          <td>${escapeHtml(h.chatName)}</td>
          <td class="mono">${h.imagesCount}i / ${h.videosCount}v</td>
          <td>${h.mrp ? `₹${escapeHtml(h.mrp)}` : '—'}</td>
          <td><span class="badge">${escapeHtml(h.status)}</span></td>
        </tr>`
      )
      .join('');
  }
}

function appendLogEl(entry) {
  if (state.logScope !== 'all' && entry.scope !== state.logScope) return;
  const term = el('terminalBody');
  const line = document.createElement('div');
  line.className = 'log-line';
  const time = String(entry.ts || '').slice(11, 19);
  line.innerHTML = `<span class="log-ts">${escapeHtml(time)}</span><span class="log-scope">[${escapeHtml(entry.scope)}]</span><span class="log-${escapeHtml(entry.level)}">${escapeHtml(entry.message)}</span>`;
  term.appendChild(line);
  term.scrollTop = term.scrollHeight;
}

function renderAllLogs() {
  const term = el('terminalBody');
  term.innerHTML = '';
  for (const entry of state.logs) {
    appendLogEl(entry);
  }
}

// Filters
document.querySelectorAll('.seg-btn').forEach((btn) =>
  btn.addEventListener('click', () => {
    document.querySelectorAll('.seg-btn').forEach((b) => b.classList.remove('active'));
    btn.classList.add('active');
    state.chatFilter = btn.dataset.filter;
    renderChats();
  })
);

document.querySelectorAll('.tf-btn').forEach((btn) =>
  btn.addEventListener('click', () => {
    document.querySelectorAll('.tf-btn').forEach((b) => b.classList.remove('active'));
    btn.classList.add('active');
    state.logScope = btn.dataset.scope;
    renderAllLogs();
  })
);

el('clearLogsBtn').addEventListener('click', () => fetch('api/logs/clear', { method: 'POST' }));

el('chatSearchInput').addEventListener('input', (e) => {
  state.chatQuery = e.target.value;
  renderChats();
});

el('reconnectBtn').addEventListener('click', () => {
  if (state.wa?.status === 'connected') {
    const ok = window.confirm('Unlink the current WhatsApp session and generate a new QR code?');
    if (!ok) return;
  }
  fetch('api/wa/reconnect', { method: 'POST' });
});

el('manualJidForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const input = el('manualJidInput');
  const fb = el('manualJidFeedback');
  const jid = input.value.trim();
  if (!jid) return;
  const res = await fetch('api/allowlist/toggle', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ jid }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data?.ok === false) {
    fb.textContent = data?.error || 'Could not add JID.';
    fb.style.color = '#ff3b30';
    fb.style.display = 'block';
    return;
  }
  if (data?.config) state.config = data.config;
  if (data?.chats) {
    state.chats = data.chats;
    renderChats();
  }
  fb.textContent = `${data.allowed ? 'Added' : 'Removed'} ${jid}.`;
  fb.style.color = '';
  fb.style.display = 'block';
  setTimeout(() => {
    fb.style.display = 'none';
  }, 3500);
  input.value = '';
});

// Settings Modal
function openSettings() {
  const c = state.config || {};
  el('cfgCmsUrl').value = c.cmsUrl || '';
  el('cfgCmsToken').value = '';
  el('cfgBatchWindow').value = c.batchWindowSeconds || 45;
  el('cfgConcurrency').value = c.cmsMediaConcurrency || 3;
  el('cfgAiUrl').value = c.aiGatewayUrl || '';
  el('cfgAiKey').value = '';
  el('cfgTgToken').value = '';
  el('cfgTgChatId').value = c.telegramChatId || '';
  el('cfgRequireTg').checked = Boolean(c.requireTelegramApproval);
  el('cfgWatchAllGroups').checked = Boolean(c.watchAllGroups);
  el('settingsBackdrop').classList.remove('hidden');
}

function closeSettings() {
  el('settingsBackdrop').classList.add('hidden');
}

el('openSettingsBtn').addEventListener('click', openSettings);
el('closeSettingsBtn').addEventListener('click', closeSettings);
el('cancelSettingsBtn').addEventListener('click', closeSettings);
el('settingsBackdrop').addEventListener('click', (e) => {
  if (e.target === el('settingsBackdrop')) closeSettings();
});
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !el('settingsBackdrop').classList.contains('hidden')) {
    closeSettings();
  }
});

el('settingsForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const patch = {
    cmsUrl: el('cfgCmsUrl').value.trim(),
    batchWindowSeconds: Number(el('cfgBatchWindow').value) || 45,
    cmsMediaConcurrency: Number(el('cfgConcurrency').value) || 3,
    aiGatewayUrl: el('cfgAiUrl').value.trim(),
    telegramChatId: el('cfgTgChatId').value.trim(),
    requireTelegramApproval: el('cfgRequireTg').checked,
    watchAllGroups: el('cfgWatchAllGroups').checked,
  };
  if (el('cfgCmsToken').value.trim()) patch.cmsToken = el('cfgCmsToken').value.trim();
  if (el('cfgAiKey').value.trim()) patch.aiGatewayKey = el('cfgAiKey').value.trim();
  if (el('cfgTgToken').value.trim()) patch.telegramBotToken = el('cfgTgToken').value.trim();

  const res = await fetch('api/config', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(patch),
  });
  const data = await res.json();
  if (data?.config) {
    state.config = data.config;
    renderMetrics();
  }
  closeSettings();
});

// Live SSE stream
const es = new EventSource('api/events');
es.addEventListener('init', (e) => {
  const d = JSON.parse(e.data);
  state.wa = d.wa || state.wa;
  state.config = d.config || state.config;
  state.batches = d.batches || state.batches;
  state.chats = d.chats || state.chats;
  state.logs = d.logs || [];
  renderStatus();
  renderMetrics();
  renderChats();
  renderBatches();
  renderAllLogs();
});
es.addEventListener('wa_status', (e) => {
  state.wa = JSON.parse(e.data);
  renderStatus();
});
es.addEventListener('batches', (e) => {
  state.batches = JSON.parse(e.data);
  renderBatches();
});
es.addEventListener('chats', (e) => {
  state.chats = JSON.parse(e.data);
  renderChats();
});
es.addEventListener('log', (e) => {
  const entry = JSON.parse(e.data);
  state.logs.push(entry);
  if (state.logs.length > 400) state.logs.shift();
  appendLogEl(entry);
});
es.addEventListener('clear', () => {
  state.logs = [];
  renderAllLogs();
});

// Update batch countdown labels every second
setInterval(() => {
  if ((state.batches?.active || []).length > 0) renderBatches();
}, 1000);
