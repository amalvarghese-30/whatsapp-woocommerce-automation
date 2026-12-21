# WhatsApp → WooCommerce Product Automation (v13)

A PHP 8.2+ / Slim 4 webhook bot that turns WhatsApp messages into real WooCommerce
products. A store owner sends product photos, a short video, or both, plus any details
they have — in any order — and the bot:

- speaks one language: **English only**, with a single message catalog,
- collects photos, videos **and** text in a batch (no forced question-by-question form),
- **waits until you tap Submit & Analyze**, so a messy burst of media and text is collected first,
- reads photos and video frames with a vision AI into a validated JSON schema, while
  keeping a video a video — it is never uploaded as a product image,
- works out audience (Men / Women / Unisex / Other / Needs review) without forcing
  a gender onto neutral products, and lets the operator correct it,
- **never attaches a category on its own**: after analysis the operator picks one from
  the store's live tree — the five curated parents are offered as a numbered reply
  (1–5), then each level opens as a native WhatsApp list that pages itself past ten rows.
  The matcher's best guess is shown as a hint, never applied; typed overrides and
  `Category: NONE` still work, and an id is never invented.
- normalises Indian prices (`₹1,49,999.50`, `Rs. 1499/-`, `INR 1499`) into a numeric
  `regular_price`, keeps sale price separate, and flags currency mismatches,
- asks only for what is genuinely missing (usually the price),
- never asks for, previews, or sends a SKU,
- shows a versioned preview and lets the owner **Save as Draft**, **Publish**
  (immediately by default), or **Cancel**,
- creates the product idempotently (one acknowledgement and at most one write per
  logical event), reports the public customer URL on publish, and the WooCommerce
  edit link for drafts.

The design goal is that a flaky network, a duplicate webhook, an expired image URL,
or a store timeout can never silently create a duplicate product or lose the user's work.

---

## 1. Features

- **English-only conversation** with a single message catalog (`App\Lang\Messages`).
- **Batched collection**: photos, videos and free text accumulate across many messages;
  labelled values (`Title:`, `MRP 199`, `Sale price 149`, `Category: Watches`)
  are parsed on the fly and never asked twice. Captions are absorbed as details.
- **Retailer tag**: once the category is locked in, the bot asks for one retailer
  TAG (reply `SKIP` to leave it blank). AI tags still go to WooCommerce `Tags`,
  while the retailer tag is stored separately as `_wa_retailer_tag` meta so the
  site can print `Retailer tag: <value>` as its own line. Install
  `deploy/wa-retailer-tag-display.php` on the store for that line to appear.
  It can also be set or cleared later from EDIT with `TAG: WB GLR 44` / `TAG: SKIP`.
- **Video is a first-class input**: short MP4/MOV/3GP clips are accepted, downloaded and
  stored as videos. ffmpeg extracts a few stills at analysis resolution for the vision
  model. A video never enters the image gallery as a photo — instead each clip is
  uploaded to the WordPress media library and shown **inside the product gallery,
  alongside the photos** via WooCommerce 11's native gallery videos
  (`_wc_video_gallery` meta, `VIDEO_EMBED=gallery` by default). The store needs
  WooCommerce's "Product gallery videos" feature enabled (experimental, off by
  default) — the tiny `wa-gallery-videos.php` must-use plugin does this on install.
  `VIDEO_EMBED=description` falls back to an inline player above the product copy
  for stores without gallery video support; `false` keeps clips analysis-only.
  A video-only submission previews with a warning that a real photo is
  still required before saving.
- **Manual analysis by default**: nothing is sent to the AI until the owner taps
  **Submit & Analyze** (`DONE` is a hidden alias). A duplicate submit while analysis is
  already running is silent, never an `action_not_allowed` error. The older quiet-period
  auto-analysis remains opt-in with `AUTO_ANALYZE_ENABLED=true` (`AUTO_ANALYZE_SECONDS`,
  plus optional cron via `POST /tick`).
- **No SKU**: the field is absent from collection copy, parsing, the AI schema, the
  preview, and the WooCommerce payload.
