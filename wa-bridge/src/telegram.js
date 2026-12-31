import fs from 'node:fs';
import { config } from './config.js';
import { addLog } from './logger.js';

let polling = false;
let offset = 0;
let pollTimer = null;
let actionHandler = null;

function tgUrl(method) {
  return `https://api.telegram.org/bot${config.telegramBotToken}/${method}`;
}

export function isTelegramConfigured() {
  return Boolean(config.telegramBotToken && config.telegramChatId);
}

const MIN_SEND_INTERVAL_MS = 3100; // ~19 msg/min (safely under Telegram's ~20 msg/min group limit)
const sendQueue = [];
let sendLoopRunning = false;
let lastSendAt = 0;

function enqueueSend(fn) {
  return new Promise((resolve) => {
    sendQueue.push({ fn, resolve });
    drainSendQueue();
  });
}

async function drainSendQueue() {
  if (sendLoopRunning) return;
  sendLoopRunning = true;
  try {
    while (sendQueue.length > 0) {
      const waitMs = Math.max(0, lastSendAt + MIN_SEND_INTERVAL_MS - Date.now());
      if (waitMs > 0) {
        await new Promise((r) => setTimeout(r, waitMs));
      }
      const item = sendQueue.shift();
      try {
        await item.fn();
      } catch {
        // errors logged inside item.fn
      }
      lastSendAt = Date.now();
      item.resolve();
    }
  } finally {
    sendLoopRunning = false;
  }
}

async function tgCall(method, body, isForm = false, attempt = 1) {
  if (!config.telegramBotToken) return null;
  const res = await fetch(tgUrl(method), {
    method: 'POST',
    headers: isForm ? undefined : { 'Content-Type': 'application/json' },
    body: isForm ? body : JSON.stringify(body),
    signal: AbortSignal.timeout(20000),
  });
  const data = await res.json().catch(() => ({}));
  if (res.status === 429 && attempt < 3) {
    const retryAfterSec = Math.max(1, Number(data?.parameters?.retry_after || 4));
    addLog('warn', 'tg', `Rate limited (429) — retrying in ${retryAfterSec}s`);
    await new Promise((r) => setTimeout(r, retryAfterSec * 1000));
    return tgCall(method, body, isForm, attempt + 1);
  }
  if (!res.ok || !data.ok) {
    throw new Error(`Telegram ${method}: ${data.description || `HTTP ${res.status}`}`);
  }
  return data.result;
}

export async function sendTelegramSummary({ ref, chatName, analysis, imagesCount, videosCount, cmsResult, requireApproval, thumbPath }) {
  if (!isTelegramConfigured()) return;

  const lines = [
    requireApproval ? `📦 *New Product Ready for Review*` : `✅ *Auto-Forwarded to WA CMS*`,
    `*Ref:* \`#${ref}\``,
    `*Source:* ${escapeMd(chatName || 'Supplier Chat')}`,
    `*Title:* ${escapeMd(analysis.title || 'Untitled Product')}`,
  ];
  if (analysis.mrp) {
    lines.push(`*Price:* ₹${escapeMd(analysis.mrp)}`);
  }
  if (analysis.category_path || analysis.category) {
    lines.push(`*Category:* ${escapeMd(analysis.category_path || analysis.category)}`);
  }
  if (analysis.retailer_tag) {
    lines.push(`*Vendor Tag:* \`${escapeMd(analysis.retailer_tag)}\``);
  }
  lines.push(`*Media:* ${imagesCount} image${imagesCount === 1 ? '' : 's'}, ${videosCount} video${videosCount === 1 ? '' : 's'}`);
  if (analysis.tags?.length) {
    lines.push(`*Tags:* ${escapeMd(analysis.tags.slice(0, 6).join(', '))}`);
  }
  if (cmsResult?.finalize?.status) {
    lines.push(`*CMS Status:* \`${cmsResult.finalize.status}\``);
  } else if (requireApproval) {
    lines.push(`_Tap below to queue auto-publish in WA CMS._`);
  }

  const text = lines.join('\n');
  // Never offer Approve & Publish on 0-image batches (WooCommerce rejects them).
  const replyMarkup =
    requireApproval && imagesCount > 0
      ? {
          inline_keyboard: [
            [
              { text: '✅ Approve & Publish', callback_data: `approve:${ref}` },
              { text: '🗑 Skip', callback_data: `skip:${ref}` },
            ],
          ],
        }
      : undefined;

  let photoBytes = null;
  if (thumbPath && fs.existsSync(thumbPath)) {
    try {
      photoBytes = fs.readFileSync(thumbPath);
    } catch {
      photoBytes = null;
    }
  }

  return enqueueSend(async () => {
    try {
      if (photoBytes) {
        const form = new FormData();
        form.append('chat_id', config.telegramChatId);
        form.append('caption', text);
        form.append('parse_mode', 'Markdown');
        if (replyMarkup) {
          form.append('reply_markup', JSON.stringify(replyMarkup));
        }
        form.append('photo', new Blob([photoBytes], { type: 'image/jpeg' }), 'preview.jpg');
        await tgCall('sendPhoto', form, true);
      } else {
        await tgCall('sendMessage', {
          chat_id: config.telegramChatId,
          text,
          parse_mode: 'Markdown',
          reply_markup: replyMarkup,
        });
      }
      addLog('success', 'tg', `Sent summary to Telegram · Ref #${ref}`);
    } catch (err) {
      addLog('warn', 'tg', `Telegram send failed: ${err.message}`);
    }
  });
}

