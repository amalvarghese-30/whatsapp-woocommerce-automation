# Engineering Report — v12

**Project:** WhatsApp → WooCommerce product automation
**Date:** 2026-10-26
**Runtime:** PHP 8.5.9 (CLI, macOS) · Slim 4 · Guzzle · JSON-file state
**Status:** Offline implementation and tests complete. **Live integrations are not verified.**

---

## 1. Executive summary

v12 adds audience/taxonomy intelligence, automatic category assignment from product copy,
multi-image handling, count-accurate acknowledgements, a Draft → Publish lifecycle, INR
price normalisation, copy hygiene and a public customer URL on publish. Collection is
manual by default: the owner sends everything, then taps **Submit & Analyze**. The older
quiet-period auto-analysis is opt-in via `AUTO_ANALYZE_ENABLED=true`. SKU has been removed
from the collection copy, AI schema, preview and WooCommerce payload.

The offline suite now has **121 tests, 121 passing, 0 failing**. All **24** PHP files in
`src/`, `public/`, `bin/` and `tests/` pass `php -l` with zero errors. A secret-free
archive was built and verified to contain **no `.env` file**.

What is **not** verified: real Meta webhook delivery, real WhatsApp media download/upload,
real Gemini/OpenAI calls, and real WooCommerce create/update/category/media operations.
Those require live credentials, host access and user authorisation (see §8).

---

## 2. What changed from v10

| Area | v10 | v12 |
|---|---|---|
| Analysis start | Manual ANALYZE button | Manual **Submit & Analyze** by default; quiet-period auto-analysis + `/tick` are opt-in; duplicate taps are silent |
| Acknowledgements | Per message | One per webhook batch; count updates when a later payload adds photos; persistent message-id dedupe |
| Audience | Not modelled | Men / Women / Unisex / Other / Unknown, with inferred/confirmed/user provenance |
| Categories | Flat name match | Hierarchical path, duplicate-name handling, normalisation, automatic assignment from copy, typed override/NONE, no invented ids |
| Images | Multiple, basic | Order-preserving gallery, content-hash duplicate rejection, late-photo invalidation, first-image featured |
| Prices | Raw string | INR parser, numeric `regular_price`, separate sale price, currency-mismatch warning |
| Descriptions | Raw AI copy | Meta/emoji/markup removal, validation, change reporting |
| Final actions | Draft / Publish / Edit / Cancel | Draft / Cancel / Publish (on by default); editing is a text command |
| Draft lifecycle | Terminal result | Resumable; Publish updates the same product |
| REST routing | Pretty `/wp-json/` only | `auto` → pretty, then `index.php?rest_route=` fallback |
| Taxonomy ops | None | Read-only sync/export, dry-run-first import with explicit write gates |
| Tests | 64 | 121 |

---

## 3. Evidence

| Check | Command | Result |
|---|---|---|
| Offline suite | `php tests/run.php` | **121 passed, 0 failed** |
| PHP syntax | `find src public bin tests -name '*.php' -exec php -l {} \;` | **24 files, 0 errors** |
| Test count | `grep -cE '^t\(' tests/run.php` | 121 |
| Source size | `find src -name '*.php'` | 6,473 lines |
| Test size | `tests/run.php` | 2,365 lines |
| Archive | `bin/package.sh` | secret-free; no `.env` |
| Secret scan | compare `.env` values against repo (excluding `.env`, `var/`, `dist/`, `vendor/`) | only non-secret model names matched documentation |

The exact final run ended with:

```
────────────────────────────────────────────────────────────
passed: 121   failed: 0
ALL TESTS PASSED
```

---

## 4. Verified behaviour (offline, fakes at network boundaries)

The suite drives the **real** `Handler`, `Conversation`, `JsonStore`, `Analyzer` (where
not scripted), `Taxonomy`, `Audience`, `PriceNormalizer`, `DescriptionSanitizer`,
`CategoryService` matching and `ProductService` payload mapping. Fakes exist only for
WhatsApp, WooCommerce/WordPress and the AI transport.

### 4.1 Manual analysis, with auto-analysis opt-in
- The normal trigger is the **Submit & Analyze** button; `DONE` remains a hidden alias.
- While auto-analysis is off, no AI call is made during collection, and `tick(false)`
  returns zero. This is the default (`AUTO_ANALYZE_ENABLED=false`).
- When auto-analysis is explicitly enabled, `tick(false)` honours the quiet period and the
  inline post-response drain runs after responding with no cron.
- `tick(true)` remains an explicit admin force and analyses a collecting conversation with
  photos immediately.
