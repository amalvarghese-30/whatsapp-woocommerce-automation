import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import makeWASocket, {
  DisconnectReason,
  downloadMediaMessage,
  fetchLatestBaileysVersion,
  useMultiFileAuthState,
} from '@whiskeysockets/baileys';
import pino from 'pino';
import QRCode from 'qrcode';
import { AUTH_DIR, DATA_DIR, config } from './config.js';
import { addLog, emitEvent } from './logger.js';
import { addMediaToBatch, addTextToBatch } from './batcher.js';

let sock = null;
let status = 'disconnected'; // disconnected | connecting | qr | connected
let qrDataUrl = null;
let account = null;
let lastError = null;
let reconnectTimer = null;
let stopping = false;

const knownChats = new Map(); // jid -> { jid, name, isGroup, isCommunity, isCommunityAnnounce, linkedParent, lastSeen }
const parentByChild = new Map(); // child/announce JID -> linkedParent community JID
const childrenByParent = new Map(); // parent community JID -> Set of child/announce JIDs
const droppedGroupLog = new Map(); // jid -> last logged timestamp (avoid spam)

function normalizeChatName(name) {
  return String(name || '')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}\s]/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function linkParentChild(parentJid, childJid) {
  if (!parentJid || !childJid || parentJid === childJid) return;
  parentByChild.set(childJid, parentJid);
  if (!childrenByParent.has(parentJid)) childrenByParent.set(parentJid, new Set());
  childrenByParent.get(parentJid).add(childJid);
}
const CONTACTS_FILE = path.join(DATA_DIR, 'contacts.json');
const contactNames = new Map(); // jid (or lid) -> saved contact name from phone address book
let contactsSaveTimer = null;

function loadContactNames() {
  try {
    if (!fs.existsSync(CONTACTS_FILE)) return;
    const raw = JSON.parse(fs.readFileSync(CONTACTS_FILE, 'utf8'));
    if (raw && typeof raw === 'object') {
      for (const [jid, name] of Object.entries(raw)) {
        if (jid && typeof name === 'string' && name.trim()) {
          contactNames.set(jid, name.trim());
        }
      }
    }
  } catch {
    // non-fatal
  }
}

function scheduleSaveContacts() {
  if (contactsSaveTimer) return;
  contactsSaveTimer = setTimeout(() => {
    contactsSaveTimer = null;
    try {
      const tmp = `${CONTACTS_FILE}.tmp`;
      fs.writeFileSync(tmp, JSON.stringify(Object.fromEntries(contactNames), null, 2));
      fs.renameSync(tmp, CONTACTS_FILE);
    } catch {
      // non-fatal
    }
  }, 3000);
}

function recordContactName(contact) {
  if (!contact) return;
  const saved = String(contact.name || contact.verifiedName || contact.notify || '').trim();
  if (!saved) return;
  // Prefer phone's saved address-book name (`contact.name`) over self-set `notify`
  const prefer = Boolean(contact.name);
  let changed = false;
  for (const key of [contact.id, contact.lid, contact.phoneNumber].filter(Boolean)) {
    const k = String(key).trim();
    if (!k) continue;
    const existing = contactNames.get(k);
    if (!existing || (prefer && existing !== saved)) {
      contactNames.set(k, saved);
      changed = true;
    }
  }
  if (changed) scheduleSaveContacts();
}

let loggedFirstUpsert = false;
let skippedEmptyCount = 0;

function resolveSenderLabel(msg) {
  const keys = [
    msg.key?.participant,
    msg.key?.participantPn,
    msg.key?.remoteJid,
  ].filter(Boolean);
  const parts = [];
  for (const k of keys) {
    const saved = contactNames.get(String(k));
    if (saved && !parts.includes(saved)) parts.push(saved);
  }
  const push = String(msg.pushName || '').trim();
  if (push && !parts.includes(push)) parts.push(push);
  return parts.join(' | ');
}

loadContactNames();

