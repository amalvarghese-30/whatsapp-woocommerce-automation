# WA Bridge — Receive-Only WhatsApp (Baileys) → Telegram & WA CMS

An Apple-themed **Linked Devices QR pairing & live activity terminal** that listens passively to **only allowlisted supplier WhatsApp chats/groups** (no manual forwarding required), runs product extraction through your **API Hub AI Gateway**, pushes SHA-256 verified media into **`wa-cms`**, and optionally sends **Telegram Bot** alerts & Approve/Publish buttons.

## Quick Start (Local or VPS)

Requires **Node.js 20+**.

```bash
cd wa-bridge
npm install
cp .env.example .env
# Fill CMS_TOKEN, AI_GATEWAY_KEY, and optionally TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID
npm start
```

Open: **http://127.0.0.1:3400**

## How to Use
1. Open the dashboard and scan the QR code from **WhatsApp → Linked Devices → Link a Device** (use a dedicated supplier number, not a sensitive personal number).
2. Under **Supplier Allowlist**, toggle ON only the supplier chats or WhatsApp group you want to watch. All other chats are ignored.
3. Whenever a supplier sends product photos, videos, and a caption in that chat:
   - The bridge groups them automatically (configurable **batch window**, default `45s`).
   - Extracts clean title, price, tags, and attributes via the AI Gateway (`google/gemma-4-26B-A4B-it`).
   - Uploads images & videos (chunked for files > 6 MB) with SHA-256 checksums straight into **`wa-cms`** (`/wp-json/wa-cms/v1/intake`, `/media`, `/finalize`).
   - Sends a preview/status message to **Telegram** (with optional **Approve & Publish** button).
4. Monitor every step live in the **macOS-style terminal** at the bottom of the page.

## Privacy & Safety
- **Receive-only on WhatsApp:** Never sends automated WhatsApp replies, reducing spam/ban risk.
- **Strict allowlist:** Unchecked chats are never downloaded, logged, or uploaded.
- **No secrets in Git:** `.env` and `data/` (auth session, config, staged media) are gitignored.
