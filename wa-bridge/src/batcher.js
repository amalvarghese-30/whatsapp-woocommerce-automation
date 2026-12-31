import fs from 'node:fs';
import path from 'node:path';
import { config, MEDIA_DIR } from './config.js';
import { addLog, emitEvent } from './logger.js';
import { analyzeProduct } from './ai.js';
import { generateRef, pushBatchToCms } from './cmsClient.js';
import { sendTelegramSummary, sendTelegramText } from './telegram.js';

const batches = new Map(); // chatJid -> batch
const history = []; // recent completed submissions
const MAX_HISTORY = 30;
const flushQueue = []; // FIFO queue of batches waiting for a flush slot
let activeFlushes = 0;

function persistBatchMeta(b) {
  try {
    const metaPath = path.join(b.dir, 'meta.json');
    const tmp = `${metaPath}.tmp`;
    fs.writeFileSync(
      tmp,
      JSON.stringify({
        ref: b.ref,
        chatJid: b.chatJid,
        chatName: b.chatName,
        texts: b.texts,
        media: b.media.map((m) => ({ type: m.type, name: m.name, mime: m.mime, size: m.size })),
        seenHashes: Array.from(b.seenHashes),
        createdAt: b.createdAt,
        updatedAt: b.updatedAt,
      })
    );
    fs.renameSync(tmp, metaPath);
  } catch {
    // non-fatal
  }
}

export function recoverPendingBatches() {
  let dirs = [];
  try {
    dirs = fs.readdirSync(MEDIA_DIR, { withFileTypes: true }).filter((d) => d.isDirectory());
  } catch {
    return;
  }
  let recovered = 0;
  for (const d of dirs) {
    const dir = path.join(MEDIA_DIR, d.name);
    const metaPath = path.join(dir, 'meta.json');
    if (!fs.existsSync(metaPath)) continue;
    try {
      const meta = JSON.parse(fs.readFileSync(metaPath, 'utf8'));
      const media = (meta.media || [])
        .map((m) => ({ ...m, filePath: path.join(dir, m.name) }))
        .filter((m) => fs.existsSync(m.filePath));
      if (!meta.chatJid || (media.length === 0 && (!meta.texts || meta.texts.length === 0))) {
        fs.rmSync(dir, { recursive: true, force: true });
        continue;
      }
      const b = {
        id: meta.ref || d.name,
        ref: meta.ref || d.name,
        dir,
        chatJid: meta.chatJid,
        chatName: meta.chatName || meta.chatJid,
        texts: Array.isArray(meta.texts) ? meta.texts : [],
        media,
        seenHashes: new Set(Array.isArray(meta.seenHashes) ? meta.seenHashes : []),
        createdAt: meta.createdAt || Date.now(),
        updatedAt: meta.updatedAt || Date.now(),
        flushAt: Date.now() + 5000,
        timer: null,
        processing: false,
      };
      batches.set(b.chatJid, b);
      b.timer = setTimeout(() => {
        flushBatch(b.chatJid).catch((err) => {
          addLog('error', 'batch', `Recovered flush failed for #${b.ref}: ${err.message}`);
        });
      }, 5000);
      recovered++;
    } catch {
      // skip corrupt meta
    }
  }
  if (recovered > 0) {
    addLog('info', 'batch', `Recovered ${recovered} pending product batch(es) from disk`);
    broadcast();
  }
}

function snapshot() {
  const active = [];
  for (const b of batches.values()) {
    active.push({
      id: b.id,
      ref: b.ref,
      chatJid: b.chatJid,
      chatName: b.chatName,
      imagesCount: b.media.filter((m) => m.type === 'image').length,
      videosCount: b.media.filter((m) => m.type === 'video').length,
      textCount: b.texts.length,
      previewText: b.texts.join(' ').slice(0, 140),
      createdAt: b.createdAt,
      updatedAt: b.updatedAt,
      flushAt: b.flushAt,
      processing: b.processing,
    });
  }
  return { active, history };
}

export function getBatchState() {
  return snapshot();
}

function broadcast() {
  emitEvent('batches', snapshot());
}

function ensureBatch(chatJid, chatName) {
  let b = batches.get(chatJid);
  if (b && !b.processing) {
    if (chatName && !b.chatName) b.chatName = chatName;
    return b;
  }
  const ref = generateRef();
  const dir = path.join(MEDIA_DIR, ref);
  fs.mkdirSync(dir, { recursive: true });
  b = {
    id: ref,
    ref,
    dir,
    chatJid,
    chatName: chatName || chatJid,
    texts: [],
    media: [], // { type, name, mime, filePath, size }
    seenHashes: new Set(),
    createdAt: Date.now(),
    updatedAt: Date.now(),
    flushAt: Date.now() + config.batchWindowSeconds * 1000,
    timer: null,
    processing: false,
  };
  batches.set(chatJid, b);
  addLog('info', 'batch', `Opened batch #${ref} for "${b.chatName}"`);
  return b;
}