function setStatus(next, extra = {}) {
  status = next;
  if (extra.qr !== undefined) qrDataUrl = extra.qr;
  if (extra.account !== undefined) account = extra.account;
  if (extra.error !== undefined) lastError = extra.error;
  emitEvent('wa_status', getWaState());
}

export function getWaState() {
  return {
    status,
    qrDataUrl,
    account,
    lastError,
    chatsCount: knownChats.size,
  };
}

export function getChats() {
  const allow = new Set(config.allowlist);
  return Array.from(knownChats.values())
    .map((c) => ({ ...c, allowed: allow.has(c.jid) }))
    .sort((a, b) => {
      if (a.allowed !== b.allowed) return a.allowed ? -1 : 1;
      if (a.isGroup !== b.isGroup) return a.isGroup ? -1 : 1;
      return (b.lastSeen || 0) - (a.lastSeen || 0);
    });
}

let chatsEmitTimer = null;
const CHATS_EMIT_DEBOUNCE_MS = 2500;

function scheduleChatsEmit(immediate = false) {
  if (immediate) {
    if (chatsEmitTimer) {
      clearTimeout(chatsEmitTimer);
      chatsEmitTimer = null;
    }
    emitEvent('chats', getChats());
    return;
  }
  if (chatsEmitTimer) return;
  chatsEmitTimer = setTimeout(() => {
    chatsEmitTimer = null;
    emitEvent('chats', getChats());
  }, CHATS_EMIT_DEBOUNCE_MS);
}

function recordChat(jid, name, meta = {}) {
  if (!jid || jid === 'status@broadcast' || jid.endsWith('@broadcast')) return false;
  const isGroup = jid.endsWith('@g.us');
  const existing = knownChats.get(jid);
  const nextName = name || existing?.name || jid.split('@')[0];
  const isCommunity = meta.isCommunity ?? existing?.isCommunity ?? false;
  const isCommunityAnnounce = meta.isCommunityAnnounce ?? existing?.isCommunityAnnounce ?? false;
  const linkedParent = meta.linkedParent ?? existing?.linkedParent ?? '';
  if (linkedParent) {
    linkParentChild(linkedParent, jid);
  }
  const changed =
    !existing ||
    (name && existing.name !== nextName) ||
    existing.isCommunity !== isCommunity ||
    existing.isCommunityAnnounce !== isCommunityAnnounce ||
    existing.linkedParent !== linkedParent;
  knownChats.set(jid, {
    jid,
    name: nextName,
    isGroup,
    isCommunity,
    isCommunityAnnounce,
    linkedParent,
    lastSeen: Date.now(),
  });
  return Boolean(changed);
}

function isAllowed(jid) {
  if (!jid || jid === 'status@broadcast' || jid.endsWith('@broadcast')) return false;
  if (config.allowlist.includes(jid)) return true;
  if (config.watchAllGroups && jid.endsWith('@g.us')) return true;
  // Auto-match WhatsApp Community Announcements <-> Parent Community JIDs:
  // If user allowlisted either one, accept messages from the linked announcement/parent channel.
  const parent = parentByChild.get(jid);
  if (parent && config.allowlist.includes(parent)) return true;
  const children = childrenByParent.get(jid);
  if (children) {
    for (const childJid of children) {
      if (config.allowlist.includes(childJid)) return true;
    }
  }
  // Fallback: match by normalized subject against allowlisted parent Community folders
  // (handles Communities where WhatsApp omits `linkedParent` in groupFetchAllParticipating).
  const meta = knownChats.get(jid);
  if (jid.endsWith('@g.us') && meta?.name) {
    const norm = normalizeChatName(meta.name);
    if (norm.length >= 4) {
      for (const allowedJid of config.allowlist) {
        const parentMeta = knownChats.get(allowedJid);
        if (parentMeta?.isCommunity && normalizeChatName(parentMeta.name) === norm) {
          linkParentChild(allowedJid, jid);
          return true;
        }
      }
    }
  }
  return false;
}

