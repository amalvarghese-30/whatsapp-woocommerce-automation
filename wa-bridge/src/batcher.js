import fs from 'node:fs';
import path from 'node:path';
import { config, DATA_DIR, MEDIA_DIR } from './config.js';
import { addLog, emitEvent } from './logger.js';
import { analyzeProduct } from './ai.js';
import { generateRef, pushBatchToCms, uploadMediaItem } from './cmsClient.js';
import { sendTelegramSummary, sendTelegramText } from './telegram.js';
import { lookupVendorTagByName } from './vendorDirectory.js';

const batches = new Map(); // chatJid -> batch
const lastSentByChat = new Map(); // chatJid -> { ref, chatName, rawText, analysis, imagesCount, videosCount, sentAt }
const PRODUCT_INDEX_FILE = path.join(DATA_DIR, 'product_index.json');
const TITLE_MATCH_WINDOW_MS = 48 * 60 * 60 * 1000; // 48 hours
const LATE_ATTACH_WINDOW_MS = 10 * 60 * 1000; // 10 minutes
const PRICE_HINT_RE = /(?:₹|rs\.?|inr|\/\-|\bprice\b|\bmrp\b|\brate\b)\s*[:=\-]?\s*\d{2,}/i;
const GREETING_POST_RE = /\b(happy new year|happy diwali|happy holi|merry christmas|eid mubarak|ramadan mubarak|jumma mubarak|happy independence day|happy republic day|good morning|good night|good evening|good afternoon|festival greetings|wishing you)\b/i;
const VENDOR_TAG_SENDER_RE = /\b([A-Z]{2,4}-\d{2,5})\b/gi;
const VENDOR_TAG_TEXT_RE = /\b([A-Z]{2,3}-\d{2,5})\b/gi;
const NON_VENDOR_PREFIXES = new Set([
  'MRP', 'RS', 'INR', 'USD', 'EUR', 'GBP', 'OFF', 'DIS', 'DISC', 'SIZE', 'SZ',
  'QTY', 'SET', 'BOX', 'COD', 'PC', 'PCS', 'PAIR', 'PACK', 'NO', 'SR', 'DAY',
  'DAYS', 'HR', 'HRS', 'MIN', 'SEC', 'MM', 'CM', 'KG', 'GM', 'GMS', 'ML', 'GB',
  'TB', 'MB', 'MAH', 'LED', 'LCD', 'USB', 'SKU', 'REF', 'ORD', 'ORDER', 'PIN',
  'TEL', 'PH', 'MOB', 'WH', 'WA', 'SHIP', 'RATE', 'COST', 'AMT', 'SALE', 'FLAT',
  'SAVE', 'BUY', 'GET', 'NEW', 'OLD', 'MAX', 'AVG', 'WT', 'LOT', 'AGE', 'PRO',
  'AIR', 'GEN', 'VER', 'MOD', 'CAT', 'TAG', 'ID', 'WIDTH', 'WIDE', 'HEIGHT',
  'HIGH', 'DEPTH', 'DEEP', 'LENGTH', 'LEN', 'WEIGHT', 'WAIST', 'CHEST', 'STRAP',
  'DIAL', 'CASE', 'BAND', 'SOLE', 'HEEL', 'NECK', 'SEAT', 'DROP', 'MODEL',
  'STYLE', 'GRADE', 'COLOR', 'ITEM', 'CODE', 'PART', 'STOCK', 'GSM', 'SPF',
  'UV', 'IP', 'BT', 'HD', 'FHD', 'QHD', 'UHD', 'FPS', 'RPM', 'DPI', 'VOL',
  'LTR', 'MTR', 'INCH', 'TEMP', 'VOLT', 'WATT', 'AMP', 'HZ', 'RAM', 'ROM',
  'SIM', 'MP', 'BOX', 'BAG', 'TOP', 'CAP', 'MAP', 'APP', 'API', 'WEB', 'URL',
]);
const TITLE_STOPWORDS = new Set(['the', 'and', 'for', 'with', 'new', 'watch', 'set', 'pack', 'only', 'available', 'stock', 'live', 'video', 'same', 'best', 'quality', 'premium']);