function scheduleFlush(b) {
  if (b.timer) clearTimeout(b.timer);
  b.flushAt = Date.now() + config.batchWindowSeconds * 1000;
  b.timer = setTimeout(() => {
    flushBatch(b.chatJid).catch((err) => {
      addLog('error', 'batch', `Auto-flush failed for #${b.ref}: ${err.message}`);
    });
  }, config.batchWindowSeconds * 1000);
}

export function addTextToBatch({ chatJid, chatName, text }) {
  const cleaned = String(text || '').trim();
  if (!cleaned) return;
  const b = ensureBatch(chatJid, chatName);
  b.texts.push(cleaned);
  b.updatedAt = Date.now();
  persistBatchMeta(b);
  scheduleFlush(b);
  addLog('info', 'batch', `[#${b.ref}] Captured text (${cleaned.length} chars) from "${b.chatName}"`);
  broadcast();
}

export function addMediaToBatch({ chatJid, chatName, type, mime, fileName, buffer, hash, caption }) {
  const b = ensureBatch(chatJid, chatName);
  if (hash && b.seenHashes.has(hash)) {
    addLog('info', 'batch', `[#${b.ref}] Skipped duplicate ${type} (${fileName})`);
    return;
  }
  if (hash) b.seenHashes.add(hash);

  const safeName = fileName.replace(/[^a-zA-Z0-9._-]/g, '_');
  const filePath = path.join(b.dir, safeName);
  fs.writeFileSync(filePath, buffer);
  b.media.push({
    type,
    name: safeName,
    mime,
    filePath,
    size: buffer.length,
  });
  if (caption && String(caption).trim()) {
    b.texts.push(String(caption).trim());
  }
  b.updatedAt = Date.now();
  persistBatchMeta(b);
  scheduleFlush(b);
  addLog('info', 'batch', `[#${b.ref}] Staged ${type} (${(buffer.length / 1024).toFixed(0)} KB) · total ${b.media.length} files`);
  broadcast();
}

export function discardBatch(chatJid) {
  const b = batches.get(chatJid);
  if (!b) return false;
  if (b.timer) clearTimeout(b.timer);
  batches.delete(chatJid);
  try {
    fs.rmSync(b.dir, { recursive: true, force: true });
  } catch {
    // ignore cleanup errors
  }
  addLog('warn', 'batch', `Discarded batch #${b.ref} ("${b.chatName}")`);
  broadcast();
  return true;
}

export function flushBatch(chatJid) {
  const b = batches.get(chatJid);
  if (!b || b.processing) return Promise.resolve(null);
  if (b.timer) clearTimeout(b.timer);
  b.timer = null;

  if (b.media.length === 0 && b.texts.length === 0) {
    batches.delete(chatJid);
    broadcast();
    return Promise.resolve(null);
  }

  b.processing = true;
  broadcast();

  return new Promise((resolve) => {
    flushQueue.push({ chatJid, b, resolve });
    if (flushQueue.length > 1 || activeFlushes >= config.maxConcurrentFlushes) {
      addLog('info', 'batch', `Queued #${b.ref} (active=${activeFlushes}/${config.maxConcurrentFlushes}, waiting=${flushQueue.length})`);
    }
    drainFlushQueue();
  });
}

function drainFlushQueue() {
  while (activeFlushes < config.maxConcurrentFlushes && flushQueue.length > 0) {
    const job = flushQueue.shift();
    activeFlushes++;
    executeFlush(job.chatJid, job.b)
      .then(job.resolve)
      .catch(() => job.resolve(null))
      .finally(() => {
        activeFlushes--;
        drainFlushQueue();
      });
  }
}