function unwrapMessage(msg) {
  let m = msg;
  while (m?.ephemeralMessage?.message) m = m.ephemeralMessage.message;
  while (m?.viewOnceMessage?.message) m = m.viewOnceMessage.message;
  while (m?.viewOnceMessageV2?.message) m = m.viewOnceMessageV2.message;
  while (m?.documentWithCaptionMessage?.message) m = m.documentWithCaptionMessage.message;
  return m;
}

function extractText(m) {
  if (!m) return '';
  return (
    m.conversation ||
    m.extendedTextMessage?.text ||
    m.imageMessage?.caption ||
    m.videoMessage?.caption ||
    m.documentMessage?.caption ||
    ''
  );
}

async function refreshGroups() {
  if (!sock || status !== 'connected') return;
  try {
    const groups = await sock.groupFetchAllParticipating();
    let announceCount = 0;
    const communityByName = new Map();
    for (const [jid, meta] of Object.entries(groups || {})) {
      const isCommunity = Boolean(meta?.isCommunity);
      const isCommunityAnnounce = Boolean(meta?.isCommunityAnnounce);
      const linkedParent = String(meta?.linkedParent || '').trim();
      if (isCommunityAnnounce) announceCount++;
      recordChat(jid, meta?.subject || jid, { isCommunity, isCommunityAnnounce, linkedParent });
      if (isCommunity && meta?.subject) {
        const norm = normalizeChatName(meta.subject);
        if (norm.length >= 4) {
          if (!communityByName.has(norm)) communityByName.set(norm, []);
          communityByName.get(norm).push(jid);
        }
      }
    }
    // Cross-link any Community Announcements channel whose normalized name matches a parent Community
    // when WhatsApp omitted `linkedParent`.
    let nameLinked = 0;
    for (const [jid, meta] of Object.entries(groups || {})) {
      if (!meta?.isCommunityAnnounce || meta?.linkedParent || !meta?.subject) continue;
      const norm = normalizeChatName(meta.subject);
      const parents = communityByName.get(norm);
      if (parents && parents.length > 0) {
        for (const pJid of parents) {
          linkParentChild(pJid, jid);
          nameLinked++;
        }
      }
    }
    emitEvent('chats', getChats());
    addLog('info', 'wa', `Synced ${Object.keys(groups || {}).length} WhatsApp groups (${announceCount} community announcement channels${nameLinked ? `, ${nameLinked} linked by name` : ''})`);
  } catch (err) {
    addLog('warn', 'wa', `Could not fetch groups: ${err.message}`);
  }
}

