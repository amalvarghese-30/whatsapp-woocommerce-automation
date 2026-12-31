import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import dotenv from 'dotenv';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
export const ROOT_DIR = path.resolve(__dirname, '..');
export const DATA_DIR = path.join(ROOT_DIR, 'data');
export const AUTH_DIR = path.join(DATA_DIR, 'auth_info');
export const MEDIA_DIR = path.join(DATA_DIR, 'staging_media');
export const CONFIG_FILE = path.join(DATA_DIR, 'config.json');

dotenv.config({ path: path.join(ROOT_DIR, '.env') });

for (const dir of [DATA_DIR, AUTH_DIR, MEDIA_DIR]) {
  fs.mkdirSync(dir, { recursive: true });
}

function splitList(val) {
  return String(val || '')
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean);
}

const defaults = {
  port: Number(process.env.PORT || 3400),
  host: process.env.HOST || '127.0.0.1',
  adminToken: (process.env.ADMIN_TOKEN || '').trim(),
  batchWindowSeconds: Math.max(5, Math.min(600, Number(process.env.BATCH_WINDOW_SECONDS || 45))),
  requireTelegramApproval: String(process.env.REQUIRE_TELEGRAM_APPROVAL || 'false').toLowerCase() === 'true',
  autoPublishFinalize: true,
  cmsUrl: (process.env.CMS_URL || 'https://wp-staging.interntools.in').replace(/\/+$/, ''),
  cmsToken: (process.env.CMS_TOKEN || '').trim(),
  cmsMediaConcurrency: Math.max(1, Math.min(6, Number(process.env.CMS_MEDIA_CONCURRENCY || 3))),
  maxConcurrentFlushes: Math.max(1, Math.min(10, Number(process.env.MAX_CONCURRENT_FLUSHES || 3))),
  aiGatewayUrl: (process.env.AI_GATEWAY_URL || '').trim(),
  aiGatewayKey: (process.env.AI_GATEWAY_KEY || '').trim(),
  aiGatewayModel: (process.env.AI_GATEWAY_MODEL || 'google/gemma-4-26B-A4B-it').trim(),
  telegramBotToken: (process.env.TELEGRAM_BOT_TOKEN || '').trim(),
  telegramChatId: (process.env.TELEGRAM_CHAT_ID || '').trim(),
  allowlist: splitList(process.env.ALLOWLIST_JIDS),
  vendorTags: {},
  watchAllGroups: false,
  captureSelfInAllowlist: true,
};

let saved = {};
if (fs.existsSync(CONFIG_FILE)) {
  try {
    saved = JSON.parse(fs.readFileSync(CONFIG_FILE, 'utf8')) || {};
  } catch {
    saved = {};
  }
}

export const config = {
  ...defaults,
  ...saved,
  port: defaults.port,
  host: defaults.host,
  adminToken: defaults.adminToken,
  allowlist: Array.isArray(saved.allowlist) ? saved.allowlist : defaults.allowlist,
  vendorTags: saved.vendorTags && typeof saved.vendorTags === 'object' && !Array.isArray(saved.vendorTags) ? saved.vendorTags : {},
};

export function saveConfig(patch = {}) {
  const allowedKeys = [
    'batchWindowSeconds',
    'requireTelegramApproval',
    'autoPublishFinalize',
    'cmsUrl',
    'cmsToken',
    'cmsMediaConcurrency',
    'maxConcurrentFlushes',
    'aiGatewayUrl',
    'aiGatewayKey',
    'aiGatewayModel',
    'telegramBotToken',
    'telegramChatId',
    'allowlist',
    'vendorTags',
    'watchAllGroups',
    'captureSelfInAllowlist',
  ];
  for (const key of allowedKeys) {
    if (Object.prototype.hasOwnProperty.call(patch, key)) {
      if (key === 'batchWindowSeconds') {
        config[key] = Math.max(5, Math.min(600, Number(patch[key]) || 45));
      } else if (key === 'cmsMediaConcurrency') {
        config[key] = Math.max(1, Math.min(6, Number(patch[key]) || 3));
      } else if (key === 'maxConcurrentFlushes') {
        config[key] = Math.max(1, Math.min(10, Number(patch[key]) || 3));
      } else if (key === 'allowlist') {
        config[key] = Array.from(new Set((Array.isArray(patch[key]) ? patch[key] : []).map((s) => String(s).trim()).filter(Boolean)));
      } else if (key === 'vendorTags') {
        const next = {};
        if (patch[key] && typeof patch[key] === 'object' && !Array.isArray(patch[key])) {
          for (const [jid, tag] of Object.entries(patch[key])) {
            const cleanJid = String(jid || '').trim();
            const cleanTag = String(tag || '').trim().slice(0, 64);
            if (cleanJid && cleanTag) next[cleanJid] = cleanTag;
          }
        }
        config[key] = next;
      } else if (key === 'cmsUrl') {
        config[key] = String(patch[key] || '').trim().replace(/\/+$/, '');
      } else if (typeof defaults[key] === 'boolean') {
        config[key] = Boolean(patch[key]);
      } else {
        config[key] = String(patch[key] ?? '').trim();
      }
    }
  }

  const persistable = {};
  for (const key of allowedKeys) {
    persistable[key] = config[key];
  }
  const tmp = `${CONFIG_FILE}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(persistable, null, 2), { mode: 0o600 });
  fs.renameSync(tmp, CONFIG_FILE);
  return publicConfig();
}

export function publicConfig() {
  return {
    batchWindowSeconds: config.batchWindowSeconds,
    requireTelegramApproval: config.requireTelegramApproval,
    autoPublishFinalize: config.autoPublishFinalize,
    cmsUrl: config.cmsUrl,
    cmsConfigured: Boolean(config.cmsUrl && config.cmsToken),
    cmsMediaConcurrency: config.cmsMediaConcurrency,
    maxConcurrentFlushes: config.maxConcurrentFlushes,
    aiGatewayUrl: config.aiGatewayUrl,
    aiGatewayModel: config.aiGatewayModel,
    aiConfigured: Boolean(config.aiGatewayUrl && config.aiGatewayKey),
    telegramConfigured: Boolean(config.telegramBotToken && config.telegramChatId),
    telegramChatId: config.telegramChatId,
    allowlist: config.allowlist,
    vendorTags: config.vendorTags || {},
    watchAllGroups: config.watchAllGroups,
    captureSelfInAllowlist: config.captureSelfInAllowlist,
  };
}