- **Accurate media acknowledgements**: one ack per webhook batch; if a later
  payload adds media, the count is updated. Copy is singular/plural correct
  (`1 photo`, `3 photos`, `2 photos and 1 video`) — never `photo(s)`.
  Text-only messages do not re-ack, message ids are deduplicated persistently,
  and a per-sender lock serialises concurrent deliveries.
- **Audience intelligence**: AI hint + linguistic markers + category path, with explicit
  `inferred` / `confirmed` / `user` provenance. A neutral product is kept out of Mens or
  Womens whenever a neutral candidate or generic fallback is available.
- **Manual category picker**: analysis ends at a picker, never at an auto-assigned
  category. Level one is a short numbered message of the curated parents
  (`CATEGORY_ROOTS`), then each parent opens as a native WhatsApp list of up to ten
  rows — a `Use “X”` row, seven children (eight when the level fits on one page),
  then `‹ Previous` / `More options ›` and `‹ Back`. A
  number reply still drills (`0` back, `S` select the branch, `NONE` skip), and any
  top-level category outside the curated five is still reachable by typing its name.
  A second message offers the configured common leaves by letter (`A`–`M`), so one
  character attaches a category directly from any picker level; `QUICK` re-sends it.
  A signed, expiring web picker page remains available as an alternate surface. The
  matcher's closest match is a hint, not a decision. A typed `Category:` resolves
  immediately and skips the picker. Category creation is **off** unless
  `ALLOW_CATEGORY_CREATE=true`.
- **Longer product copy**: generated descriptions are two short paragraphs (80–130
  words) built only from visible or stated facts, with `short_description` kept to a
  single summary sentence. Copy pasted into chat as a block (a headline plus
  paragraphs/bullets) is kept verbatim — only emoji/markup and a standalone price line
  are cleaned, and a `#` headline becomes the title when none was given.
- **Hierarchical matching for the hint**: exact name/path → containment → Levenshtein,
  plus a description-mention pass over the product copy. Duplicate leaf names stay
  disambiguated (`Mens > Wallets` vs `Womens > Wallets`), and the suggestion always
  carries a real id from the live taxonomy.
- **Price normalisation**: MRP becomes a numeric WooCommerce `regular_price`; a distinct
  sale price is validated to be lower than MRP. Currency symbols, lakh separators and
  `Rs. …/-` are parsed, but a price is never invented or silently converted.
- **Description hygiene**: AI meta commentary, emojis, markdown residue and templated
  openers are stripped before the preview; real copy is preserved and every change is
  reported for review.
- **Image handling**: download → EXIF orientation → transparent→white → resize (max
  1600px) → re-encode JPEG for the store. The vision model gets a separate 1024px
  analysis copy so uploads stay sharp without paying the latency/token cost of full-size
  images. Gallery order is preserved, the first image is featured, and duplicate content
  is rejected by hash. The processed bytes are stored in state so the flow never depends
  on WhatsApp's expiring media URLs.
- **Idempotent lifecycle**: products are stamped with a `_wa_submission_id` meta key.
  An uncertain create (timeout, dropped connection, 5xx or an unreadable 2xx body) is
  reconciled by that key instead of blindly retried; a 5xx on draft→publish is
  re-checked by re-reading the product status. Product requests also always send a
  `_fields` list that omits `related_ids`, because computing that field has crashed
  product responses on some stores *after* the write succeeded. A saved draft can be
  resumed and published, updating the same product; cancelling never deletes it.
  Every action button carries `epoch:version` tokens, so repeated or stale taps cannot
  write twice.
- **Reliable webhook**: duplicate delivery detection by message id, fast 200 ack,
  an on-disk inbox journal retried by the next webhook or cron `/tick` (so a worker
  killed after the 200 cannot lose a photo/video), bounded retries on 429/5xx for
  outbound sends and media downloads/uploads, stale `ANALYZING`/`CREATING` recovery,
  structured JSON logs with correlation ids and secret redaction.
- **Security**: `X-Hub-Signature-256` verification, no hardcoded credentials
  (`.env` + `.env.example` placeholders), a logger that scrubs secrets, and an
  always-closed `/tick` endpoint until `TICK_TOKEN` is set.

---

## 2. Architecture

