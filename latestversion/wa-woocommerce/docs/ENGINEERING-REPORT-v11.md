# Engineering Report — v11

**Project:** WhatsApp → WooCommerce product automation
**Date:** 2026-10-24
**Runtime:** PHP 8.5.9 (CLI, macOS) · Slim 4 · Guzzle · JSON-file state
**Status:** Offline implementation and tests complete. **Live integrations are not verified.**

---

## 1. Executive summary

v11 replaces the manual "ANALYZE" step with automatic, quiet-period analysis and adds
audience/taxonomy intelligence, multi-image handling, single-ack idempotency, a
Draft → Publish lifecycle, INR price normalisation and copy hygiene.

The offline suite now has **109 tests, 109 passing, 0 failing**. All **24** PHP files in
`src/`, `public/`, `bin/` and `tests/` pass `php -l` with zero errors. A secret-free
archive was built and verified to contain **no `.env` file**.

What is **not** verified: real Meta webhook delivery, real WhatsApp media download/upload,
real Gemini/OpenAI calls, and real WooCommerce create/update/category/media operations.
Those require live credentials, host access and user authorisation (see §8).

---

## 2. What changed from v10

| Area | v10 | v11 |
|---|---|---|
| Analysis start | Manual ANALYZE button | Quiet-period auto-analysis + optional `/tick`; DONE is an optional accelerator |
| Acknowledgements | Per message | At most one per collection window; persistent message-id dedupe |
| Audience | Not modelled | Men / Women / Unisex / Other / Unknown, with inferred/confirmed/user provenance |
| Categories | Flat name match | Hierarchical path, duplicate-name handling, normalisation, confidence, no forced gender |
| Images | Multiple, basic | Order-preserving gallery, content-hash duplicate rejection, late-photo invalidation, first-image featured |
| Prices | Raw string | INR parser, numeric `regular_price`, separate sale price, currency-mismatch warning |
| Descriptions | Raw AI copy | Meta/emoji/markup removal, validation, change reporting |
| Final actions | Draft / Publish / Edit / Cancel | Draft / Publish (on by default) / Cancel; editing is a text command |
| Draft lifecycle | Terminal result | Resumable; Publish updates the same product |
| REST routing | Pretty `/wp-json/` only | `auto` → pretty, then `index.php?rest_route=` fallback |
| Taxonomy ops | None | Read-only sync/export, dry-run-first import with explicit write gates |
| Tests | 64 | 109 |

---

## 3. Evidence

| Check | Command | Result |
|---|---|---|
| Offline suite | `php tests/run.php` | **109 passed, 0 failed** |
| PHP syntax | `find src public bin tests -name '*.php' -exec php -l {} \;` | **24 files, 0 errors** |
| Test count | `grep -cE '^t\(' tests/run.php` | 108 |
| Source size | `src/**/*.php` | 5,866 lines |
| Test size | `tests/run.php` | 2,106 lines |
| Archive | `bin/package.sh` | 566 files, 760 KB, no `.env` |
| Secret scan | compare `.env` values against repo (excluding `.env`, `var/`, `dist/`, `vendor/`) | only non-secret model names matched documentation |

The exact final run ended with:

```
────────────────────────────────────────────────────────────
passed: 109   failed: 0
ALL TESTS PASSED
```

---

## 4. Verified behaviour (offline, fakes at network boundaries)

The suite drives the **real** `Handler`, `Conversation`, `JsonStore`, `Analyzer` (where
not scripted), `Taxonomy`, `Audience`, `PriceNormalizer`, `DescriptionSanitizer`,
`CategoryService` matching and `ProductService` payload mapping. Fakes exist only for
WhatsApp, WooCommerce/WordPress and the AI transport.

### 4.1 Automatic analysis
- `tick(true)` analyses a collecting conversation with photos, with no ANALYZE text.
- `tick(false)` honours the configured quiet period.
- Inline post-response drain analyses after the quiet period with no cron.
- Sessions without photos are never auto-analysed.
- Manual `DONE`/`ANALYZE` without a photo replies with a "send a photo" message.
- `/tick` authorisation is constant-time; an empty expected token always denies.

### 4.2 Audience and category
- Neutral products remain `Unknown / Needs review`; no gender is forced.
- Explicit language ("for Men") is inferred and surfaced as inferred.
- Operator correction (`AUDIENCE: Women`) wins and is marked user-confirmed.
- A gendered leaf is **not** auto-attached when audience is unknown; it remains a candidate.
- Full paths disambiguate duplicate leaves (`Mens > Wallets` vs `Womens > Wallets`).
- HTML-encoded names (`Art &amp; Posters`) are decoded for display and matching.
- `men` never substring-matches `women`.
- Category API failure falls back to a typed name, attaches no id and creates nothing.
- Category creation is disabled by default and audited when enabled.

### 4.3 Images
- Corrupt, oversized and unsupported-mime images are rejected with a reason.
- Download failures are reported and do not break the session.
- Duplicate media ids are downloaded once; identical content under a new id is rejected.
- Gallery order is preserved; the first image is featured.
- A new photo after preview returns the session to collection and re-analyses.
- Two senders never share images.

