import { config } from './config.js';
import { addLog } from './logger.js';

function extractPrice(text) {
  const raw = String(text || '');
  const patterns = [
    /(?:price|mrp|rate|rs\.?|inr|₹)\s*[:=\-]?\s*₹?\s*([\d,]+(?:\.\d{1,2})?)/i,
    /([\d,]+(?:\.\d{1,2})?)\s*₹/,
    /([\d,]+(?:\.\d{1,2})?)\s*\/\-/,
  ];
  for (const re of patterns) {
    const m = raw.match(re);
    if (m && m[1]) {
      const cleaned = m[1].replace(/,/g, '');
      const n = Number(cleaned);
      if (Number.isFinite(n) && n > 0 && n < 1000000) {
        return String(n);
      }
    }
  }
  return '';
}

/**
 * Remove standalone supplier price lines (e.g. "*250₹*", "🛍️ Price : 1350 /-",
 * "MRP 1499") while preserving every other line, emoji, and line break verbatim.
 */
function stripPriceLines(text) {
  const lines = String(text || '').split(/\r?\n/);
  const kept = lines.filter((line) => {
    const plain = line
      .replace(/[*_~`]/g, '')
      .replace(/[\u{1F000}-\u{1FAFF}\u{2600}-\u{27BF}\u{FE0F}]/gu, '')
      .trim();
    if (plain === '') return true;
    // Standalone currency/amount line: "250₹", "₹1,350/-", "Rs. 599", "1350 /-"
    if (/^(?:₹|rs\.?|inr)?\s*[\d,]+(?:\.\d{1,2})?\s*(?:₹|rs\.?|inr|\/\-|\/)?$/i.test(plain) && /(?:₹|rs\.?|inr|\/\-)/i.test(plain)) {
      return false;
    }
    // Labeled price line: "Price : 1350 /-", "MRP 1499", "Rate - 599", "Cost price: 250", "Wholesale: 300"
    if (/^(?:mrp|price|rate|amount|selling\s*price|sale\s*price|discounted\s*price|offer\s*price|cost(?:\s*price)?|purchase\s*price|dealer\s*price|buying\s*price|wholesale(?:\s*price)?)\s*[:=\-]?\s*(?:₹|rs\.?|inr)?\s*[\d,]+(?:\.\d{1,2})?\s*(?:₹|rs\.?|inr|\/\-|\/)?$/i.test(plain)) {
      return false;
    }
    // Section header "PRICE AND MRP"
    if (/^price\s+and\s+mrp$/i.test(plain)) {
      return false;
    }
    return true;
  });
  return kept
    .join('\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

function fallbackTitle(text) {
  const lines = String(text || '')
    .replace(/[*_~`]/g, '')
    .split(/\r?\n/)
    .map((l) => l.replace(/[^\p{L}\p{N}\s\-&()\/.,]/gu, '').trim())
    .filter((l) => l.length >= 4);
  return (lines[0] || 'New Product').slice(0, 80);
}

function extractJson(text) {
  const trimmed = String(text || '').trim();
  try {
    const direct = JSON.parse(trimmed);
    if (direct && typeof direct === 'object') return direct;
  } catch {
    // try substring match
  }
  const m = trimmed.match(/\{[\s\S]*\}/);
  if (m) {
    try {
      const parsed = JSON.parse(m[0]);
      if (parsed && typeof parsed === 'object') return parsed;
    } catch {
      return null;
    }
  }
  return null;
}

export async function analyzeProduct({ rawText, mediaCount = 0 }) {
  const detectedPrice = extractPrice(rawText);
  const exactText = stripPriceLines(rawText);
  const fallback = {
    title: fallbackTitle(rawText),
    // Match sharpestbest.com: exact original WhatsApp text with wholesale price line stripped
    short_description: exactText,
    description: exactText,
    category: '',
    audience: 'unknown',
    mrp: detectedPrice,
    base_price: detectedPrice,
    sale_price: '',
    tags: [],
    attributes: [],
  };

  if (!config.aiGatewayUrl || !config.aiGatewayKey) {
    addLog('warn', 'ai', 'AI gateway not configured — using raw caption & regex price parser');
    return { ...fallback, _source: 'fallback' };
  }

  const prompt = [
    'You are an e-commerce product analyst. Extract clean structured JSON from the supplier WhatsApp listing below.',
    'Rules:',
    '1. Never invent prices, brands, or specs not stated in the text.',
    '2. Keep title short, clean, human-readable (no emojis, no ALL CAPS).',
    '3. Keep price numeric only (no currency symbol).',
    '4. Return ONE valid JSON object only with keys: title, short_description, description, category, audience (men|women|unisex|other|unknown), mrp, sale_price, tags (array of strings), attributes (array of {name, value}).',
    '',
    `MEDIA_COUNT: ${mediaCount}`,
    'SUPPLIER_TEXT:',
    rawText || '(no text caption provided)',
  ].join('\n');

  const started = Date.now();
  try {
    const res = await fetch(config.aiGatewayUrl, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${config.aiGatewayKey}`,
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({ prompt }),
      signal: AbortSignal.timeout(45000),
    });

    if (!res.ok) {
      throw new Error(`HTTP ${res.status}`);
    }
    const data = await res.json();
    if (!data?.success || !data?.content) {
      throw new Error(data?.error || 'empty gateway response');
    }

    const parsed = extractJson(data.content);
    if (!parsed) {
      throw new Error('gateway response was not valid JSON');
    }

    const price = String(parsed.mrp || detectedPrice || '').replace(/[^\d.]/g, '');
    const out = {
      title: String(parsed.title || fallback.title).trim().slice(0, 120),
      // Keep the EXACT WhatsApp description format verbatim (as displayed on sharpestbest.com)
      short_description: exactText || String(parsed.short_description || '').trim(),
      description: exactText || String(parsed.description || '').trim(),
      category: String(parsed.category || '').trim(),
      audience: ['men', 'women', 'unisex', 'other', 'unknown'].includes(parsed.audience) ? parsed.audience : 'unknown',
      mrp: price,
      base_price: price,
      sale_price: String(parsed.sale_price || '').replace(/[^\d.]/g, ''),
      tags: Array.isArray(parsed.tags) ? parsed.tags.map((t) => String(t).trim()).filter(Boolean).slice(0, 10) : [],
      attributes: Array.isArray(parsed.attributes) ? parsed.attributes : [],
      _source: data.model || config.aiGatewayModel,
    };

    addLog('success', 'ai', `Extracted "${out.title}"${price ? ` · ₹${price}` : ''} in ${Date.now() - started}ms (${out._source})`);
    return out;
  } catch (err) {
    addLog('warn', 'ai', `AI gateway failed (${err.message}) — falling back to raw caption`);
    return { ...fallback, _source: 'fallback' };
  }
}