```
public/index.php            Slim app: DI/services, routes, base-path detection,
                            fastest-possible webhook ack, /tick worker
src/Webhook/Handler.php     The conversation state machine (all orchestration)
src/Webhook/Signature.php   X-Hub-Signature-256 verification
src/Webhook/TickAuth.php    Constant-time token check for /tick
src/State/Conversation.php  Per-sender state + transitions + session TTL
src/State/JsonStore.php     Atomic JSON persistence, locks, claims, housekeeping
src/AI/Analyzer.php         Provider dispatch + JSON schema validation + retries
src/Catalog/Audience.php    Men/Women/Unisex/Other/Unknown model + inference
src/Catalog/Taxonomy.php    Hierarchical taxonomy, normalisation, mention scoring
src/Catalog/PriceNormalizer.php  INR parsing/formatting/validation
src/Catalog/DescriptionSanitizer.php  Copy hygiene + validation
src/Woo/ProductService.php  WP media upload + WooCommerce create/update + reconcile
src/Woo/CategoryService.php Cached category fetch + matching for the hint (never auto-assigns, never creates)
src/Webhook/PickerLink.php    Signed, expiring tokens for the hosted picker
src/Webhook/PickerPage.php    Self-contained searchable picker page (no CDN, no build step)
src/Woo/TaxonomySync.php    Explicit store taxonomy sync/export
src/WhatsApp/Client.php     Cloud API: text / buttons / list / media
src/Util/ImageProcessor.php Resize / EXIF / transparency / JPEG re-encode
src/Util/VideoProcessor.php ffmpeg frame extraction for analysis (video stays video)
src/Support/Logger.php      Structured JSON logs, correlation ids, redaction
src/Lang/Messages.php       English-only user-facing catalog
tests/run.php               Offline automated suite (drives the real Handler)
bin/sync-taxonomy.php       Read-only store taxonomy sync + tree export
bin/import-taxonomy.php     Dry-run reference import; writes require explicit flags
```

### State machine

```
idle ──START──▶ collecting
collecting ──Submit & Analyze / DONE (or opt-in tick/quiet period)──▶ analyzing ──▶ clarifying ──▶ preview_ready
preview_ready ──EDIT (text)──▶ editing ──DONE──▶ preview_ready
preview_ready ──DRAFT──────────────────▶ draft_saved (resumable)
preview_ready ──PUBLISH (confirm only if PUBLISH_CONFIRM=true)──▶ published ──▶ idle
draft_saved ──PUBLISH──▶ update same product ──▶ idle
preview_ready / draft_saved ──CANCEL──▶ idle (a saved draft is never deleted)
```

`clarifying` re-asks only for fields the real data shows are missing or invalid.
The picker is the only path to an attached category; if the taxonomy is unreachable the
conversation continues without one and the preview says so.

With `CMS_MODE=true`, `preview_ready` is replaced by a single `cms_saved` terminal step:
the category picker and retailer tag prompt are skipped, no Draft/Publish buttons are sent,
and publishing happens only in WP Admin → WA CMS.

---

## 3. Requirements

- PHP **8.2+** with the GD extension (image processing), `curl`, `mbstring`, `json`.
- **ffmpeg + ffprobe** on the host for video analysis. Without it the bot still runs and
  politely declines videos (`video_unreadable`) instead of crashing.
- Composer.
- A public HTTPS endpoint for the webhook (Meta requires TLS).
- A WordPress + WooCommerce store reachable over HTTPS.
- A Meta WhatsApp Cloud API app and an AI provider key (Gemini or OpenAI).

Install:

```bash
composer install
cp .env.example .env      # then fill in the values (see below)
```

---

## 4. Configuration (`.env`)

`.env.example` documents every variable with placeholders. Never commit a real `.env`.

### Meta / WhatsApp Cloud API
1. Create an app at <https://developers.facebook.com/> and add the WhatsApp product.
2. From **WhatsApp → API Setup** copy:
   - `META_PHONE_NUMBER_ID`
   - `META_ACCESS_TOKEN` (use a permanent System User token in production)
   - `META_WABA_ID` (WhatsApp Business Account id)
3. From **App settings → Basic** copy `META_APP_SECRET` (this enables signature verification).
4. Set `META_VERIFY_TOKEN` to any random string you choose.