### 4.4 Pricing
- `₹1,49,999.50` → `149999.50`, rendered `₹1,49,999.50` (Indian grouping).
- `Rs. 1499/-`, `INR 1499` and lakh separators parse correctly.
- MRP maps to WooCommerce `regular_price`; a sale price maps separately.
- Sale price at/above MRP is dropped and flagged.
- Currency mismatch is flagged and never silently converted.
- AI-invented prices are discarded when the user supplied none.
- AI-suggested SKUs are ignored; only an operator-supplied SKU reaches the payload.

### 4.5 Lifecycle and idempotency
- Preview menu is Draft / Publish / Cancel by default, and Draft / Cancel when `ENABLE_PUBLISH=false`.
- Every action id is `epoch:version`-bound; stale taps are refused.
- Duplicate draft taps re-send the result without a second create or update.
- Draft → Publish updates the **same** product; no second create.
- Publish requires a version-bound confirmation by default.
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

1. **Auto-analysis via post-response drain + `/tick`.**
   Rejected: a pure background worker (needs a daemon) or a synchronous analysis before
   the webhook 200 (violates Meta's fast-ack expectation). The drain is best-effort and
   the tick is the reliable path.

2. **Quiet period, not per-message analysis.**
   Rejected: analysing on every photo/text event would produce duplicate AI calls, acks
   and previews. `collect_seq` and `auto_analyze_at` collapse a burst into one analysis.

3. **Strong penalty for gendered categories with unknown audience (−0.30).**
   Rejected: a token bump (−0.08) still auto-attached an exact `Wallets` leaf into a
   gendered branch. The stronger penalty keeps it as a candidate (0.70) below the 0.72
   attach threshold while letting an explicit audience or path win.

4. **Path-first, then category-name-only matching, then full query.**
   Rejected: mixing title/keywords into the query diluted an exact `Watches` match below
   threshold. Explicit taxonomy paths are validated against the real store, so a matching
   path is unambiguous.

5. **Publishing available by default, with confirmation default-on.**
   Rejected: shipping a bot whose final action set omits Publish. `ENABLE_PUBLISH=false`
   exists for draft-only deployments; `PUBLISH_CONFIRM=true` still requires an explicit,
   version-bound second tap before a product goes live.

6. **Cancel never deletes a saved draft.**
   Rejected: silent destructive deletion. The draft survives; the operator can delete it
   in WooCommerce.

7. **AI SKU discarded.**
   SKUs are unique identifiers with inventory consequences; only an operator-supplied
   SKU is trusted.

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
- Publish is version-bound and confirmation-gated by default.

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
6. **One draft** — send `START`, one photo, `MRP 1499`; wait for auto analysis; tap
   **Save as Draft**. Verify exactly one WooCommerce draft, images in order, category id
   from the store, `regular_price=1499`.
7. **Idempotency** — resend the webhook and re-tap the draft button; verify no duplicate.
8. **Publish (authorised, test product only)** — publishing is on by default
   (`ENABLE_PUBLISH=true`), so tap **PUBLISH**, confirm, and verify the same product id
   becomes `publish`. Set `ENABLE_PUBLISH=false` only for a deliberate draft-only setup.
9. **Tick** — `POST /tick` with the token on a collecting conversation; verify one
   analysis and 403 without the token.

No live destructive action (publish, category create) should be run without explicit
operator approval on a test product.

---

## 9. Known limitations

- JSON-file state is single-host; locks are per sender and not distributed.
- Inline drain is constrained by PHP `max_execution_time`; use `/tick` for reliability.
- Taxonomy matching is heuristic; confidence threshold and candidate list are the safety net.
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
- `docs/ENGINEERING-REPORT-v11.md`

**Rewritten/changed**
- `src/Webhook/Handler.php` — v11 state machine, auto-analysis, draft lifecycle, acks.
- `src/State/Conversation.php` — audience/draft/activity/sequence fields.
- `src/State/JsonStore.php` — locks, claims, `allSessions`, test path helper.
- `src/AI/Analyzer.php` — v11 schema, price anti-invention, audience hint validation.
- `src/Woo/ProductService.php` — REST fallback, numeric price hardening, create/update.
- `src/Woo/CategoryService.php` — taxonomy facade, path-first matching, guarded creation.
- `src/Lang/Messages.php` — EN/HI v11 catalog (≥70 keys).
- `public/index.php` — v11 config, tick secret, `/tick` route.
- `tests/run.php` — 109-test offline suite.
- `.env.example`, `README.md` — v11 configuration and operations.

## 11. Archive

Built with `bin/package.sh`:

```
dist/wa-woocommerce-v11.zip
566 files · 760 KB
```

Verified: no exact `.env`, no `var/`, no logs/state, no `dist/`; `.env.example` included.
The packaging gate was negative-tested with a temporary `.env.production` and refused it.

---

## 12. Bottom line

The offline deliverable is complete and mechanically verified: **109/109 tests, 0 lint
errors, secret-free archive**. The product's live behaviour remains unproven until the
runbook in §8 is executed against the real WhatsApp, AI and WooCommerce endpoints with
operator authorisation.