function extractVendorTag(value, { strict = false } = {}) {
  const str = String(value || '');
  const re = strict ? VENDOR_TAG_TEXT_RE : VENDOR_TAG_SENDER_RE;
  re.lastIndex = 0;
  let m;
  while ((m = re.exec(str)) !== null) {
    const code = m[1].toUpperCase();
    const prefix = code.split('-')[0];
    if (!NON_VENDOR_PREFIXES.has(prefix)) {
      return code;
    }
  }
  return '';
}
const history = []; // recent completed submissions

function loadProductIndex() {
  try {
    if (!fs.existsSync(PRODUCT_INDEX_FILE)) return [];
    const list = JSON.parse(fs.readFileSync(PRODUCT_INDEX_FILE, 'utf8'));
    if (!Array.isArray(list)) return [];
    const cutoff = Date.now() - TITLE_MATCH_WINDOW_MS;
    return list.filter((item) => item && item.ref && item.title && (item.sentAt || 0) >= cutoff);
  } catch {
    return [];
  }
}

let productIndex = loadProductIndex();

function saveProductIndex() {
  try {
    const cutoff = Date.now() - TITLE_MATCH_WINDOW_MS;
    productIndex = productIndex.filter((item) => (item.sentAt || 0) >= cutoff).slice(-200);
    const tmp = `${PRODUCT_INDEX_FILE}.tmp`;
    fs.writeFileSync(tmp, JSON.stringify(productIndex, null, 2));
    fs.renameSync(tmp, PRODUCT_INDEX_FILE);
  } catch {
    // non-fatal
  }
}

function normalizeTitle(str) {
  return String(str || '')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}\s]/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function titleTokens(str) {
  return normalizeTitle(str)
    .split(' ')
    .filter((w) => w.length >= 2 && !TITLE_STOPWORDS.has(w));
}

function findMatchingProductByTitle(title, excludeRef = '') {
  const norm = normalizeTitle(title);
  if (!norm || norm === 'new product' || norm === 'unknown product' || norm.length < 6) {
    return null;
  }
  const tokens = titleTokens(title);
  const cutoff = Date.now() - TITLE_MATCH_WINDOW_MS;

  // Search newest first
  for (let i = productIndex.length - 1; i >= 0; i--) {
    const entry = productIndex[i];
    if (!entry || entry.ref === excludeRef || (entry.sentAt || 0) < cutoff) continue;
    const entryNorm = normalizeTitle(entry.title);
    if (!entryNorm) continue;
    if (entryNorm === norm) return entry;

    const entryTokens = titleTokens(entry.title);
    if (tokens.length < 3 || entryTokens.length < 3) continue;
    const setA = new Set(tokens);
    const setB = new Set(entryTokens);
    let overlap = 0;
    for (const t of setA) {
      if (setB.has(t)) overlap++;
    }
    const minLen = Math.min(setA.size, setB.size);
    const unionLen = setA.size + setB.size - overlap;
    // Strong overlap: either >= 75% Jaccard OR the shorter title is fully contained (>= 85%)
    if (unionLen > 0 && (overlap / unionLen >= 0.72 || overlap / minLen >= 0.85)) {
      return entry;
    }
  }
  return null;
}

function upsertProductIndex(entry) {
  const existingIdx = productIndex.findIndex((p) => p.ref === entry.ref);
  if (existingIdx >= 0) {
    productIndex[existingIdx] = { ...productIndex[existingIdx], ...entry, sentAt: Date.now() };
  } else {
    productIndex.push({ ...entry, sentAt: Date.now() });
  }
  saveProductIndex();
}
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
    sawTextAfterMedia: false,
    senderName: '',
    vendorTag: '',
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
  const hasImages = b.media.some((m) => m.type === 'image');
  const hasRealText = b.texts.some((t) => String(t || '').trim().length >= 20 || PRICE_HINT_RE.test(String(t || '')));
  // Give photo-only albums extra time (min 90s) for the supplier's caption/price to arrive before flushing.
  const delaySec = hasImages && !hasRealText ? Math.max(config.batchWindowSeconds, 90) : config.batchWindowSeconds;
  b.flushAt = Date.now() + delaySec * 1000;
  b.timer = setTimeout(() => {
    flushBatch(b.chatJid).catch((err) => {
      addLog('error', 'batch', `Auto-flush failed for #${b.ref}: ${err.message}`);
    });
  }, delaySec * 1000);
}