### AI provider
- Gemini: `AI_PROVIDER=gemini`, `GEMINI_API_KEY=...`, `GEMINI_MODEL=...`
- OpenAI: `AI_PROVIDER=openai`, `OPENAI_API_KEY=...`, `OPENAI_MODEL=...`

Only the key for the selected provider is required.

Each can take a comma-separated list, and an optional `GEMINI_MODEL_FALLBACKS`
(resp. `OPENAI_MODEL_FALLBACKS`) provides extra models tried in order when a
model is temporarily unavailable (`HTTP 500/502/503/504`). Use stable, non-preview
model ids — preview models are frequently overloaded. Example:

```
GEMINI_MODEL=gemini-3.5-flash-lite
GEMINI_MODEL_FALLBACKS=gemini-3.8-flash,gemini-3.1-flash-lite
```

A `4xx` (bad request, auth) is never retried against a fallback; only transient
overload/5xx triggers failover, and every model is named in the final error.

### WooCommerce + WordPress media
1. WooCommerce → **Settings → Advanced → REST API → Add key** (Read/Write):
   `WOOREST_KEY` (`ck_...`), `WOOREST_SECRET` (`cs_...`), `WOOREST_URL`.
2. WordPress → **Users → Profile → Application Passwords**: create one and copy it into
   `WOOREST_WP_APP_PASSWORD` (media uploads use `/wp-json/wp/v2/media`), and set
   `WOOREST_WP_USER` to that WordPress username.
3. If `/wp-json/` returns 404 on the host (common on LiteSpeed + Cloudflare), leave
   `WOOREST_REST_STYLE=auto`: the app retries through `index.php?rest_route=...`
   automatically. The fallback is also used for media uploads.

### CMS mode (WhatsApp → CMS → WooCommerce)

Set `CMS_MODE=true` to stop publishing from chat. The bot still collects media/details,
runs AI analysis and validation, then sends the row and media to the WordPress `WA CMS`
plugin and replies only `Saved to CMS · Ref #XXXXXXXX`. Category, retailer tag, copy
regeneration and publishing happen exclusively in **WP Admin → WA CMS**.

`CMS_URL` is the store's public base URL (for example `https://sharpestbest.com`).
`CMS_TOKEN` must match `WA_CMS_INTAKE_TOKEN` in the CMS plugin's `config.php`; it is sent as
`X-WA-CMS-TOKEN`. The intake ref is stable per submission, so `RETRY` after a CMS/network
failure updates the same row and skips media already received.

