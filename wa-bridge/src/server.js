import path from 'node:path';
import { fileURLToPath } from 'node:url';
import express from 'express';
import { config, publicConfig, saveConfig } from './config.js';
import { addLog, bus, clearLogs, getLogs } from './logger.js';
import { discardBatch, flushBatch, getBatchState, handleTelegramAction, recoverPendingBatches } from './batcher.js';
import { getChats, getWaState, resetWhatsAppSession, startWhatsApp, stopWhatsApp } from './whatsapp.js';
import { startTelegramPolling, stopTelegramPolling } from './telegram.js';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PUBLIC_DIR = path.resolve(__dirname, '../public');

const app = express();
app.use(express.json({ limit: '1mb' }));

// Optional bearer / header auth if ADMIN_TOKEN is configured
app.use('/api', (req, res, next) => {
  if (!config.adminToken) return next();
  const token = req.headers['x-admin-token'] || req.query.token || '';
  if (token === config.adminToken) return next();
  return res.status(401).json({ ok: false, error: 'Unauthorized' });
});

app.use(express.static(PUBLIC_DIR));

app.get('/api/status', (_req, res) => {
  res.json({
    ok: true,
    wa: getWaState(),
    config: publicConfig(),
    batches: getBatchState(),
    chats: getChats(),
    logs: getLogs(),
  });
});

app.get('/api/events', (req, res) => {
  res.setHeader('Content-Type', 'text/event-stream');
  res.setHeader('Cache-Control', 'no-cache');
  res.setHeader('Connection', 'keep-alive');
  res.flushHeaders?.();

  const send = (event, data) => {
    res.write(`event: ${event}\ndata: ${JSON.stringify(data)}\n\n`);
  };

  send('init', {
    wa: getWaState(),
    config: publicConfig(),
    batches: getBatchState(),
    chats: getChats(),
    logs: getLogs(),
  });

  const onLog = (entry) => send('log', entry);
  const onClear = () => send('clear', {});
  const onWa = (state) => send('wa_status', state);
  const onBatches = (state) => send('batches', state);
  const onChats = (list) => send('chats', list);

  bus.on('log', onLog);
  bus.on('clear', onClear);
  bus.on('wa_status', onWa);
  bus.on('batches', onBatches);
  bus.on('chats', onChats);

  const keepAlive = setInterval(() => res.write(': ping\n\n'), 20000);

  req.on('close', () => {
    clearInterval(keepAlive);
    bus.off('log', onLog);
    bus.off('clear', onClear);
    bus.off('wa_status', onWa);
    bus.off('batches', onBatches);
    bus.off('chats', onChats);
  });
});

app.post('/api/config', (req, res) => {
  const updated = saveConfig(req.body || {});
  addLog('success', 'sys', 'Updated bridge settings');
  bus.emit('chats', getChats());
  res.json({ ok: true, config: updated });
});

app.post('/api/allowlist/toggle', (req, res) => {
  const jid = String(req.body?.jid || '').trim();
  if (!jid || !jid.includes('@')) {
    return res.status(400).json({ ok: false, error: 'Valid WhatsApp JID required (e.g. 1203...@g.us). Use Vendor Tag for vendor names.' });
  }
  const set = new Set(config.allowlist);
  let allowed;
  if (set.has(jid)) {
    set.delete(jid);
    allowed = false;
  } else {
    set.add(jid);
    allowed = true;
  }
  const updated = saveConfig({ allowlist: Array.from(set) });
  addLog(allowed ? 'success' : 'warn', 'wa', `${allowed ? 'Added' : 'Removed'} ${jid} ${allowed ? 'to' : 'from'} allowlist`);
  bus.emit('chats', getChats());
  res.json({ ok: true, allowed, config: updated, chats: getChats() });
});

app.post('/api/allowlist/vendor-tag', (req, res) => {
  const jid = String(req.body?.jid || '').trim();
  const tag = String(req.body?.tag || '').trim().slice(0, 64);
  if (!jid) return res.status(400).json({ ok: false, error: 'jid required' });
  const next = { ...(config.vendorTags || {}) };
  if (tag) {
    next[jid] = tag;
  } else {
    delete next[jid];
  }
  const updated = saveConfig({ vendorTags: next });
  addLog('info', 'sys', tag ? `Set vendor tag "${tag}" for ${jid}` : `Cleared vendor tag for ${jid}`);
  bus.emit('chats', getChats());
  res.json({ ok: true, vendorTag: tag, config: updated });
});

app.post('/api/batches/flush', async (req, res) => {
  const chatJid = String(req.body?.chatJid || '').trim();
  if (!chatJid) return res.status(400).json({ ok: false, error: 'chatJid required' });
  const result = await flushBatch(chatJid);
  res.json({ ok: true, result });
});

app.post('/api/batches/discard', (req, res) => {
  const chatJid = String(req.body?.chatJid || '').trim();
  const ok = discardBatch(chatJid);
  res.json({ ok });
});

app.post('/api/wa/reconnect', async (_req, res) => {
  await resetWhatsAppSession();
  res.json({ ok: true });
});

app.post('/api/logs/clear', (_req, res) => {
  clearLogs();
  addLog('system', 'sys', 'Terminal cleared');
  res.json({ ok: true });
});

app.listen(config.port, config.host, () => {
  addLog('system', 'sys', `WA Bridge dashboard listening on http://${config.host}:${config.port}`);
  recoverPendingBatches();
  startTelegramPolling(handleTelegramAction);
  startWhatsApp().catch((err) => addLog('error', 'wa', err.message));
});

for (const sig of ['SIGINT', 'SIGTERM']) {
  process.on(sig, async () => {
    addLog('system', 'sys', `Received ${sig}, shutting down cleanly...`);
    stopTelegramPolling();
    await stopWhatsApp();
    process.exit(0);
  });
}

// Keep bridge alive on transient Baileys network/retry errors (e.g. Boom 500/400)
process.on('unhandledRejection', (reason) => {
  const msg = reason instanceof Error ? reason.message : String(reason);
  addLog('warn', 'wa', `Ignored unhandled rejection: ${msg}`);
});

process.on('uncaughtException', (err) => {
  addLog('error', 'sys', `Uncaught exception (kept alive): ${err?.message || String(err)}`);
});
