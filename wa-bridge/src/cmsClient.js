import crypto from 'node:crypto';
import fs from 'node:fs';
import { config } from './config.js';
import { addLog } from './logger.js';

const BASE64_CHUNK_CHARS = 1200000; // 1.2M base64 chars (~900 KB binary, well under Rest.php's 2.5M char limit)
const DIRECT_LIMIT_BYTES = 6 * 1024 * 1024; // 6 MB binary goes direct; larger uses /media-chunk
const CATEGORY_CACHE_TTL_MS = 10 * 60 * 1000;

let categoryCache = { fetchedAt: 0, cmsUrl: '', items: [] };

function sha256(input) {
  return crypto.createHash('sha256').update(input).digest('hex');
}

function cmsEndpoint(route) {
  return `${config.cmsUrl}/wp-json/wa-cms/v1${route}`;
}

async function postJson(route, body, attempt = 1) {
  const url = cmsEndpoint(route);
  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-WA-CMS-TOKEN': config.cmsToken,
      },
      body: JSON.stringify(body),
      signal: AbortSignal.timeout(60000),
    });

    const text = await res.text();
    let json = {};
    try {
      json = JSON.parse(text);
    } catch {
      json = { ok: false, error: text.slice(0, 200) };
    }

    if ((res.status === 502 || res.status === 503 || res.status === 504 || res.status === 500) && attempt < 3) {
      await new Promise((r) => setTimeout(r, 700 * attempt));
      return postJson(route, body, attempt + 1);
    }
    if (!res.ok) {
      throw new Error(`CMS ${route} HTTP ${res.status}: ${json.error || 'request failed'}`);
    }
    return json;
  } catch (err) {
    if (attempt < 3 && (err.name === 'TimeoutError' || /fetch failed/i.test(err.message))) {
      await new Promise((r) => setTimeout(r, 700 * attempt));
      return postJson(route, body, attempt + 1);
    }
    throw err;
  }
}

export function generateRef() {
  return crypto.randomBytes(4).toString('hex').toUpperCase();
}