### Behaviour flags
| Variable | Default | Meaning |
|---|---|---|
| `SESSION_TTL_HOURS` | `24` | Unfinished submission lifetime |
| `REQUIRE_PRICE` | `true` | Require a valid positive price before preview |
| `ENABLE_PUBLISH` | `true` | Show/allow the PUBLISH action (set false to draft-only); ignored when `CMS_MODE=true` |
| `PUBLISH_CONFIRM` | `false` | Require a version-bound second tap; `false` publishes immediately; ignored when `CMS_MODE=true` |
| `CMS_MODE` | `false` | Hand analysed submissions to the WordPress CMS instead of creating products from chat |
| `CMS_URL` | *(empty)* | Public WordPress base URL used for CMS REST intake |
| `CMS_TOKEN` | *(empty)* | Bearer token matching the CMS plugin's `WA_CMS_INTAKE_TOKEN` |
| `ALLOW_CURRENCY_MISMATCH` | `false` | Allow draft despite a currency mismatch (warning always shown) |
| `ALLOW_CATEGORY_CREATE` | `false` | Never create categories unless `true` |
| `APP_URL` | *(derived)* | Public HTTPS base used to sign picker links; derived from the request host when empty |
| `PICKER_SECRET` | `META_APP_SECRET` | HMAC key for picker links; falls back to the app secret when empty |
| `PICKER_TTL_MINUTES` | `60` | How long a picker link stays valid |
| `CATEGORY_ROOTS` | `Bags,Electronics,Men,Women,Designer` | Parents offered by number in chat, in order. A name also matches its plural (`Men` → `Mens`); fewer than two matches falls back to every root |
| `CATEGORY_QUICK` | 13 common leaves | Leaf categories offered by letter (A–M) in a second "Quick access" message. One line each; max 13 so `N`/`S` stay free for NONE/select |
| `MAX_IMAGES` | `0` | Max photos per product; `0` means unlimited |
| `MAX_IMAGE_BYTES` | `8388608` | Per-image byte cap (WhatsApp rejects >5 MB upstream) |
| `MAX_VIDEOS` | `0` | Max videos per product; `0` means unlimited |
| `MAX_VIDEO_BYTES` | `16777216` | Per-video byte cap |
| `VIDEO_FRAMES` | `3` | Stills extracted per video for analysis |
| `VIDEO_EMBED` | `gallery` | Clip placement: `gallery` (WooCommerce 11+ photo gallery), `description` (inline player above the copy) or `false` (analysis only) |
| `FFMPEG_PATH` | `ffmpeg` | ffmpeg binary; ffprobe is looked up beside it |
| `IMAGE_MAX_DIMENSION` | `1600` | Resize ceiling |
| `IMAGE_QUALITY` | `85` | JPEG quality |
| `CATEGORY_CACHE_TTL` | `900` | Category cache seconds |
| `AUTO_ANALYZE_ENABLED` | `false` | Enable the legacy quiet-period auto-analysis |
| `AUTO_ANALYZE_SECONDS` | `15` | Quiet period before optional automatic analysis |
| `AUTO_ANALYZE_INLINE` | `true` | Run the optional drain after responding |
| `AUTO_ANALYZE_MAX_WAIT` | `20` | Cap on optional inline wait |
| `TICK_TOKEN` | *(empty)* | Enables `POST /tick` when set; empty always denies |
| `ENABLE_LOGS` | `true` | Structured JSON logs in `var/logs` |
| `LOG_RETENTION_DAYS` | `30` | Delete daily log files older than this; `0` keeps everything |

---

## 5. Configure the Meta webhook

1. Expose the app over HTTPS (see Local dev / Deployment below). The endpoint is
   `https://<your-host>/webhook`.
2. Meta app → **WhatsApp → Configuration → Webhooks → Edit**:
   - **Callback URL**: `https://<your-host>/webhook`
   - **Verify token**: the same value as `META_VERIFY_TOKEN`
3. Subscribe to the **messages** field.
4. Confirm the subscription shows **Active**, or verify manually:

```bash
curl "https://<your-host>/webhook?hub_mode=subscribe&hub_verify_token=YOUR_TOKEN&hub_challenge=test123"
# → prints: test123
```

`GET /health` returns `{"status":"ok"}` for uptime checks.

---

## 6. Running locally

```bash
php -S 127.0.0.1:8090 -t public
# in another terminal, expose it:
cloudflared tunnel --url http://127.0.0.1:8090   # or: ngrok http 8090
```

Point the Meta webhook at the tunnel URL. Logs stream to `var/logs/app-YYYYMMDD.log`.

### Deployment on shared hosting (no rewrite rules)
`public/index.php` auto-detects its base path from `SCRIPT_NAME`, so the webhook also
works when URL rewriting is unavailable, e.g.:

```
https://<host>/wa-woocommerce/public/index.php/webhook
```

Upload the project (with `vendor/` and a filled `.env`) and use the `index.php/...`
form for the Meta callback URL.

### Housekeeping
Dedup marks are pruned automatically during traffic. Optionally add a daily cron for
dead sessions:

```bash
0 3 * * * php /path/to/project/bin/prune.php
```

---

## 7. Tests

```bash
php tests/run.php        # offline suite — drives the real Handler state machine
```

The suite fakes only the network boundaries (WhatsApp API, WooCommerce/WordPress, AI)
and the ffmpeg extractor. It currently reports **152 passed, 0 failed** on PHP 8.5.9 (macOS). Coverage:

- English-only start (no language step) and migration of legacy `lang_select` sessions;
- batched collection, accurate singular/plural media acknowledgements, duplicate media
  ids and content hashes;
- video acceptance: stored as video not image, frames reaching the AI, video-only
  preview with a missing-photo warning, create blocked without a photo, duplicate,
  cap, unsupported mime, oversized, unreadable video, late video invalidation;