- A duplicate submit while `analyzing` is a silent no-op, never `action_not_allowed`.
- Sessions without photos are never analysed, manually or automatically.
- Manual `DONE`/`ANALYZE` without a photo replies with a "send a photo" message.
- `/tick` authorisation is constant-time; an empty expected token always denies.

### 4.2 Audience and category
- Neutral products remain `Unknown / Needs review`; no gender is forced.
- Explicit language ("for Men") is inferred and surfaced as inferred.
- Operator correction (`AUDIENCE: Women`) wins and is marked user-confirmed.
- Root categories are included first in the AI hint set, so a broad category such as
  Furniture is not hidden by a large store's leaf list.
- If the model names a missing child, the closest real path fragment is used (for
  example, "Home > Furniture > Chairs" resolves to the real Furniture category) before
  any generic fallback.
- The best real category is assigned automatically from the validated path, AI category
  name, title, tags/keywords and product copy (including the head noun of multi-word
  leaves such as `Wrist Watches`). There is no confidence prompt in the normal flow.
- A typed `Category:` wins; `Category: NONE` skips deliberately; neither invents an id.
- Full paths disambiguate duplicate leaves (`Mens > Wallets` vs `Womens > Wallets`).
- HTML-encoded names (`Art &amp; Posters`) are decoded for display and matching.
- `men` never substring-matches `women`.
- With an unknown audience, a neutral candidate is preferred whenever one exists; if none
  is ranked, a generic/root fallback is preferred. If the store offers only gendered
  branches, the best real category is still used rather than blocking the preview.
- Category API failure skips the category (no id, no question) and creation stays off.
- Re-analysis clears a stale automatic category before assigning again; typed/operator
  categories are preserved.
- Category creation is disabled by default and audited when enabled.

### 4.3 Images
- Corrupt, oversized and unsupported-mime images are rejected with a reason.
- Download failures are reported and do not break the session.
- Duplicate media ids are downloaded once; identical content under a new id is rejected.
- Gallery order is preserved; the first image is featured.
- Every accepted image (up to the cap) reaches the vision model; WooCommerce receives the
  full-size gallery. The AI gets a separate 1024px/q78 analysis copy, while the store gets
  the 1600px/q85 image, so speed improves without degrading uploads.
- A new photo after preview returns the session to collection and re-analyses.
- Two senders never share images.

### 4.4 Pricing
- `₹1,49,999.50` → `149999.50`, rendered `₹1,49,999.50` (Indian grouping).
- `Rs. 1499/-`, `INR 1499` and lakh separators parse correctly.
- MRP maps to WooCommerce `regular_price`; a sale price maps separately.
- Sale price at/above MRP is dropped and flagged.
- Currency mismatch is flagged and never silently converted.
- AI-invented prices are discarded when the user supplied none.
- SKU is not part of the schema, preview, or payload.

### 4.5 Lifecycle and idempotency
- Preview menu is Draft / Cancel / Publish by default, and Draft / Cancel when `ENABLE_PUBLISH=false`.
- Every action id is `epoch:version`-bound; stale taps are refused.
- Duplicate draft taps re-send the result without a second create or update.
- Draft → Publish updates the **same** product; no second create.
- Publish is immediate by default. `PUBLISH_CONFIRM=true` restores a version-bound
  second tap before a product goes live.
- The publish result reports a customer-facing product URL (response permalink, re-read
  product permalink, or `?p=<id>` fallback), never the wp-admin edit link.
- Cancel after a draft leaves the WooCommerce draft intact.
- All-upload failure aborts creation and keeps the preview for RETRY.
- Partial upload failure creates the product with a warning.
- Uncertain create is reconciled by `_wa_submission_id`, not blindly retried.
- A WhatsApp send failure after creation is recovered by RETRY without duplication.
- Duplicate webhook deliveries are processed once; a thrown handler releases the dedup mark.
- Concurrent senders have independent submissions.

### 4.6 Copy hygiene
- AI meta ("As an AI…", "Here's a product description:"), emojis, markdown and
  templated openers are removed.
- Real product sentences are preserved.
- The pipeline sanitises descriptions before preview, not just on direct use.

---

## 5. Unverified integrations (explicitly not claimed)