export function addTextToBatch({ chatJid, chatName, senderName = '', text }) {
  const cleaned = String(text || '').trim();
  if (!cleaned) return;
  const b = ensureBatch(chatJid, chatName);
  if (senderName && !b.senderName) b.senderName = senderName;
  if (!b.vendorTag) {
    b.vendorTag = extractVendorTag(senderName) || lookupVendorTagByName(senderName) || lookupVendorTagByName(b.chatName);
  }
  b.texts.push(cleaned);
  if (b.media.some((m) => m.type === 'image') && (cleaned.length >= 60 || PRICE_HINT_RE.test(cleaned))) {
    b.sawTextAfterMedia = true;
  }
  b.updatedAt = Date.now();
  persistBatchMeta(b);
  scheduleFlush(b);
  addLog('info', 'batch', `[#${b.ref}] Captured text (${cleaned.length} chars) from "${b.chatName}"`);
  broadcast();
}

export function addMediaToBatch({ chatJid, chatName, senderName = '', type, mime, fileName, buffer, hash, caption }) {
  // Rule 1: If the current batch already has images + a standalone description/price text
  // arrived after them (with at least a 4s pause so multi-photo albums never split mid-album),
  // and a NEW image arrives, flush the previous product immediately and start a fresh batch.
  const existing = batches.get(chatJid);
  if (
    existing &&
    !existing.processing &&
    type === 'image' &&
    existing.sawTextAfterMedia &&
    existing.media.some((m) => m.type === 'image') &&
    Date.now() - existing.updatedAt >= 4000
  ) {
    addLog('info', 'batch', `[#${existing.ref}] New product image detected — splitting & flushing previous batch`);
    void flushBatch(chatJid);
  }

  const b = ensureBatch(chatJid, chatName);
  if (senderName && !b.senderName) b.senderName = senderName;
  if (!b.vendorTag) {
    b.vendorTag = extractVendorTag(senderName) || lookupVendorTagByName(senderName) || lookupVendorTagByName(b.chatName);
  }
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
    hash: hash || '',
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

    // Skip obvious festival/greeting posts with no price so they never publish as products
    if (rawText.trim() && !PRICE_HINT_RE.test(rawText) && GREETING_POST_RE.test(rawText)) {
      addLog('info', 'batch', `Skipped greeting/festival post #${b.ref} from "${b.chatName}"`);
      record.status = 'SKIPPED_GREETING';
      history.unshift(record);
      if (history.length > MAX_HISTORY) history.pop();
      if (batches.get(chatJid) === b) batches.delete(chatJid);
      try {
        fs.rmSync(b.dir, { recursive: true, force: true });
      } catch {
        // ignore cleanup errors
      }
      broadcast();
      return record;
    }

    // Pre-run AI when we have text so title-based matching works even hours later or across groups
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

    // Rule 2: Match by same/similar product title within 48h (even across groups),
    // OR attach late 0-image follow-up to the last product in this group within 10 min,
    // OR attach a delayed caption/price/collage batch back onto a recent untitled "New Product" in this group within 10 min.
    const titleMatch = findMatchingProductByTitle(analysis.title);
    const prev = lastSentByChat.get(chatJid);
    const prevTitleNorm = normalizeTitle(prev?.title || '');
    const prevIsUntitled = !prevTitleNorm || prevTitleNorm === 'new product' || prevTitleNorm === 'unknown product';
    const currHasDetails = Boolean(analysis.mrp || (rawText.trim().length >= 40 && normalizeTitle(analysis.title) !== 'new product'));
    const timeFollowUp =
      prev &&
      prev.imagesCount > 0 &&
      Date.now() - prev.sentAt <= LATE_ATTACH_WINDOW_MS &&
      (imagesCount === 0 || (prevIsUntitled && currHasDetails && imagesCount <= 2))
        ? prev
        : null;
    const targetProduct = titleMatch || timeFollowUp;

    if (targetProduct && config.cmsUrl && config.cmsToken) {
      const targetHashes = new Set(Array.isArray(targetProduct.seenHashes) ? targetProduct.seenHashes : []);
      let attachedImg = 0;
      let attachedVid = 0;
      let skippedDup = 0;
      let skippedPublished = false;
      for (let i = 0; i < b.media.length; i++) {
        const item = b.media[i];
        if (item.hash && targetHashes.has(item.hash)) {
          skippedDup++;
          continue;
        }
        try {
          await uploadMediaItem(targetProduct.ref, item, (targetProduct.imagesCount || 0) + (targetProduct.videosCount || 0) + i, { allowUpdate: true });
          if (item.hash) targetHashes.add(item.hash);
          if (item.type === 'video') attachedVid++;
          else attachedImg++;
        } catch (err) {
          if (/409|published submissions cannot accept/i.test(err.message)) {
            skippedPublished = true;
          } else {
            addLog('warn', 'cms', `Update media attach failed for #${targetProduct.ref}: ${err.message}`);
          }
        }
      }
      targetProduct.seenHashes = Array.from(targetHashes).slice(-100);
      targetProduct.imagesCount = (targetProduct.imagesCount || 0) + attachedImg;
      targetProduct.videosCount = (targetProduct.videosCount || 0) + attachedVid;
      targetProduct.sentAt = Date.now();

      const mergeVendorTag = String(
        config.vendorTags?.[b.chatJid] ||
          b.vendorTag ||
          targetProduct.analysis?.retailer_tag ||
          extractVendorTag(b.senderName) ||
          lookupVendorTagByName(b.senderName) ||
          lookupVendorTagByName(b.chatName) ||
          ''
      ).trim();

      let updatedInfo = false;
      if (rawText.trim()) {
        const mergedText = [targetProduct.rawText, rawText].filter(Boolean).join('\n\n');
        const reAnalysis = await analyzeProduct({
          rawText: mergedText,
          mediaCount: (targetProduct.imagesCount || 0) + (targetProduct.videosCount || 0),
        });
        const mergedTags = Array.isArray(reAnalysis.tags) && reAnalysis.tags.length
          ? [...reAnalysis.tags]
          : Array.isArray(targetProduct.analysis?.tags)
            ? [...targetProduct.analysis.tags]
            : [];
        if (mergeVendorTag) {
          const hasTag = mergedTags.some((t) => String(t).trim().toLowerCase() === mergeVendorTag.toLowerCase());
          if (!hasTag) mergedTags.unshift(mergeVendorTag);
          reAnalysis.retailer_tag = mergeVendorTag;
        }
        reAnalysis.tags = mergedTags;
        // Prefer the newly supplied price if the update explicitly contains one; otherwise keep the existing price.
        const nextPrice = analysis.mrp || reAnalysis.mrp || targetProduct.analysis?.mrp || '';
        const patch = {
          ref: targetProduct.ref,
          title: reAnalysis.title || targetProduct.title,
          description: reAnalysis.description || targetProduct.analysis?.description || '',
          short_description: reAnalysis.short_description || targetProduct.analysis?.short_description || '',
          ai_tags: mergedTags,
          ...(mergeVendorTag ? { retailer_tag: mergeVendorTag } : {}),
          category_id: Number(reAnalysis.category_id || targetProduct.analysis?.category_id || 0),
          category_label: reAnalysis.category_label || reAnalysis.category || targetProduct.analysis?.category_label || '',
          audience: reAnalysis.audience || targetProduct.analysis?.audience || 'unknown',
          mrp: nextPrice,
          base_price: nextPrice,
          raw_text: mergedText,
          analysis: reAnalysis,
        };
        try {
          const r = await fetch(`${config.cmsUrl}/wp-json/wa-cms/v1/intake`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'X-WA-CMS-TOKEN': config.cmsToken,
            },
            body: JSON.stringify(patch),
            signal: AbortSignal.timeout(30000),
          });
          if (r.ok) {
            targetProduct.rawText = mergedText;
            targetProduct.analysis = reAnalysis;
            targetProduct.title = patch.title;
            updatedInfo = true;
          }
        } catch (err) {
          addLog('warn', 'cms', `Update text merge failed for #${targetProduct.ref}: ${err.message}`);
        }
      }

      let queuedRepublish = false;
      if (attachedImg > 0 || attachedVid > 0 || updatedInfo) {
        try {
          const fin = await fetch(`${config.cmsUrl}/wp-json/wa-cms/v1/intake/${targetProduct.ref}/finalize`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'X-WA-CMS-TOKEN': config.cmsToken,
            },
            body: JSON.stringify({ force_republish: true }),
            signal: AbortSignal.timeout(20000),
          });
          const finJson = await fin.json().catch(() => ({}));
          if (fin.ok && finJson.queued) {
            queuedRepublish = true;
          }
        } catch (err) {
          addLog('warn', 'cms', `Auto-republish trigger failed for #${targetProduct.ref}: ${err.message}`);
        }
      }

      upsertProductIndex(targetProduct);
      const matchReason = titleMatch ? 'title match' : 'follow-up';
      addLog(
        'success',
        'batch',
        `Updated existing #${targetProduct.ref} (${matchReason}: +${attachedImg} img, +${attachedVid} vid, dup=${skippedDup}, infoUpdated=${updatedInfo}, republish=${queuedRepublish})`
      );
      const parts = [];
      if (attachedImg > 0) parts.push(`+${attachedImg} image${attachedImg === 1 ? '' : 's'}`);
      if (attachedVid > 0) parts.push(`+${attachedVid} video${attachedVid === 1 ? '' : 's'}`);
      if (updatedInfo) parts.push(analysis.mrp ? `updated info & price (₹${analysis.mrp})` : 'updated info/description');
      if (queuedRepublish) parts.push('auto-republish queued');
      if (skippedPublished) parts.push('note: upload updated Rest.php on sharpestbest.com to attach new media to already-published products');
      if (parts.length > 0) {
        const tagLine = mergeVendorTag ? `\n*Vendor Tag:* \`${mergeVendorTag}\`` : '';
        void sendTelegramText(`🔄 *Updated Existing Product · Ref \`#${targetProduct.ref}\`*${tagLine}\n${b.chatName}: ${parts.join(' · ')}`);
      }

      record.status = 'MERGED_TO_' + targetProduct.ref;
      record.title = targetProduct.title || analysis.title;
      history.unshift(record);
      if (history.length > MAX_HISTORY) history.pop();
      if (batches.get(chatJid) === b) batches.delete(chatJid);
      try {
        fs.rmSync(b.dir, { recursive: true, force: true });
      } catch {
        // ignore cleanup errors
      }
      broadcast();
      return record;
    }

    let cmsResult = null;
    const retailerTag = String(
      config.vendorTags?.[b.chatJid] ||
        b.vendorTag ||
        extractVendorTag(b.senderName) ||
        lookupVendorTagByName(b.senderName) ||
        lookupVendorTagByName(b.chatName) ||
        ''
    ).trim();
    // Always include the seller/vendor tag inside WooCommerce product tags too (e.g. WTH-065)
    if (retailerTag) {
      const existingTags = Array.isArray(analysis.tags) ? analysis.tags : [];
      const hasTag = existingTags.some((t) => String(t).trim().toLowerCase() === retailerTag.toLowerCase());
      if (!hasTag) {
        analysis.tags = [retailerTag, ...existingTags];
      }
      analysis.retailer_tag = retailerTag;
    }
    // Only hold 0-image batches (WooCommerce requires at least one photo).
    // Products with images but no description/price/title still auto-publish so they can be edited live on the site.
    const holdForReview = imagesCount === 0;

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
        addLog('warn', 'batch', `Held #${b.ref} in WA CMS (not auto-published): no image attached (text/video-only)`);
      }
    } else {
      record.status = 'STAGED_ONLY';
      addLog('warn', 'cms', `Ref #${b.ref} analyzed, but CMS_TOKEN is empty — skipped CMS upload`);
    }

    if (imagesCount > 0 && cmsResult?.ref) {
      const idxEntry = {
        ref: cmsResult.ref,
        chatName: b.chatName,
        title: analysis.title,
        rawText,
        analysis,
        imagesCount,
        videosCount,
        seenHashes: Array.from(b.seenHashes || []).slice(-100),
        sentAt: Date.now(),
      };
      lastSentByChat.set(chatJid, idxEntry);
      upsertProductIndex(idxEntry);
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