- missing-info validation, no-SKU preview/payload, invalid prices;
- manual mode (no AI call before Submit & Analyze), plus opt-in automatic analysis via quiet-period drain, `tick(true)`, and `tick(false)` timing;
- AI retries on malformed output, model fallback on 503 but not 400, price-invention refusal;
- hierarchical category matching for the suggestion, duplicate leaf names, HTML entities,
  audience-aware gendered-branch guard, description-driven suggestion, root-first prompt
  hints, typed overrides/NONE, API-failure skip, no auto-creation;
- the manual picker: signed/expiring links, tamper and expiry rejection, every category
  listed, search field and escaping, a web pick attaching the id and reaching the preview,
  `NONE`, unknown/stale ids, numbered drill-down with `0`/`S`, the curated numbered
  parents, native list pages with `‹ Previous`/`More options ›`/`‹ Back`, and a sticky operator pick
  across re-analysis;
- the Submit & Analyze button reaches preview without `action_not_allowed`, and a duplicate
  tap during analysis is silent;
- image validation (corrupt / oversized / unsupported / download failure / cap / order /
  multiple images reaching both the AI and WooCommerce / late photo invalidation /
  sender isolation);
- version-bound preview actions, stale taps, cancel semantics, disabled publishing;
- draft payload correctness, real `MRP → regular_price` mapping, sale-price validation,
  currency-mismatch flagging, edit + FEATURE reordering;
- draft → publish update path, public customer URL on publish, duplicate confirmation
  protection, all/partial upload failure, uncertain-create reconciliation, WhatsApp send
  failure recovery;
- duplicate webhooks, concurrent users, session expiry, START guard, signature check,
  log redaction, secret-free state files, English-only catalog completeness;
- catalog unit tests for taxonomy normalisation, pricing and description hygiene.

The tests do **not** call Meta, the AI provider or the live WooCommerce store. Live
integration must be verified separately (see §9) and is not claimed by this suite.

Lint everything:

```bash
find public src tests bin -name '*.php' -exec php -l {} \;
```

---

## 8. Taxonomy sync and import

Read the authoritative store taxonomy (read-only, no writes) and export a tree:

```bash
php bin/sync-taxonomy.php
```

Import the reference taxonomy (`config/taxonomy-sharpestbest.json`) is **dry-run by
default** and never deletes, renames or moves categories:

```bash
php bin/import-taxonomy.php --file=config/taxonomy-sharpestbest.json
```

Applying requires all three: `ALLOW_CATEGORY_CREATE=true`, `--apply`, and
`--i-understand-this-writes-to-the-store`. Source-site ids are never reused as store ids.

Optional cron only when `AUTO_ANALYZE_ENABLED=true` (or for an explicit admin force with
`?force=1`), plus housekeeping:

```bash
* * * * * curl -fsS -X POST -H "X-Tick-Token: $TICK_TOKEN" https://<host>/tick >/dev/null
0 3 * * * php /path/to/project/bin/prune.php
```

---

## 9. Manual end-to-end verification

1. Send `START` to the WhatsApp test number.
2. Send one or more photos, a short video, **and** some details in any order
   (e.g. `MRP 1499`, `Sale price 1299`, `Title: ...`, `Category: Watches`).
3. Tap **Submit & Analyze**. The preview should appear; nothing should be analysed before
   that tap. Automatic analysis only happens if `AUTO_ANALYZE_ENABLED=true`.
4. When the picker message arrives, reply `1`–`5` for the parents, then tap through the
   native list that follows (`‹ Previous`/`More options ›` pages, `‹ Back` steps up). Numbers still
   walk the tree (`0` back, `S` select the branch, `NONE` skip). Correct audience with
   `AUDIENCE: Women`; a typed `Category: Bags` still overrides the picker.
   Check that the preview shows the category you picked.
5. Tap **Save as Draft**, confirm the product exists in WooCommerce as a **Draft** with
   images attached, then optionally tap **PUBLISH**. Publish is immediate unless
   `PUBLISH_CONFIRM=true`; the result must include a customer-facing product URL (not the
   wp-admin edit link).