export async function startWhatsApp() {
  if (sock) return;
  stopping = false;
  if (reconnectTimer) {
    clearTimeout(reconnectTimer);
    reconnectTimer = null;
  }

  setStatus('connecting', { error: null, qr: null });
  addLog('info', 'wa', 'Initializing receive-only Baileys session...');

  try {
    const { state, saveCreds } = await useMultiFileAuthState(AUTH_DIR);
    let version;
    try {
      ({ version } = await fetchLatestBaileysVersion());
    } catch {
      // fallback to bundled protocol version
    }

    const logger = pino({ level: 'silent' });
    sock = makeWASocket({
      ...(version ? { version } : {}),
      auth: state,
      logger,
      printQRInTerminal: false,
      markOnlineOnConnect: false, // stay passive / receive-only
      syncFullHistory: true,
      browser: ['WA Bridge', 'macOS', '15.0'],
    });

    sock.ev.on('creds.update', saveCreds);

    sock.ev.on('connection.update', async (update) => {
      const { connection, lastDisconnect, qr } = update;

      if (qr) {
        try {
          const dataUrl = await QRCode.toDataURL(qr, {
            width: 320,
            margin: 2,
            color: { dark: '#1d1d1f', light: '#ffffff' },
          });
          setStatus('qr', { qr: dataUrl, account: null, error: null });
          addLog('info', 'wa', 'QR code ready — scan from WhatsApp → Linked Devices');
        } catch (err) {
          addLog('error', 'wa', `QR render failed: ${err.message}`);
        }
      }

      if (connection === 'open') {
        const user = sock?.user || {};
        const acc = {
          id: user.id || '',
          phone: String(user.id || '').split(':')[0].split('@')[0],
          name: user.name || 'Linked Device',
        };
        setStatus('connected', { qr: null, account: acc, error: null });
        addLog('success', 'wa', `Connected as ${acc.name} (+${acc.phone}) — receive-only mode active`);
        setTimeout(() => refreshGroups(), 1500);
      }

      if (connection === 'close') {
        const code = lastDisconnect?.error?.output?.statusCode;
        const loggedOut = code === DisconnectReason.loggedOut;
        const message = lastDisconnect?.error?.message || `closed (code ${code || 'unknown'})`;
        sock = null;

        if (loggedOut) {
          addLog('warn', 'wa', 'Logged out from WhatsApp — clear session or scan a new QR code');
          setStatus('disconnected', { qr: null, account: null, error: 'Logged out — scan QR to reconnect' });
          return;
        }

        if (!stopping) {
          setStatus('connecting', { qr: null, error: message });
          addLog('warn', 'wa', `Connection lost (${message}) — reconnecting in 3s...`);
          reconnectTimer = setTimeout(() => {
            startWhatsApp().catch((e) => addLog('error', 'wa', e.message));
          }, 3000);
        } else {
          setStatus('disconnected', { qr: null, account: null, error: null });
        }
      }
    });

    sock.ev.on('chats.upsert', (list) => {
      let changed = false;
      for (const c of list || []) {
        if (recordChat(c.id, c.name || c.subject)) changed = true;
      }
      if (changed) scheduleChatsEmit();
    });

    sock.ev.on('messaging-history.set', ({ contacts }) => {
      let changed = false;
      for (const c of contacts || []) {
        recordContactName(c);
        if (recordChat(c.id, c.name || c.verifiedName || c.notify)) changed = true;
      }
      if ((contacts || []).length > 0) {
        addLog('info', 'wa', `Synced ${contacts.length} contacts from WhatsApp history (${contactNames.size} saved in cache)`);
      }
      if (changed) scheduleChatsEmit();
    });

    sock.ev.on('contacts.upsert', (list) => {
      let changed = false;
      for (const c of list || []) {
        recordContactName(c);
        if (recordChat(c.id, c.notify || c.name || c.verifiedName)) changed = true;
      }
      if (changed) scheduleChatsEmit();
    });

    sock.ev.on('contacts.update', (list) => {
      let changed = false;
      for (const c of list || []) {
        recordContactName(c);
        if (c.id && (c.name || c.verifiedName || c.notify)) {
          if (recordChat(c.id, c.name || c.verifiedName || c.notify)) changed = true;
        }
      }
      if (changed) scheduleChatsEmit();
    });

    sock.ev.on('messages.upsert', async ({ messages, type }) => {
      if (!loggedFirstUpsert) {
        loggedFirstUpsert = true;
        const first = (messages || [])[0];
        addLog('info', 'wa', `First messages.upsert seen: type=${type} count=${(messages || []).length} hasMessage=${Boolean(first?.message)} jid=${first?.key?.remoteJid || 'none'} stub=${first?.messageStubType ?? 'none'}`);
      }
      if (type !== 'notify' && type !== 'append') return;

      for (const msg of messages || []) {
        try {
          if (!msg?.message) {
            if (skippedEmptyCount < 5) {
              skippedEmptyCount++;
              addLog('warn', 'wa', `Skipped message with empty payload (jid=${msg?.key?.remoteJid || '?'}, stub=${msg?.messageStubType ?? 'none'})`);
            }
            continue;
          }
          const jid = msg.key?.remoteJid;
          if (!jid || jid === 'status@broadcast' || jid.endsWith('@broadcast')) continue;

          // Always record chat so user can easily add it in the Allowlist UI
          const chatChanged = recordChat(jid, msg.pushName && !jid.endsWith('@g.us') ? msg.pushName : undefined);

          // Enforce strict privacy allowlist first
          if (!isAllowed(jid)) {
            if (jid.endsWith('@g.us')) {
              const last = droppedGroupLog.get(jid) || 0;
              if (Date.now() - last > 30 * 60 * 1000) {
                droppedGroupLog.set(jid, Date.now());
                const cm = knownChats.get(jid);
                if (cm?.isCommunityAnnounce || cm?.isCommunity) {
                  addLog('info', 'wa', `Skipped non-allowlisted community chat "${cm.name}" (${jid}, announce=${Boolean(cm.isCommunityAnnounce)}, parent=${cm.linkedParent || 'none'})`);
                }
              }
            }
            if (chatChanged) scheduleChatsEmit();
            continue;
          }

          // Allow own messages inside explicitly allowlisted groups/chats (so testing/forwarding from the linked phone works)
          if (msg.key?.fromMe && !config.captureSelfInAllowlist) {
            continue;
          }

          const inner = unwrapMessage(msg.message);
          const chatMeta = knownChats.get(jid);
          const chatName = chatMeta?.name || jid.split('@')[0];

          const img = inner?.imageMessage;
          const vid = inner?.videoMessage;
          const text = extractText(inner);

          if (img || vid) {
            const isVideo = Boolean(vid);
            const mediaMsg = isVideo ? vid : img;
            const mime = (mediaMsg?.mimetype || (isVideo ? 'video/mp4' : 'image/jpeg')).split(';')[0].trim().toLowerCase();
            const ext = mime.includes('png') ? 'png' : mime.includes('webp') ? 'webp' : isVideo ? 'mp4' : 'jpg';
            const buffer = await downloadMediaMessage(
              msg,
              'buffer',
              {},
              { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
            );
            const hash = crypto.createHash('sha256').update(buffer).digest('hex');
            const fileName = `${Date.now()}-${hash.slice(0, 8)}.${ext}`;

            addMediaToBatch({
              chatJid: jid,
              chatName,
              senderName: resolveSenderLabel(msg),
              type: isVideo ? 'video' : 'image',
              mime,
              fileName,
              buffer,
              hash,
              caption: text,
            });
          } else if (text && text.trim()) {
            addTextToBatch({
              chatJid: jid,
              chatName,
              senderName: resolveSenderLabel(msg),
              text: text.trim(),
            });
          }
        } catch (err) {
          addLog('error', 'wa', `Message handling error: ${err.message}`);
        }
      }
    });
  } catch (err) {
    sock = null;
    setStatus('disconnected', { error: err.message });
    addLog('error', 'wa', `Failed to start Baileys: ${err.message}`);
  }
}

export async function resetWhatsAppSession() {
  stopping = true;
  if (reconnectTimer) {
    clearTimeout(reconnectTimer);
    reconnectTimer = null;
  }
  if (sock) {
    try {
      await sock.logout();
    } catch {
      try {
        sock.end();
      } catch {
        // ignore
      }
    }
    sock = null;
  }
  try {
    fs.rmSync(AUTH_DIR, { recursive: true, force: true });
    fs.mkdirSync(AUTH_DIR, { recursive: true });
  } catch {
    // ignore
  }
  setStatus('disconnected', { qr: null, account: null, error: null });
  addLog('warn', 'wa', 'Cleared linked-device auth state — generating fresh QR code...');
  return startWhatsApp();
}

export async function stopWhatsApp() {
  stopping = true;
  if (reconnectTimer) clearTimeout(reconnectTimer);
  if (sock) {
    try {
      sock.end();
    } catch {
      // ignore
    }
    sock = null;
  }
}