function decodeHtmlEntities(str) {
  return String(str || '')
    .replace(/&amp;/g, '&')
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/&#8217;/g, "'")
    .replace(/&#8216;/g, "'")
    .replace(/&#8211;/g, '-')
    .replace(/&#8212;/g, '-')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .trim();
}

export async function fetchCategories({ force = false } = {}) {
  const cmsUrl = String(config.cmsUrl || '').replace(/\/+$/, '');
  if (!cmsUrl) return [];

  if (
    !force &&
    categoryCache.cmsUrl === cmsUrl &&
    categoryCache.items.length > 0 &&
    Date.now() - categoryCache.fetchedAt < CATEGORY_CACHE_TTL_MS
  ) {
    return categoryCache.items;
  }

  try {
    const raw = [];
    for (let page = 1; page <= 10; page++) {
      const url = `${cmsUrl}/wp-json/wc/store/v1/products/categories?per_page=100&page=${page}`;
      const res = await fetch(url, { signal: AbortSignal.timeout(25000) });
      if (!res.ok) break;
      const batch = await res.json();
      if (!Array.isArray(batch) || batch.length === 0) break;
      raw.push(...batch);
      if (batch.length < 100) break;
    }

    const byId = new Map();
    for (const cat of raw) {
      const id = Number(cat?.id || 0);
      const name = decodeHtmlEntities(cat?.name || '');
      const parent = Number(cat?.parent || 0);
      if (id > 0 && name) {
        byId.set(id, { id, name, parent });
      }
    }

    const buildPath = (cat) => {
      const parts = [cat.name];
      const seen = new Set([cat.id]);
      let parentId = cat.parent;
      while (parentId > 0 && byId.has(parentId) && !seen.has(parentId)) {
        seen.add(parentId);
        const parentCat = byId.get(parentId);
        parts.unshift(parentCat.name);
        parentId = parentCat.parent;
      }
      return parts.join(' > ');
    };

    const items = [];
    for (const cat of byId.values()) {
      const path = buildPath(cat);
      if (/^uncategorized$/i.test(cat.name)) continue;
      items.push({ id: cat.id, name: cat.name, parent: cat.parent, path });
    }
    items.sort((a, b) => a.path.localeCompare(b.path));

    if (items.length > 0) {
      categoryCache = { fetchedAt: Date.now(), cmsUrl, items };
    }
    return items;
  } catch (err) {
    addLog('warn', 'cms', `Failed to fetch store categories: ${err.message}`);
    return categoryCache.cmsUrl === cmsUrl ? categoryCache.items : [];
  }
}

export async function uploadMediaItem(ref, item, sortOrder, { allowUpdate = false } = {}) {
  const binary = fs.readFileSync(item.filePath);
  const base64 = binary.toString('base64');
  const checksum = sha256(base64); // Rest.php verifies hash('sha256', $base64)

  if (binary.length <= DIRECT_LIMIT_BYTES) {
    return postJson(`/intake/${ref}/media`, {
      type: item.type,
      name: item.name,
      mime: item.mime,
      base64,
      checksum,
      sort_order: sortOrder,
      is_primary: sortOrder === 0 && item.type === 'image' ? 1 : 0,
      include_in_product: true,
      ...(allowUpdate ? { allow_update: true } : {}),
    });
  }

  // Chunked upload for large videos/images: slice full base64 string directly so
  // intermediate chunks never contain padding (`=`) and reassembled SHA-256 matches exactly.
  const uploadId = sha256(`${ref}:${item.name}:${checksum}`);
  const chunks = [];
  for (let offset = 0; offset < base64.length; offset += BASE64_CHUNK_CHARS) {
    chunks.push(base64.slice(offset, offset + BASE64_CHUNK_CHARS));
  }

  let lastResp = null;
  for (let i = 0; i < chunks.length; i++) {
    const chunkBase64 = chunks[i];
    const isLast = i === chunks.length - 1;
    lastResp = await postJson(`/intake/${ref}/media-chunk`, {
      upload_id: uploadId,
      chunk_index: i,
      chunk_total: chunks.length,
      chunk_checksum: sha256(chunkBase64),
      base64: chunkBase64,
      ...(isLast
        ? {
            type: item.type,
            name: item.name,
            mime: item.mime,
            checksum,
            sort_order: sortOrder,
            is_primary: sortOrder === 0 && item.type === 'image' ? 1 : 0,
            include_in_product: true,
            ...(allowUpdate ? { allow_update: true } : {}),
          }
        : {}),
    });
  }
  return lastResp;
}

async function runPool(items, concurrency, worker) {
  const results = [];
  let index = 0;
  async function next() {
    while (index < items.length) {
      const i = index++;
      results[i] = await worker(items[i], i);
    }
  }
  const runners = Array.from({ length: Math.min(concurrency, items.length) }, () => next());
  await Promise.all(runners);
  return results;
}

export async function pushBatchToCms({ ref, sender, rawText, analysis, mediaItems, retailerTag = '', finalize = true }) {
  if (!config.cmsUrl || !config.cmsToken) {
    throw new Error('CMS_URL or CMS_TOKEN is not configured');
  }

  const started = Date.now();
  const intakeRes = await postJson('/intake', {
    ref,
    submission_id: `bridge-${ref.toLowerCase()}`,
    sender,
    status: 'NEW',
    title: analysis.title,
    description: analysis.description,
    short_description: analysis.short_description,
    ai_tags: analysis.tags || [],
    retailer_tag: String(retailerTag || '').trim(),
    category_id: Number(analysis.category_id || 0),
    category_label: analysis.category_label || analysis.category || '',
    audience: analysis.audience || 'unknown',
    mrp: analysis.mrp || '',
    base_price: analysis.base_price || analysis.mrp || '',
    sale_price: analysis.sale_price || '',
    raw_text: rawText || '',
    analysis,
  });

  const resolvedRef = String(intakeRes.ref || ref).toUpperCase();
  addLog('info', 'cms', `Intake created · Ref #${resolvedRef} (${mediaItems.length} files queued)`);

  let uploaded = 0;
  let failed = 0;
  await runPool(mediaItems, config.cmsMediaConcurrency, async (item, i) => {
    try {
      await uploadMediaItem(resolvedRef, item, i);
      uploaded++;
    } catch (err) {
      failed++;
      addLog('error', 'cms', `Media upload failed (${item.name}): ${err.message}`);
    }
  });

  let finalizeRes = null;
  if (finalize) {
    finalizeRes = await postJson(`/intake/${resolvedRef}/finalize`, {});
  }

  const elapsed = Date.now() - started;
  addLog(
    'success',
    'cms',
    `Ref #${resolvedRef} synced · ${uploaded}/${mediaItems.length} media uploaded${failed ? ` (${failed} failed)` : ''} · status=${finalizeRes?.status || 'NEW'} · ${elapsed}ms`
  );

  return {
    ref: resolvedRef,
    uploaded,
    failed,
    finalize: finalizeRes,
    elapsedMs: elapsed,
  };
}