| Integration | Why unverified | What is needed |
|---|---|---|
| Meta webhook verification + signed POSTs | No live endpoint requested in this run | Deploy to HTTPS host, set `META_VERIFY_TOKEN`/`META_APP_SECRET`, run Meta verification |
| WhatsApp media download | No live Meta token used | Send a real photo from a test number |
| WhatsApp text/button/list sends | Fake client only | Live test number |
| Gemini/OpenAI vision analysis | Scripted/stubbed transport only | Provider key + quota, one real image |
| WooCommerce product create/update | Fake product service only | Store credentials, authorised test draft |
| WordPress media upload | Fake product service only | Application Password with media rights |
| Live category fetch / taxonomy sync | No store call made | `php bin/sync-taxonomy.php` (read-only) |
| `public/index.php` route wiring | Lint only; not booted against a live host | Deploy and `GET /health` |
| `/tick` HTTP endpoint | `TickAuth` unit-tested; route not booted | `POST /tick` with token on the host |
| LiteSpeed `rest_route` fallback | Logic unit-shaped, no live 404 exercised | Host verification |

**No claim of live success is made anywhere in this report or the README.**

---

## 6. Decisions and rejected alternatives

1. **Manual Submit & Analyze, not automatic analysis by default.**
   A store owner sends messy bursts, so the button gives one explicit analysis and one
   preview after they are done. Rejected: analysing during collection (surprising, and
   easy to trigger on an incomplete batch) or a synchronous call before the webhook 200
   (violates Meta's fast-ack expectation). The opt-in drain/`tick` path remains for
   deployments that prefer quiet-period analysis.

2. **Burst collection, then one analysis.**
   Rejected: analysing on every photo/text event would produce duplicate AI calls, acks
   and previews. `collect_seq`, the Submit button (or the opt-in quiet period) collapse a
   burst into one analysis.

3. **Automatic category assignment; no confidence prompt.**
   The old 0.72 attach threshold and numbered candidate list forced a blocking question
   even when the product copy clearly named a real category. v12 resolves the best real
   category from path/name/title/tags/description, keeps typed `Category:` and
   `Category: NONE` authoritative, and never invents an id. Rejected: keeping a
   confidence gate in the normal flow.

4. **Neutral preference, not a hard veto, for gendered categories.**
   With an unknown audience, a neutral/generic candidate is preferred whenever one is
   available. If no neutral candidate or generic fallback exists, the best real category
   is still used rather than blocking the preview. Rejected: leaving the category empty
   (breaks the “must assign” requirement) and silently forcing Men/Women when a neutral
   option exists.

5. **Submit & Analyze is idempotent and silent while analysis runs.**
   The root cause of `action_not_allowed` was a missing `ANALYZE` switch case; restoring it
   exposed the need to handle duplicate taps. Rejected: sending an error to a user who
   tapped a stale button.

6. **Publishing is immediate by default.**
   The final action set always includes Publish; `ENABLE_PUBLISH=false` exists for
   draft-only deployments. `PUBLISH_CONFIRM=true` is available for stores that want a
   version-bound second tap, but the default is one tap plus a public result URL. Rejected:
   making every publish pay a confirmation tax.

7. **Cancel never deletes a saved draft.**
   Rejected: silent destructive deletion. The draft survives; the operator can delete it
   in WooCommerce.

8. **SKU removed from the product model.**
   The owner never supplies one in this flow, and an AI-invented identifier has inventory
   consequences. Removing the field is safer than carrying an optional, half-trusted SKU
   through the schema and preview. Rejected: keeping an optional SKU input.

9. **Publish result uses a customer-facing URL.**
   Preference is response permalink → re-read product permalink → `?p=<id>`. Rejected:
   showing the wp-admin edit link as the “view product” result.

---

## 7. Security posture

- Secrets come from `.env` only; `.env` is excluded from git and archives.
- Logger registers Meta, AI, WooCommerce and tick secrets; redacts secret-named keys,
  `EAA…` tokens and `Bearer …`.
- State files contain conversation data only; a test asserts known secrets do not leak.
- `/tick` is disabled unless `TICK_TOKEN` is set; comparison is `hash_equals`.
- Category import refuses to write without `ALLOW_CATEGORY_CREATE=true`, `--apply` **and**
  `--i-understand-this-writes-to-the-store`.
- Packaging refuses an archive containing `.env` or credential-shaped strings.
- Publish is version-bound and immediate by default; `PUBLISH_CONFIRM=true` adds a second
  version-bound tap.

Residual risks:
- Conversation state and caches live on local disk (`var/`). A multi-node deployment or
  object-storage filesystem would break the per-sender lock and dedupe assumptions.
- Logs contain phone numbers and product titles (not secrets) and should be access-controlled.
- The `/tick` endpoint is a paid-action trigger; treat the token as a secret and rate-limit
  at the edge.

---

## 8. Live verification runbook (requires authorisation)

Do these in order; stop on the first failure.

1. **Deploy/config** — copy the archive, create `.env` from `.env.example`, set Meta, AI,
   WooCommerce and WordPress credentials, and set `TICK_TOKEN`.
2. **Boot** — `GET https://<host>/wa-woocommerce/public/index.php/health` → `{"status":"ok"}`.
3. **Read-only WooCommerce** — `php bin/sync-taxonomy.php` and confirm the exported tree
   matches the store; confirm no categories were created.
4. **Read-only AI** — run one analysis against a real image in a non-production harness,
   confirm JSON schema validation and no invented price.
5. **WhatsApp webhook** — complete Meta verification and subscribe to `messages`.
6. **One draft** — send `START`, one photo, `MRP 1499`; confirm no analysis happens before
   the button; tap **Submit & Analyze**, then **Save as Draft**. Verify exactly one
   WooCommerce draft, images in order, category id from the store, `regular_price=1499`.
7. **Idempotency** — resend the webhook and re-tap the draft button; verify no duplicate.
8. **Publish (authorised, test product only)** — publishing is on by default
   (`ENABLE_PUBLISH=true`), so tap **PUBLISH** and verify the same product id becomes
   `publish` immediately. Set `PUBLISH_CONFIRM=true` only if a second tap is required;
   `ENABLE_PUBLISH=false` for a deliberate draft-only setup.
9. **Tick** — with `AUTO_ANALYZE_ENABLED=true` (or `?force=1`), `POST /tick` with the token
   on a collecting conversation; verify one analysis and 403 without the token.

No live destructive action (publish, category create) should be run without explicit
operator approval on a test product.

---

## 9. Known limitations

- JSON-file state is single-host; locks are per sender and not distributed.
- Inline drain is constrained by PHP `max_execution_time`; use `/tick` for reliability.
- Taxonomy matching is heuristic; automatic assignment always picks a real category but can
  still choose the wrong branch. The preview is the correction point, and a typed
  `Category:` always overrides it.
- The vision model receives a 1024px analysis copy; very small text or fine serials may be
  harder to read than on the full image.
- No currency conversion: a mismatch is flagged, not converted.
- Publishing updates the product; it does not re-upload images (already attached).
- No automatic draft cleanup or unpublish.
- The AI prompt/schema can still produce plausible-but-wrong specs; the preview is the
  human gate, and fields are labelled AI-generated.
- The test suite is offline by design; API contract changes (Meta/Woo/AI) would not be
  caught until live verification.

---

## 10. Files added or materially changed

**New**
- `src/Catalog/Audience.php`
- `src/Catalog/Taxonomy.php`
- `src/Catalog/PriceNormalizer.php`
- `src/Catalog/DescriptionSanitizer.php`
- `src/Woo/TaxonomySync.php`
- `src/Webhook/TickAuth.php`
- `bin/sync-taxonomy.php`
- `bin/import-taxonomy.php`
- `bin/package.sh`
- `config/taxonomy-sharpestbest.json`
- `docs/ENGINEERING-REPORT-v12.md`

**Rewritten/changed**
- `src/Webhook/Handler.php` — v12 state machine, manual **Submit & Analyze** (optional auto-analysis), automatic category flow, stale-category refresh, draft lifecycle, public publish URL.
- `src/State/Conversation.php` — audience/draft/activity/sequence fields.
- `src/State/JsonStore.php` — locks, claims, `allSessions`, test path helper.
- `src/AI/Analyzer.php` — v12 schema, price anti-invention, audience hint validation, bounded output tokens.
- `src/Util/ImageProcessor.php` — full store image plus a smaller analysis-only image.
- `src/Woo/ProductService.php` — REST fallback, numeric price hardening, create/update, public permalink guarantee.
- `src/Woo/CategoryService.php` — taxonomy facade, automatic category assignment, neutral-category preference, guarded creation.
- `src/Catalog/Taxonomy.php` — path/name/keyword/description matching, multi-word head nouns, audience metadata.
- `src/Lang/Messages.php` — EN/HI v12 catalog (≥70 keys), customer-facing publish URL copy.
- `public/index.php` — v12 config, tick secret, `/tick` route.
- `tests/run.php` — 121-test offline suite.
- `.env.example`, `README.md` — v12 configuration and operations.

## 11. Archive

Built with `bin/package.sh`:

```
dist/wa-woocommerce-v12.zip
```

Verified: no exact `.env`, no `var/`, no logs/state, no `dist/`; `.env.example` included.
The packaging gate was negative-tested with a temporary `.env.production` and refused it.

---

## 12. Bottom line

The offline deliverable is complete and mechanically verified: **121/121 tests, 0 lint
errors, secret-free archive**. The product's live behaviour remains unproven until the
runbook in §8 is executed against the real WhatsApp, AI and WooCommerce endpoints with
operator authorisation.
