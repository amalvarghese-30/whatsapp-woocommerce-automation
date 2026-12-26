import { EventEmitter } from 'node:events';

const MAX_LOGS = 400;
const logs = [];
export const bus = new EventEmitter();
bus.setMaxListeners(50);

let seq = 0;

export function addLog(level, scope, message, meta = null) {
  const entry = {
    id: ++seq,
    ts: new Date().toISOString(),
    level, // info | success | warn | error | system
    scope, // wa | batch | ai | cms | tg | http | sys
    message: String(message),
    meta: meta || undefined,
  };
  logs.push(entry);
  if (logs.length > MAX_LOGS) {
    logs.shift();
  }
  bus.emit('log', entry);
  const tag = `[${entry.ts.slice(11, 19)}] [${entry.scope.toUpperCase()}] [${entry.level.toUpperCase()}]`;
  // Never dump secrets in console logs
  console.log(`${tag} ${entry.message}`);
  return entry;
}

export function getLogs() {
  return logs;
}

export function clearLogs() {
  logs.length = 0;
  bus.emit('clear');
}

export function emitEvent(type, payload) {
  bus.emit(type, payload);
}