6. Re-tap the same button or resend the webhook — no duplicate product appears.
7. Cancel after saving a draft — the WooCommerce draft must remain.

### CMS-mode verification

1. With `CMS_MODE=true`, send `START`, media and details, then **Submit & Analyze**.
2. The bot must reply `Saved to CMS · Ref #XXXXXXXX`; no preview, category picker or
   retailer-tag question may appear.
3. In WP Admin → WA CMS, confirm one row with status `NEW` and the expected media count.
4. Edit title/description/category/retailer tag if needed; use Regen only for copy.
5. Click Publish only when the row is final. Confirm the WooCommerce product and status
   `PUBLISHED` with its reference in the CMS log.
6. Use Cancel for entries that should never publish; the row remains with status
   `CANCELLED`. Delete is the only action that removes the row.

---

## 10. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Meta verification fails | Callback URL must be HTTPS and match `META_VERIFY_TOKEN`; check the `index.php/webhook` form on hosts without rewrites. |
| `signature_invalid` in logs | `META_APP_SECRET` is wrong, or a proxy altered the body. Signature verification is skipped when the secret is empty. |
| Webhook 404 | Base path not detected — use the `.../public/index.php/webhook` URL form. |
| Media upload fails | WP Application Password invalid/expired or `WOOREST_WP_USER` mismatch. |
| Video says it could not be read | `ffmpeg`/`ffprobe` missing, not executable, or not on `PATH`; set `FFMPEG_PATH` and check `var/logs` for `video_extract_failed`. |
| Category never attaches | No category was picked yet, the operator chose NONE, or a typed name did not match a real store category. Nothing is auto-assigned. |
| Picker button missing | `APP_URL` and the derived request host were empty, or the CTA send failed; the message then carries the link as text. |
| Picker link says expired | Links live `PICKER_TTL_MINUTES` (60 by default). Reply `PICK` in the chat for a fresh one. |
| Photos/videos missing from a burst | Check `media_queued`, `media_queue_item_done`, `media_queue_gave_up`, `media_rejected` (`too_large`, `mime`), and `inbox_retry`. Counts are unlimited; busy-state and failed-download items are queued in the session and retried by the next webhook or `/tick`. |
| Stuck on "Analyzing…" | `stale_analyzing_recovered` after `ANALYZING_STALE_SECONDS` (180) returns the session to collecting and accepts new media; the journaled message is replayed by `/tick`. |
| Products not created | Check `var/logs` for `product_create_failed`; a 401/403 means the WooCommerce REST key is wrong. |
| Product created twice | Check `product_saved` for `reconciled: true`. If duplicates exist, a store plugin may be stripping `_wa_submission_id`; reconciliation otherwise prevents them. |
| `product_create_failed` with `diagnostics.status: 500` | The write may still have succeeded. The bot re-reads by submission id; check `product_reconciled` and the diagnostics `server`/`cf_ray`/`body` fields. |
| Preview never arrives | Tap **Submit & Analyze** and confirm a photo or video was stored. If auto mode is enabled, check `AUTO_ANALYZE_INLINE` / cron `/tick`; `POST /tick` returns 403 until `TICK_TOKEN` is set. |
| Category is empty | No category was picked, or the operator chose NONE. Open the picker and pick one to attach it. |
| `/tick` returns 403 | `TICK_TOKEN` is empty or the header/query token does not match. |
| `/wp-json/` 404s | Leave `WOOREST_REST_STYLE=auto`; the app falls back to `index.php?rest_route=...`. |

---

## 11. Security notes

- `X-Hub-Signature-256` is verified on every POST when `META_APP_SECRET` is set.
- No credentials are hardcoded; all secrets come from `.env` (git-ignored).
- Logs redact registered secrets, bearer tokens, and secret-named keys.
- `/tick` is closed unless `TICK_TOKEN` is configured and matches (constant-time).
- Nothing is published without an explicit, version-bound confirmation.
- Categories are never created unless `ALLOW_CATEGORY_CREATE=true`, and the import
  script additionally requires `--apply` plus a written confirmation flag.
- Cancelling never deletes a saved WooCommerce draft.
- Never ship `.env` in an archive; `bin/package.sh` builds a secret-free zip.