async function executeFlush(chatJid, b) {
  const rawText = b.texts.join('\n\n');
  const imagesCount = b.media.filter((m) => m.type === 'image').length;
  const videosCount = b.media.filter((m) => m.type === 'video').length;
  const firstImage = b.media.find((m) => m.type === 'image');

  const record = {
    ref: b.ref,
    chatName: b.chatName,
    chatJid: b.chatJid,
    imagesCount,
    videosCount,
    title: '',
    mrp: '',
    status: 'PROCESSING',
    error: '',
    ts: new Date().toISOString(),
  };

  try {
    addLog('info', 'batch', `Flushing #${b.ref} (${imagesCount} img, ${videosCount} vid, ${b.texts.length} text)`);
    const analysis = rawText.trim()
      ? await analyzeProduct({ rawText, mediaCount: b.media.length })
      : {
          title: 'New Product',
          short_description: '',
          description: '',
          category: '',
          audience: 'unknown',
          mrp: '',
          base_price: '',
          sale_price: '',
          tags: [],
          attributes: [],
          _source: 'no_caption',
        };
    record.title = analysis.title;
    record.mrp = analysis.mrp;

    let cmsResult = null;
    const retailerTag = String(config.vendorTags?.[b.chatJid] || '').trim();
    const titleLower = String(analysis.title || '').trim().toLowerCase();
    const isBlankProduct =
      imagesCount > 0 &&
      (titleLower === '' || titleLower === 'unknown product' || titleLower === 'new product') &&
      !analysis.mrp &&
      rawText.trim().length < 25;
    const holdForReview = imagesCount === 0 || isBlankProduct;

    if (config.cmsUrl && config.cmsToken) {
      const shouldFinalize = !holdForReview && config.autoPublishFinalize && !config.requireTelegramApproval;
      cmsResult = await pushBatchToCms({
        ref: b.ref,
        sender: b.chatJid.split('@')[0],
        rawText,
        analysis,
        mediaItems: b.media,
        retailerTag,
        finalize: shouldFinalize,
      });
      record.status = cmsResult.finalize?.status || (holdForReview ? 'NEEDS_REVIEW' : config.requireTelegramApproval ? 'AWAITING_TELEGRAM' : 'CMS_NEW');
      if (holdForReview) {
        const reason = imagesCount === 0 ? 'no image attached (text/video-only)' : 'missing title/price/description';
        addLog('warn', 'batch', `Held #${b.ref} in WA CMS (not auto-published): ${reason}`);
      }
    } else {
      record.status = 'STAGED_ONLY';
      addLog('warn', 'cms', `Ref #${b.ref} analyzed, but CMS_TOKEN is empty — skipped CMS upload`);
    }

    // Fire Telegram alert asynchronously (rate-limited queue reads photo bytes immediately)
    void sendTelegramSummary({
      ref: b.ref,
      chatName: b.chatName,
      analysis,
      imagesCount,
      videosCount,
      cmsResult,
      requireApproval: config.requireTelegramApproval || holdForReview,
      thumbPath: firstImage?.filePath || null,
    });

    history.unshift(record);
    if (history.length > MAX_HISTORY) history.pop();
    if (batches.get(chatJid) === b) {
      batches.delete(chatJid);
    }
    try {
      fs.rmSync(b.dir, { recursive: true, force: true });
    } catch {
      // ignore cleanup errors
    }
    broadcast();
    return record;
  } catch (err) {
    record.status = 'FAILED';
    record.error = err.message;
    history.unshift(record);
    if (history.length > MAX_HISTORY) history.pop();
    if (batches.get(chatJid) === b) {
      batches.delete(chatJid);
    }
    addLog('error', 'batch', `Failed #${b.ref}: ${err.message}`);
    void sendTelegramText(`⚠️ *Bridge Error* · Ref \`#${b.ref}\`\n${err.message}`);
    broadcast();
    return record;
  }
}

export async function handleTelegramAction(action, ref) {
  if (action === 'approve') {
    if (!config.cmsUrl || !config.cmsToken) {
      await sendTelegramText(`⚠️ CMS is not configured for \`#${ref}\`.`);
      return;
    }
    try {
      const res = await fetch(`${config.cmsUrl}/wp-json/wa-cms/v1/intake/${ref.toUpperCase()}/finalize`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-WA-CMS-TOKEN': config.cmsToken,
        },
        body: '{}',
        signal: AbortSignal.timeout(20000),
      });
      const json = await res.json().catch(() => ({}));
      addLog('success', 'tg', `Telegram approved #${ref} -> status=${json.status || res.status}`);
      await sendTelegramText(`🚀 *Queued for Publish* · Ref \`#${ref}\`\nStatus: \`${json.status || 'PROCESSING'}\``);
    } catch (err) {
      addLog('error', 'tg', `Telegram approve failed for #${ref}: ${err.message}`);
      await sendTelegramText(`⚠️ Could not publish \`#${ref}\`: ${err.message}`);
    }
  } else if (action === 'skip') {
    addLog('info', 'tg', `Telegram skipped #${ref}`);
  }
}