export async function sendTelegramText(text) {
  if (!isTelegramConfigured()) return;
  return enqueueSend(async () => {
    try {
      await tgCall('sendMessage', {
        chat_id: config.telegramChatId,
        text,
        parse_mode: 'Markdown',
      });
    } catch (err) {
      addLog('warn', 'tg', `Telegram message failed: ${err.message}`);
    }
  });
}

function escapeMd(str) {
  return String(str || '').replace(/([_*\[\]`])/g, '\\$1');
}

export function startTelegramPolling(onAction) {
  actionHandler = onAction;
  if (String(process.env.TELEGRAM_POLL || 'true').toLowerCase() === 'false') {
    return;
  }
  if (polling) return;
  polling = true;
  tickPoll();
}

async function tickPoll() {
  if (!polling) return;
  if (!isTelegramConfigured()) {
    pollTimer = setTimeout(tickPoll, 5000);
    return;
  }

  try {
    const res = await fetch(tgUrl('getUpdates'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ offset, timeout: 15, allowed_updates: ['callback_query', 'message'] }),
      signal: AbortSignal.timeout(25000),
    });
    const data = await res.json().catch(() => ({}));
    if (data?.ok && Array.isArray(data.result)) {
      for (const update of data.result) {
        offset = Math.max(offset, update.update_id + 1);
        const msgChat = update.message?.chat || update.my_chat_member?.chat;
        if (msgChat && (msgChat.type === 'group' || msgChat.type === 'supergroup')) {
          addLog('info', 'tg', `Group detected: "${msgChat.title || 'Unnamed'}" · chat_id=${msgChat.id}`);
        }
        const msgText = String(update.message?.text || '').trim();
        if (msgChat && /^\/id(@\w+)?$/i.test(msgText)) {
          await tgCall('sendMessage', {
            chat_id: msgChat.id,
            text: `Chat ID: \`${msgChat.id}\`\nType: \`${msgChat.type}\``,
            parse_mode: 'Markdown',
          }).catch(() => {});
        }
        if (update.callback_query) {
          const cq = update.callback_query;
          const cqChatId = String(cq.message?.chat?.id || '');
          if (config.telegramChatId && cqChatId !== String(config.telegramChatId)) {
            addLog('warn', 'tg', `Ignored unauthorized button press from chat_id=${cqChatId}`);
            continue;
          }
          const [action, ref] = String(cq.data || '').split(':');
          await tgCall('answerCallbackQuery', {
            callback_query_id: cq.id,
            text: action === 'approve' ? `Publishing #${ref}...` : `Skipped #${ref}`,
          }).catch(() => {});
          if (actionHandler && ref) {
            await actionHandler(action, ref, cq.message?.chat?.id);
          }
        }
      }
    }
  } catch {
    // ignore transient poll timeouts
  } finally {
    pollTimer = setTimeout(tickPoll, 1500);
  }
}

export function stopTelegramPolling() {
  polling = false;
  if (pollTimer) clearTimeout(pollTimer);
}
