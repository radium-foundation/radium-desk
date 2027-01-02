## 4.2.318 — 2026-01-02 — To-Do full-form due_at fix + WhatsApp/realtime test hygiene (P8 / PR #819)

- **To-Dos:** `+ Details` / API `todos.store` with explicit `due_at` and no `due_preset` no longer clears due date (P6 quick-add presets unchanged).
- **Tests:** Invoice PDF Q&A assertion matches natural WhatsApp offer wording; dashboard realtime settings test avoids live Ably HTTP.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.317** / **`74c768bec`**.

## 4.2.317 — 2026-01-02 — To-Do quick-add next week, custom due, first-name assignees (P6 / PR #817)

- **To-Dos quick-add:** Due presets add **Next week** (next Monday 11:00 AM IST) and **Custom date…** with inline `datetime-local`.
- **Assignees:** Quick-add and manager filter show first-name labels; duplicate first names get last initial; logged-in user omitted below **Me**.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.316** / **`ba75c3e1d`**.

## 4.2.316 — 2026-01-02 — Invoice serial PDF sync, KPI delay dots, staff pendency Telegram (P5 / PR #815)

- **RD service invoices:** Strip empty `(Sr. No. )` on PDF lines; inject live Desk `serial_number` on presentation/regeneration without changing invoice number or totals.
- **Orders:** Auto `regeneratePresentation` on linked statutory PDFs when `serial_number` updates (safe try/catch).
- **Dashboard KPI strip:** Yellow/orange/red oldest-delay pill on WhatsApp and Email Intake cards (watchdog-aligned SLAs).
- **Watchdog:** Pendency Telegram also goes to logged-in, on-duty staff (`pendency_staff_names` config) with deduped recipients.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.315** / **`8413d8fa0`**.

## 4.2.315 — 2026-01-02 — Smarter human-like Ira replies: model/L0 read, AWB tracking, auth & OEM tips (P4 / PR #813)

- **Ira Read:** Vision extraction adds `device_model` and `is_l0_device`; inbox strip shows model chip and amber **L0** tag.
- **Media auto-reply:** L0 upgrade + L1 buy link; device photo quotes model/serial and asks the concern; non-customer non-Radium invoices route to Rs. 99 support + RD registration links.
- **Order tracking:** Hardware dispatch phrases and pasted 12–16 digit Shiprocket AWB replies with live status, courier, and tracking URL for verified owners.
- **Text IQ:** Fingerprint “not capturing / not ready” auth tips (EN/HI) and OEM server-issue follow-up after recent agent server-side notes.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.314** / **`f6eaa4478`**.

## 4.2.314 — 2026-01-02 — WhatsApp Inbox cleanup, dedupe guard & Ira Q&A polish (P3 / PR #811)

- **Needs Reply:** Self-serve Ira auto-replies clear the queue (handoffs stay); linked secondary chats clear when completion/driver templates deliver on the linked Primary number.
- **Noise filter:** Hindi business welcomes, devotional auto-greetings, and sub-60s post-template greeting bounces (when no safety signal) skip Needs Reply.
- **Agent sends:** 15-second server-side duplicate reply lock plus composer in-flight Send/Enter guard.
- **Inbox UI:** Stronger blue selected-thread highlight in the left sidebar.
- **Ira Q&A:** Duplicate-word vague greetings (`Hii Hii`), 5-minute per-thread auto-reply cooldown (except invoice PDF confirm), `temporary block` handoff guard, warmer Forgot Transaction ID opener (`Hi!` / `नमस्ते!`); default `qa_auto_reply_supervised_keep_needs_reply` **false**.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.313** / **`1d7caf328`**.

## 4.2.313 — 2026-01-02 — Ira Read inbox strip and attachment-aware media handoff (P2 / PR #809)

- **Media auto-read:** Gemini Vision + PDF text extraction now classify `attachment_type` (error screenshot, payment proof, device serial, invoice/order, other) with no extra API calls.
- **Ira handoff:** Photo/PDF `media_received` replies acknowledge what was sent (EN/HI) instead of the generic text handoff; order-lookup auto-reply and 24h handoff locks unchanged.
- **WhatsApp Inbox:** Light “Ira Read” strip on inbound media bubbles shows summary plus order/serial chips from `media_auto_read`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.312** / **`624cc236a`**.

## 4.2.312 — 2026-01-02 — Ira WhatsApp portal URL, Q&A dedupe, technical handoff & auto-away noise (P1 / PR #807)

- **Ira invoice links:** `StorefrontCustomerPortalUrl` ignores loopback, private IP, and non-HTTPS `order_lookup` spoke bases so customers get public HTTPS `/login` URLs on WhatsApp.
- **Q&A auto-reply:** Combine inbound burst text only after the latest outbound message; 24h per-thread dedupe by rule code and identical reply body; technical-error phrases hand off to support instead of matching sales/renewal rules.
- **Needs Reply:** Classify more WhatsApp Business auto-away greetings (English “thank you for contact” variants and common Hindi/Hinglish away text) as non-actionable when safety signals are absent.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.311** / **`25bdc8c0c`**.

## 4.2.311 — 2026-01-01 — Auto-reconcile Shiprocket AWB already-assigned rejections (P2 / PR #805)

- **Hardware fulfilment:** When Shiprocket `assign/awb` rejects with “AWB is already assigned”, Desk auto-binds the provider AWB via search (same as reconcile) so **Ship & Generate Label** completes in one click.
- **Tracking:** Provider-search AWB bind syncs live track status and pickup timestamps when the shipment is already pickup-generated at Shiprocket.
- **Alerts:** Suppress `awb_failed` operational alerts for already-assigned rejections that reconcile immediately.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.310** / **`e8a79dbf5`**.

## 4.2.310 — 2026-01-01 — Weekly/monthly/FY agent performance Telegram to owner DM only (P1 / PR #803)

- **Telegram:** Weekly, monthly, and FY agent performance leaderboards no longer post to the Radium Box team group by default; they route to the superadmin owner DM only unless `AGENT_PERFORMANCE_TELEGRAM_GROUP_WEEKLY_ENABLED`, `GROUP_MONTHLY_ENABLED`, or `GROUP_FY_ENABLED` is set.
- **Config:** Per-period group switches `group_weekly_enabled`, `group_monthly_enabled`, and `group_fy_enabled` (default `false`); daily still uses `group_daily_enabled`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.309** / **`257052704`**.

## 4.2.309 — 2026-12-31 — Shiprocket NDR/AWB alerts to dispatch team only (P4 / PR #801)

- **Notifications:** Shiprocket NDR, AWB/label failures, pickup failures, and related exception bells route to the dispatch/hardware email list (Avinash, Dileep, Sumit) — not operations admin or superadmin inboxes.
- **Routing:** `OperationalAlertType::ShiprocketException` uses `shiprocket_exception_emails`; role fallback is `hardware_team` only (no admin/superadmin merge).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.308** / **`fc2acf466`**.

## 4.2.308 — 2026-12-31 — Hardware product case close without transaction ID (P1 / PR #799)

- **Service cases:** Agents can close hardware **product** order cases (e.g. `RBP*`) without assigning a service reference (`transaction_id`); at least one remark is still required.
- **RD Service:** Non-product RD Service orders still require a service reference before agent close.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h` at release start; verified).
- Rollback target: **v4.2.307** / **`64954edd9`**.

## 4.2.307 — 2026-12-30 — HR half-day leave edit, expired UPI verify, Telegram leave line (P22 / PR #797)

- **Leave requests:** Management **Edit Dates** can switch an approved manual-exception **Full Day** leave to **Half Day (exception)** without policy/coverage re-blocking when dates stay within the approved window; validation errors keep the edit form open.
- **Customer UPI:** Expired WhatsApp/customer QR requests can be bank-verified when payment is confirmed; new customer requests default to **24h** expiry (POS counter UPI intents remain 60 min).
- **Telegram:** Daily compact **Leave:** line lists names only (no full-day login hours).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h`, verified).
- Rollback target: **v4.2.306** / **`08fe7797a`**.

## 4.2.306 — 2026-12-30 — POS counter add-ons for RD Service, warranty, and OTG (P21 / PR #795)

- **POS counter:** Hardware cart lines can include optional **RD Service** (1/2/3 Yr), **Warranty** (1/2/3 Yr), and **OTG** (Type-C / Micro-USB).
- **Sale records:** Selected add-ons appear on the sale page, internal invoice, and GST tax invoice.
- **UPI:** Add-ons stay on the cart through UPI payment confirmation.
- **Migrations:** 1 (`inventory_sale_lines.addons`, `DEPLOY_RUN_MIGRATIONS=1`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h`, verified).
- Rollback target: **v4.2.305** / **`baaf851fc`**.

## 4.2.305 — 2026-12-30 — Leave detail UX, Ira auto-close attribution, review popover dismiss (P20 / PR #793)

- **Leave requests:** `/leave-requests/{id}` shows leave details and actions first; stale **Manual review required** is hidden after a decision; Operational Impact is a compact summary with a full-breakdown toggle; Manage Leave uses **Edit Dates** and **Cancel Leave**.
- **Case closure:** Automatic closures attribute **Closed By** to **Ira**.
- **Customer 360:** The Review popover closes on outside click and Escape without closing the drawer.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h`, verified).
- Rollback target: **v4.2.304** / **`6c9f94b2d`**.

## 4.2.304 — 2026-12-30 — Leave override UX + reverse rejected approvals (P19 / PR #792)

- **Leave requests:** Authorized override uses a single **review notes** field (optional separate override reason); inline **Override limit/coverage** on pending index rows; **Details** link to the leave page; duplicate workspace nav removed on `/leave-requests`.
- **Service:** Managers with `leave-requests.manage` can re-approve **Rejected** requests via authorized override; audit includes `previous_status`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h`, verified).
- Rollback target: **v4.2.303** / **`4aba71b1a`**.

## 4.2.303 — 2026-12-30 — Authorized leave coverage override on approve (P17 / P18 / PR #791)

- **Leave requests:** Management-approved medical/urgent exceptions can bypass `LeaveCoverageGuard` on **approve** when **Authorized override** is checked (`leave-requests.manage` + reason). Overlapping-leave and payroll locks still enforced. Audit: `approval_source = authorized_override` on `LeaveApproved`.
- **UI:** Checkbox label clarifies override scope on `leave-requests/show`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261230T101911Z` (`<24h`, verified).
- Rollback target: **v4.2.302** / **`65a6719bd`**.

## 4.2.302 — 2026-12-30 — Blind Customer 360 review send + icon-only popover (P15 / P16 / PR #790)

- **Customer 360 Review:** Agents no longer see signed review URLs, copy actions, or `wa.me` links. **Radium Box Review** popover uses WhatsApp and Email icon buttons only.
- **WhatsApp:** Product reviews always send via Meta template `radium_product_review_request`; short links are minted only on send. Google Review WhatsApp works inside the 24-hour service window; outside the window, agents are directed to Email.
- **Email:** Added policy-safe **Google Review** request mail for branch-specific Google links.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.301** / **`edd049e52`**.

## 4.2.301 — 2026-12-30 — 1-click Customer 360 product review send via Meta WhatsApp Cloud (P9 / P10 / PR #789)

- **Customer 360 Review:** Product **WhatsApp** sends through Meta WhatsApp Cloud when enabled — `sendText` inside the 24-hour service window, otherwise template `radium_product_review_request` with customer name, order code, product name, and dynamic short-link button suffix.
- **Frontend:** `customer-360-review-request.js` opens `wa.me` only when the backend returns `whatsapp_url`; Cloud sends show **Sent on WhatsApp**.
- **Config:** `product_review_request_template_name` / `product_review_request_template_language` + inbox template preview in `config/whatsapp_cloud.php`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.300** / **`d3280eea8`**.

## 4.2.300 — 2026-12-30 — Suppress duplicate generic handoff after media auto-read (P4 / P5 / PR #788)

- **WhatsApp media auto-read / QA:** Delayed QA handoff reloads the inbound message and skips when media auto-read already sent an order lookup reply (cache, `media_auto_read.order_lookup_replied`, or outbound auto-reply after inbound).
- **Race guards:** Media order lookup marks inbound payload when a reply is sent; skips when any auto-reply already exists for that inbound. `SendWhatsAppCloudQaAutoReplyJob` passes a freshly reloaded message into the QA service.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.299** / **`e6a6e8ce3`**.

## 4.2.299 — 2026-12-30 — Ready Queue single color-shifted priority dot (P2 / P3 / PR #787)

- **Ready Queue:** At most one status dot per row — red (high priority only), amber (`Prior: AW-*` unlocked), or violet when both (tooltip `High Priority · Prior: AW-...`).
- **Frontend:** `resources/css/app.css`, dashboard partials (`service-case-row`, `aw-prior-badge`, combined badge).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.298** / **`78e01ae5`**.

## 4.2.298 — 2026-12-29 — Real WA/Email Customer Touches + compact UPI QR + disable deleted buy templates (P31 / P32 / PR #786)

- **Team Activity:** Customer Touches now include batched manual WhatsApp Cloud inbox replies and email inbox replies alongside existing audit-based effort events (templates not double-counted).
- **Send UPI QR:** Compact modal; bank segmented toggle; Order ID field removed from UI (backend `order_id` still optional).
- **Communication actions:** `buy_rd_service` / `buy_product` default disabled (deleted Meta templates); set `INTERAKT_TEMPLATE_BUY_RD_SERVICE_ENABLED=false` and `INTERAKT_TEMPLATE_BUY_PRODUCT_ENABLED=false` on production `.env`.
- **Frontend:** `resources/css/app.css`, `upi-qr-sender.js` (Vite build on deploy).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.297** / **`13a530e76`**.

## 4.2.297 — 2026-12-29 — Team Activity polish + WhatsApp switcher speed (P27 / P29 / PR #785)

- **Team Activity:** Assignment rows show `Assigned to <Name>` via batched user preload; serial updates show `old → new` when audit payloads include serial numbers; Presence sub-header spacing so columns do not collide with Latest Event.
- **WhatsApp Inbox:** Bounded outbound template status lookups (10-minute window, limit 25) with per-request cache; alternate-contact discovery split into indexed phone vs order queries; reuses resolved primary `Order` for the primary switcher.
- **Frontend:** `resources/css/app.css` (Vite build on deploy).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.296** / **`b9c3f201c`**.

## 4.2.296 — 2026-12-29 — WhatsApp media auto-reader for Ira order lookup (P24 / P25 / PR #784)

- **WhatsApp media:** `WhatsAppMediaOrderExtractor` reads order codes and device serials from inbound PDFs (`pdftotext`) and JPEG/PNG images (Gemini).
- **Ira:** Reuses the existing verified order lookup reply and takeover guards; unmatched or ambiguous media gets no lookup reply.
- **Config:** `WHATSAPP_MEDIA_AUTO_READ_ENABLED` (default `false`), enabled in production with `gemini-3.5-flash-lite`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.295** / **`35986ea44`**.

## 4.2.295 — 2026-12-29 — AW prior blinking red dot (P19 / PR #783)

- **Ready Queue / My Work:** Replaced amber **Prior: AW-…** text pill with compact pulsing red dot (`high-priority-dot`); full prior ref remains in `title` / `aria-label` / screen-reader text.
- **Frontend:** `resources/css/app.css` (Vite build on deploy).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.294** / **`1e941bf42`**.

## 4.2.294 — 2026-12-29 — Shiprocket delivery time + RadiumBox delivered callbacks (P17 / PR #782)

- **Shiprocket tracking:** Populate `shipments.provider_delivered_at` once when `provider_track_normalized` becomes `delivered`, reading `shipment_track[].delivered_date` with safe fallbacks.
- **RadiumBox callbacks:** Enqueue one `hardware.fulfilment.delivered` outbox event per eligible RadiumBox shipment on the delivery transition; `hardware_fulfilments.state` unchanged.
- **HTTP gateway:** `HttpBoxFulfilmentCallbackGateway` bound when `HARDWARE_FULFILMENT_CALLBACK_ENABLED=true` plus callback URL and `DESK_CALLBACK_SECRET`; non-RadiumBox workflow callbacks are not sent to the storefront.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.293** / **`ea51cedff`**.

## 4.2.293 — 2026-12-29 — WA auto-reply allowlist, human Ira invoices & order lookup (P11 / P12 / PR #780 / PR #781)

- **WhatsApp auto-replies:** Approved-host URL allowlist on rule save; audit trail on `WhatsAppAutoReplyRuleController`; QA shortening respects allowlist (`WhatsAppAutoReplyUrlAllowlist`).
- **GST invoices:** `commerce_auto_email_on_issuance` default **false** — no automatic email on commerce invoice issuance; manual agent / Ira on-demand flows unchanged.
- **Ira:** Warm RD order status replies (**no internal Reference No.**); storefront-aware customer portal URL; natural invoice confirmation (no **YES** gate); staggered PDF delivery with short closing line; greeting uses `Hi {name}` without `Ji`; cross-phone inbox note without backticks around template names.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261229T082717Z` (`<24h`, verified).
- Rollback target: **v4.2.292** / **`d948390b9`**.

## 4.2.292 — 2026-12-29 — WhatsApp switcher, auto-email GST invoices, Ira order lookup (P8 / P9 / PR #779)

- **WhatsApp Inbox:** Primary/alt phone switcher (`⇄ Primary` / `⇄ Alt`) without merging composers; muted secondary note when guide/invoice/tracking went to primary.
- **GST invoices:** `AutoEmailIssuedCommerceStatutoryInvoiceJob` emails issued commerce tax invoices (skips invalid email / prior audit); Ira free 24h **YES** invoice flow; paid Meta `tax_invoice_pdf` not auto-sent on issuance.
- **Ira:** Deterministic verified-phone order status for patterns like `RDS22198`; unverified / complaint wording still escalates to humans.
- **Frontend:** `resources/css/app.css` updates (Vite build on deploy); queue worker restart for new job.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup:** `20261229T082717Z` (fresh `cloud_uploaded`).
- Rollback target: **v4.2.291** / **`a32e55fda`**.

## 4.2.291 — 2026-12-29 — AW-* Ready Queue re-entry with amber badge (P5 / P6 / PR #778)

- **Already-whitelisted (`AW-*`) refs:** Unlocked open cases re-enter Ready Queue / My Work with amber **Prior: AW-…** badge; untouched `AW-*` cases stay **Completed**.
- **RD operators:** Auto-unlock on RD assign and explicit **Unlock for Fresh RD** (admin / operations_admin / superadmin); audit `service_case.aw_unlocked_for_rd`.
- **Ref re-entry:** Admin/RD can replace an unlocked `AW-*` OEM ref with a real ref; strict lock for non-unlocked `AW-*`.
- **Frontend:** Amber pill in `resources/css/app.css` (Vite build on deploy).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261228T083004Z` (`<24h`, verified).
- Rollback target: **v4.2.290** / **`07efc2db3`**.

## 4.2.290 — 2026-12-29 — Customer 360 refund method & payout ref clarity (P2 / P3 / PR #777)

- **Refund presentation:** Agent-facing method labels (OPM vs Radium Money), sanitized payout/wallet execution refs, and partial-refund deduction hints on `RefundRequest`.
- **Customer 360:** **Refund Completed** commercial state card shows Method, deduction-aware Amount, and Payout/Wallet Ref; refunds list shows method plus muted execution reference.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261228T083004Z` (`<24h`, verified).
- Rollback target: **v4.2.289** / **`ec079a6bd`**.

## 4.2.289 — 2026-12-28 — Pre-pickup cancel UX, refund gate & stock notes (P13 / P14)

- **Hardware fulfilment show:** Terminal cancelled-pre-shipment view — hide allocate, label, manifest, and dispatch noise after cancel-before-pickup (PR `#776`).
- **Customer 360 drawer:** Cancelled pre-shipment note; hide allocate and label/manifest actions when fulfilment is cancelled before pickup.
- **Refunds:** Allow refund request when all linked hardware fulfilments are cancelled pre-shipment and no serials remain allocated.
- **Cancel banner:** Refund/Order link opens Dashboard search for the source order.
- **Stock history:** Human-readable order references on serial allocation and return-release movements.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261228T083004Z` (`<24h`, verified).
- Rollback target: **v4.2.288** / **`95a4cffa4`**.

## 4.2.288 — 2026-12-28 — Hardware fulfilment show less-clutter polish (P11 / P12)

- **Hardware fulfilment show:** Declutter operator view — hide empty courier block, lift label/manifest/mark-ready actions into **Current step**, move Shiprocket audit IDs into **Advanced Details**, dedupe tracking sidebar, align Product & Serial grid (PR `#775`).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **DB backup (reuse):** `20261228T083004Z` (`<24h`, verified).
- Rollback target: **v4.2.287** / **`6293e89ae`**.

## 4.2.287 — 2026-12-28 — Hardware fulfilment show Blade compile hotfix (P10)

- **Hotfix:** Fix production 500 on `/inventory/hardware-fulfilments/{id}` caused by `@php($ppc = …)` compiling to invalid PHP; use `@php` block for pre-pickup-cancelled flash payload.
- **Tests:** Hardware fulfilment show `assertOk()` in `HardwarePrePickupCancellationTest`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.285** / **`16611e777`**.

## 4.2.286 — 2026-12-28 — Desk cancel-before-pickup for hardware fulfilments (P8)

- **Hardware fulfilment:** Cancel Before Pickup (Shiprocket cancel when applicable, shipment marked cancelled, serial restock, `CancelledPreShipment`) with reason + parcel-held confirmation on fulfilment show.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.285** / **`16611e777`**.

## 4.2.285 — 2026-12-28 — Keep syncing non-terminal RTO shipments (P7)

- **Shipment tracking batch:** Non-terminal `rto` rows (`RTO Initiated`, `RTO IN INTRANSIT`, etc.) stay in stale AWB polling; only `RTO Delivered` / `RTO Acknowledged` provider statuses are treated as terminal alongside `Delivered`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.284** / **`3e9bbd159`**.

## 4.2.284 — 2026-12-28 — Evening Brief AWO window, TEAM layout, To-Do Telegram HTML (P6)

- **Evening Brief:** `AWO` / `AWOC` use yesterday 20:00 IST → now when the evening brief runs at 20:00:02 (fixes a ~2s window reporting zero).
- **Evening Brief TEAM:** Seven-character labels with names left-aligned and metrics right-aligned in the `pre` block.
- **To-Do Completed Telegram:** HTML body with escaped content via optional `userTelegramParseMode()` on `UserTelegramChannel`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.283** / **`781215f42`**.

## 4.2.283 — 2026-12-28 — Sec-CH-UA-Mobile client hint for device class (P4)

- **Device classification:** Chromium mobile browsers sending `Sec-CH-UA-Mobile: ?1` are treated as mobile on the first request (even with a desktop User-Agent); `?0` or absent leaves laptop/desktop sessions unchanged.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.282** / **`b55cbdee0`**.

## 4.2.282 — 2026-12-28 — External courier in hardware popup without parcel blocker (P3)

- **Hardware external shipping:** Record manual/external courier AWBs from the dashboard action popup without Shiprocket parcel dimensions; parcel info stays optional. **Start Shipment** on external orders opens the external shipment UI (or blocker list) instead of a dead-end “Open Fulfilment” message.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.281** / **`50a5ac97f`**.

## 4.2.281 — 2026-12-28 — Manual invoice selection in Record lump-sum payment modal (P2)

- **Finance lump-sum / advance:** Staff can manually pick invoices after entering a total — checkbox toggles re-enable amount fields, **Clear** resets selections beside **Auto-FIFO**, and changing the total no longer wipes manual picks. Over-allocation shows in red on the summary line.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.280** / **`6b81179ad`**.

## 4.2.280 — 2026-12-28 — Mobile leave-only access for non-admin staff (P1)

- **Mobile Desk:** Authenticated staff who are not Super Admin / Admin / Operations Admin are restricted on mobile browsers to Leave Requests and required auth/absence-explanation routes; other Desk URLs redirect silently to leave requests (no warning banner). Admins and desktop sessions unchanged.
- **Navigation:** Minimal sidebar/navbar on restricted mobile sessions (Leave Requests + Logout).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.279** / **`85d6e33e3`**.

## 4.2.279 — 2026-12-27 — Finance payment long-reference idempotency fix (P3)

- **Finance Customer Payments:** Long bank narration `reference` values and max-length client `idempotency_key` values no longer overflow `VARCHAR(120)` on `customer_payments` / `payment_allocations` (fixes production 500 on `POST /finance/payments`). Legacy short keys are unchanged; long inputs use deterministic hashed keys.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.278** / **`e5a5c052c`**.

## 4.2.278 — 2026-12-27 — POS Sale Detail UI/UX polish (P2)

- **POS sale detail (`/pos/sales/{sale}`):** Workspace nav at the top; compact header, status pills, buyer/totals strip, and product rows. Serial numbers render as a pill grid with an inline filter when more than ten serials are on a line. Cancel and return actions sit side by side on wide viewports with sensible mobile stacking. Swap-modal and Shiprocket modal behavior is unchanged.
- **GST invoice / e-Invoice / shipping strips:** Icon-driven compact actions on the sale detail page; statutory copy and test-facing strings (`Statutory invoice:`, `View PDF`, `IRN:`, etc.) are preserved.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.277** / **`2df36ec11`**.

## 4.2.277 — 2026-12-27 — Commerce list UI polish and inline PO invoice upload (P1)

- **Commerce lists:** Compact headers, filter bars, and tables on Orders, Hardware Operations (Work / Open / Awaiting), Purchase Orders, and the three UPI index pages. Workspace nav sits at the top of each page. Existing filters, query params, permissions, and JS hooks are unchanged.
- **Purchase Orders:** Upload icon opens an inline Bootstrap modal that posts to the existing `purchasing.supplier-invoices.store` action. `redirect_to=purchase_orders_index` returns to the PO list; the dedicated create page is unchanged.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.276** / **`96d234490`**.

## 4.2.276 — 2026-12-26 — Purchasing PO invoice PDF visibility & clean filenames (P37)

- **Supplier invoice filenames:** `PurchasingDocumentService::buildSupplierInvoiceFilename()` for PO/vendor/invoice-number/date naming on new uploads and dynamic display/download for existing documents (no migrations).
- **Downloads:** R2 presigned URLs sign `response-content-disposition`; local/R2 responses use inline PDF + clean `Content-Disposition` filename.
- **PO show:** Invoiced badges, smart Record vs **+ Add another invoice** CTA, tab count pills, Supplier Invoices card on PO Details with PDF links; Payments tab PDF links.
- **UI:** Reusable red PDF icon partial on PO show, supplier invoice index/show (**PDF** pill on index).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.275** / **`25ade9403`**.

## 4.2.275 — 2026-12-26 — Purchasing UI/UX polish (PO & supplier invoices) (P36)

- **Purchase orders:** Header button alignment; index shows status badges, clickable PO numbers, and an **Invoice** column (Recorded / Pending + Upload).
- **Supplier invoices:** Create form PO summary bar, prefilled amounts, upload hints, validation errors, and Cancel/Back; index search, **Upload via PO**, and file attachment indicator; detail shows taxable amount and missing-document note.
- **Queries:** `withCount` for supplier invoices on PO index and documents on invoice index (read-only).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.274** / **`bfe151b2a`**.

## 4.2.274 — 2026-12-26 — WhatsApp quick-reply newline encoding hotfix (P35)

- **Hotfix:** `config/whatsapp_cloud.php` quick-reply bodies now use proper PHP `\n` escapes (real paragraph breaks); fixes mistaken `\\\n` literals shipped in **v4.2.273**.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.273** / **`5159935e5`**.

## 4.2.273 — 2026-12-26 — WhatsApp quick replies, agent URL shortening & 24h composer gate (P35)

- **WhatsApp quick replies:** Real newline breaks in `config/whatsapp_cloud.php`; apex `radiumbox.com` URLs; removed legacy `/upi-bank` quick replies and `hello_world` from the local template picker (Meta-approved templates unchanged).
- **Agent replies:** `WhatsAppCloudInboxController::reply()` shortens URLs via `ShortLinkService` (reuses static slugs such as `F3em`) with safe fallback on failure.
- **WhatsApp Inbox UI:** Inside the 24h window show **Quick Replies** + **₹ UPI QR** only; outside 24h show **Templates** + **₹** (slash quick-reply autocomplete disabled when expired).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.272** / **`69603ea2c`**.

## 4.2.272 — 2026-12-26 — WhatsApp UPI QR phone prefill & top-bar Send UPI QR (P34)

- **WhatsApp Inbox:** `₹` UPI QR button prefills customer name and phone from thread boot (`customerPhone` / `waId` / `contactName`); no immediate 422 when opening the modal.
- **Send UPI QR modal:** Skip `/upi/payment-requests/recent` when phone is blank; normalize 12-digit `91` numbers to 10-digit display.
- **Top bar:** `₹` quick-open **Send UPI QR** for cold IVR / phone-only callers when receiving accounts are configured.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.271** / **`809e8d9ca`**.

## 4.2.271 — 2026-12-26 — Hide pre-cutoff ingested rows from Hardware Dashboard (P33)

- **Hardware Dashboard:** `All` and `Scheduled` queues, workspace chip total, and legacy in-memory rows exclude `ingested` fulfilments tied to orders before **2026-09-05 00:00 IST** (legacy Sep backfill clutter); no DB deletes; Customer 360 and Search unchanged.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.270** / **`125a4fa04`**.

## 4.2.270 — 2026-12-26 — Post-RTO service case timeline, refund gate, and dashboard status (P32)

- **Hardware post-RTO:** Return serial release and close-without-reship now post deduped System Remarks on linked open service cases (same pattern as replacement close).
- **Refunds:** Standalone `RefundRequest` allowed for shipped/synced, `RtoClosedNoReship`, and RTO fulfilments after verified courier RTO plus return serial release (unblocks orders such as **RBP3261**).
- **Hardware ops queue:** Fulfilments awaiting post-RTO resolution show **Post-RTO Pending** / **Post-RTO Action** instead of **Awaiting Serial** / **Allocate Serial**.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.269** / **`bbaafb6e6`**.

## 4.2.269 — 2026-12-26 — Short-link apex normalization & WhatsApp auto-reply access (P30)

- **Short links:** `ShortLinkService` rewrites `www.radiumbox.com` targets to apex on `shorten()` / `upsert()`; new `short-links:normalize-radiumbox-apex` backfills existing rows (one-hop redirects on `ra8.in` slugs such as `F3em`).
- **WhatsApp Q&A admin:** `/whatsapp-inbox/auto-replies` gated by `whatsapp.auto-replies.manage`; inbox link uses `@can`; `whatsapp:auto-replies-access --grant` / `--revoke` for temporary full access (e.g. Dileep #4, Shubhanshi #6).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.268** / **`f9bee2078`**.

## 4.2.268 — 2026-12-26 — Hardware inclusive GST rounding for invoice issuance (P28)

- **Hardware invoices:** `HardwareInclusiveGstReconciler` tolerates up to **2 paisa** inclusive drift and **5 paisa** exclusive drift when projecting GST from authoritative `line_total`, and derives legal slabs when `tax ÷ taxable` is within **0.10%** (unblocks **RBP3793** / SKU 342).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.267** / **`8efce5216`**.

## 4.2.267 — 2026-12-26 — WhatsApp auto-replies admin console overhaul (P27)

- **Superadmin UI (`/whatsapp-inbox/auto-replies`):** Compact searchable/filterable/sortable rules table with Add/Edit Bootstrap modals; KPI strip (master switch, supervised mode, short links, rule counts); Dry-Test with optional `wa_id` and WhatsApp-style reply preview; **Top Unmatched Queries (7d)** tab with one-click Test and prefill Add Rule.
- **Read-only helper:** `WhatsAppAutoReplyUnmatchedQueryService` (5-minute cache) surfaces unreplied inbound text phrases from `whatsapp_cloud_messages`, excluding messages auto-replied within 10 minutes.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.266** / **`570809a58`**.

## 4.2.266 — 2026-12-26 — WhatsApp auto-reply short links & CTA matching (P26)

- **WhatsApp Q&A / offline auto-reply:** Reply text runs through `ShortLinkService::shortenUrlsInText()` (reuses static `ra8.in` slugs when present) so auto-replies show short links in live sends and Dry-Test.
- **Matching:** Punctuation-normalized triggers, expanded vague greetings, commerce-order segment detection, all business order-ID prefixes for non-customer handoff, bare order ID → **QA-208** for existing customers, and a **2-hour** configurable human-reply mute window (was 24h).
- **Ops:** `php artisan whatsapp:sync-qa-cta-rules` appends website click-to-chat CTA phrases and creates **Forgot Transaction ID** rules **QA-020** / **QA-211** when missing.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.265** / **`cce82d97d`**.

## 4.2.265 — 2026-12-25 — Telegram owner brief cleanup (P25)

- **Telegram (18:30):** Super-admin daily performance table drops the `Idle` column (idle time remains in Desk / Workforce 360).
- **Evening Brief:** `Extra` in TEAM SUMMARY lists agents only when active desk seconds exceed expected shift seconds; `RB Sync` is labeled **Order Sync**; `ORDERS (TODAY)` is ordered RDS → … → Others → Total.
- **AWO / AWOC:** Morning and Evening counts use the prior **20:00 IST** Evening Brief anchor through report time (report-to-report window).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.264** / **`788558856`**.

## 4.2.264 — 2026-12-25 — Skip ZeptoMail `554 5.1.8` false-positive suppressions (P22)

- **Mail:** ZeptoMail `hardbounce` webhooks with `554 5.1.8` recipient-suppression diagnostics no longer create a new local `email_suppressions` row unless that address was already actively suppressed; outbound events in `zeptomail_outbound_emails` are unchanged. Real SMTP hard bounces (e.g. `550 5.1.1 User unknown`) still upsert suppressions.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).

## 4.2.263 — 2026-12-25 — Shorter ra8 slugs & customer link shortening (P15)

- New auto-generated short links use **4-character** slugs (with a safe fallback to 5 on collision).
- Customer-facing hardware tracking, notification email, and communication-action links shorten through `ra8.in` when short links are enabled, without double-shortening links that are already on `ra8`.
- WhatsApp schedule templates still use tracked tokens only; Interakt CTA button path suffixes stay compatible with existing Meta URL prefixes.

## 4.2.262 — 2026-12-25 — Short-io CSV import format & ra8 KVM8 preload (P13)

- **Short links:** `desk:import-short-io-csv` reads Short-io exports (`Short URL`, `Original URL`, blank `Clicks`) — extracts slugs from full short URLs (case preserved, e.g. `K`), and skips root / `shortio-bundle://` rows as `skipped` (not errors).
- **Ops:** KVM8 `radium_desk.short_links` loaded with all **26** production redirects from `ra8-short-io-links.csv`; pre-DNS `Host:` header checks pass on KVM8 LiteSpeed.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- **Config:** `SHORT_LINK_ENABLED=false` until Owner DNS cutover to **`187.127.129.16`**.
- Rollback target: **v4.2.261** / **`8796714aa`**.

## 4.2.261 — 2026-12-25 — Send UPI QR modal polish (P12)

- **Send UPI QR:** Compact 2-column form layout and a clearer footer (full-width WhatsApp send, Download QR / Copy Message side by side).
- **UPI:** Receiving account dropdown shows bank name and UPI VPA with a Primary badge on the first account (no masked last-four digits).
- **Copy Message:** Copies a customer-ready payment note with UPI ID, payee, and reference for WhatsApp, email, or SMS.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.260** / **`fa2b7c727`**.

## 4.2.260 — 2026-12-25 — Self-hosted ra8 short links (P11)

- **Short links:** Desk can host `ra8.in` redirects from a new `short_links` table, with admin create/edit, click counts, and Short-io CSV import. Public shortening stays off (`SHORT_LINK_ENABLED=false`) until the 27 imported links and DNS cutover.
- **Reviews:** Customer 360 product review URLs stay on the current long RadiumBox links while shortening is disabled.
- **Migrations:** additive `short_links` table only (`DEPLOY_RUN_MIGRATIONS=1`).
- Rollback target: **v4.2.259** / **`5731476c8`**.

## 4.2.259 — 2026-12-25 — IndusInd UPI primary, RDP/legacy reviews, PEVCLEAKIT map (P10)

- **UPI:** Idempotent `desk:setup-indusind-upi-primary` creates/enables IndusInd `radium@upi` as the first POS/Customer receiving account and keeps HDFC enabled as secondary. Receiving order uses VPA/bank, not alphabetical `bank_name`.
- **Reviews:** Customer 360 accepts `RDP*` orders. Pre-2026-12-07 orders and `RDP*` orders without a signed RadiumBox review link fall back to the RadiumBox product page plus nearest Mumbai/Delhi Google review (`https://ra8.in/mumbai` / `https://ra8.in/delhi`) with a 1-click branch override.
- **SKU:** `PEVCLEAKIT` maps to canonical `RBEVOLISCK` (Box model_id 342) via `channel_sku_maps` and the inventory SKU alias layer.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.258** / **`d85a0d0e6`**.

## 4.2.258 — 2026-12-25 — 14-day mailbox-full soft-bounce outbound cooldown (P1)

- **Mail:** ZeptoMail `soft_bounce` events with mailbox-full diagnostics (`4.2.2` / `5.2.2`, quota / storage markers) add a **temporary** `email_suppressions` row for **14 days** (configurable); cooldown auto-expires or clears on later `delivered` / `opened` webhooks without downgrading permanent `hard_bounce` / NXDOMAIN / Zoho / manual rows.
- **CLI:** Idempotent `mail:suppressions --backfill-soft-bounces --days=14 [--apply]`.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.257** / **`f144bf73`**.

## 4.2.257 — 2026-12-24 — UPI verify credits Customer 360 Radium Money wallet (P12 / PR TBD)

- **P12:** Customer / WhatsApp UPI verification with **Credit to Customer's Radium Money Wallet** now resolves the same Central Wallet as Customer 360 (order-bound `customer_id` and verified email), instead of provisioning a duplicate phone-only wallet when only `desk_email` credentials exist.
- **Customer 360:** Desk-originated ledger credits (`source_system` `radium_desk`, including UPI verify) appear in the wallet transaction list by default.
- **Tests:** `UpiPaymentRequestV2Test` regression for order-bound phone `9266166524`-style identity and `+91` phone formatting.

## 4.2.256 — 2026-12-24 — Hardware post-RTO support-order serial sync & close-gate trust (P11)

- Post-RTO replacement close updates the linked support `Order` serial to the replacement unit, backfills blank `product_name` / `device_model` from commerce lines, and records a case remark for open service cases.
- Hardware fulfilment AWB sync backfills blank support-order product/model fields from commerce.
- Service-case close no longer blocks on IRA serial warnings when the support-order serial matches Desk inventory / post-RTO replacement allocation (RD-Service self-entered serial rules unchanged).
- New idempotent repair artisan: `desk:hardware-sync-support-orders` (`--dry-run`, `--apply`, `--order=`, `--all-open`).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.255** / **`bf93b7d4`**.

## 4.2.255 — 2026-12-24 — Dynamic UPI QR v2: copy fix, wallet credit, Finance nav, Shipra UX, WA utility template (P9)

- Send UPI QR modal: embedded receiving accounts, client-side validation, JSON-safe `/upi/payment-requests*` errors (no HTML parse failures).
- WhatsApp UPI QR: 24h direct media with automatic `radium_upi_payment_request` utility-template fallback (image header + 4 body params); delivery mode recorded on `sent_via`.
- Shipra verification: default Radium Money wallet credit (`upi_payment_request:<id>` idempotency), status tabs, inline verify, Finance **UPI Verification** nav with pending badge, agent **Customer Paid — Ping Shipra** (Desk + Telegram).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.254** / **`e4000327`**.

## 4.2.254 — 2026-12-24 — POS UPI intents 500, Superadmin verify access, caption & C360 order ID (P8)

- **Superadmin** can open POS **UPI verify** and **Customer UPI QR** without direct `pos.payments.verify` assignment (`PosAccess`).
- Customer 360 / Send UPI QR accepts alphanumeric business order numbers (`RA3506774`, `RBP…`, etc.) on recent + create JSON APIs; receiving accounts always load in the modal.
- WhatsApp UPI caption is four lines (no trailing scan/pay instruction block).
- **Migrations:** none in this release (`DEPLOY_RUN_MIGRATIONS=0`). If production is missing `pos_payment_intents`, re-run migration `2026_09_04_220100_create_pos_payment_intents_table` once before smoke (table dropped / migration row out of sync).
- Rollback target: **v4.2.253** / **`19e1e835`**.

## 4.2.253 — 2026-12-24 — Customer 360 Send UPI QR click propagation fix (P7)

- **Send UPI QR** opens from Customer 360: panel `stopPropagation()` no longer blocks `[data-upi-qr-open]`; document delegation uses capture phase.
- Modal backdrop stacks above the Customer 360 drawer when opened from the drawer.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.252** / **`63316e49b`**.

## 4.2.252 — 2026-12-24 — UPI QR body modal, MARC 11 Mantra vendor, refund close guard (P6)

- Render **Send UPI QR** once in `app` layout with document-level open binding and body teleport (`z-index` 1095).
- **MARC 11** (and `marc11` / L1 aliases) warranty checks resolve to **Mantra**, not Morpho.
- Close service cases without serial/reference when commercial state is **Refund Completed** or reason is **Customer Cancelled**.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.251** / **`21738bc58`**.

## 4.2.251 — 2026-12-24 — Hardware Needs Action keeps ready-for-shipment until AWB (P5)

- Stocked fulfilments without an AWB (`Ready for Shipment`, `Awaiting Invoice`, and pre-AWB stages) stay in **Needs Action** until Shipping (AWB assigned).
- SQL `HardwareNeedsActionSqlQuery` and PHP `HardwareFulfilmentOperationalRow` classifier stay in parity; badge `needs_action` count matches `hw_filter=needs_action` rows.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.250** / **`65ff714f6`**.

## 4.2.250 — 2026-12-24 — UPI QR sender modal bootstrap import + z-index (P4)

- Fix Send UPI QR modal not opening in Vite bundles (`import * as bootstrap` fallback when `window.bootstrap` is undefined).
- Stack UPI QR modal above Customer 360 drawer; enable Download / Copy without pre-creating a payment request.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.249** / **`9250c835`**.

## 4.2.249 — 2026-12-24 — Dynamic UPI QR sender + hardware workspace refresh (P2/P3 / PR #734)

- Dynamic UPI QR PNG sender (POS, Customer 360, WhatsApp Inbox); `upi_payment_requests` table and verification queue (`pos.payments.verify`).
- `desk:setup-hdfc-upi` for live HDFC Phil Technologies VPA `8434384343@upi`.
- Hardware action dialogs clear page cache and refresh the workspace immediately after successful mutations.
- **Migrations:** additive `upi_payment_requests` only (`DEPLOY_RUN_MIGRATIONS=1`).
- Rollback target: **v4.2.248** / pre-deploy RIP on KVM8.

## 4.2.248 — 2026-12-23 — Customer 360 product review signed URL match (P20 / PR #733)

- Compare submitted review links to storefront refetch by scheme, host, and path (ignore rotating `expires` / `signature` query params).
- Copy, WhatsApp, and email dispatch use the freshest signed URL from the integration response.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.247** / **`40bfd249`**.

## 4.2.245 — 2026-12-23 — Compact Customer 360 top card + commerce serial fallback (P12 / PR #730)

- Merged Customer 360 context card (status bar, device facts, other orders with S/P badges).
- `OrderCommerceDisplaySerialResolver` falls back to linked commerce metadata for display and universal search serials.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.244** / **`95576428`**.

## 4.2.244 — 2026-12-23 — RDS commerce serial sync, backfill command, Order History Completed badge (P11 / PR #729)

- Project `RDS*` commerce `serial_no` onto `orders.serial_number` (ingest + RadiumBox sync).
- `desk:backfill-rds-missing-serials` for one-time restoration of missing RDS serials.
- Order History **Completed** badge when service cases are closed.

## 4.2.243 — 2026-12-23 — RadiumBox SKU map for RBP3697 (P9)

- Owner-approved `radiumbox_com` map: `1744 → RBIRIUNIV1` (legacy catalog `RBPBIOIRI1`) for hardware order **RBP3697** / **CO-039439** (Single Iris Scanner IriUniverse-One).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.242** / **`7bef16407`**.

## 4.2.242 — 2026-12-23 — Customer 360 header Order No. + global search polish (P7)

- Customer 360 operations header shows linked **order_id** for product orders; inquiry / no commerce order number uses **`#SC…`** via `display_reference`.
- Navbar universal search polish: rounded input group, dashboard-only live suggestions (min 5 chars), Enter on email/WhatsApp inbox opens Customer 360 drawer on single exact match.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.241** / **`bbf860ee`**.

## 4.2.241 — 2026-12-23 — RadiumBox SKU maps for RBP3713 (P6)

- Owner-approved `radiumbox_com` maps: `615 → RBMORPHS60` (PMTMORPH60) and `676 → RBADAPTBIO` (PMORXADAPT) for hardware order **RBP3713** / **CO-039652**.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.240** / **`8128fb1f`**.

## 4.2.240 — 2026-12-23 — Dashboard live refresh query storm + F5 KPI cache (P5)

- Request-scoped `InboxAcknowledgmentDetector` shared across WhatsApp inbox + noise filter (eliminates ~1.7k closing-ack `EXISTS` on `/dashboard/live` cold refresh).
- Short TTL cache for live operational KPIs + queue chip counts (`DashboardLiveRefreshMetricsCache`); batched legacy verification preload before service-case row render.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.239** / **`8be6e7cb`**.

## 4.2.239 — 2026-12-23 — WhatsApp inbox threads() query optimization (P2/P3)

- Batch human-outbound preload for closing-ack / 24h desk-reply checks; memoize actionable-inbound scan; hydrate display previews only for visible inbox rows (bounded SQL vs prior ~3,541-query storm).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.238** / **`b3d81fba`**.

## 4.2.238 — 2026-12-22 — Correct Device Identity on legacy imported service orders (P22)

- **P22:** Customer 360 **Correct Device Identity** is available for legacy imported RD service orders (`legacy_source` set, no Cashfree payment id) with the same agent permission, live serial validation, model-switch confirmation, and audit trail as Cashfree-paid orders; inquiry, hardware, and unpaid non-legacy orders stay blocked.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.237** / **`4c1f1f09`**.

## 4.2.237 — 2026-12-22 — High-signal notification routing matrix + IVR bell cleanup (P19)

- Config-backed recipient routing for refund manual review, late-login blocks, low stock, and Shiprocket RTO; ACPL sync-failure alerts debounce until repeated failures in a rolling window.
- Self-assignment no longer creates assignment bell/telegram side-effects; incoming call screen-pop stays live without persistent `New Caller` / `Incoming Call` database bell rows (opt-in via `DESK_NOTIFY_IVR_PERSISTENT_BELL`).
- Rollback target: **v4.2.236** / **`152b457af`**.

## 4.2.236 — 2026-12-22 — Stop auto-assigned service case bell noise + Ira system actor (P19)

- Desk assignment/reassignment bell notifications fire only for **manual** (`assignment_origin=manual`) ownership changes; round-robin, intake routing, and other automated assignments no longer flood agent notification inboxes.
- Service case assigned/reassigned notification copy attributes automation actors as **Ira** (via `AutomationIdentityService`) instead of the system user's human first name (e.g. Ravi).
- Rollback target: **v4.2.235** / **`b91d2564`**.

## 4.2.235 — 2026-12-22 — Storefront read-only customer POS orders API (P18)

- **P18:** Authenticated spoke integration **`GET /api/integrations/v1/customer-pos-orders`** (Bearer / `X-Desk-Token`) returns completed POS product sales for a customer `phone` and/or `email` with line items, serials, payment summary (incl. Radium Money), Shiprocket tracking, and 60-minute signed statutory GST invoice PDF URLs.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.234** / **`5b345b28`**.

## 4.2.234 — 2026-12-22 — POS counter price/line typing without cart re-render (P15)

- **P15:** POS cart **Price** and GST-inclusive **Line** inputs update sibling fields and checkout totals in-place on `input` (no `renderCart()` / focus loss); `toFixed(2)` formatting runs on `blur` only.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.233** / **`23ef1e5f`**.

## 4.2.233 — 2026-12-22 — Customer 360 order history UI polish + service shipping label fix (P15)

- **P15:** Customer 360 **Order history** matches native stitch card layout (compact two-line rows, channel pills, subtle **Current** marker) and sits **below Payment & invoice**.
- **P15:** RD Service / digital orders no longer show **`Unknown`** as shipping — shipping/AWB badges only on POS (and future hardware) rows; service rows show **Pending / Active / Completed** status badges and separate payment summary when present.
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.232** / **`f8a0966d`**.

## 4.2.232 — 2026-12-22 — Customer 360 order-history render + POS catalog-inclusive add-to-cart (P14 hotfix)

- **P14:** Fix Customer 360 drawer 500 when **Order history** renders ISO-8601 `order_date` strings from `CustomerOrderHistoryService` (POS + service rows) through `AppDateFormatter::date()`.
- **P14:** POS counter add-to-cart treats catalog **selling price as GST-inclusive** — new lines back-calculate ex-GST **Price** via `PosRetailInclusiveLineGst` (e.g. ₹599 → ₹507.63 + ₹91.37 tax = ₹599 total).
- **Migrations:** none (`DEPLOY_RUN_MIGRATIONS=0`).
- Rollback target: **v4.2.231** / **`bdd3f2cd`**.

## 4.2.231 — 2026-12-22 — POS GST-inclusive line, Shiprocket dispatch, C360 POS history (P12 / PR #716)

- **P12 (PR #716):** POS counter **Line (incl. GST)** two-way sync with ex-GST **Price** (paise-safe `PosRetailInclusiveLineGst`); completed POS sales **Ship via Shiprocket** from sale detail (AWB, label, tracking refresh); Customer 360 **Order history** includes POS product sales by phone/email.
- **Migrations:** `2026_12_22_150000_add_inventory_sale_id_to_shipments_table`; `2026_12_22_150001_allow_shipments_without_commerce_order_for_pos` (nullable `shipments.commerce_order_id`, unique `inventory_sale_id`).
- **DB backup:** fresh verified backup required before migrate (medium-risk).
- Rollback target: **v4.2.230** / **`0b0f5ec0b`**.
- Application merge (PR #716): **`aa733f23e652f20ce024f97595dbe1b309841bf7`** (feature **`f5b06d27c`**).

## 4.2.230 — 2026-12-22 — Post-RTO hardware fulfilment close actions (P10 / PR #715)

- **P10 (PR #715):** Post-RTO hardware actions on fulfilments stuck in Needs Action / Awaiting Serial after RTO return serial release: **Allocate Replacement Serial & Close** (deduct branch stock, preserve `invoice_serials`) and **Close RTO — No Reship** (required reason, no stock change). Terminal states `rto_replacement_closed` / `rto_closed_no_reship`; metadata audit only.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- **DB backup (reuse):** `20261222T081617Z` (`cloud_uploaded`) — fresh backup not required for this low-risk deploy.
- **Pre-RIP:** `RIP-221226-1349-radium-desk-post-v4229-p7-pos-wallet-6bfe8d0` (live `6bfe8d01` / v4.2.229).
- Rollback target: **v4.2.229** / **`6bfe8d01`**.
- Application merge (PR #715): **`a98f07338aaff2723c4c8534385d6bedf7c10369`** (feature **`d06870ad2`**).

## 4.2.229 — 2026-12-22 — POS order lookup + Radium Money wallet (P7 / PR #714)

- **P7 (PR #714):** POS Retail Counter customer fetch by previous Order ID (RBP/RD/RDS/POS) or phone; auto-fill billing/GST; live Radium Money balance; full or split wallet payment with Cash/HDFC/INDUS/Unpaid; server-side wallet debit with sale; finance journal integration.
- **Migrations:**  —  (nullable , ; finance account **2100** Radium Money Wallet Liability if missing).
- **Seeder:** .
- **DB backup:** **** () before migration.
- **Pre-RIP:** **** (live **** / ).
- Rollback target: **v4.2.228** / ****.
- Application merge (PR #714): ****.

## 4.2.228 — 2026-12-22 — Split-tender PSC wallet refund cap (P5 / PR #713)

- **P5 (PR #713):** Permanent split-tender pre-shipment cancellation and wallet refund cap: infer wallet tender when `commerce_orders.wallet_tender_amount` is NULL; wallet refunds may use combined paid total; Cashfree/OPM stays capped at external leg; channel ingest persists storefront wallet/tenders into `wallet_tender_amount`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- Rollback target: **v4.2.227** / **`61a41bf1`**.
- Application merge (PR #713): **`cfc12683336a984b6466047fae940033267c22c1`**.

## 4.2.227 — 2026-12-22 — Legacy Order Preview Cashfree + customer order ID (P2 / PR #712)

- **P2 (PR #712):** Legacy Order Preview shows Cashfree order ID and customer order ID; RD-service lookup correlates customer-facing IDs with gateway IDs so device model and serial render when customer ID differs from Cashfree ID (e.g. RD218593 vs RD3379180).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- Rollback target: **v4.2.226** / **`2e39f996`**.
- Application merge (PR #712): **`7760350eff909b37f49ddc9bc2b73b2ef96d711d`** (includes feature **`1fc3ac38`**).

## 4.2.226 — 2026-12-21 — Evening Brief shorthand & order volume watchdog headers (P39 / PR #711)

- **P39 (PR #711):** Compact Evening Brief health shorthand and order volume watchdog headers.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- Rollback target: **v4.2.225** / **`4520f5cd`**.
- Application merge (PR #711): **`2a94fe9b86913623fc0cd68da43ebe8e8871fe87`**.

## 4.2.225 — 2026-12-21 — Compact Telegram reports + Ira watchdog alerts (P34 / PR #710)

- **P34 (PR #710):** Compact owner Telegram agent-performance and weekly mobile-usage tables (`<pre>` SS1 layout); cleaner Ira watchdog alerts (order surge, reply pendency, channel silence). Default `owner_compact_mode` true in config; `pendency_cooldown_minutes` default 60.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- Rollback target: **v4.2.224** / **`a79b109f`**.
- Application merge (PR #710 merge): **`0ff110ec4cfbeed01470ebd007734158eaa66b36`** (includes squash **`4218cf964`**).

## 4.2.216 — 2026-12-21 — Business Watchdog Phase 2 channel silence and reply pendency (P11 / PR #700)

- **P11 (PR #700):** Owner watchdog Phase 2 — BonVoice/WhatsApp/email channel silence detection and WhatsApp/email reply pendency alerts; scheduled every 15 minutes during business hours; no change to Phase 1 order/site alerts.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- DB backup **`20261220T203003Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Pre-RIP: **`RIP-211226-0950-radium-desk-pre-p12-watchdog-p2-eac0f49`** (live **`eac0f49c5`** / `v4.2.215`).
- Rollback target: **v4.2.215** / **`eac0f49c5c10271dc6fe43c20db0b9938fc149fa`** (short **`eac0f49c`**).
- Application merge (PR #700 squash): **`473ee7e6e84f5fed5577792b6826a3d7583f3497`** (short **`473ee7e6`**).

## 4.2.215 — 2026-12-20 — Evening Brief order prefix breakdown (P22 / PR #699)

- **P22 (PR #699):** 8:00 PM Evening Brief adds a compact `ORDERS (TODAY)` block with IST-day counts by business order ID prefix (`TO`, `RBP`, `RB`, `RDP`, `RDS`, `RN`, `RNP`, optional `Other`); morning brief unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- DB backup **`20261220T062923Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: **v4.2.214** / **`14f0861c040b31a933ceecb7889f7488e22f3058`** (short **`14f0861c`**).
- Application merge (PR #699 squash): **`5e8ff6df1d2f9d83467844b0d79290df7accfd59`** (short **`5e8ff6df1`**).

## 4.2.214 — 2026-12-20 — Mobile owner brief width + silent business watchdog (P7/P17 / PR #697 & #698)

- **P7 (PR #697):** Owner morning/evening Telegram briefs use 27-character `<pre>` rows so lines do not wrap on mobile.
- **P17 (PR #698):** Silent-unless-urgent owner business watchdog (order volume + site health); calibrated surge floors (15+ extra orders, product surge min 15); enable with `OWNER_WATCHDOG_ENABLED=true`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- DB backup **`20261220T062923Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: **v4.2.213** / **`6aa9290e5d300ec4b4260552612662a873a6f225`** (short **`6aa9290e`**).
- Application merge (PR #697 squash): **`34a91b98fdb5b033463aff4c5d8ff920a8828abd`** (short **`34a91b98`**).
- Application merge (PR #698 squash): **`9dbbffe47`** (includes surge-floor calibration on **`feat/p17-silent-business-watchdog-phase1`**).

## 4.2.213 — 2026-12-20 — Telegram owner brief — true AWOC, Sunday present, compact headers (P5 / PR #696)

- **P5 (PR #696):** True AWOC from audit-backed `AwOrderDailyCountService`; Sunday-duty **Present** in owner briefs; compact morning/evening Telegram headers (no redundant AWO/AWOC legend).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`. No schema change.
- DB backup **`20261220T062923Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Pre-RIP: **`RIP-201226-1201-radium-desk-pre-v42213-p5-dad11ea`** (live **`dad11ea3c`** / `v4.2.212`).
- Rollback target: **v4.2.212** / **`dad11ea3c`** (short **`dad11ea3`**).
- Application merge (PR #696 squash): **`40fd3012bca1828a01855706ec6a02efedcc99cf`** (short **`40fd301`**).

## 4.2.212 — 2026-12-20 — Hourly smart Gmail Spam rescue (P1 / PR #695)

- **P1 (PR #695):** Read-only Gmail Spam rescue for matched customer mail (existing customer email or Radium order ID in subject/body); scheduled hourly 9 AM–7 PM IST via `inbound-email:rescue-gmail-spam`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- DB backup **`20261219T193913Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Pre-RIP: **`RIP-201226-0109-radium-desk-pre-v42212-p2-fef2c88`** (live **`fef2c881027abc04543927b6ce1cbdb1aff15a65`** / `v4.2.211`).
- Rollback target: **v4.2.211** / **`fef2c881027abc04543927b6ce1cbdb1aff15a65`** (short **`fef2c881`**).
- Application merge (PR #695 squash): **`6b930a3dfddb0cb4d91b0e8496c83f49df1d0464`** (short **`6b930a3`**).

## 4.2.211 — 2026-12-19 — Compact HTML Telegram owner digests + AWO/AWOC (P31/P32 / PR #694)

- **P31/P32 (PR #694):** Compact `<pre>` HTML owner morning/evening Telegram digests; AWO/AWOC counts; evening health fixes (WhatsApp Cloud, uptime clamp); Cashfree row shows missing orders; Extra footer includes overtime labels.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- DB backup **`20261219T164619Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Pre-RIP: **`RIP-191226-2216-radium-desk-pre-v42211-p32-ddaf907`** (live **`ddaf9072f43a9aa1e9c3d3bfae3057ad7cd2f3ee`** / `v4.2.210`).
- Rollback target: **v4.2.210** / **`ddaf9072f43a9aa1e9c3d3bfae3057ad7cd2f3ee`** (short **`ddaf9072`**).
- Application merge (PR #694 squash): **`a915469297ca1a578a840719a8a8a1165a50cffb`** (short **`a915469`**).

## 4.2.210 — 2026-12-19 — Ira warm personalized vague greeting (P29 / PR #693)

- **P29 (PR #693):** Warm, personalized Ira reply for vague greetings (Hi/Hello/namaste) using customer first name from contact/order profile when available.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- DB backup **`20261219T144919Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Pre-RIP: **`RIP-191226-2020-radium-desk-pre-v42210-p30-9bdad49`** (live **`9bdad49436dd7bd9c027fb7e6324617f04d17882`** / `v4.2.209`).
- Rollback target: **v4.2.209** / **`9bdad49436dd7bd9c027fb7e6324617f04d17882`** (short **`9bdad494`**).
- Application merge (PR #693 squash): **`39bc56517893295f2d0fcf29215775404a7de944`** (short **`39bc565`**).

## 4.2.209 — 2026-12-19 — Ira Phase 2 WhatsApp Q&A for existing customers (P28 / PR #692)

- **P28 (PR #692):** Phase 2 Q&A auto-replies for `existing_customer` segment — 10 rules (`QA-201`..`QA-210`) with live order/RD/invoice lookups, invoice PDF send, and superadmin breadcrumb fix.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change. Seed via `whatsapp:seed-qa-rules` (no `--force`); activate `META_WHATSAPP_QA_AUTO_REPLY_PHASE=phase_2` after Owner approval of new rules.
- DB backup **`20261219T135912Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Pre-RIP: **`RIP-191226-1930-radium-desk-pre-v42209-p28-b9a76d4`** (live **`b9a76d45035adb7fdee828c3380f1419c41be38e`** / `v4.2.208`).
- Rollback target: **v4.2.208** / **`b9a76d45035adb7fdee828c3380f1419c41be38e`** (short **`b9a76d4`**).
- Application merge (PR #692 squash): **`006045c89d00195b74372fe616e56983091f9bcf`** (short **`006045c`**).

## 4.2.208 — 2026-12-19 — Gmail internalDate for inbound email received_at (P25 / PR #691)

- **P25 (PR #691):** `InboundEmailReceivedAtResolver` prefers Gmail `internalDate` for inbound `received_at`; safer RFC `Date` fallback and weekday-safe header parsing.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- DB backup **`20261219T124129Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Pre-RIP: **`RIP-191226-1812-radium-desk-pre-v42208-p25-a681b3a`** (live **`a681b3ac5`** / `v4.2.207`).
- Rollback target: **v4.2.207** / **`a681b3ac5`** (short **`a681b3a`**).
- Application merge (PR #691 squash): **`92a35deb21121270793d7bffc86fcb48b13e9c66`** (short **`92a35de`**).

## 4.2.207 — 2026-12-19 — WhatsApp Ira label, Q&A auto-replies (seeded dark), thread notes, bubble wrap fix (P20/P21/P22 / PR #690)

- **P20/P22 (PR #690):** WhatsApp inbox shows **Ira** label on auto-reply bubbles; same-language Phase 1 Q&A rules via `whatsapp:seed-qa-rules` (14 rules; `META_WHATSAPP_QA_AUTO_REPLY_ENABLED` stays **false** until Owner review).
- **P20/P22:** Internal `whatsapp_thread_notes` on any thread; composer bubble text overflow fix.
- **P21 (PR #690):** Configurable **20–50s** random delay before Ira Q&A job dispatch; delayed job aborts if a human agent replied or burst dedupe handles a newer inbound.
- **Migrations:** `2026_12_19_120000_create_whatsapp_thread_notes_table` — deploy with `DEPLOY_RUN_MIGRATIONS=1`; `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- DB backup **`20261219T114955Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: **v4.2.206** / **`7db310889`** (short **`7db3108`**).
- Application merge (PR #690 squash): **`50f185f11911b35c8b35a4aca30f79cbb481955b`** (short **`50f185f`**).

## 4.2.206 — 2026-12-19 — WhatsApp Needs Reply noise filter + 38 EN/HI quick replies (P19 / PR #689)

- **P19 (PR #689):** `WhatsAppInboundNeedsReplyNoiseFilter` excludes business auto-away greetings, punctuation-only pings, post-reply closing acks within 24h, and sticker inbounds from Needs Reply counts; media inbounds (including empty captions) remain actionable.
- **P19:** Expanded `config/whatsapp_cloud.php` `quick_replies` to **38** EN/HI entries; slash menu matches shortcut, label, or body.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change. Application + frontend assets only.
- Rollback target: **v4.2.205** / **`47b874825`** (short **`47b8748`**).
- Application merge (PR #689 squash): **`587e2d99e12dea11ed90089135fcebeb9099a126`** (short **`587e2d9`**).

## 4.2.205 — 2026-12-19 — Clear customer invoice RD/Warranty/OTG descriptions and Online CF payment mode (P13/P14 / PR #688)

- **P13/P14 (PR #688):** Customer-facing statutory PDF invoices show **RD**, **warranty**, and **OTG** from configurable hardware variant metadata (`HardwareConfigurableVariantDisplay`).
- **P13/P14:** Cashfree gateway payments render as **Online CF** on customer invoices via `CustomerFacingPaymentMode` (Simple PDF renderer).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change. Backend PHP only.
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations).
- Rollback target: **v4.2.204** / **`f758a250f60e4c6cbe012cc1971ea4b53f394369`** (short **`f758a25`**).
- Application merge (PR #688 squash): **`3682411363c6bd3a15fb1ebb028ce41366de0307`** (short **`3682411`**).

## 4.2.204 — 2026-12-19 — Single canonical Refunds dashboard URL and Ready Queue row density parity (P11 / PR #687)

- **P11 (PR #687):** `GET /refunds` redirects to `/dashboard?workspace=refunds` (preserves queue/filter query params; default `status=pending`); Finance Refunds nav and pending-refunds KPI link directly to the dashboard workspace (no redirect hop).
- **P11:** Refund Queue table rows match main Desk Ready Queue compact density — status pill sizing, typography, and compact eye action button (CSS + workspace row partial).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change. **Vite** CSS publish required (`app.css` dashboard refunds table rules).
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations).
- Rollback target: **v4.2.203** / **`33754e5d8f098b059f0b14aaafac51ce0c1314a9`** (short **`33754e5d`**).
- Application merge (PR #687 squash): **`5002730c4b1ced18cd992e9bc512ee22afe896d2`** (short **`5002730`**).

## 4.2.203 — 2026-12-19 — Unified calm dashboard Refunds queue, slide-over review drawer, and compact detail page (P9 / PR #686)

- **P9 (PR #686):** Unifies `/refunds` with the dashboard Refund Queue — **All** chip, compact search, collapsible advanced filters, and soft pastel status pills; replaces the legacy giant filter list and loud badges.
- **P9:** Refund row / eye opens a right-side **review drawer** (`?drawer=1`) with Escape/backdrop close and **Open full page**; `/refunds/{id}` renders the same compact detail partial (overview, action panels, collapsible lifecycle/hardware/remarks).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change. **Vite** CSS/JS publish required (`refund-review-drawer`, dashboard/refunds pages).
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations).
- Rollback target: **v4.2.202** / **`aebf0b8ae9e4489e19a7c23e115c215a8287fd97`** (short **`aebf0b8a`**).
- Application merge (PR #686 squash): **`23d84fcd6b86bea0bf2f96321dcdca829614f957`** (short **`23d84fc`**).

## 4.2.202 — 2026-12-19 — Cashfree auto-recovery 2-band IST schedule (10m business hours / hourly off-hours) (P7 / PR #685)

- **P7 (PR #685):** `cashfree:auto-recover-missing` runs every **10 minutes** during **8:00–18:59 IST** (`7-59/10 8-18 * * *`) and **hourly at :07** during **19:00–07:59 IST** (`7 19-23,0-7 * * *`), with named scheduler mutexes and config keys `business_hours_start/end`, `off_hours_minute`, and `timezone`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations).
- Rollback target: **v4.2.201** / **`57f203c5132b250bcfc85ad7a3a063f0251e8a7e`** (short **`57f203c`**).
- Application merge (PR #685 squash): **`e7ab3a8dd662eb36cedaf43f474b45ef448b6d9f`** (short **`e7ab3a8`**).

## 4.2.201 — 2026-12-19 — Serial waiting visibility, Customer 360 serial timeline, admin Waiting tab, and RadiumBox 429 backoff (P5 / PR #684)

- **P5 (PR #684):** Clear identity-correction waiting and restore Action Required when a valid manual serial is entered, even if RadiumBox is rate-limited (`RECONCILIATION_REQUIRED` / `FAILED` / HTTP 429); invalid serials and business holds remain gated.
- **P5:** Customer 360 Timeline shows Order-level `serial.assigned` as **Serial number updated** with actor, timestamp, and new/previous serial; admins see the **Waiting Customer** dashboard tab (zero-count hide unchanged).
- **P5:** RadiumBox enrichment honors `Retry-After` or jittered 60/180/600s backoff on HTTP 429; new `desk:repair-stuck-serial-waiting` command (dry-run default, `--apply` to repair stuck `serial_number` waiting states).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Post-deploy:** run `php artisan desk:repair-stuck-serial-waiting` (dry-run) then `--apply` to unblock orders such as **`RB2837`** / incident **#87165**.
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations; repair command mutates waiting state only).
- Rollback target: **v4.2.200** / **`9ddcea9dbb0474e98015b06f97022c83b9629a2f`** (short **`9ddcea9`**).
- Application merge (PR #684 squash): **`17e440aa3f905507e5fa6e78ed0399132bf87ac6`** (short **`17e440a`**).

## 4.2.200 — 2026-12-19 — To-Do accountability & UX overhaul (In Progress/Urgent, auto-reminders, Desk + Telegram, digests, escalations) (P4 / PR #683)

- **P4 (PR #683):** To-Do accountability & UX overhaul — **In Progress** / **Urgent** states, smart auto-reminders & snooze, mandatory completion notes on delegated High/Urgent tasks, Admin Nudge & Team Accountability view, dashboard overdue strip, dual Desk + Telegram notifications, 10 AM / 4 PM digests, and auto-escalation.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` (additive `2026_12_19_095000_add_accountability_columns_to_todos_table` only).
- **Post-deploy:** Owner-authorized KVM8 `.env` cutover — `TODO_TELEGRAM_NOTIFICATIONS_ENABLED=true`, `TODO_TELEGRAM_DIGEST_ENABLED=true`, `TODO_ESCALATION_ENABLED=true`; then `php artisan config:clear`.
- **Fresh verified DB backup required** before migrate (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: **v4.2.199** / **`5f26ae2d7854a10f62f246ddf124573623cb9880`** (short **`5f26ae2`**).
- Application merge (PR #683 squash): **`08b4f9f4c94ce25288c9de0444decd4c912f956d`** (short **`08b4f9f`**).

## 4.2.199 — 2026-12-19 — Remove unused Finance → Amazon Reconciliation SP-API module and drop settlement tables (P2 / PR #682)

- **P2 (PR #682):** Reverts PR #681 — removes Finance → **Amazon Reconciliation** SP-API module (unused, deployed dark).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` (`2026_12_19_014000_drop_amazon_settlement_tables` drops `amazon_settlement_lines`, `amazon_settlement_reports`).
- **Post-deploy:** remove `AMAZON_SP_API_*` keys from production `.env` and `php artisan config:clear`.
- **Fresh verified DB backup required** before migrate (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: **v4.2.198** / **`84390ffb8faf057b3198888a92a3fba5c8e79b7d`** (short **`84390ff`**).
- Application merge (PR #682 squash): **`5f26ae2d7854a10f62f246ddf124573623cb9880`** (short **`5f26ae2`**).

## 4.2.198 — 2026-12-19 — Finance → Amazon Reconciliation (SP-API India Flat File V2 settlements + Leak Finder, deployed dark) (P13 / PR #681)

- **P13 (PR #681):** Finance → **Amazon Reconciliation** — India SP-API Flat File V2 settlement sync, bank UTR match, KPI strip, CSV export, and Refund/Reimbursement Leak Finder; `amazon:sp-api:ping` and daily 06:15 IST schedule when enabled.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` (additive `2026_12_18_180000_create_amazon_settlement_reports_table`, `2026_12_18_180100_create_amazon_settlement_lines_table` only).
- **Config:** `AMAZON_SP_API_ENABLED=false` (default). Do not enable live SP-API credentials until Owner authorizes KVM8 `.env` cutover.
- **Fresh verified DB backup required** before migrate (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: **v4.2.197** / **`f082ce2f5964dc6f993584c47107af8f11745e65`** (short **`f082ce2`**).
- Application merge (PR #681 squash): **`097f7803a2a1033ed26cb81ca2d309a9df334d6a`** (short **`097f780`**).

## 4.2.197 — 2026-12-18 — Pre-send hard-bounce & NXDOMAIN email suppression guard (P10 / PR #680)

- **P10 (PR #680):** Global `MessageSending` listener blocks or strips suppressed outbound recipients before SMTP; ZeptoMail `hardbounce` webhooks upsert active `email_suppressions`; optional cached NXDOMAIN/MX guard; `php artisan mail:suppressions` for Zoho CSV import, ZeptoMail backfill, and per-address release.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` (additive `2026_12_18_120000_create_email_suppressions_table` only).
- **Post-deploy:** Owner-authorized backfill from `zeptomail_outbound_emails` hard bounces and Zoho SuppressionList CSV (`mail:suppressions`).
- **Config:** `MAIL_HARD_BOUNCE_SUPPRESSION_ENABLED=true`, `MAIL_NXDOMAIN_GUARD_ENABLED=true` (defaults).
- **Fresh verified DB backup required** before migrate (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: **v4.2.196** / **`6bef9471ca768e5c41034f1baf329bcc6797ca9a`** (short **`6bef9471`**).
- Application merge (PR #680 squash): **`9411f9fff3addc02d1cbdf58880af4e5c9357920`** (short **`9411f9f`**).

## 4.2.196 — 2026-12-18 — Auto Leave leave-approval audit event fits production `audit_logs.event` (P8 hotfix)

- **P8 hotfix:** Shorten workforce audit event for approved-leave Auto Leave reversal to **`workforce.attendance.auto_leave.leave_approved`** (≤50 chars) so reconciliation can write `audit_logs` on production MariaDB.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- Rollback target: **v4.2.195** / **`995357e3ca768e5c41034f1baf329bcc6797ca9a`** (short **`995357e3`**).

## 4.2.195 — 2026-12-18 — Reverse Auto Leave when overlapping leave is approved (P6 / PR #679)

- **P6 (PR #679):** Approving a leave request (manual, manual exception, or auto-approval) reverses any still-active same-day `workforce_auto_leave_incidents` inside the covered date range and reconciles `auto_leave_non_login` attendance to approved leave (`reversed_by_approved_leave:{leave_request_id}`).
- **P6:** `workforce:reconcile-approved-leave-auto-leaves` defaults to `--dry-run`; `--apply` backfills historical overlaps (optional `--user`, `--date`). Owner-approved post-deploy reconciliation for Jayram **2026-12-17** incident **#17** → leave **#138**.
- **P6:** Monthly Auto Leave grace ladder excludes `reversed_by_approved_leave` only; HR Mark Present and login auto-resolve behavior unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Fresh verified DB backup required** before any `workforce:reconcile-approved-leave-auto-leaves --apply` (Owner-approved 1-row write).
- Rollback target: **v4.2.194** / **`6d4e3edb61ed9d6b07da101d753d36eba852a4a1`** (short **`6d4e3ed`**).
- Application merge (PR #679 squash): **`e7f633f60738fcef10e0b59c097edaaa3fc845e6`** (short **`e7f633f`**).
- Production application code at tag head includes reconciliation command and in-transaction reversal from merge SHA **`e7f633f`**.

## 4.2.194 — 2026-12-18 — Agent performance Telegram OOM fix and routing (P1 / PR #677)

- **P1 (PR #677):** `operations:send-agent-performance-telegram` avoids 128M CLI OOM by selecting clip columns only, paging work sessions with `chunkById(200)`, and bounded orphan-timeout lookups; raises positive CLI `memory_limit` below 512M to 512M.
- **P1:** Weekly report schedule **Monday 09:30 IST** (`30 9 * * 1`); weekly window Monday 00:00:00 through Sunday 23:59:59 IST. Monday Sunday Duty to owner DM (`sunday_duty`); owner default is full all-staff report when not group-routed.
- **P1:** Daily leaderboards and late/no-login stay out of the team group (`AGENT_PERFORMANCE_TELEGRAM_GROUP_DAILY_ENABLED=false`, `TEAM_TELEGRAM_NO_LOGIN_GROUP_ENABLED=false`). Weekly/monthly/FY use the group when enabled; owner DM skipped when the same period posts to a valid group chat id.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations / **0** prod DB writes).
- Rollback target: **v4.2.193** / **`80c41aad30f7c4607dd85a5ca75d9e047b284f68`** (short **`80c41aa`**).
- Application merge (PR #677 squash): **`afdd0d3bd32d679cb9d8bcc7043d6f13e1f27b2f`** (short **`afdd0d3`**).

## 4.2.193 — 2026-12-17 — Universal search error banner and customer order history (P27 / PR #676)

- **P27 (PR #676):** Universal search isolates post-render failures so a loaded result table is not replaced by “Unable to load search results”; exact order IDs (for example `RN207`) stay pinned first with the customer’s other Desk orders underneath, sorted latest to oldest by order date.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations / **0** prod DB writes).
- Rollback target: **v4.2.192** / **`4ca533818`** (short **`4ca5338`**).
- Application merge (PR #676 squash): **`fd3bc8e1b`** (short **`fd3bc8e`**).

## 4.2.192 — 2026-12-17 — Hardware buyer GSTIN correction and Issue Invoice bridge (P25 / PR #675)

- **P25 (PR #675):** **Correct Customer Details** can fix or clear an invalid hardware **Buyer GSTIN** before invoicing (strict GSTIN check digit + audit trail); **Issue Invoice** opens that correction when the GSTIN is invalid.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`<24h`** (`cloud_uploaded`, code-only, **0** migrations / **0** prod DB writes).
- Rollback target: **v4.2.191** / **`c1283414c`** (short **`c128341`**).
- Application merge (PR #675 squash): **`fed47b93f`** (short **`fed47b9`**).

## 4.2.191 — Unreleased — Ready Queue model-aware search, high-priority pin, tab-focus catch-up (P22)

- **P22:** Ready Queue quick search resolves known device model shorthands in the existing search box and matches **only** the case’s current `displayDeviceModelName()` (fixes `mfs 110` vs `MIS 100` and `MIS` vs customer *Mishra* on `MSO E3`).
- **P22:** Admin Ready Queue (`pending_admin`) pins `high_priority` cases above normal cases while preserving existing SLA / attention tie-break order within each group.
- **P22:** Dashboard live polling triggers an immediate catch-up refresh when the tab returns visible after **>15s** hidden (before resuming the heartbeat interval).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.

## 4.2.190 — 2026-12-17 — Finance Radium Money customer search and Maker-Checker manual credit (PR #672)

- **PR #672:** Finance **Radium Money** at **`/finance/radium-money`** — customer search and **Maker-Checker** manual credit workflow with `cash_balance` and `source_system = radiumbox.com`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261216T203006Z`** (`cloud_uploaded`, `artifacts_verified=true`, code-only, **0** migrations / **0** prod DB writes, `<24h`).
- Rollback target: **v4.2.189** / **`63067bb72`** (short **`63067bb`**).
- Application merge (PR #672 squash): **`a70d4b0f9`** (short **`a70d4b0`**).

## 4.2.189 — 2026-12-17 — Customer 360 Radium Money wallet ledger and tab polish (P11–P12 / PR #671)

- **P11 (PR #671):** Customer 360 **Radium Money** stitch toggle, wallet ledger tab, and compact wallet history read path (verified-customer identity gates, enquiry resolution, authority-gap warnings).
- **P12 (PR #671):** Wallet tab visual hierarchy — slim meta strip, filters hidden for short ledgers, two-line transaction rows, calmer **Details** disclosure (`wallet-tab.blade.php`, `app.css`, drawer wallet hooks preserved).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261216T203006Z`** (`cloud_uploaded`, `artifacts_verified=true`, code-only, **0** migrations / **0** prod DB writes, `<24h`).
- Rollback target: **v4.2.188** / **`db04d95ca`** (short **`db04d95`**).
- Application merge (PR #671 squash): **`63067bb72`** (short **`63067bb`**).

## 4.2.188 — 2026-12-17 — Customer 360 compact polish, Ready Queue serial badge cleanup, Morpho 1→I autocorrect (P5 / PR #667, PR #668)

- **P3 (PR #667):** Compact Customer 360 conversation feed and business timeline rows (denser typography, trimmed metadata, timeline title presenter polish).
- **P4 (PR #668):** Hide green valid-serial checkmarks on Admin Ready Queue while keeping exception badges; guarded Morpho fifth-character `1`→`I` autocorrect on IRA intake and serial validation paths.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261216T203006Z`** (`cloud_uploaded`, `artifacts_verified=true`, code-only, **0** migrations / **0** prod DB writes, `<24h`; also **`20261216T094454Z`** verified).
- Rollback target: **v4.2.187** / **`89c97acbf`** (short **`89c97ac`**).
- Application merges: PR **#667** **`336fc4fee`** (short **`336fc4f`**); PR **#668** **`d24110181`** (short **`d241101`**).

## 4.2.187 — 2026-12-16 — WhatsApp Inbox N+1 query fix and index-friendly order lookup (P18 / P19 (2026-12-16))

- **P18 (PR #665):** `/whatsapp-inbox` batch-loads secondary-linked order desk metadata and eager-loads `assignee.roles` in `classifyThreads()` to eliminate hundreds of per-thread SQL queries.
- **P18 (PR #665):** Secondary-contact order resolution uses index-friendly `order_id` equality and a single shared `customer_phone` lookup (no `UPPER(TRIM(order_id))` full-table scan).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261216T094454Z`** (`cloud_uploaded`, `artifacts_verified=true`, code-only, **0** migrations / **0** prod DB writes, `<24h`).
- Rollback target: **v4.2.186** / **`b9fb3140d`** (short **`b9fb3140`**).
- Application merge (PR #665 squash): **`4c27d85f5`** (short **`4c27d85`**).

## 4.2.186 — 2026-12-16 — Protect Admin Ready Queue from WhatsApp reply takeover (P13 / P15 (2026-12-16))

- **P13 (PR #663 / RDS13243):** Admin Ready Queue cases awaiting a Service Reference are no longer reassigned to support agents on automatic WhatsApp reply, inbound, or call sync.
- **P13 (PR #663):** The WhatsApp inbox owner dropdown directs agents to Business Hold, Refund, or Case Workspace instead of taking those Ready Queue cases.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261216T094454Z`** (`cloud_uploaded`, code-only, **0** migrations / **0** prod DB writes, `<24h`).
- Rollback target: **v4.2.185** / **`b3d312d14`** (short **`b3d312d1`**).
- Application merge (PR #663 squash): **`b4a29b54a`** (short **`b4a29b5`**).

## 4.2.185 — 2026-12-16 — Auto Leave selective reassignment and next-day absence explanation (P11 / P12 (2026-12-16))

- **P11 (PR #661):** Auto-assignment skips agents with an active unreversed **Auto Leave** incident for today (IST), the same way approved leave already does.
- **P11 (PR #661):** When **Auto Leave** is recorded, selective auto-reassignment moves **Open** / **Action Required** service cases and **today's scheduled appointments** to another logged-in eligible agent, with a system note **`Auto-reassigned from <Absent Agent> (Auto Leave) -> <New Agent>`**. **Waiting Customer**, **Business Hold**, **Closed/Resolved** cases, future appointments, and assignee clears are untouched.
- **P11 (PR #661):** Mandatory next-day absence explanation at **`/workforce/absence-explanation`** for staff with an unexplained prior-day Auto Leave (when enabled). Submitting the explanation does not reverse the incident or make the day payable.
- **P11 (PR #661):** **Repeat Unplanned Absence (Nx)** badge when an agent has two or more unreversed Auto Leave days in the same IST calendar month — shown on Workforce 360, Monthly Attendance, and Manager/HR Telegram alerts.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` (additive nullable explanation columns on `workforce_auto_leave_incidents`: **`2026_12_16_142500_add_explanation_columns_to_workforce_auto_leave_incidents`**). **Fresh verified DB backup required** before deploy; do not reuse a code-only backup from **v4.2.184**.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Production flags (Owner-approved on deploy):** set **`WORKFORCE_AUTO_LEAVE_REASSIGN_ENABLED=true`**, **`WORKFORCE_AUTO_LEAVE_EXPLANATION_ENABLED=true`**, and **`WORKFORCE_AUTO_LEAVE_EXPLANATION_STARTS_AT=2026-12-16`**; rebuild config/route/view caches and restart **`radium-desk-queue-worker`**. Reassignment and the explanation gate default **off** in code until these are set. No payment, wallet, statutory invoicing, or payroll payable-day changes.
- Rollback target: **v4.2.184** / **`3275b0cfd`** (short **`3275b0c`**).
- Application merge (PR #661 squash): **`33cf5b7bf`** (short **`33cf5b7`**).

## 4.2.184 — 2026-12-16 — Timeline UX, closed Needs Attention, and read-only WhiteBooks GST (P9 / P8 (2026-12-16))

- **P9 (PR #659):** Customer 360 timeline deduplicates Service Reference events (one row per correction with actor and old → new), surfaces **Device model updated** as its own top-level row, renames the expander to **Details**, and uses full-width expanded layout.
- **P9 (PR #659):** Closed and resolved service cases no longer show the derived orange **Needs Attention** icon in the workspace header; open cases and reopen keep it.
- **P8 (PR #658):** Read-only **Vendor GST & Filing Status** and **PAN → GSTIN** lookup on **`/purchasing/vendors/{vendor}`** via WhiteBooks public APIs (`STATUTORY_PUBLIC_GST_LOOKUP_ENABLED`).
- **P8 (PR #658):** Read-only **GST Compliance Cockpit** at **`/finance/gst-compliance`** — notices, cash/ITC/liability balances, and GSTR-2B supplier summary via GSTN OTP for Mumbai and Delhi (`STATUTORY_GST_COMPLIANCE_COCKPIT_ENABLED`).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Production flags (Owner-approved on deploy):** set **`STATUTORY_PUBLIC_GST_LOOKUP_ENABLED=true`** and **`STATUTORY_GST_COMPLIANCE_COCKPIT_ENABLED=true`**; leave existing e-Invoice GSP credentials unchanged.
- Reuse verified DB backup **`20261215T203003Z`** (`cloud_uploaded`, code-only, **0** migrations / **0** prod DB writes).
- Rollback target: **v4.2.183** / **`1d897b7d5`** (short **`1d897b7`**).
- Application merges: P9 **`de2f61a3a`** (short **`de2f61a`**); P8 **`ddea793d4`** (short **`ddea793`**).

## 4.2.183 — 2026-12-16 — Service Reference correction audit trail + Ready Queue current device model search (P4 / P5 / P7 (2026-12-16))

- **P4 (`RDS3659`):** Whitelisted Service Reference corrections on completed orders update **`transaction_assigned_by`**, show **Updated by** on the dashboard completion tooltip, and record Activity Log + Customer 360 Timeline events. Timeline rows use **11.5px** typography with an unclipped **Raw** action in normal flex flow.
- **P5 (`RDS12779`):** Ready Queue / dashboard search matches the **current linked device model** via lean snapshot **`operator.dashboard.snapshot:v3`** (loads `device_model_id` and model name); superseded **`orders.product_name`** values no longer match after a model update. Snapshot **`v2`** is forgotten on write.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`cloud_uploaded`, code-only, **0** migrations / **0** prod DB writes).
- Rollback target: **v4.2.182** / **`667187255`** (short **`6671872`**).
- Application commits: P4 **`1843aa725`** (short **`1843aa7`**); P5 port **`8b0f8eea0`** (short **`8b0f8ee`**, cherry-pick of **`ad5e86ce9`**).

## 4.2.182 — 2026-12-15 — Delhi velocity low-stock alerts, Delhi display name, ACPL toast link (P25 / PR #652)

- **P25 (PR #652):** Low-stock operational alerts for serialized SKUs at **Delhi** (`DELHI-RETAIL`) use **7-day cover** from the last **30 days** of `sale` inventory movements (POS + hardware fulfilment), with optional per-SKU `reorder_level` override; zero-sales SKUs alert only at **0**. Other branches do not receive these alerts.
- **P25:** User-facing branch label is **Delhi** (migration renames `inventory_branches.name`; `code` stays **`DELHI-RETAIL`**).
- **P25:** ACPL Wallet Low / ACPL Sync Failed toast **Open** links go to the Desk dashboard (not the raw wallet JSON endpoint); Startek ACPL lookup/renewal failures log the exception message.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` — `2026_12_15_210000_add_inventory_product_reorder_level_and_rename_delhi_branch` (nullable `inventory_products.reorder_level` + Delhi branch display name).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** when still `<24h` and valid; otherwise capture a fresh verified dump before deploy (one additive migration).
- Rollback target: **v4.2.181** / **`1c54129d9`** (short **`1c54129`**).
- Application merge (PR #652): **`bd56b0134`** (short **`bd56b01`**).
## 4.2.181 — 2026-12-15 — Email signature, inbox attachments, and clickable URLs (P18 / PR #651)

- **P18 (PR #651):** Desk email replies append a Gmail-safe HTML table signature with a hosted Radium logo (`/brand/logo.png`).
- **P18:** Email Inbox composer accepts up to **3** attachments and **10 MB** total; client and server enforce the same limits.
- **P18:** Inbox message bodies render URLs as clickable links.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.180** / **`68d33d34b`** (short **`68d33d3`**).
- Application merge (PR #651): **`d5118a435`** (short **`d5118a4`**).
## 4.2.180 — 2026-12-15 — WhatsApp composer rebind and secondary auto-link (P16 / PR #650)

- **P16 (PR #650):** WhatsApp composer controls (quick replies, slash menu, templates, attachments, reply, and internal note) rebind after a sidebar thread swap and after a pane reload. Note submit posts JSON, shows the 422 reason inline and in a toast, and refreshes the thread on success.
- **P16:** Secondary auto-link matches `RD` order codes, one alternate 10-digit Indian phone (ignoring the sender), or an unambiguous device serial, then scans the last 10 inbound messages when the latest text has no match. `whatsapp-cloud:backfill-secondary-links --days=7` retro-links recent unlinked, non-suppressed contacts.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.179** / **`c8d4bd82c`** (short **`c8d4bd8`**).
- Application merge (PR #650): **`c63fe3ec3`** (short **`c63fe3e`**).
## 4.2.179 — 2026-12-15 — Watchdog alert bundling, Cashfree grace, wallet alerts, Finance dashboard cleanup (P15 / PRs #648–#649)

- **P13 (PR #648):** Production watchdog bundles same-tick critical alerts into one Telegram message; Cashfree missing-payment integrity uses a **10-minute** grace window before alerting.
- **P12 (PR #649):** Finance dashboard drops Startek ACPL panel clutter; Shipra receives low-wallet email alerts when ACPL falls below **₹20,000** or Shiprocket below **₹500** (12-hour cooldown, hourly check 09:00–20:00 IST).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.178** / **`c8b4c2c83`** (short **`c8b4c2c`**).
- Application merges: PR #648 **`b6311f012`**, PR #649 **`95b98f72d`**.
## 4.2.178 — 2026-12-15 — Ira Telegram cleanup and evening metric fixes (P8 / PR #647)

- **P8 (PR #647):** BonVoice critical alerts require 5 failures in 15 minutes with a 60-minute cooldown; watchdog BonVoice, dead-letter, and RadiumBox hygiene are on by default. Cashfree missing-payment alerts still fire immediately.
- **P8:** Owner daily briefing is off by default; morning Owner Intelligence runs at **10:15**; the 20:00 brief is one Telegram message with consistent Present, SLA, Cashfree, queue, and RadiumBox windows.
- **P8:** Private owner agent-performance DM is compact (team line, top 3, missed/auto-logout only).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.177** / **`010663a98`** (short **`010663a`**).
- Application merge (PR #647): **`6809d27b7`** (short **`6809d27`**).
## 4.2.177 — 2026-12-14 — Startek expired RD renewal from Dashboard OEM icon (P23 / PR #646)

- **P23 (PR #646):** Startek ACPL Step 3 success (`REFRENCE NO`) is recognized reliably so renewals are not marked failed because of Chrome script noise on the confirm page.
- **P23:** On the Desk Dashboard, the existing **Check OEM warranty / renewal** icon on Startek (FM 220) rows with active RD validity still fills the inline **AW-** service reference with **₹0 ACPL charge**; expired RD opens a confirmation modal (payable and wallet before → after) and only then renews on ACPL, prefilling the live ACPL reference (e.g. `1787703`) instead of **AW-**.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.176** / **`45f139559`** (short **`45f1395`**).
- Application merge (PR #646): **`db04d1937`** (short **`db04d19`**).

## 4.2.176 — 2026-12-14 — Compact hardware fulfilment detail page (P22 / PR #645)

- **P22 (PR #645):** Hardware fulfilment show is a full-width summary banner, horizontal progress tracker, two-column layout with unified **Shipping Details** (dispatch, route, parcel, courier/shipment/AWB/label/pickup/manifest forms unchanged), product/invoice side cards, collapsible tracking timeline, and collapsed **Advanced Details & Shiprocket API Audit**. One-click copy buttons for order, fulfilment, serial, invoice, AWB, and Shiprocket ids (`data-hw-copy`).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.175** / **`b80c32482`** (short **`b80c324`**).
- Application merge (PR #645): **`a2c758b61`** (short **`a2c758b`**).

## 4.2.175 — 2026-12-14 — Startek ACPL Phase 3 RD renewal (dark) + activation guard (P21 / PR #644)

- **P21 (PR #644):** Finance Startek panel adds a two-step **RD Service Renewal (Phase 3)** preview (payable amount, wallet before/after, single-use preview token) and gated live `btnConfirm` only when **`STARTEK_ACPL_RENEWAL_ENABLED=true`**. Default remains **false** everywhere — no ACPL wallet debit until an owner explicitly enables renewal in `.env`.
- **P21:** Phase 2 device activation now sends already-activated devices (prior warranty or last registration) to Phase 3 renewal instead of first-time activation.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.174** / **`f5b265cfd`** (short **`f5b265c`**).
- Application merge (PR #644): **`d887ae4a0`** (short **`d887ae4`**).

## 4.2.174 — 2026-12-14 — International 10-digit WhatsApp wa_id reply + display (P20 / PR #643)

- **P20 (PR #643):** WhatsApp Cloud replies to existing threads no longer prepend `91` to every 10-digit `wa_id`, so international numbers such as Singapore `6592973016` send to Meta as `6592973016` (not `916592973016`), outbound rows stay on the same thread, and inbox display shows `+6592973016` instead of `+91 65929 73016`. Indian 12-digit `wa_id`s and raw 10-digit local order phones without a matching `wa_id` row still normalize to `91` + digits.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.173** / **`dab66c4d5`** (short **`dab66c4`**).
- Application merge (PR #643): **`140ab833c`** (short **`140ab83`**).

## 4.2.173 — 2026-12-14 — Unbound ambiguous Shiprocket courier refresh (P19 / PR #642)

- **P19 (PR #642):** Hardware fulfilment no longer deadlocks when a Shiprocket create timed out left an unbound `ambiguous` shipment and the courier quote expired: operators can refresh courier options on that row, and Ship & Generate Label re-selects the same `courier_id` when Shiprocket still returns it (or prompts confirm/select when it does not). Start Shipment modal section title renders `Ship & generate label` without a double-escaped ampersand.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.172** / **`97153e53a`** (short **`97153e5`**).
- Application merge (PR #642): **`9765839eb`** (short **`9765839`**).

## 4.2.172 — 2026-12-14 — WhatsApp empty-thread 500 and Customer 360 orders popover (P18 / PR #641)

- **P18 (PR #641):** WhatsApp Inbox no longer returns HTTP 500 when opening a `wa_id` that has never chatted while Needs Reply is on; the empty thread stays selected with desk customer context so an agent can send a template. Customer 360 orders badge (2+ orders) opens a hover/click popover of every order id and switches the open drawer to another case in one click.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.171** / **`9ca4c140a`** (short **`9ca4c14`**).
- Application merge (PR #641): **`73fcc0f3a`** (short **`73fcc0f`**).

## 4.2.171 — 2026-12-14 — Default-collapsed sidebar with auto-collapse (P17 / PR #640)

- **P17 (PR #640):** Sidebar starts **collapsed** on every page load (no `localStorage` boot restore). Toggle still expands via `[data-sidebar-toggle]`; auto-collapse on outside click/pointerdown, real sidebar nav links, `change` outside the sidebar, **Escape**, window blur, `hashchange`, and `popstate`. Legacy `radium.sidebarExpanded` key cleared on init.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.170** / **`71559b0e3`** (short **`71559b0`**).
- Application merge (PR #640): **`278397ba2`** (short **`278397b`**).

## 4.2.170 — 2026-12-14 — Customer 360 direct WhatsApp inbox + empty-thread context (P16 / PR #639)

- **P16 (PR #639):** Customer 360 WhatsApp header icon opens WhatsApp Cloud Inbox directly in one click (no legacy popup) when cloud is enabled; inbox `threadMessages()` resolves customer phone from `wa_id` and fills `contact_name` / template variables for never-chatted numbers from desk order context.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T104932Z`** (`<24h`, 0 migrations); **no new dump**.
- Rollback target: **v4.2.169** / **`0f4ab8607`** (short **`0f4ab86`**).
- Merge commit (PR #639): **`0ad7a61bb`** (short **`0ad7a61`**).

## 4.2.169 — 2026-12-14 — WhatsApp Q&A auto-reply (dark) + secondary contact link (P14 / PR #637, P15 / PR #638)

- **P14 (PR #637):** Phase 1 WhatsApp Q&A auto-reply engine — deterministic approved-rule matching, escalation guardrails, queued job + webhook hook; superadmin `/whatsapp-inbox/auto-replies` CRUD, approval, and dry-test UI. Master flag `META_WHATSAPP_QA_AUTO_REPLY_ENABLED` defaults **false** (deployed dark; outbound uses `isAutoReply: true` when enabled).
- **P15 (PR #638):** WhatsApp & Email **secondary contact** auto-link on unambiguous exact Order ID (`RDS|RBP|RB`…); link records on `whatsapp_cloud_contacts` / `email_contact_links` only (never overwrites registered order phone/email). Manual Link/Unlink icon immediately before Customer 360 in WhatsApp + Email thread headers.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` — `whatsapp_auto_reply_rules`, secondary-link columns on `whatsapp_cloud_contacts`, `email_contact_links`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Fresh verified DB backup required** before migrate — new timestamped KVM `bin/backup-run.sh` run (do **not** reuse `20261214T033222Z`).
- **Protected configuration:** `META_WHATSAPP_QA_AUTO_REPLY_ENABLED` must remain **false** / unset in production `.env`. `META_WHATSAPP_ENABLED` unchanged unless separately authorized.
- Rollback target: **v4.2.168** / **`f2043a862`** (short **`f2043a8`**).
- Merge commits: **PR #637** **`c4e291727`** (short **`c4e2917`**); **PR #638** **`0f4ab8607`** (short **`0f4ab86`**).

## 4.2.168 — 2026-12-14 — WhatsApp inbound translation persistence + 2-language UX (P13 / PR #636)

- **P13 (PR #636):** WhatsApp inbound message translation — persistent event delegation on the inbox page (survives live sync / thread pane swaps), in-session rehydration of open translation boxes, per-bubble `Hindi | English` toggle with client cache; 30-day server translation cache TTL (`inbox_reply_translate:v2:`); reply composer pins detected customer language + English at top of translate dropdown when regional language detected.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h`); **no new dump**.
- Rollback target: **v4.2.167** / **`84f96a4ca`** (short **`84f96a4`**).
- Merge commit (PR #636): **`f2043a862`** (short **`f2043a8`**).

## 4.2.167 — 2026-12-14 — Customer 360 header noise cleanup; POS CSS + workspace UI (P11–P12 / PRs #634–#635)

- **P11 (PR #634):** Customer 360 operations header — reduce visual noise for orders and closed-priority flags (icon-only treatment; behavior unchanged).
- **P12 (PR #635):** Restore `@stack('styles')` in app layout; move `.pos-counter-page` tokens into Vite `app.css`; clean product/service counter search chrome; unify POS & Service POS counter/sales workspace styling (visual-only).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h`); **no new dump**.
- Rollback target: **v4.2.166** / **`2164335ca`** (short **`2164335`**).
- Merge commits: **PR #634** **`a53826b6c`** (short **`a53826b`**); **PR #635** **`72aae6c7c`** (short **`72aae6c`**).

## 4.2.166 — 2026-12-14 — Customer 360 icon-only Open/Closed pill toggle (P10 / PR #633)

- **P10 (PR #633):** Restore a proper horizontal pill toggle for icon-only Customer 360 case Open/Closed status (36×20 track, 14px knob; green open / slate closed) without text labels.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h`); **no new dump**.
- Rollback target: **v4.2.165** / **`6307ae80a`** (short **`6307ae8`**).
- Merge commit (PR #633): **`a6ebb6b5d`** (short **`a6ebb6b`**).

## 4.2.165 — 2026-12-14 — Email inbox Needs Reply sync + unarchive; C360 header shortcuts (P8–P9 / PRs #631–#632)

- **P8 (PR #631):** Email Inbox partial navigation keeps Needs Reply / tab / owner filters in sync with the URL and empty state; one-click unarchive (restore to Needs Reply) for Email and WhatsApp threads.
- **P9 (PR #632):** Customer 360 operations header icon-only case state plus compact WA / Email / Orders shortcuts with unreplied and order count badges; count plumbing in `Customer360Service::drawerData()`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h`); **no new dump**.
- Rollback target: **v4.2.164** / **`abb352ff6`** (short **`abb352f`**).
- Merge commits: **PR #631** **`d3a076057`** (short **`d3a0760`**); **PR #632** **`516572430`** (short **`5165724`**).

## 4.2.164 — 2026-12-14 — Strict literal inbound WhatsApp translation (P7 / PR #630)

- **P7 (PR #630):** Inbox translation `mode` (`reply` \| `inbound`) with strict literal prompt for incoming customer bubbles (`NEVER reply`), `<text>…</text>` delimiters, and `inbox_reply_translate:v2:` cache keys including mode; WhatsApp inbound Hindi translate sends `mode: inbound`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h`); **no new dump**.
- Rollback target: **v4.2.163** / **`811507d4e`** (short **`811507d`**).
- Merge commit (PR #630): **`53de62e9b`** (short **`53de62e`**).

## 4.2.163 — 2026-12-14 — WhatsApp live templates cache + inbox translate icons (P6 / PR #629)

- **P6 (PR #629):** Stop caching static catalog fallback when Meta approved-template fetch fails so live WABA templates always refresh; icon-only composer `文⇄A` SVG translate control; inbound message-bubble one-click translate-to-Hindi icon.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h` from **v4.2.160** deploy); **no new dump**.
- Rollback target: **v4.2.162** / **`6bd86f8f9`** (short **`6bd86f8`**).
- Merge commit (PR #629): **`b6149374c`** (short **`b614937`**).

## 4.2.162 — 2026-12-14 — Service POS counter UI polish (P5 / PR #628)

- **P5 (PR #628):** Mirror scoped `.pos-counter-page` tokens from `/pos/counter` on `/service-pos/counter` — compact customer grid, search shortcut, elevated totals card; cart and billing behavior unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h` from **v4.2.160** deploy); **no new dump**.
- Rollback target: **v4.2.161** / **`c7898748a`** (short **`c789874`**).
- Merge commit (PR #628): **`84a34a22a`** (short **`84a34a2`**).

## 4.2.161 — 2026-12-14 — Suppress deferred unassigned support appointment admin alert (P4 / PR #627)

- **P4 (PR #627):** Skip in-app `SmartAssignmentUnassignedNotification` when `smart_assignment.deferred.enabled` is true; audit logs, `pending_smart_assignment`, and warning logs unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261214T033222Z`** (`cloud_uploaded`, `<24h` from **v4.2.160** deploy); **no new dump**.
- Rollback target: **v4.2.160** / **`a7080d6a3`** (short **`a7080d6`**).
- Merge commit (PR #627): **`38c7126ef`** (short **`38c7126`**).

## 4.2.160 — 2026-12-14 — P1 channel 422 alerts, P2 Startek ACPL Phase 2, P3 POS counter UI (PRs #624–#626)

- **P1 (PR #624):** Operational in-app alert on paid commerce channel ingest HTTP 422 rejections (deduped; safe `try/catch` — no ingest persistence or response change).
- **P2 (PR #625):** Startek ACPL device activation Phase 2 behind `STARTEK_ACPL_ACTIVATION_ENABLED` (default **false**); dry-run preview, audit logging, finance UI; live activation POSTs gated.
- **P3 (PR #626):** POS counter workspace layout and scoped styling polish (`.pos-counter-page`); behavior unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Fresh pre-deploy DB backup **`20261214T033222Z`** (`cloud_uploaded`); do **not** enable `STARTEK_ACPL_ACTIVATION_ENABLED` in production `.env`.
- Rollback target: **v4.2.159** / **`24ac629c0`** (short **`24ac629`**).
- Merge SHAs: **#624** `46b6dc2b1`; **#625** `4af2a5ccf`; **#626** `83ea490d3` (release tip **`b7c9a1b0`**).
- Pre-RIP: **`RIP-131226-2305-radium-desk-p31-v42159-deploy-24ac629`** (live **`v4.2.159`** / **`24ac629c`**).

## 4.2.159 — 2026-12-13 — Role-based operational in-app alerts (P31 / PR #623)

- **P31 (PR #623):** Minimalist role-scoped in-app notifications for low stock, Shiprocket exceptions, ACPL/Startek wallet or sync failures, and cash-book approval; deduped database bell delivery with safe hook isolation; inbox-translate Gemini default `gemini-3.5-flash-lite`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261212T203002Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<24h`); **no new dump**.
- Rollback target: **v4.2.158** / **`fe0a2a947`** (short **`fe0a2a9`**).
- Merge commit (PR #623): **`4bad8dce0`** (short **`4bad8dce`**).
- Pre-RIP: **`RIP-131226-1953-radium-desk-topbar-badge-micro-pill-fe0a2a9`** (live **`v4.2.158`** / **`fe0a2a94`**).

## 4.2.158 — 2026-12-13 — Soft-red micro-pill topbar count badges (P25 / PR #622)

- **P25 (PR #622):** `.topbar-icon-count-badge` on notifications bell and to-do topbar buttons — soft-red pill (`#fee2e2`), deep red text (`#b91c1c`), white ring; Vite CSS rebuild at deploy.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261212T203002Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<26h`); **no new dump**.
- Rollback target: **v4.2.157** / **`dbe636749`** (short **`dbe6367`**).
- Merge commit (PR #622): **`c34921cda`** (short **`c34921c`**).
- Pre-RIP: **`RIP-131226-1945-radium-desk-wa-needs-reply-sidebar-dbe6367`** (live **`v4.2.157`** / **`dbe636749`**).

## 4.2.157 — 2026-12-13 — WhatsApp Needs Reply sidebar drops replied threads (P24 / PR #621)

- **P24 (PR #621):** With **Needs Reply** on, WhatsApp inbox no longer prepends the open `wa_id` into the sidebar after a human reply, template send, or dismiss; the chat pane still loads via `threadMessages()`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261212T203002Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<26h`); **no new dump**.
- Rollback target: **v4.2.156** / **`a4529519c`** (short **`a452951`**).
- Merge commit (PR #621): **`cc9f5d03a`** (short **`cc9f5d0`**).
- Pre-RIP: **`RIP-131226-1229-radium-desk-minimal-red-count-badges-a452951`** (live **`v4.2.156`** / **`a4529519`**).

## 4.2.156 — 2026-12-13 — Minimalist red-number topbar count badges (P17 / PR #620)

- **P17 (PR #620):** `.topbar-icon-count-badge` on notifications bell and to-do topbar buttons — bold red numerals (`#dc2626`) at the icon shoulder; no solid red pill / white ring (`resources/css/app.css` only).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Reuse verified DB backup **`20261212T203002Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<26h`); **no new dump**.
- Rollback target: **v4.2.155** / **`aa481b37d`** (short **`aa481b37`**).
- Merge commit (PR #620): **`a69802cb6`** (short **`a69802c`**).
- Pre-RIP: **`RIP-131226-1134-radium-desk-frameless-icons-stop-tx-notif-aa481b3`** (live **`aa481b37`** / `v4.2.155`).

## 4.2.155 — 2026-12-13 — Frameless topbar icons & stop Transaction ID Added notif (P14 / PR #619)

- **P14 (PR #619):** Frameless topbar icon buttons for notifications and to-do (Blade + `resources/css/app.css`); stops noisy in-app **Transaction ID Added** notifications while keeping transaction saves and timeline behavior.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.154** / **`f1a1ac934`** (short **`f1a1ac9`**).
- Merge commit (PR #619): **`3255a7255`** (short **`3255a72`**).

## 4.2.154 — 2026-12-13 — Navbar bell popover, unread clear & compact badges (P9 / PR #617)

- **P9 (PR #617):** Notification bell dropdown fixes horizontal overflow and text clipping; preview shows unread only (up to 15). Mark all read clears the popover to “All caught up” and syncs the notifications inbox UI.
- **P9:** Compact topbar count badges; navbar To-Do badge matches default modal Open + Mine scope.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.153** / **`d9fcf2867`** (short **`d9fcf28`**).
- Merge commit (PR #617): **`7c83ab658`**.

## 4.2.152 — 2026-12-13 — Customer 360° post-delivery cleanup, delivered hardware auto-close & compact timeline (P1 / PR #615)

- **P1 (PR #615):** Delivered Customer 360 shipment cards hide pre-delivery tracking actions. Review stays on the primary row; Fulfilment, Label, Manifest, and Track package move into a `⋯` overflow menu. In-transit shipments are unchanged.
- **P1:** A Delivered Shiprocket track silently closes eligible open linked hardware service cases (`incident.auto_closed_on_delivery` audit only; no customer email or WhatsApp). Open or pending refunds, active returns/RTO, and orders still waiting on RD Service activation are skipped.
- **P1:** `desk:close-delivered-hardware-cases {--days=30} {--apply}` backfill is a dry run unless `--apply` is passed.
- **P1:** Customer 360 timeline is a collapsible card of compact single-line rows.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Post-deploy (KVM):** Run `desk:close-delivered-hardware-cases --days=30` (dry-run), then `--apply`.
- Rollback target: **v4.2.151** / **`39673cec3`** (short **`39673ce`**); pre-deploy KVM `public/build/manifest.json` SHA256 **`87015e18b210fa9e0a2e1849672deb6c50ecede85686dd4955041e49d6e91071`**.
- Merge commit (PR #615): **`4bcb6b9bf`** (short **`4bcb6b9`**).

## 4.2.151 — 2026-12-13 — Dashboard 9-card KPI reuse & zero-flicker tab switching (P23 / PR #614)

- **P23 (PR #614):** Per-user last-captured KPI snapshot now includes WhatsApp inbox and hardware stuck-order cards; hardware and main dashboard shells reuse a fresh (60s) snapshot so tab switches avoid redundant `kpis_only` refresh and disappearing KPI cards.
- **P23:** `data-hardware-kpi-refresh="0"` when the strip is fresh; stale snapshots still trigger live KPI reconcile after the fresh window.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.150** / **`acf36e35c`** (short **`acf36e3`**); pre-deploy KVM `public/build/manifest.json` SHA256 **`87015e18b210fa9e0a2e1849672deb6c50ecede85686dd4955041e49d6e91071`**.
- Merge commit (PR #614): **`fe1f4d8a3`** (short **`fe1f4d8`**).

## 4.2.150 — 2026-12-12 — Auto-Leave policy auto-resolution + Attendance UI polish (P22 / PR #613)

- **P22 (PR #613):** Active Auto Leave (non-login) auto-resolves to **Late** on desktop session start and late-login HR unblock (`AutoLeaveAutoResolver`); monthly grace ladder unchanged (`priorIncidentCounts` still includes reversed incidents). HR **Mark Present** override remains for genuine exceptions.
- **P22:** `desk:resolve-worked-auto-leaves {--month=} {--apply}` one-time cleanup for worked days with an actual `WorkSession` (dry-run by default).
- **P22:** Attendance page compact action strip, collapsible Auto Leave table, inline payroll lock toolbar, today column highlight, sticky P/L/AL totals column.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Post-deploy (KVM):** Run `desk:resolve-worked-auto-leaves --month=2026-12` (dry-run), then `--apply` for December worked Auto Leaves.
- Rollback target: **v4.2.149** / **`f04857c0c`** (short **`f04857c`**); pre-deploy KVM `public/build/manifest.json` SHA256 **`f2a0b8c511313a9d1114f6c09aa36f47344caa7eae1adb223075adfe8564209c`**.
- Merge commit (PR #613): **`70f3c4247`** (short **`70f3c42`**).

## 4.2.149 — 2026-12-12 — Light & modern notifications inbox UI polish (P20 / PR #611)

- **P20 (PR #611):** Calmer `/notifications` — P19-style segmented category pills with per-category unread badges, date-grouped feed (`Today` / `Yesterday` / `Earlier`), whole-row navigation (no repeated Open buttons), and hover/touch mark-read; single grouped SQL query for `categoryUnreadCounts`; inbox AJAX syncs pills, badges, and navbar bell.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.148** / **`227bbf508`** (short **`227bbf5`**); pre-deploy `resources/views/notifications/index.blade.php` SHA256 **`66b56678b25cc55a6c2a3d2fffa5ff5fe1472037be8bbebd7c754096a945d1f1`**; `resources/js/pages/notifications-inbox.js` SHA256 **`4e21517c4a341cd432b8b2a719f1b43dc5b6a4778e82f346113f26c8d7c3ec91`**; KVM `public/build/manifest.json` SHA256 **`66f642c8a8e74171d1e13f34690c7b62860485fbde0deddddae89284a4c108fb`**.
- Merge commit (PR #611): **`f1c68746b`** (short **`f1c6874`**).

## 4.2.148 — 2026-12-12 — Light & modern To-Do drawer UI polish (P19 / PR #610)

- **P19 (PR #610):** Calmer To-Do drawer — segmented status filters, flat list rows, and subtle overdue styling instead of heavy badges and bordered cards; existing panel hooks, AJAX flows, and quick actions unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.147** / **`6dd737607`** (short **`6dd7376`**); pre-deploy `resources/views/todos/partials/panel-list.blade.php` SHA256 **`f30942236e253b329d5ab765f47a98c5069b5e6287c62dfc77113fc14245908b`**; `resources/js/todo-modal.js` SHA256 **`e4d7e1ca6f085434be3dbb6f40ac4f6c59ba8dc5a66e508f4ca43cffeb31df2e`**; KVM `public/build/manifest.json` SHA256 **`f05280c7c86e954435c19f424a320e2c4dabd1e790f3d7a0a809e9b28cc4309a`**.
- Merge commit (PR #610): **`f0b206ae0`** (short **`f0b206a`**).

## 4.2.147 — 2026-12-12 — Action-needed in-page toast (P18 / PR #609)

- **P18 (PR #609):** `/notifications/poll` and Reverb `NotificationCreated` payloads include notification `category` (in-memory `NotificationCategoryMapper`, no extra SQL).
- **P18:** Deduplicated bottom-right Bootstrap toast for visible-tab **Action Needed** items (refunds, leave, To-Do assign, etc.) with **Open** link; routine inbox notifications unchanged; desktop notifications still when permitted.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.146** / **`9fa994f2f`** (short **`9fa994f`**); pre-deploy `NotificationPollController.php` SHA256 **`a88d748f15373fadd5d180d7bc0303556d6c9b1ac278f1ba04e3c4f3689f9d1f`**; `public/build/manifest.json` SHA256 **`ce0c6c057e6b855121e14c3bd3eb5494297f7247f7e88e765ac20bdc4d2962a7`**.
- Merge commit (PR #609): **`a24b50174`** (short **`a24b501`**).

## 4.2.146 — 2026-12-12 — To-Do speed & delegation upgrade (P17 / PR #608)

- **P17 (PR #608):** Fix null-first `due_at` ordering; **Overdue** / **Today** and manager **assignee** filters on drawer and `/todos`.
- **P17:** Inline quick-add, one-click complete/reopen in panel (`quick=1` stays on list); `TodoAssignedNotification` on delegation; Action Needed bell category.
- **P17:** Top-bar To-Do icon open/overdue badge (single aggregated query) with live updates from drawer AJAX.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.145** / **`e84d66745`** (short **`e84d667`**); pre-deploy `TodoController.php` SHA256 **`a4053cdde52274d1a1fb53d4453e4d136a96689f1722608c51415d390d3bd9cf`**; `TodoService.php` SHA256 **`6f724a2c6dbfa693cabe7166b60cd7b6e72332d105071dacfe615100213809a5`**; `public/build/manifest.json` SHA256 **`7e60db47ca01d0b6b6aecff34d9773f4843623ede7842feebcd102148a816d94`**.
- Merge commit (PR #608): **`2b8d21cbc`** (short **`2b8d21c`**).

## 4.2.145 — 2026-12-12 — Notification zero-fatigue upgrade (P16 / PR #607)

- **P16 (PR #607):** Bell dropdown **Mark all read** (AJAX) + category icons; unread-first bell preview; single-SQL bulk mark-read and JSON responses for mark-one / mark-all endpoints.
- **P16:** `/notifications` unread toggle and category tabs (Action Needed / Cases & Inbox / System) via `NotificationCategoryMapper`; inbox AJAX mark-read without full page reload.
- **P16:** Nightly pruner retires read notifications after 30 days and unread after 90 days (`DESK_PRUNE_NOTIFICATIONS_READ_DAYS` / `DESK_PRUNE_NOTIFICATIONS_UNREAD_DAYS`).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- Rollback target: **v4.2.144** / **`7bae4d022`** (short **`7bae4d0`**); pre-deploy `NotificationController.php` SHA256 **`2817527324070b7a2cfa0bd41ddf1be1c80e31942623430e25ee8c5d80ba94fc`**; `public/build/manifest.json` SHA256 **`306e98199440ab1e661734a7fb1741bf1b50aa73fd8a4af4ac80bb5871f146c4`**.
- Merge commit (PR #607): **`e10498614`** (short **`e104986`**).

## 4.2.144 — 2026-12-12 — Wallet refund auto-execute + Pending Execution banner (P15 / PR #606)

- **P15 (PR #606):** Eligible agent-requested wallet refunds with wallet auto-approval pilot now **auto-execute** immediately after create when `REFUNDS_WALLET_AUTO_EXECUTE_ENABLED=true` — credits Central Wallet via existing desk-first executor, records `execution_source: auto` on `refund.completed`, and falls back to `Pending Execution` with `refund.auto_execute_failed` audit if payout fails.
- **P15:** Customer 360 commercial banner for approved-but-not-paid refunds (`Pending Execution`) shows **Refund Approved — Pending Execution** and execution-oriented copy instead of misleading “commercial decision pending”.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Production config (Owner-authorized):** `REFUNDS_WALLET_AUTO_EXECUTE_ENABLED=true` on KVM (wallet auto-approval already enabled).
- Rollback target: **v4.2.143** / **`f0a4c6515`** (short **`f0a4c65`**).
- Merge commit (PR #606): **`9d1f9a256`** (short **`9d1f9a2`**).

## 4.2.143 — 2026-12-12 — Inbox reply on-demand translate (P14 / PR #605)

- **P14 (PR #605):** On-demand **Translate** in WhatsApp (24h composer) and Email reply toolbars — local Unicode script detection on latest customer inbound (no page-load API calls), `POST /inbox/translate-reply` with Gemini/OpenAI (`auto` provider), 24h cache, Undo before send.
- **P14:** Preserves order IDs, serials, phones, URLs, currency, WhatsApp `*bold*`, and brand terms in LLM translations.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized. Set `GEMINI_API_KEY` and/or `OPENAI_API_KEY` (plus `INBOX_TRANSLATE_ENABLED`) for live translation — keys are not committed.
- Rollback target: **v4.2.142** / **`9cae2eb3e`** (short **`9cae2eb`**).
- Merge commit (PR #605): **`cae514810`** (short **`cae5148`**).

## 4.2.142 — 2026-12-12 — WhatsApp auto-assign, call pill, inbox header (P13 / PR #604)

- **P13 (PR #604):** WhatsApp inbox ownership transfers to the replying support agent (`assignOnReply`); inbound unassigned threads use `CustomerLastInteractedAgentResolver`; answered Bonvoice webhooks auto-assign unassigned threads at write-time.
- **P13:** Call-handled cross-channel pill uses telephone icon, IST-relative date (`Today` / `Yesterday` / `d M`) + time, and `CallDuration` when present; email markers share the same date format.
- **P13:** Hide redundant WhatsApp/Email inbox breadcrumb title row; visually hidden `<h1>`; reclaim ~55px via `.wa-inbox-page` height adjustment.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.141** / **`1f844df45`** (short **`1f844df`**).
- Merge commit (PR #604): **`377e7578b`** (short **`377e757`**).

## 4.2.141 — 2026-12-12 — Email Inbox warm-cache Carbon fix + SSR list (P12 / PR #603)

- **P12 (PR #603):** Fix production list-partial 500 — thread-index cache now stores timestamps as ISO strings (no `__PHP_Incomplete_Class` / `Carbon::parse` TypeError on warm cache); safe carbon coercion in closing-ack / SLA paths.
- **P12:** Email Inbox server-renders thread list on first paint (`?defer=1` optional); `list_partial=1` + `no-store` partial fetches with `Vary` headers; strip `list_partial` from thread links.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.140** / **`5e99eaa5f`** (short **`5e99eaa`**).
- Merge commit (PR #603): **`a7e5a305e`** (short **`a7e5a30`**).

## 4.2.140 — 2026-12-12 — Email Inbox thread index N+1 fix (P11 / PR #602)

- **P11 (PR #602):** Eliminate Email Inbox thread-index N+1 — batch preload orders, incidents, users, and latest-order-by-email once per cache rebuild; defer WhatsApp cross-channel and Customer 360 URLs to `threadDetail()` only.
- **P11:** ZeptoMail Sent index capped at 250 rows per rebuild; thread-index cache TTL 120s (still invalidated immediately via `email_inbox:index_version`).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.139** / **`6f6d68c79`** (short **`6f6d68c`**).
- Merge commit (PR #602): **`c363e61c7`** (short **`c363e61`**).

## 4.2.139 — 2026-12-12 — Customer 360 Ref. No. correction + morning brief AWOC (P9 / PR #601)

- **P9 (PR #601):** Superadmin, Admin, and Operations Admin can correct a locked service reference (`transaction_id`) from Customer 360 (pencil + optional note) with audit event `service_reference.corrected` — no driver guides, completion notifications, or invoice re-issue.
- **P9:** `PATCH orders/{order}/transaction/correct`; morning Telegram Ira briefing adds **`AWOC: {count} ({date})`** directly below **`AWO`** (previous-day correction count from `audit_logs`).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.138** / **`5953fb9e0`** (short **`5953fb9`**).
- Merge commit (PR #601): **`ec9fd1a92`** (short **`ec9fd1a`**).

## 4.2.138 — 2026-12-12 — Email Inbox triage, scroll, hydration & outbound dedupe (P10 / PR #600)

- **P10 (PR #600):** Customer replies no longer misroute to **Auto** when a thread contains `own_outbound` Gmail echoes — `isAutoLikeThread()` honors active human external inbound before ignore-reason auto classification.
- **P10:** `threadDetail()` dedupes Gmail-synced `own_outbound` rows against desk `outgoing_email_messages` (provider/RFC id + time/subject fallback); outbound signature plain text preserves line breaks.
- **P10:** Thread list host flex/scroll CSS after shimmer hydration; deferred list hydration retries inline (no full-page reload loop) and ignores stale partial responses on rapid tab clicks.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.137** / **`352d16aa7`** (short **`352d16a`**).
- Merge commit (PR #600): **`cce300840`** (short **`cce3008`**).

## 4.2.137 — 2026-12-12 — Email Inbox agent speed, shimmer UX, ZeptoMail body, 360 icon (P5 / PR #599)

- **P5 (PR #599):** Instant Email Inbox shell — shimmer skeleton on first paint, async `X-Inbox-List-Partial` / `X-Inbox-Partial` hydration, tab/filter partial navigation, and debounced hover pane prefetch (15s cache).
- **P5:** Versioned 30s thread-index cache (`email_inbox:index_version`) with immediate invalidation on inbox mutations (inbound ingest, notes, owner/bucket/archive, outbound, ZeptoMail logger/webhook).
- **P5:** ZeptoMail Sent lazy full-body (`bi-file-text` + `GET /email-inbox/zeptomail/{id}/body`); desk sends store `raw_payload.body_text` snapshot (4k cap).
- **P5:** HTML-to-text spacing fix for block/table tags; Customer 360 header uses `bi-person-vcard`; Learning Center CI removes stale `bi-envelope` sidebar assertion.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.136** / **`5840132d0`** (short **`5840132`**).
- Merge commit (PR #599): **`9792ea1ba`** (short **`9792ea1`**).

## 4.2.136 — 2026-12-12 — Email Inbox speed, Sent tab, text-first HTML, promo triage (P4 / PR #598)

- **P4 (PR #598):** Faster Email Inbox list/thread loads — lightweight thread index (no default `body_html`), text-first bubbles with collapsible quoted chains, on-demand sanitized HTML via `GET /email-inbox/messages/{id}/html`.
- **P4:** Dedicated **Sent** tab (`tab=sent`) for ZeptoMail and outbound-only desk threads; promos/updates (Gmail categories, List-Unsubscribe, bulk headers) route to **Auto** with **Promo** / **Update** badges and never Needs Reply; ingest ignores only SPAM/TRASH.
- **P4:** Fix outbound-only Auto rows — stable timestamps (no `now()` fallback) and orphan outbound thread indexing when inbound is empty.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.135** / **`cf8a0f46f`** (short **`cf8a0f46`**).
- Merge commit (PR #598): **`f7d594a2d`** (short **`f7d594a`**).

## 4.2.135 — 2026-12-12 — WhatsApp non-actionable inbound types (P3 / PR #597)

- **P3 (PR #597):** Shared `NON_ACTIONABLE_INBOUND_TYPES` (`unsupported`, `reaction`, `system`, `request_welcome`) — excluded from Needs Reply, SLA dots, inbox performance archive-reopen/episode math, and archive dismiss clearing on inbound.
- **P3:** Thread list prefers latest actionable preview/time; unsupported-only threads show muted **Unsupported message**; chat pane renders muted system pills (Meta error title when present).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.134** / **`5107f88f0`** (short **`5107f88`**).
- Merge commit (PR #597): **`2c5759522`** (short **`2c57595`**).

## 4.2.134 — 2026-12-12 — Startek FM 220 OEM icon click handler (P2 / PR #596)

- **P2 (PR #596):** Dashboard Startek FM **220** OEM icon uses a dedicated Desk trigger so the Mantra/Morpho Chrome extension cannot intercept the click.
- **P2:** Capture-phase Desk handler runs desk-live ACPL lookup with busy-state protection, serial fallbacks, and a success toast showing ACPL device details.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.133** / **`c44911f7d`** (short **`c44911f7`**).
- Merge commit (PR #596): **`44ae56702`** (short **`44ae567`**).

## 4.2.133 — 2026-12-12 — Finance dashboard KPI drill-downs (P1 / PR #595)

- **P1 (PR #595):** Finance dashboard KPI cards — owner-facing **Company cash on hand · View breakdown** copy (GL 1000 jargon removed from dashboard); clickable **Cash Drawer Balance**, **Today's Collection**, and **Today's Expense** with lazy-loaded person-wise breakdown panels on `/finance/dashboard`.
- **P1:** Read-only drill-down JSON (`CashBookAccess::assertCompanyTotals` + `finance.dashboard.view`) — cash drawer reconciliation to GL 1000 (opening/POS row), IST-today collection by person/mode, IST-today expenses with receipt links; refunds/draft KPIs link through to refunds and draft expenses index.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.132** / **`37ed8d3d1`** (short **`37ed8d3`**).
- Merge commit (PR #595): **`604cc67ce`** (short **`604cc67`**).

## 4.2.132 — 2026-12-12 — Startek ACPL Phase 1 read-only OEM (P22 / PR #594)

- **P22 (PR #594):** `App\Services\Oem\Startek\` — ASP.NET WebForms ACPL portal client (login, ViewState round-trip, read-only submit whitelist: no `btnActivate` / `btnConfirm`).
- **P22:** FM **220** → `OemWarrantyCheckVendor::Startek`; desk-live device lookup handoff, `POST /oem/startek/lookup`; finance-gated wallet + renewal quote preview (`CashBookAccess::canViewCompanyTotals()`).
- **P22:** Default **`STARTEK_ACPL_ENABLED=false`**; no portal activation or wallet commits in this release.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T180503Z`** (`cloud_uploaded`, `artifacts_verified=true`, `<24h`; zero-migration Low-Risk). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.131** / **`0d778e7d3`** (short **`0d778e7`**).
- Merge commit (PR #594): **`d9b22e159`** (short **`d9b22e1`**).

## 4.2.131 — 2026-12-11 — Unified cash book, GL 1000 balance, role privacy & mobile receipts (P20 / PR #593)

- **P20 (PR #593):** Company **Cash Drawer** balance unified on **GL 1000 · Cash on Hand** across `/finance/dashboard`, company `/cash-book`, and `/finance/cash`; today's expense includes posted cash-book + finance expenses.
- **P20:** `CashBookAccess::canViewCompanyTotals()` — Super Admin, Finance Lead (Operations Admin + finance/closings), env allow-list; others get **My Cash & Expenses** (`created_by` scoped) with handover-aware **My Cash in Hand**; 403 on company finance routes and foreign receipts.
- **P20:** Mobile receipt upload (R2/local), ₹500 receipt / ₹2 000 approval thresholds; 2-step cash handovers; daily closing vs GL 1000; bank/UPI-only `/finance/expenses/create` (physical cash → Cash Book).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` — additive guarded `2026_12_11_230000_cash_book_p20_receipts_approvals_handovers_closings` (6 columns on `cash_book_entries` + `cash_book_handovers` + `cash_daily_closings`; **no** mutation to existing GL 1000 journal rows).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Fresh verified DB backup required** before migrate — do **not** reuse **`20261211T134731Z`**. `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.130** / **`cc9f2dc17`** (short **`cc9f2dc`**).
- Merge commit (PR #593): **`0fe888cfe`** (short **`0fe888c`**).

## 4.2.130 — 2026-12-11 — Inbox performance v2 + daily 18:30 Telegram inbox block (P19 / PR #592)

- **P19 (PR #592):** Inbox **Today/Yesterday** scorecard windows aligned to **18:30 IST → 18:30 IST** business days with active range shown under filters.
- **P19:** Archive **re-open** tracking (customer return within 24h, non-closing-ack), median return time, SLA clawback when archives bounce back; **WA/Mail** channel breakdown and **off-hours credit** (`0m` working delay, 🌙 badge).
- **P19:** Daily **18:30 IST** agent performance Telegram group message appends compact **💬 Inbox** section (after ★ Calls, before `L Logouts`).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Reuse verified DB backup** **`20261211T134731Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<24h`). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: **v4.2.129** / **`b02e832`** (short `b02e832`).
- Merge commit (PR #592): **`b3daead84`** (short **`b3daead`**).
- Pre-RIP: **`RIP-111226-2305-radium-desk-pre-v42130-p19-b02e832`** (live **`b02e832`** / `v4.2.129`); Post-RIP: after **`v4.2.130`** deploy (`status=deployed`; **not** `known-good` until Owner visual sign-off on `/operations/inbox-performance`).

## 4.2.129 — 2026-12-11 — Inbox closing ack, archive accountability, performance scorecard (P18 / PR #591)

- **P18 (PR #591):** `InboxAcknowledgmentDetector` treats short thanks/emoji as **closing ack** only after a recent Desk outbound; threads stay in Needs Reply with muted `wa-inbox-dot--closing-ack` instead of red SLA breach dot (WhatsApp + Email).
- **P18:** Archive accountability via nullable `needs_reply_dismissed_by_user_id` on `whatsapp_cloud_contacts` and `email_inbox_thread_states` (set on Archive, cleared on next inbound).
- **P18:** Admin scorecard `GET /operations/inbox-performance` — date/channel filters, working-hours FRT & SLA KPIs, per-agent table; link on Operations hub nav.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` (additive `2026_12_11_180000_add_needs_reply_dismissed_by_user_id_to_inbox_tables`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Fresh verified DB backup required** before deploy — **`20261211T134731Z`** (`cloud_uploaded`, `artifacts_verified: true`). Do **not** reuse **`20261211T071454Z`**. `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.128 / `aea3b36dd` (short `aea3b36`).
- Merge commit (PR #591): `e6b13ec30` (short `e6b13ec`).
- Pre-RIP: **`RIP-111226-1917-radium-desk-pre-v42129-p18-aea3b36`** (live **`aea3b36`** / `v4.2.128`); Post-RIP: after **`v4.2.129`** deploy (`status=deployed`; **not** `known-good` until Owner visual sign-off on `/operations/inbox-performance`).

## 4.2.128 — 2026-12-11 — Official Email Inbox signature + unlinked template preview (P17 (2026-12-11))

- **P17:** `/email-inbox` outbound replies use the official Phil Technologies / Radium Box signature (`{Agent Name}`, Customer Service, team + company contact block) via `OutgoingEmailInboxSignatureService`; composer preview updated; de-duplication when the body already ends with `Phil Technologies (P) Limited` (legacy `Radium Box Support` still respected).
- **P17:** `/ Templates` on unlinked threads calls `POST /email-inbox/messages/{id}/reply-preview` with sender-derived placeholders so **all** canned templates render **HTTP 200** without a linked order/case; dashboard IRA preview unchanged.
- **P17 (addendum):** Official HTML signature styling (`#e11d48` accent bar, agent + company blocks); composer preview `Auto-signature: {Name} (Customer Service) · Phil Technologies (P) Limited`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T071454Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<24h`). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.127 / `8e59801f8` (short `8e59801`).
- Merge commit (PR #590): `d1db8606e` (short `d1db860`).
- Pre-RIP: **`RIP-111226-1736-radium-desk-pre-v42128-p17-8e59801`** (live **`8e59801`** / `v4.2.127`); Post-RIP: after **`v4.2.128`** deploy (`status=deployed`; **not** `known-good` until Owner visual Email Inbox signature/template sign-off).

## 4.2.127 — 2026-12-11 — Email Inbox auto agent signature (P16 / PR #589)

- **P16 (PR #589):** Automatic branded agent signature on `/email-inbox` outbound replies (`INBOUND_EMAIL_SIGNATURE_ENABLED`, default true) via `OutgoingEmailInboxSignatureService`; de-duplication when the body already ends with `Radium Box Support`; muted composer preview (hidden on Internal Note). Customer 360 / ZeptoMail paths unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T071454Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<24h`). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.126 / `712ec69c1` (short `712ec69`).
- Merge commit (PR #589): `4c556f7d` (short `4c556f7`).
- Pre-RIP: **`RIP-111226-1643-radium-desk-pre-v42127-p16-712ec69`** (live **`712ec69`** / `v4.2.126`); Post-RIP: after **`v4.2.127`** deploy (`status=deployed`; **not** `known-good` until Owner visual Email Inbox reply sign-off).

## 4.2.126 — 2026-12-11 — Global inbox search + silent realtime sync (P14 / PR #587, P15 / PR #588)

- **P14 (PR #587):** Cross-tab **global search** on `/whatsapp-inbox` and `/email-inbox` (`q` bypasses Needs Reply filter; owner filter skipped during search); thin-outline **Auto** tab SVG; empty state **“No conversations match your search.”** when searching.
- **P15 (PR #588):** Shared Ably channels `private-email-inbox` / `private-whatsapp-inbox` with tiny `{ type, thread_key, ts }` payloads; `X-Inbox-List-Partial: 1` silent list/message refresh; composer-safe client sync (`inbox-silent-sync.js`, `whatsapp-inbox-live.js`) with 500ms debounce, 2m hidden disconnect, 30s visibility-gated fallback polling.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T071454Z`** (`cloud_uploaded`, `artifacts_verified: true`, `<24h`). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.125 / `8a4fcfcf9` (short `8a4fcfcf`).
- Merge commits: P14 `da92c3065`; P15 `ff7d5197c` (release tag includes changelog commit on `main`).
- Pre-RIP: capture against live **`8a4fcfcf`** (`v4.2.125`) before deploy; Post-RIP: after **`v4.2.126`** deploy (`status=deployed`; **not** `known-good` until Owner two-tab live inbox verification).

## 4.2.125 — 2026-12-11 — WhatsApp & Email inbox polish (P13 / PR #586)

- **P13 (PR #586):** Lock **Needs Reply** default on Customers/Others (including deep links); preserve `needs_reply` + `owner` on inbox actions; **Archive** dismisses threads without outbound messages; icon-only category tabs; search `×` / Esc; Owner dropdown z-index; Others card tint; delegated media/lightbox after AJAX thread swap; icon Reply/Note/Archive composer; `CustomerLastInteractedAgentResolver` auto-assign on inbound + non-admin reply. Additive nullable `needs_reply_dismissed_at` on `whatsapp_cloud_contacts` and `email_inbox_thread_states`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` (additive `2026_12_11_140000_add_needs_reply_dismissed_at_to_inbox_thread_state`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Fresh verified DB backup required** before deploy (do not reuse `20261211T040015Z`). `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.124 / `e1d27c030` (short `e1d27c0`).
- Application merge (PR #586): `04a391c96` (includes feature `f724b751f`).
- Pre-RIP: capture against live **`e1d27c0`** (`v4.2.124`) before deploy; Post-RIP: after **`v4.2.125`** deploy (`status=deployed`; **not** `known-good` until Owner visual inbox sign-off).

## 4.2.124 — 2026-12-11 — Nightly chunked operational log pruner (P12 / PR #585)

- **P12 (PR #585):** `desk:prune-operational-logs` — zero-lock chunked PK-batch deletes for `interakt_webhook_logs`, `cashfree_webhook_logs`, `bonvoice_webhook_logs`, completed `outbox_events`, `notifications`, and `audit_logs` with env-tunable retention (`config/log_pruning.php`). Scheduled daily **00:00** `Asia/Kolkata`. Code-only; no `Interakt*` application changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T040015Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. `DESK_LOG_PRUNING_ENABLED` defaults **true**; optional tune `DESK_LOG_PRUNE_*` / `DESK_PRUNE_*_DAYS` without redeploy. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.123 / `a959c24bf` (short `a959c24`).
- Merge commit (PR #585): `c5d33f0f2`.
- Pre-RIP: capture against live **`a959c24b`** (`v4.2.123`) before deploy; Post-RIP: after **`v4.2.124`** deploy (`status=deployed`; **not** `known-good` until Owner sign-off).

## 4.2.123 — 2026-12-11 — AJAX inbox thread switching + full Gmail email bodies (P11 / PR #584)

- **P11 (PR #584):** WhatsApp and Email inbox thread links swap the right pane via `X-Inbox-Partial: 1` / `?partial=1` + `inbox-thread-swap.js` (`fetch`, `history.pushState`, `popstate`) without reloading the left thread list. Email thread detail loads full Gmail bodies on demand (`IncomingEmailLiveContentService`, 30-minute cache, preview fallback) and strips quoted reply tails. Email Inbox ZeptoMail detail card drops the ZeptoMail pill; delivery status badges use high-contrast sent/delivered/opened/bounced colors. Code/JS/CSS-only. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T040015Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.122 / `f20846eb5` (short `f20846e`).
- Merge commit (PR #584): `ed62048c6`.
- Pre-RIP: capture against live **`f20846e`** (`v4.2.122`) before deploy; Post-RIP: after **`v4.2.123`** deploy (`status=deployed`; **not** `known-good` until Owner visual sign-off on both inboxes).

## 4.2.122 — 2026-12-11 — Inbox UI parity + remove ZeptoMail list branding (P10 / PR #583)

- **P10 (PR #583):** Email Inbox **Auto** list rows drop ZeptoMail/ZM badges; show customer name + order · email and inline delivery status on the preview line. Shared inbox CSS (`340px` left pane, flexible tabs, compact filter bar, unified thread typography) for `/whatsapp-inbox` and `/email-inbox`; Email **Owner: All** matches WhatsApp. Code/CSS-only. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T040015Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.121 / `9f2938a4` (short `9f2938a`).
- Merge commit (PR #583): `b7915c1f8` (release tag commit records changelog pin after merge).
- Pre-RIP: capture against live **`9f2938a4`** before deploy; Post-RIP: after **`v4.2.122`** deploy (`status=deployed`; **not** `known-good` until Owner visual sign-off on both inboxes).

## 4.2.121 — 2026-12-11 — Email Inbox support-agent access + no auto-reload (P8 / PR #581, P9 / PR #582)

- **P8 (PR #581):** Support specialists get the same **Email Inbox** access as WhatsApp Inbox (sidebar, `/email-inbox` routes, inbox reply gate, Echo channel) without legacy `email.reply`; customer threads stay in **Customers** / **Others** after `mail@radiumbox.com` replies (external-party classification). Code-only. No `Interakt*` changes.
- **P9 (PR #582):** Remove Email Inbox automatic `window.location.reload()` and 30s HTTP signature polling; **EmailInboxUpdated** shows a passive **“New email arrived — Refresh”** pill and manual **↻** refresh in the thread toolbar. Code-only. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T040015Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.120 / `d1124981` (short `d112498`).
- Merge commits: PR #581 `c68c71a46`; PR #582 `3612bf403`.

## 4.2.120 — 2026-12-11 — Zoho ZeptoMail Auto tab + Customer 360 (P5 / PR #580)

- **P5 (PR #580):** Secured ZeptoMail webhook (`POST /api/webhooks/zeptomail`) with idempotent `zeptomail_outbound_emails` tracking; Desk `MessageSent` mirror; Email Inbox **Auto** tab + Customer 360 email workspace with bounce alerts; long-URL wrap in email cards. Code-only. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` — `2026_12_11_120000_create_zeptomail_outbound_emails_table`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Fresh verified DB backup** **`20261211T040015Z`** (`phase=cloud_uploaded`, `artifacts_verified: true`) taken before migrate. Configure `ZEPTOMAIL_WEBHOOK_SECRET` when enabling webhook. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.119 / `f3e21b3f` (short `f3e21b3`).
- Merge commit (PR #580): `4482d0fbb3184368489a883c5495a41c4cf7c6cf`.
- Pre-RIP: **`RIP-111226-0932-radium-desk-pre-v42120-p5-f3e21b3`** (`deployed`, build **`f3e21b3`**).

## 4.2.119 — 2026-12-11 — Hotfix orders `created_at` sort (P7 / PR #579)

- **P7 (PR #579):** Emergency hotfix — desk `orders` has no `ordered_at` column; `Customer360IncidentResolver` now sorts latest customer order by `created_at` (fixes production HTTP 500 on Email Inbox **360°** and Customer 360 order routes). Code-only. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T012653Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.118 / `af8102194` (short `af81021`).
- Merge commit (PR #579): `095c514a2e32c795e0b41222c0ada373c2610075`.

## 4.2.118 — 2026-12-11 — Email Inbox 360°, lightbox, From name, live sync (P6 / PR #578)

- **P6 (PR #578):** Email Inbox polish — **360°** resolves the customer’s latest order/case (no order-route 404), same-page Customer 360 drawer for order-only threads; image attachment lightbox + `?inline=1` for PDF/image preview; outbound **`From: "Radium Box" <mailbox>`** via `inbound_email.reply.from_name`; **EmailInboxUpdated** Ably/Reverb event + visibility-gated signature poll on `/email-inbox`. Code-only. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T012653Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.117 / `96b3de7f4` (short `96b3de7`).
- Merge commit (PR #578): `b22666b5d2cfd471e7a5f8b71903666902e801ad`.
- Pre-RIP: **`RIP-111226-0847-radium-desk-pre-v42118-p6-96b3de7f-96b3de7`** (`deployed`, build **`96b3de7f`**).

## 4.2.117 — 2026-12-11 — Unified Needs Reply + sidebar + WA polish (P4 / PR #577)

- **P4 (PR #577):** Unified **Needs Reply** on `/whatsapp-inbox` and `/email-inbox` — Customers first, `Others · N` section divider, combined red superscript; tab clicks and Auto/Spam disable the filter so Auto stays populated. Sidebar: only WhatsApp or Email icon active on inbox routes (Home no longer double-highlighted). WhatsApp polish: compact first-name Owner pills, tab spacing, Others profile + inbound preview (skips auto-reply snippet), suppress empty inbound bubbles, offline auto-reply skipped for empty/unsupported/bot-prompt inbound. Code-only. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T012653Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.116 / `31c2ca54f` (short `31c2ca5`).
- Merge commit (PR #577): `aa7cdedbaf80c37af120e512d7d412e2e0770db4`.

## 4.2.116 — 2026-12-11 — Email Inbox v1.1 polish (P3 / PR #576)

- **P3 (PR #576):** Email Inbox UX polish — remove duplicate breadcrumb; **Auto** / **Spam** tabs stay populated when Needs Reply is on; owner dropdowns show agent first names; **360°** opens same-page Customer 360 drawer; mint outbound vs white inbound message cards with full body text; viewport-locked two-pane layout and stacked composer; `/ Templates` inserts real preview text. Code-only; no backend query contract changes beyond stream direction/body. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup **`20261211T012653Z`** (`cloud_uploaded`, `artifacts_verified: true`); **no new dump** required. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.115 / `0794e1185` (short `0794e11`).
- Merge commit (PR #576): `1d0c7e2db`.

## 4.2.115 — 2026-12-11 — Dashboard KPI single row, uniform compact style & hover popovers (P2 / PR #575)

- **P2 (PR #575):** Operations dashboard KPI strip keeps up to nine compact cards on one desktop row (`≥1200px`) with uniform 11px labels and 15px metrics; Email Intake, WhatsApp, and To-Do match the icon + two-line layout; shared downward hover popovers with right-edge alignment for trailing cards and higher stacking so tooltips are not clipped above Ready Queue. Code-only; no backend query changes. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Reuse verified DB backup from **`v4.2.114`** deploy (or **`20261210T063359Z`** if deploying before **`v4.2.114`** went live and before **12:03 IST**); **no new dump** required for this release. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.114 / `6985d0dc8` (short `6985d0d`).
- Merge commit (PR #575): `a423faffb`.

## 4.2.114 — 2026-12-11 — Agent Email Inbox v1 (`/email-inbox`) (P1 / PR #574)

- **P1 (PR #574):** Two-pane **Email Inbox** at `/email-inbox` — Customers / Others / Auto / Spam tabs, needs-reply SLA dots, non-admin owner assignment, internal notes, spam/auto sender rules, inbox replies (including unlinked Needs Review) with optional attachments, cross-channel WhatsApp + Customer 360 links. Cutover via `INBOUND_EMAIL_INBOX_NOT_BEFORE` for inbox list, sidebar dot, and Email Intake KPI (legacy IRA Learning Center unchanged).
- **Migrations:** `2026_12_11_000000_create_email_inbox_tables` (`email_inbox_thread_states`, `email_inbox_notes`, `email_inbox_sender_rules`; optional `outgoing_email_messages.attachments` JSON). Set **`DEPLOY_RUN_MIGRATIONS=1`** for this release.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. **Fresh** verified DB backup required before migrate (do not reuse `20261210T063359Z`). Suggested inbox cutover: `INBOUND_EMAIL_INBOX_NOT_BEFORE=2026-12-11 00:00:00` when ready. Leave `META_WHATSAPP_ENABLED=false` unless separately authorized.
- Rollback target: v4.2.113 / `eb36527b8` (short `eb36527`).
- Merge commit (PR #574): `451795b73`.

## 4.2.113 — 2026-12-11 — WhatsApp Inbox v2: collapsible search, owner, SLA, cutoff (P36 / PR #573)

- **P36 (PR #573):** Collapsible search + default **Needs Reply** on Customers/Others with red superscript count; **Owner** filter and header assignment via existing `incidents.assigned_to_user_id` (non-admin support agents only); working-hours SLA dot (>10m red); **Reply | Note** composer (internal remarks); cross-channel timeline pills; optional `WHATSAPP_CLOUD_INBOX_NOT_BEFORE` non-destructive inbox cutoff. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` unless Owner authorizes. Leave `META_WHATSAPP_ENABLED=false` for this deploy. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`). Pre-RIP **`RIP-111226-0038-radium-desk-pre-v42113-p36-3cde66b-3cde66b`**.
- Rollback target: v4.2.112 / `3cde66b9` (short `3cde66b`).
- Merge commit (PR #573): `38dbf958c5a911e1fae2cb45791a88fbb8a85330`.

## 4.2.112 — 2026-12-10 — WhatsApp Inbox Auto tab + Others rename (P35 / PR #572)

- Adds **Auto** tab (`tab=auto`) for non-spam WhatsApp Cloud threads with zero inbound messages; renames inbox **Unknown** tab label to **Others** (`tab=unknown` unchanged) and dashboard KPI hover **Others**. Deep-link `wa_id` selects the correct tab. No migrations. No `Interakt*` changes.

## 4.2.111 — 2026-12-10 — WhatsApp inbox UX polish: C360 direct link, needs-reply dot/KPI, human templates (P34 / PR #571)

- **P34 (PR #571):** Customer 360 opens WhatsApp Inbox directly when Cloud is enabled (no modal); **Enter** on `/whatsapp-inbox` opens Customer 360 from focused thread links; cleaner thread list names for Customers vs Unknown; sidebar **subtle dot** (no count) when needs reply; dashboard **WhatsApp** KPI with exact needs-reply count + hover breakdown; human-readable stored/displayed template bodies with muted Template tag. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.110 / `b14fe7fcf` (short `b14fe7f`).
- Merge commit (PR #571): pending merge.

## 4.2.110 — 2026-12-10 — Customer 360 WhatsApp Cloud Inbox integration (P33 / PR #570)

- **P33 (PR #570):** When `META_WHATSAPP_ENABLED` is true, Customer 360 WhatsApp channel meta, Recent Conversations, Timeline, and overflow actions deep-link to Desk WhatsApp Cloud Inbox (`/whatsapp-inbox`) using `whatsapp_cloud_messages`, with legacy `interakt_messages` as read-only fallback per direction when Cloud has no row yet. Neutral WhatsApp copy in action dialogs. No `Interakt*` service/webhook changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.109 / `5f8890a89` (short `5f8890a`).
- Merge commit (PR #570): `42f9e472f43a62898cfc4a6ea91d4f8fd93f7a54`.

## 4.2.109 — 2026-12-10 — WhatsApp live Meta templates, null-safe pre-fill, Enter → Customer 360 (P31 / PR #569)

- **P31 (PR #569):** Load **APPROVED** Meta WABA templates (15-minute cache, config fallback); send templates with exact Meta `language` codes; normalize Customer 360 template context so missing values never render as literal `"null"`; live template preview on selection with unfilled `{{n}}` placeholders; **Enter** opens in-page Customer 360 for linked incident threads when focus is not in controls/overlays. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.108 / `72519f3c3` (short `72519f3`).
- Merge commit (PR #569): `3a6800b32b42becd308486f7c3c6728e13ec6c8f`.

## 4.2.108 — 2026-12-10 — WhatsApp inbox bubble emphasis, composer placeholder, 360° icon (P30 / PR #568)

- **P30 (PR #568):** Deeper message pane (`#eef1f5`) with crisp inbound customer bubbles and muted outbound agent tints; shorter reply placeholder (`Type a reply…  /`) with muted color that hides on focus; primary-blue Customer 360 `360°` sweep-arrow header icon. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.107 / `521e17c3e` (short `521e17c`).
- Merge commit (PR #568): `467a16764e48504586439ccf6026bbed432377b6`.

## 4.2.107 — 2026-12-10 — WhatsApp inbox 360° icon, phone dedup, image lightbox (P29 / PR #567)

- **P29 (PR #567):** Custom inline `360°` arc SVG on Customer 360 header button; single formatted phone line (no duplicate `wa_id` + `customer_phone`); Spam / restore icon beside identity; right header actions limited to 24h countdown + 360; in-page image lightbox for loaded chat photos (PDFs still open in new tab). Click-to-load media unchanged. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.106 / `a6f9fb0c2` (short `a6f9fb0`).
- Merge commit (PR #567): `704506b55e48504586439ccf6026bbed432377b6`.

## 4.2.106 — 2026-12-10 — WhatsApp inbox in-page Customer 360, 24h countdown, compact thread list (P28 / PR #566)

- **P28 (PR #566):** Customer 360 slide-over drawer on `/whatsapp-inbox` (same drawer host as dashboard; `customer360:open` with matched `incident_id`); live 24h reply-window countdown pill (`data-wa-window-expires-at`, 60s tick, green / amber / expired); compact Customer 360 (`bi-person-vcard`) and Spam / restore icon header actions; thread list prefers `order->order_id` for desk reference, inline case-owner initials on one metadata line, blue needs-reply dot only (no green 24h dot or stacked Case pill). No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.105 / `edcb6c902` (short `edcb6c90`).
- Merge commit (PR #566): `dfb034734e48504586439ccf6026bbed432377b6`.

## 4.2.105 — 2026-12-10 — WhatsApp C360 URL, refresh-icon media pills, inbound high-priority dot (P27 / PR #565)

- **P27 (PR #565):** Open **Customer 360 →** from `/whatsapp-inbox` links to `/dashboard?open_customer_360={incident_id}` (styled dashboard drawer) instead of the raw customer-360 partial route; synced photo/video/audio/sticker media uses compact single-row click-to-load pills with type/size and a subtle refresh icon (no visible “Load Photo” text); non-spam inbound WhatsApp messages set `incidents.high_priority` on the newest operational RD case matched via WA phone variants (IVR/email parity; sticky until resolve/close). No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.104 / `d86e91f3a9cb3f7b45049a0e8fba3b57ff2505ef` (short `d86e91f`).
- Merge commit (PR #565): `5c260632389e87019316298365f8cd9f1b78a9b5`.

## 4.2.104 — 2026-12-10 — WhatsApp inbox polish & click-to-load media (P21 + P24 / PR #564)

- **P21 + P24 (PR #564):** Move WhatsApp Inbox styles into head-loaded `app.css` to eliminate FOUC on thread load; return **422** JSON and redirect with flashed errors when Meta Graph send fails, with inline composer error banner on failed reply/media/template sends; synced inbox media uses click-to-load placeholders (photo, sticker, video, audio, documents) so `/whatsapp-inbox/media/{message}` is not fetched until the agent loads or opens the file; client polling preserves loaded media for the session. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.103 / `bcd67efe8` (short `bcd67ef`).
- Merge commit (PR #564): `bee52193a9574ad92e2eed699e28acdd383217e1`.

## 4.2.103 — 2026-12-10 — WA-4 outbound WhatsApp provider switch (P18 / PR #563)

- **P18 (PR #563):** Env-gated outbound template routing: `WHATSAPP_OUTBOUND_PROVIDER=interakt|meta_cloud` (default **`interakt`**) in `InteraktOutboundProcessorService`; when `meta_cloud` and `META_WHATSAPP_ENABLED`, `WhatsAppCloudTemplateDispatchAdapter` maps dispatch payloads to `WhatsAppCloudClient::sendTemplate()` and returns `InteraktSendResult` for existing outbox completion/retry. Meta disabled with `meta_cloud` fails cleanly without Interakt fallback. No `InteraktService` / webhook / Interakt table changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `WHATSAPP_OUTBOUND_PROVIDER=interakt` and `META_WHATSAPP_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.102 / `7539a861b` (short `7539a861`).
- Merge commit (PR #563): `a3f6a89c4e112ec0a199002a2dad8bca4884854e`.

## 4.2.102 — 2026-12-10 — WA-3b zero-clutter WhatsApp composer (P17 / PR #562)

- **P17 (PR #562):** Zero-clutter `/whatsapp-inbox` composer: `/` slash quick replies, ⚡ Quick Replies popover, 📄 Templates popover with Customer 360 `template_context` auto-fill, live preview, and `POST …/template` sends outside the 24-hour window; structured `quick_replies` and `templates` catalogs in `config/whatsapp_cloud.php`. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `META_WHATSAPP_ENABLED=false`. Leave `META_WHATSAPP_OFFLINE_AUTO_REPLY_ENABLED=false`. Reuse verified DB backup **`20261210T063359Z`** (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.101 / `20f3a612fa8d5ecb5bbfe8a3d4c33f9cff102eb6` (short `20f3a612`).
- Merge commit (PR #562): `61cd63990c366393d0716904319787f3aa1a0a37`.

## 4.2.101 — 2026-12-10 — Meta WA-3 templates, media send, inbox team UX, offline auto-reply (P16 / PR #561)

- **P16 (PR #561):** Direct Meta Cloud API template and in-memory image/PDF outbound (`WhatsAppCloudClient`); agent attribution (`sent_by_user_id`, `is_auto_reply`); inbox quick replies, media paperclip, soft case-owner pill, outbound sender labels; `Needs Reply` retains threads after offline auto-reply until a human agent replies; presence-driven `SendWhatsAppCloudOfflineAutoReplyJob` with 12h cooldown (feature-gated, default off). No `Interakt*` changes.
- **Migrations:** `2026_12_10_130000_add_attribution_columns_to_whatsapp_cloud_messages_table` — run `php artisan migrate --force` on KVM after deploy (`DEPLOY_RUN_MIGRATIONS=0` in `desk deploy`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `META_WHATSAPP_ENABLED=false`. Leave `META_WHATSAPP_OFFLINE_AUTO_REPLY_ENABLED=false` (default). `WHATSAPP_OUTBOUND_PROVIDER` remains **`interakt`** until WA-4 cutover. Fresh DB backup before migrate: **`20261210T063359Z`** (`phase=cloud_uploaded`, `upload.artifacts_verified=true`).
- Rollback target: v4.2.100 / `bfd3cd21b` (short `bfd3cd2`).
- Merge commit (PR #561): `709cb6f23cfe14585f6147e8089d3b9f000109f5`.

## 4.2.100 — 2026-12-10 — Desk universal search redirect, exact-order C360, serial correction audit (P15)

- **P15 (PR #560):** Preserve `q` when `DashboardController` rewrites an invalid `workspace` to the resolved queue; auto-open Customer 360 when exactly one returned incident’s Order ID matches the search query (case-insensitive), including among prefix matches; record prior serial in `serial.assigned` audit logs and order timeline as `OLD → NEW` on serial correction.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. `META_WHATSAPP_ENABLED` stays **false**. Reuse verified DB backup `20261210T020129Z` (`cloud_uploaded`, `artifacts_verified=true`).
- Rollback target: v4.2.99 / `6ee887203` (short `6ee88720`).
- Merge commit (PR #560): `26bdba233dd818cff0ba8f03948302a05fa85bf5`.

## 4.2.99 — 2026-12-10 — Leave coverage guards (P13) + Gemalto CT30 SKU map (P14)

- **P13 (PR #558):** `LeaveCoverageGuard` enforces Support max-one (five named roles) and Mumbai office pair coverage; configure via `WORKFORCE_LEAVE_SUPPORT_MAX_ONE_EMAILS` and `WORKFORCE_LEAVE_MUMBAI_PAIR_EMAILS` (admin pair remains `WORKFORCE_LEAVE_ADMIN_PAIR_LEAVE_EMAILS`).
- **P14 (PR #559):** Hardware fulfilment channel SKU map for Box `model_id=348` (`PGECT30SCR` → desk `RBGEMACT30`). Post-deploy: `php artisan desk:seed-radiumbox-hardware-sku-maps --apply`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** Owner-approved `.env` updates for the three leave coverage email groups only; `META_WHATSAPP_ENABLED` stays **false**. Interakt still uses the existing `INTERAKT_APP_URL`.
- Rollback target: v4.2.98 / `022d3a74026620519e66807a14bffd054faacda5`.
- Merge commits: P13 `f7dcdf46e04c2cd75879417b5231fad9be274ef2`; P14 `e023ae34c64fe5a17666aa21bd4348bae422d68d`.

## 4.2.98 — 2026-12-10 — Customer 360 commercial restore modal backdrop (P12 / PR #557)

- Customer 360 **Restore commercial service** Bootstrap modal now teleports to `document.body` with drawer-aware z-index and teardown on close, reload, and successful restore, so the dimmed backdrop is no longer trapped under the drawer stacking context.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `META_WHATSAPP_ENABLED=false`. Interakt still uses the existing `INTERAKT_APP_URL`. Seller PANs, dashboard hardware, Cashfree, case auto-close, and hardware shipment tracking flags remain as deployed on v4.2.97.
- Rollback target: v4.2.97 / `474a7c723e932bc579b7c6aee2d4100be9f35555`.
- Merge commit (PR #557): `671f78664197fd521bc916cd1c4e1e7808059fcf`.

# Changelog

## 4.2.97 — 2026-12-10 — WhatsApp Cloud inbox Customers / Unknown / Spam tabs, needs-reply, spam R2 skip (WA-2b / PR #556)

- Feature-gated `/whatsapp-inbox` thread list tabs for linked customers, unknown numbers, and spam; needs-reply filter; contact moderation (`whatsapp_cloud_contacts`) with block/spam toggle; batched thread classification; webhook path skips async R2 media sync for blocked/spam numbers. Still gated by `META_WHATSAPP_ENABLED` (default false). No `Interakt*` changes.
- **Migrations:** `2026_12_10_130000_create_whatsapp_cloud_contacts_table` (deploy runs `php artisan migrate --force`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `META_WHATSAPP_ENABLED=false` for this deploy. Interakt still uses the existing `INTERAKT_APP_URL`. Seller PANs, dashboard hardware, Cashfree, case auto-close, and hardware shipment tracking flags remain as deployed on v4.2.96.
- Rollback target: v4.2.96 / `fd3cdebac3ee6c9ec83c911535fd957d4046156f`.
- Merge commit (PR #556): `489c6811a055d5a84edc96a9f2cf0c2ce913042e`.

## 4.2.96 — 2026-12-10 — WhatsApp Cloud inbox, R2 media viewer, Customer 360 link (WA-2 / PR #555)

- Feature-gated `/whatsapp-inbox` split-pane UI with thread search, 24h-window reply composer, delivery ticks, and 10s JSON polling for the active thread. `WhatsAppCloudInboxService` and controller routes for messages, throttled reply, and auth-gated R2 presigned media redirect (15 min). Customer 360 shows a compact **WhatsApp Chat** pill when Cloud messages exist for the customer phone; sidebar link when `META_WHATSAPP_ENABLED` is true. No `Interakt*` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `META_WHATSAPP_ENABLED=false` for this deploy (inbox UI remains gated). Interakt still uses the existing `INTERAKT_APP_URL`. Seller PANs, dashboard hardware, Cashfree, case auto-close, and hardware shipment tracking flags remain as deployed on v4.2.95.
- Rollback target: v4.2.95 / `743fad643d68e6164efa3dfa571261ea601f260d`.
- Merge commit (PR #555 squash): `1611d0db4f61314c85f9bf868f2d65ea79274bc2`.

## 4.2.95 — 2026-12-10 — Meta WhatsApp Cloud API + R2 media sync (WA-1 / PR #554)

- Isolated Meta Cloud API path separate from Interakt: verified webhook ingest at `GET/POST /api/webhooks/meta-whatsapp`, signature verification, outbound text client, SigV4 R2 storage client, queue-driven async media sync, and expiry prune command. Feature-gated via `META_WHATSAPP_ENABLED` (default false). Interakt paths unchanged.
- **Migrations:** `2026_12_10_120000_create_whatsapp_cloud_messages_table` (deploy runs `php artisan migrate --force`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `META_WHATSAPP_ENABLED=false` for this deploy. Do not add Meta or R2 secrets in production until Owner authorizes cutover. Interakt still uses the existing `INTERAKT_APP_URL`. Seller PANs, dashboard hardware, Cashfree, case auto-close, and hardware shipment tracking flags remain as deployed on v4.2.94.
- Rollback target: v4.2.94 / `fae37bb8170231bef791632fca155e67d1b4c051`.
- Merge commit (PR #554 squash): `ebeb7700490555e61e9415275df538d9c23504a9`.

## 4.2.94 — 2026-12-09 — Multi-invoice lump-sum receipts and unallocated advance credit (P23 (2026-12-09) / PR #553)

- `POST /finance/payments/lump-sum` records one `CustomerPayment` for a single UTR or reference, optionally splits it across many open invoices via `PaymentAllocation` rows, and leaves any remainder as unallocated advance on that same receipt. `POST /finance/payments/apply-advance` spends that FIFO advance against an outstanding invoice without creating a second bank receipt.
- Receivables company record-payment and Customer Ledger **Record lump-sum / advance** open a multi-invoice modal with total amount, method, date, reference, notes, checkbox allocation lines, Auto-FIFO distribution, and a live allocated vs advance summary. Invoice-level record payment is unchanged and still posts to `POST /finance/payments`.
- Customer Ledger credits show the full receipt amount once per `CustomerPayment`, including unallocated advance. The summary shows **Available advance credit** when balance remains. Unpaid or partial rows get **Apply advance** when advance exists and the user may record payments.
- Historical POS invoices inside a lump-sum still require backfill permission and HDFC M, HDFC D, IndusInd, or Cash. They attach to the shared receipt through `StatutoryInvoicePaymentBackfillService::attachExistingCustomerPayment()`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Seller PANs are read from the existing `statutory_invoices.location_series` GSTINs. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.93 / `417137bd1a77726212b43e28d6b9bc118e809a1c`.
- Merge commit (PR #553 squash): `c9906b2d9714d876d808a5fbe9f673a41683c538`.

## 4.2.93 — 2026-12-09 — Historical POS invoices record through payment backfill (P21 (2026-12-09) / PR #552)

- `POST /finance/payments` for a historical Desk POS invoice (issued on or after 1 Sep 2026, and not a forward payment-pending sale) now goes through `StatutoryInvoicePaymentBackfillService` when the user can record payments and can backfill historical payments. The receipt is `paid` when the amount covers the outstanding balance within 0.005, and `partially_paid` otherwise. The service still creates the official reconciliation row, payment allocation, idempotency key, and audit event. HDFC M, HDFC D, IndusInd, and Cash map to `hdfc_m`, `hdfc_d`, `indus`, and `cash`. Bank and branch stay the Finance defaults: HDFC / Mumbai, HDFC / Delhi, and IndusInd with no branch. Notes are the verification remark. Empty notes store `Recorded via Finance Customer Payments (<method>)`. A safe `return_to` comes back to Receivables or Customer Ledger with `Historical payment recorded. Invoice marked paid.` or `Historical payment recorded. Invoice remains partially paid.`
- Someone who can record payments but cannot backfill still gets `Historical payment reconciliation is required before Finance payment receipt can be recorded.` UPI and legacy Bank Transfer are not historical backfill methods, so they stay on that guard. Invoices locked unpaid, cancelled invoices, overpayments, and invoices that are not historical keep the existing validation and `ServicePaymentService::recordPayment()` path. The invoice backfill form at `/finance/invoices/{id}` is unchanged and still rejects a posted `paid` outcome.
- The Record payment modal is unchanged: Amount, Method, Payment date, Reference / UTR, and Notes.
- The own-PAN receivables test matches the Internal transfer badge markup. The v4.2.92 What's New note also contains the words Internal transfer, and that note is on every Finance page.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Seller PANs are read from the existing `statutory_invoices.location_series` GSTINs. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.92 / `990048f682cea156ef781369797a015dc8853fb3`.
- Merge commit (PR #552 squash): `aba60590b3a95facc08f5fd89d89e3578cc253e4`.

## 4.2.92 — 2026-12-09 — Fast record-payment modal and own-PAN internal transfer filter (P20 (2026-12-09) / PR #551)

- Receivables company rows and expanded invoice rows replace the grey `UNPAID` / `PARTIAL` / `PAID` badges with a 9px dot. Red `#dc2626` is Unpaid, orange `#d97706` is Partial Paid, and green `#16a34a` is Paid. The tooltip and `aria-label` match POS sales and Customer Ledger: `Unpaid (₹0.00 / ₹Y)`, `Partial Paid (₹X / ₹Y)`, or `Paid (₹X / ₹Y)`.
- Record payment on a Receivables company row, an expanded invoice row, and an unpaid or partial Customer Ledger row is a compact wallet-plus icon (`title` and `aria-label` `Record payment`). It opens one Bootstrap modal, `record-payment-modal`. An invoice button locks that invoice and pre-fills Amount with its outstanding balance. A company button lists only that company's open invoices, selects the oldest, and updates Amount and the customer when the invoice changes.
- The modal and `/finance/payments` share five fields: Amount (₹), Method (`HDFC M`, `HDFC D`, `IndusInd`, `Cash`, `UPI`), Payment date (today, IST), Reference / UTR, and a one-line Notes field. Bank and Branch are not on the form. `CustomerPaymentController::store()` accepts those five methods and still accepts a posted `Bank Transfer` so older receipts keep working. When bank name and branch are omitted, HDFC M stores HDFC / Mumbai, HDFC D stores HDFC / Delhi, IndusInd stores IndusInd with no branch, and Cash and UPI store neither. An explicit bank name or branch is kept. A `return_to` value must start with `/finance/` and must not be an external, protocol-relative, or `..` URL. A safe value returns Finance to that page with the success flash. `/finance/payments?invoice_id=` pre-fills Amount with the outstanding balance. `?customer_id=` limits the invoice list to that customer.
- `/finance/receivables` leaves out an invoice whose valid 15-character buyer GSTIN uses the same 10-character PAN as a configured seller GSTIN. Delhi `07AAICP1128M1Z9` and Mumbai `27AAICP1128M1Z7` both yield `AAICP1128M`. Those internal branch transfers stay out of the company rows and the summary strip (companies with dues, open invoices, billed, allocated, outstanding) until `include_internal=1`. The filter is the checkbox **Include internal transfers**. An included company shows an Internal transfer tag beside its name. No database row is changed. Customer Ledger can still open any customer that is selected. If no seller GSTIN is configured, nothing is treated as internal.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Seller PANs are read from the existing `statutory_invoices.location_series` GSTINs. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.91 / `e78af0db7fa00d2fe15ba2714722609b0f6b6bf7`.
- Merge commit (PR #551 squash): `e276b3222b58470166458213a40ce59bbf4cc596`.

## 4.2.91 — 2026-12-09 — Company-wise receivables and customer ledger filters (P19 (2026-12-09) / PR #550)

- `/finance/receivables` is now Receivables for issued Desk POS product and Desk Service tax invoices and debit notes. Credit notes and other channels stay out. The old 100-row Desk Service cap is gone. Outstanding is invoice value minus Finance `payment_allocations`, rounded to 2 decimals, and never below zero. A POS checkout tender does not reduce the balance.
- The default status is Unpaid & Partial. Status can also be Unpaid, Partial, or All. Channel is All, POS Products, or POS Services. Search matches buyer or customer name, phone, GSTIN, and invoice number.
- The summary strip totals companies with dues, open invoices, billed, allocated, and outstanding across every matching invoice, not only the current page.
- Invoices for one legal entity collapse to one row when their GSTINs share a 10-character PAN. Invoices without a valid GSTIN group by the linked inventory customer, then phone, then name. Companies sort by outstanding, highest first, 25 per page. Each row shows GSTIN or a multi-GSTIN badge, invoice counts, the oldest open date, billed, allocated, outstanding, and UNPAID, PARTIAL, or PAID. Expand lists every matching invoice with Record payment. Ledger opens the linked customer, or searches the company name when no customer is linked.
- Customer Ledger filters wrap so Filter stays visible. Changing the company, financial year, or channel submits the form. A search that matches exactly one customer opens that ledger.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.90 / `069665cc7e49a1ef27f7ff7dffe95971e85315b9`.
- Merge commit (PR #550 squash): `c910caa626255a4a5a834d98f5b7a0f0c1243d52`.

## 4.2.90 — 2026-12-09 — Customer FY ledger and POS payment dot (P18 (2026-12-09) / PR #549)

- POS sale history (`/pos/sales`) drops the Payment column and the `P` / `PP` / `U` pill. `POS-XXXX` stays a standard `text-primary` link. A 9px dot sits immediately to its left: green `#16a34a` is Paid, orange `#d97706` is Partial Paid, and red `#dc2626` is Unpaid. Cancelled sales, returned sales, cancelled invoices, and sales with no issued invoice keep a transparent spacer so the sale numbers still line up. The dot keeps the tooltip and `aria-label`: `Paid (₹X / ₹Y)`, `Partial Paid (₹X / ₹Y)`, or `Unpaid (₹0.00 / ₹Y)`. The table header says `Green = Paid · Orange = Partial · Red = Unpaid`. The empty state colspan is 7. Paid amounts are still one grouped `payment_allocations` sum for the page. A POS checkout tender is not payment.
- When the signed-in user can open Finance receivables or Finance customer payments, and the sale has a customer, the customer name and a muted Ledger link open `/finance/customer-ledger?customer_id=`.
- Customer Ledger is `GET /finance/customer-ledger` and `GET /finance/customer-ledger/export`, listed under Ledgers & Reports. Access is the existing receivables view or payments view permission. No new permission and no seeder change.
- Search matches an inventory customer by name, phone, or GSTIN. The Indian financial year runs 1 Apr–31 Mar IST. The default is the current year. The list also includes recent years, any year that already has a Desk POS or Desk Service invoice, and All years. Channel is All, POS Products (`desk_pos`), or POS Services (`desk_service`).
- Debits are issued Desk POS and Desk Service statutory invoices. Credit notes post as credits. Cancelled invoices are omitted. Credits are Finance `payment_allocations` on those invoices, so the closing balance is the receivable outstanding. A checkout tender stored on the sale or the invoice is not a credit. Opening balance is debits minus credits before 1 Apr 00:00 IST, and ₹0.00 when the year is All. The statement runs oldest to newest with a running balance. An unpaid or partial invoice shows Record Payment to `/finance/payments?invoice_id=` when the user can record payments. The CSV has the opening row, each entry with its running balance, and the closing row.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.89 / `70ad6595e168f92a04ac31f40185842df77f5caa`.
- Merge commit (PR #549 squash): `e081015267bd163e55c11e9a95febdf78adff741`.

## 4.2.89 — 2026-12-09 — POS sale history invoice date and finance payment status (P17 (2026-12-09) / PR #548)

- POS sale history (`/pos/sales`) adds Invoice Date between Sale and Invoice. The date is the statutory invoice `issued_at`, or `invoice_date` when that is the date stored on the invoice, shown in IST as `09 Dec 2026`. A sale with no statutory invoice shows an em dash.
- Payment sits after Status. The code and dot come from Finance `payment_allocations` for the statutory invoices on the 30-row page, summed in one grouped query. That is the same outstanding math as `ServicePaymentService::outstandingForInvoice()`: invoice value and allocated amount rounded to 2 decimals, outstanding never below zero. `P` with a green dot is Paid when outstanding is zero and the invoice value is above zero. `PP` with an orange dot is Partial Paid when some amount is allocated and some is still outstanding. `U` with a red dot is Unpaid when nothing is allocated. The tooltip reads `Paid (₹paid / ₹total)`, `Partial Paid (₹paid / ₹total)`, or `Unpaid (₹0.00 / ₹total)`.
- A POS checkout tender does not count. Cash, UPI, or a reference stored on the sale or on the statutory invoice stays Unpaid until Finance allocates a customer payment. Cancelled sales, returned sales, cancelled statutory invoices, and sales with no issued statutory invoice show a muted em dash, not Unpaid.
- Search, branch scope, status filters, and the 30-row page size are unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.88 / `a72502e403e4144543463d511030de39fa04df70`.
- Merge commit (PR #548 squash): `d73488da22d307014fb40b7a7079c82dec699f9b`.

## 4.2.88 — 2026-12-09 — Desk Service SAC 998529 and 998313 e-invoice classification (P16 (2026-12-09) / PR #547)

- Desk Service invoices billed under SAC `998313` classify as a service (`IsServc = Y`, `Unit = OTH`) even when the line SKU and UQC are empty.
- Desk Service invoices already issued with SAC `998529` classify the same way and keep `998529` on the IRP line. The code is not rewritten to `998313`.
- Storefront RD Service display names, AMC, freight auction `998311`, and consultancy `998312` are unchanged. An unmapped SAC such as `999999` still fails closed with `missing_uqc` and `missing_is_servc`.
- Posted invoice rows are not rewritten. This release does not call WhiteBooks or IRP.
- **After deploy only**, submit `INV-07671179` (`30809`) and `INV-07671185` (`31005`) one at a time. Do not submit cancelled `INV-07671181` (`30882`). Each command runs Get-IRN first and GENERATE only when the IRN is absent. The completed `statutory-irn:{id}` outbox row stays completed, so the minute outbox cron does not also submit that invoice. Do not run `desk:einvoice-sync-request-payload` first: that reopens the completed outbox, and `outbox:process` then drains every pending event, not just this invoice. If `results` is empty, `issued_at` is outside the window; widen the dates and keep `--invoice` and `--limit=1`.
  - `php artisan desk:einvoice-backfill --from='2026-12-05 00:00:00' --to='2026-12-05 23:59:59' --invoice=30809 --generate --limit=1`
  - `php artisan desk:einvoice-backfill --from='2026-12-05 00:00:00' --to='2026-12-05 23:59:59' --invoice=31005 --generate --limit=1`
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.87 / `f9a66ded5ddcd19314195f6f27060f2e10d78467`.
- Merge commit (PR #547 squash): `af5bd27b2e81f40d9eca20ff43dfcbfda7f186d6`.

## 4.2.87 — 2026-12-09 — Late-login block and Shipra 1-click unblock (P12 (2026-12-09) / PR #546)

- Agents and admins on a scheduled IST working day are checked on the first attributable login, after the password succeeds and before a Desk session or work session is created.
- Late arrivals 1–3 in the calendar month under 30 minutes sign in as usual. The 4th shows a one-time dashboard warning and sends Shipra a fail-open notice. The 5th or later blocks only when lateness is over 15 minutes. Any working day at 30 minutes or more blocks immediately.
- A block logs the person out, stores one `late_login_unblocks` row for that IST day, and tells them to contact Shipra. Retries update the last attempt and do not send the alert again. Shipra or a Super Admin can unblock that day from Workforce → Late-Login Blocks. The late arrival stays on the attendance record. The unblock does not apply the next day.
- Super Admin, Operations Admin (Shipra), and anyone with `attendance.late_login.unblock` are never blocked. Holidays, weekly offs, missing schedules, approved leave, half-day exceptions, and late-arrival exceptions are never blocked. A same-day attributable session or an unblock already recorded for today also skips the gate.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1`. One additive table, `late_login_unblocks`. Take a fresh verified pre-deploy database dump before deploy. Normal risk.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=1`. `RolePermissionSeeder` grants `attendance.late_login.unblock` to Operations Admin and Super Admin. Run the seeder on deploy so the permission exists without a manual click. Until it runs, those two roles can still open the panel because the gate recognizes the roles directly. Agents and admins cannot.
- **Protected configuration:** do not edit production `.env`. The new keys live in `config/presence.php` and already default to on: `LATE_LOGIN_BLOCK_ENABLED` true, monthly count 5, repeat threshold 15 minutes, severe threshold 30 minutes. Set `LATE_LOGIN_BLOCK_ENABLED=false` only to turn the gate off. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.86 / `fc686e1c4c52334bfaa1ee337d0ddb5be7312dc5`.
- Merge commit (PR #546 squash): `1e6df5aa15fc0f28a05a3d272ddd88dfbd6de5e2`.

## 4.2.86 — 2026-12-09 — Attendance duration integrity and after-hours overtime gate (P11 (2026-12-09) / PR #545)

- An open work session is never ticked past the current time. A register refresh that asks for end of day no longer moves `last_tick_at` into the future or re-adds the same lunch and idle interval on the next real tick.
- Every tick clamps lunch to the scheduled lunch overlap (none when the day has no lunch window), active time to the remaining wall clock, idle to what is left, break to the break allowance, and extra idle to idle minus break.
- A manual logout that leaves the scheduled shift unfinished stays Short Attendance if the person logs in again after shift end. That after-hours time is not overtime. A lunch logout on a finished shift still completes the day, and ten minutes after shift end is still 600 seconds of overtime. Weekly off, holiday, and unscheduled days keep their existing overtime behaviour.
- No production backfill. Existing rows are not rewritten by this release.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.85 / `88aa4843e5ae9f960bcced446d0ff2d7ce8801bd`.
- Merge commit (PR #545 squash): `1dc3fa4f31401fdb28465dbcfe45d4e248cf7cde`.

## 4.2.85 — 2026-12-09 — Older invoices stay selectable on Finance customer payments (P14 (2026-12-09) / PR #544)

- Customer payments opened with `?invoice_id=<id>` keep that Desk service or POS statutory invoice in the dropdown, including when it is older than the latest 100. The invoice is selected in the statutory invoice field.
- A search field above the dropdown accepts `q` and matches invoice number or buyer name on every Desk service and POS statutory invoice. The match is case-insensitive, newest first, and limited to 100. The opened invoice stays in the list when the search is empty or does not match it.
- Recording a payment is unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.84 / `c9b7ac681300f8837684a08055d435a4d6d3b96c`.
- Merge commit (PR #544 squash): `deb56ee0f93bd16ae17b321108816ad9958ff8fa`.

## 4.2.84 — 2026-12-09 — Unified 8 AM briefing with previous-day AW- count (P8 (2026-12-09) / PR #543)

- The 8 AM owner Telegram briefing leaves a blank line between the greeting and Operations. Ready Queue, Scheduled Today, Working Now, and On Leave stay.
- Operations includes the previous IST day's AW- service-reference order count as `AWO: <count> (<dd Mon>)`, for example `AWO: 75 (08 Dec)`.
- That Telegram message no longer includes Customer Waiting, overdue or action-required lines, waiting-customer follow-ups, or Ira Suggestion. The briefing object still carries those fields for the dashboard.
- `operations:send-aw-order-daily-telegram` is not on the scheduler. The command remains for a manual run and still sends only when `AW_ORDER_DAILY_TELEGRAM_ENABLED` is true.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. The previous-day AW- count is inside `ira:send-daily-briefing` (default 08:00). Leave `AW_ORDER_DAILY_TELEGRAM_ENABLED` as already deployed; it still gates a manual run, and that command is no longer scheduled. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.83 / `dd32aadabe3fbb271ad7364efc9b55fa17c09b79`.
- Merge commit (PR #543 squash): `bdbd874d97f28cf9924fdff2763301f5566afffc`.

## 4.2.83 — 2026-12-09 — Customer 360 invoice copy, timeline overflow, and duplicate email (P7 (2026-12-09) / PR #542)

- Customer 360 missing-invoice notice reads `Invoice pending — waiting for admin step.` at `0.78rem` in muted `#64748b`. The statutory coverage classifier used by admin audit tables is unchanged.
- Collapsed rows in Recent conversations and the Timeline are `0.8125rem`. A long summary stays inside the timeline card and ellipsizes. Shipment Details and the Review menu stay `overflow: visible`.
- The same storefront email is listed once in Recent conversations. The row kept is the `rdservice.in` Sent row.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.82 / `9152d31f7e6c7c5d74d34dbf9e41fa39b200576e`.
- Merge commit (PR #542 squash): `70e7f8f903ace55bf9b8bc9dde9286164954862b`.

## 4.2.82 — 2026-12-09 — Customer 360 conversation polish (P6 (2026-12-09) / PR #541)

- Recent conversations, the Email and WhatsApp status lines, and the Email pop-up include matching storefront `external_customer_communications`. A sent storefront email shows Sent with its time. The pop-up labels it `Automated ·` the source site. A Desk email that already recorded the same message is not listed twice.
- A case with no WhatsApp, email, or notes shows one line: `No conversations yet.` When a channel has activity, only that channel's status is shown.
- Communication rows in Recent conversations and the Timeline start as one summary line and open on click. Other timeline events are unchanged.
- Timeline search is a magnifying-glass button. The field opens and focuses on click, and closes on Escape or a second click when it is empty.
- The WhatsApp pop-up no longer repeats the Interakt source-of-truth paragraph. Last inbound and Last outbound stay hidden when both are empty. Customer, Owner, Continue in WhatsApp, and Open in Interakt stay.
- An agent who can email the customer can compose a new message, including the five templates, when the case has a valid customer email and no inbound message. The sent row is an `OutgoingEmailMessage` with `in_reply_to_incoming_email_message_id` null. A reply to an existing inbound email still threads as before.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Standalone compose uses the existing inbound email reply switch and mailbox list. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.81 / `bc37134efcf8ee547573f631fc0974ebf54d3ed4`.
- Merge commit (PR #541 squash): `017ae2fc03bee3958ba58bd8545a6e09ccdac49e`.

## 4.2.81 — 2026-12-09 — Customer 360 conversations and Hardware needs-action pill (P4 (2026-12-09) / PR #540)

- Product & service no longer includes Synchronization history. The Synced pill, and any error or pending sync state, stays on the card. Sync events remain on the Timeline.
- Recent conversations WhatsApp and Email open above the drawer. Open in Interakt is available whenever a phone exists, including before the first Interakt snapshot. Continue in WhatsApp stays beside it. The icon tooltips are `WhatsApp / Interakt` and `Email thread & compose`.
- The email composer has a Template selector: Blank / Custom, Order Confirmation / Status Update, Hardware Tracking / Dispatch Update, RD Service Activation / Serial Required, and Refund / Wallet Update. Choosing one fills subject and body. The agent can still edit both. Send stores the selected `template_key`.
- The dashboard Hardware queue pill, next to Ready Queue, Exceptions, and Scheduled, shows the cached Needs Action count on the first render, on live refresh, and in the Reverb payload. Other queue pills and the Hardware workspace tabs (Needs Action, Pickup, Shipping, Completed, Review, All) are unchanged. A cold cache shows `0` until the existing hardware filter-count cache is warm. It does not show the active hardware total.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Predefined email templates live in `config/service_case_email_templates.php`. Interakt still uses the existing `INTERAKT_APP_URL`. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.80 / `695b0eb47c3be36c0d1aebedb045209ab3b0bd7a`.
- Merge commit (PR #540 squash): `14f763c4a92eaafc9353b3dee0c7a4fdb2170513`.

## 4.2.80 — 2026-12-08 — Customer 360 shipment timeline and review menu (P38 (2026-12-08) / PR #539)

- Shipment details is one flat card (`1px solid #e5e7eb`, white). The order id sits with a soft status pill (truck for In Transit, check for Delivered). Product and serial sit under the order id. Courier, AWB, Last scan, EDD, and Last synced are a two-column grid with muted labels. Tracking actions are 28px borderless icon buttons.
- Last scan opens a vertical Shipment Timeline (`X of 5 stages`). Completed stages use a green check, the active stage has a `Current status` pill, and later stages stay muted with `Pending`. The timeline is collapsed until Last scan is clicked.
- The Review menu is no longer clipped. The action row had `overflow-x: auto`, which also clipped the dropdown vertically. Fulfilment, Label, Manifest, and Review are all `30px` tall. Review uses a soft blue fill. Review owner controls stay on a hairline footer at `28px`.
- Send Review, tracking actions, claim, release, reassign, and fulfilment routes are unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.79 / `1de533e620062da53c9158660b03f1caf20158e9`.
- Merge commit (PR #539 squash): `bd63b725089b23376a61b76c9e75f3f8c3e824f0`.

## 4.2.79 — 2026-12-08 — Customer 360 payment, wallet, shipment, and review controls (P37 (2026-12-08) / PR #538)

- Payment & invoice replaces the green Paid pill with a green circle `P` (`title` and `aria-label` Paid). The invoice number is `0.875rem` semibold and stays on the same line as its date and status. The wallet toggle is a wallet icon plus the balance (`title` and `aria-label` Wallet balance).
- The wallet panel no longer repeats Central Wallet, One customer wallet, or active · Central Wallet. Active reservations appear only when the reserved amount is above zero. The wallet id is muted text. An empty wallet says `No wallet transactions yet.` and hides Type, Business reference, and Apply until there is a transaction or an active filter. A filter with no matches still says no transactions match the current filters.
- Shipment details keep one live status. In Transit uses a truck icon and Delivered uses a check icon. Fulfilment, Label, Manifest, and Review are shorter buttons; the previous names stay on `title` and `aria-label`. Last scan opens the five milestone steps. A View order with no blocker no longer says `Hardware cannot start yet.`
- Review owner reads `Review Owner · <first name>`, or `Review Owner · Unclaimed`. Done, Release, Agent, and Reassign sit on one quiet row. Claim, release, reassign, Send Review, and fulfilment transitions are unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.78 / `ea881e31fdae7cc6e38f16b484cdddf3c98bde52`.
- Merge commit (PR #538 squash): `8ab2b14c77c4b3d6949ce65afb6b88cf21dcff44`.

## 4.2.78 — 2026-12-08 — Hardware toolbar, inline B2B mark, and Hardware Orders hover (P36 (2026-12-08) / PR #537)

- The Hardware toolbar no longer shows a Desk back link. Actions and the 25/50/100 page-size pill are first, then the Shiprocket wallet pill reads `SR` (for example `SR ₹2,245.07`). Its tooltip and accessible name stay `Shiprocket wallet balance`.
- Needs Action, Review, and All stay as their own pills. Pickup, Shipping, and Completed share one menu. The pill shows the open queue and its count, or Shipping when none of those three is open. The menu items keep the existing `hw_filter` links, and live counts still update inside the menu and on the pill.
- A B2B customer keeps the `B` superscript on the same line as the name. A long name still ellipsizes, and the `B` stays visible beside it.
- The Hardware Orders card lifts the outer rounded card, the same way Open, Overdue, Refunds, and Email Intake do. Hovering no longer draws an inner rectangle. The breakdown chevron and popover still open.
- Hardware queue filters, `hw_per_page`, Reverb flap handling, Universal Search, and Send Review are unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.77 / `9133b14ec5e0dd0b15f726fd46ce036989f2f13a`.
- Merge commit (PR #537 squash): `f5b614a331fc3fefdff945af8aacf1e11563fc68`.

## 4.2.77 — 2026-12-08 — Sidebar logo opens the dashboard and the version footer is one line (P34 (2026-12-08) / PR #536)

- The sidebar logo links to the dashboard in both the collapsed icon and the expanded wordmark. Icon and wordmark size and alignment are unchanged. The login page is unchanged.
- The expanded sidebar footer is one line: a green status dot and `Radium Desk` plus the version, shown once. It no longer repeats the version and it no longer shows `Build <sha>`.
- The collapsed footer stays a green status dot and the short version. Opening the sidebar moves the live connection dot onto the expanded line.
- Build and release details stay in the What's New modal.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.76 / `f691340d727a42e2c1afa147d49ca789f1e9f9ff`.
- Merge commit (PR #536 squash): `a432c5ec7f9935b59f7665eb8f94841ddb1f13b2`.

## 4.2.76 — 2026-12-08 — Customer 360 Send Review for RadiumBox products (P28 (2026-12-08) / PR #535)

- A RadiumBox hardware order (`RBP*` or `RDE*`) shows **Send Review** on the Customer 360 shipment card. Opening it loads product review links through Desk. Desk calls RadiumBox with the existing storefront integration token, and that token is not sent to the browser.
- A product that already has a review shows a green Reviewed badge, including the star rating when RadiumBox returned one. Otherwise the agent can copy a short message, open WhatsApp with the customer's number and that message filled in, or email the customer through the existing outbound mail layout.
- The message asks for honest feedback on the product (device quality, genuineness, and how it is working) and includes the signed `radiumbox.com` review link. It does not offer an incentive, a discount, cashback, or a request for five stars.
- If the shipment is not Delivered, Desk asks the agent to confirm before the request is sent. A recent request for the same product shows `Sent · HH:MM` from the audit log. Copy, WhatsApp, and email are written to the audit log and the Customer 360 timeline.
- A missing order or a RadiumBox timeout is shown in the popover and does not become a server error. When `REVIEW_GOOGLE_BUSINESS_URL` is unset, the Google review row is omitted.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change. Dedupe and timeline reuse the existing audit log.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `REVIEW_GOOGLE_BUSINESS_URL` unset so the Google review row stays hidden. Review links reuse the existing RadiumBox storefront base URL and desk integration token. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.75 / `9ec0a8688911d9b9cd6dfc9387586cc478dd45e6`.
- Merge commit (PR #535 squash): `78cd9ddfb60e74bf977ca801ec9b7ea064089bf0`.

## 4.2.75 — 2026-12-08 — Universal Search leaves Hardware Workspace once (P27 (2026-12-08) / PR #534)

- A Hardware-default search from the top bar, or a visit to `/dashboard?q=<term>` with no workspace, opens that person's service-case queue. The service-case results are mounted, and the page does not reload the same address.
- Searching from Hardware Workspace, including `hw_filter=needs_action&hw_scope=active&hw_per_page=25`, goes once to `/dashboard?workspace=my_work&q=<term>`.
- If that destination is already the current address, the search script does not navigate again.
- Hardware Workspace stays the default when the search term is empty. A hardware filter link without a search term stays on Hardware Workspace. A person with no service-case queue is left on their current workspace and is not redirected. Reverb flap handling and the 25/50/100 page size are unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.74 / `a9a962f204692db615e7804b1710b9fa982b76bd`.
- Merge commit (PR #534 squash): `fcfc9fba85945f4e29d842f317a1451b93acd857`.

## 4.2.74 — 2026-12-08 — Calm Reverb flap refresh (P26 (2026-12-08) / PR #533)

- A Reverb socket that flips between connected and connecting every 1–2 seconds no longer restarts Dashboard fallback polling or Hardware row fetches. Dashboard no longer stays on Refreshing, and Hardware Workspace no longer resets to grey skeleton rows.
- Reconnect catch-up runs only after the socket has been down for at least 15 seconds, and not again for 30 seconds.
- Three disconnects or connecting transitions inside 60 seconds open a circuit breaker: calm 45-second background polling, a steady indicator, and one reconnect attempt after 5 minutes.
- A duplicate realtime refresh for the same hardware query no longer aborts the in-flight rows request. A background refresh cannot replace loaded rows with skeleton markup.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change. Frontend JS/CSS only.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.73 / `51641b8b86bc399e9258e22e499582f9522f34d0`.
- Merge commit (PR #533 squash): `431ec1f5787a428ac3b9de67776a8af84444b2b6`.

## 4.2.73 — 2026-12-08 — Hardware page size and tighter Auto Leave (P14 (2026-12-08) / PR #531, #532)

- Hardware Workspace replaces the 10-row Load more control with a `25 / 50 / 100` pill beside Actions. The default is 25. `hw_per_page` accepts only 25, 50, and 100; anything else falls back to 25. Each page is one rows request, and the choice is kept in the URL and localStorage.
- The pagination footer shows `Showing X–Y of Z`. Prev, the page count, and Next appear only when the queue is longer than one page.
- Agents and Admins with an assigned shift are marked Auto Leave when they have no desktop login after a monthly incident ladder of 20, 15, 10, then 5 minutes past shift start. A 10:00 shift with no desktop login at 10:20 is the first strike, so a 10:30 sign-in no longer skips it.
- After three desktop logins more than 10 minutes late in the IST month, later days use a 10-minute cutoff when that is stricter than the incident ladder. Those days come from existing work sessions and are not double-counted with auto-leave incidents, approved leave, weekly off, or company holidays. Super Admin stays exempt, including when that account also has the Admin role. HR and Super Admin Mark Present still reverses Auto Leave the same way.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave for Agents and Admins on a monthly incident ladder of 20, 15, 10, then 5 minutes after shift start. After three desktop logins more than 10 minutes late in the month, later days are capped at 10 minutes when that is stricter. Super Admin stays exempt. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.72 / `aa02cf32f61182f191a197d6fc766f6a31d143dd`.
- Merge commits (squash): PR #531 `a9e21e769ee528c2cad5d7a93fce31caf4bb4da2`, PR #532 `b305ef9ca4c8b4537c503e3694b93422f1af8941`.

## 4.2.72 — 2026-12-08 — Undelivered tracking fix and admin return serial release (P10 (2026-12-08) / PR #530)

- Shiprocket scans that say undelivered, not delivered, delivery failed, failed attempt, or RTO (including RTO Delivered) are classified before a plain delivered match. Labels such as `Undelivered-AT DESTINATION HUB` and `Undelivered-EN-ROUTE` stay NDR, and RTO scans stay RTO.
- `shipping:reconcile-misnormalized-tracks` reports shipments already stored as delivered when the raw status or last scan still contains undelivered or rto. It writes only with `--apply`, clears the stored delivered time, and leaves every other row unchanged.
- Admin and Super Admin can Receive Return / Release Serial on a hardware fulfilment (detail page and Customer 360) when the row is RTO, refunded, canceled AWB, undelivered, or unshipped and still has an allocated serial. Dispositions are Available, Damaged, and Lost in Transit. The release is locked in a transaction, writes a fulfilment event and `hw.fulfilment.serial_released` audit row, and does not change issued GST invoices or finance journals.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.71 / `3ad13d1c2c93519a70a4678bb743cb3f8fd0fda8`.
- Merge commit (PR #530 squash): `b5f7ea699420a1a0d08af33ca49e4a3b0e2fd005`.

## 4.2.71 — 2026-12-08 — Review date guard and a single-line Hardware toolbar (P6 (2026-12-08) / PR #528, #529)

- Hardware Review still lists fulfilments created on or after 7 Dec 2026 00:00 IST, and now also requires the commerce order date on or after that cutoff. Orders placed before December and ingested later no longer appear in Review counts or the Review list.
- A RadiumBox `RDE` or `RBP` handoff cannot open a new fulfilment when the commerce order date, or the handoff order date, is before 5 Sep 2026 00:00 IST.
- A Review row with no linked Support Case is not clickable and does not offer Claim. Claiming that row is rejected. An already-claimed row without a case shows Release to Admin and Super Admin.
- The Hardware toolbar stays on one desktop line. Shipping no longer adds Out for Pickup, Ready for Pickup, In Transit, or Picked Up pills. A saved shipping-filter link still opens that queue.
- Bulk actions sit in a fixed Actions menu immediately after All. With nothing selected it reads Actions and stays disabled. With rows selected it reads Actions (N). Download, print, open, cancel, and clear keep their current permission checks, and the table does not jump.
- A moving shipment shows In Transit. Delivered, RTO, NDR / Failed, Out for Delivery, and Delayed (the stored delivery date is before today in Asia/Kolkata) take precedence. The pill does not copy city-by-city courier text.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.70 / `250676c43290d075baefd31324c7058d087ba121`.
- Merge commits (squash): PR #528 `b3b130d2fcac6d20814650ca0ae0384916b907de`, PR #529 `70cb923f21143f08078b9e4b467091fe94e088d8`.

## 4.2.70 — 2026-12-08 — Faster hardware counts and a shorter grace audit event (P1 (2026-12-08) / PR #527)

- Hardware Needs Action totals now come from one indexed read of active fulfilments plus targeted lookups. The bucket rules are unchanged.
- A cold count is kept for 4 minutes. Overlapping tabs share that count instead of starting a second scan. A request that arrives while a scan is running receives the last known totals.
- When a grace-period assignment cannot be validated, the audit row is stored as `assignment.grace_expired_fallback` so it fits the audit log. The previous longer name was rejected.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS` unset so the shipped 240-second count cache applies. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.69 / `c12aedcbafe232b96f505ef7d1e1ccd711ee4142`.
- Merge commit (PR #527 squash): `5bd4a3cf550a211a070cfa04ae98a054abc7cc30`.

## 4.2.69 — 2026-12-07 — Invoice search, one auto-logout count, and order-id rows (P53 (2026-12-07) / PR #524, #525, #526)

- Universal Search opens an exact `INV-` tax invoice, `CN-` GST credit note, or `SVC-` service-order reference when no viewable support incident is linked. Finance users with invoice access get the invoice page. Users without that access see no statutory result.
- A statutory invoice linked to a support incident the user can view still opens that service case. Unmatched historical invoice numbers without a hyphen still offer historical reprint.
- Returning to a browser tab after an automatic logout still signs the person out, and the daily leaderboard counts that logout once. Older extra rows stay in place and are not counted again.
- Dashboard and search order rows show only the order id. The Hardware badge under the order id is gone. The Hardware Orders KPI and the Hardware workspace are unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.68 / `f530e2ba57ba28547054976739ef0b55b16e08eb`.
- Merge commits (squash): PR #524 `c7c6a29ee3cd85dd9b848181ded6faff8077a26d`, PR #525 `20a6579bed5d82878624d525c981c4287ec37221`, PR #526 `6cd12ba2fece601f1fe7259bbe5f70b43ae481d5`.

## 4.2.68 — 2026-12-07 — Slim hardware Review rows and live courier status (P51 (2026-12-07) / PR #523)

- Hardware Review rows are a single line again: unclaimed rows show only Claim, and claimed rows show `Claimed · Name`.
- Follow-up actions (Mark Review Done, Release, Reassign) stay in Customer 360 for admins and superadmins, with a confirmation step before dismiss. Agents still receive 403.
- The separate Shipment Journey card is gone. A compact five-step strip (Ordered → Serial → Shipped → Out for Delivery → Delivered) sits inside the existing Shipment details card.
- Hardware status pills follow the latest courier scan (In Transit, Out for Delivery, Delivered, NDR / Exception), including when the stored status is older than the scan text.
- Dashboard search results show a Hardware badge instead of the Fulfilment / Shipment link. Closing Customer 360 during a search keeps the KPI strip in place.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.67 / `0cc35dab08004eec55a0ee56f56668f65d4aaedc`.
- Merge commit (PR #523 squash): `bc88ca75fc3788e5d3cd192a23ffece2035d3204`.

## 4.2.67 — 2026-12-07 — Cross-site outbound email and WhatsApp ingest plus Customer 360 timeline (P45 (2026-12-07) / PR #522)

- Spoke sites can post outbound email and WhatsApp events to `POST /api/integrations/v1/customer-communications`. The route uses the same Bearer token Desk already sends to spoke `/api/integrations/v1/*` calls. A repeated `idempotency_key` returns the existing row with HTTP 200.
- Ingested rows match the open order by `orders.order_id`, commerce order identifiers (including `channel_order_id` when that column exists), and `hardware_fulfilments.source_id`.
- Customer 360 activity timeline and communication summary show the source badge (`Email · radiumbox.com`, `WhatsApp · rdservice.in`, `Email · rdservice.net`), subject or template, `SENT` / `FAILED`, failure reason, and exact IST time. Desk sends that match the same recipient, subject, and minute are not listed twice.
- **Migration:** `2026_12_07_210000_create_external_customer_communications_table` creates `external_customer_communications` with unique `idempotency_key` (`ecc_idempotency_unique`) and indexes on order reference, phone, email, and sent time (`DEPLOY_RUN_MIGRATIONS=1`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. The ingest route accepts the existing spoke bearer tokens already configured (`DESK_ORDER_API_TOKEN`, `RDSERVICE_IN_DESK_TOKEN`, `RADIUMBOX_STOREFRONT_DESK_TOKEN`, `RDSERVICE_NET_DESK_TOKEN`). Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.66 / `779f91298cc335b08d94631115fc548c588cc504`.
- Merge commit (PR #522 squash): `bfa7492c5f067f897554bf7a6631b4f01beb0f0a`.

## 4.2.66 — 2026-12-07 — Single-pass hardware counts and versioned Needs Action cache (P44 (2026-12-07) / PR #521)

- Hardware Needs Action tab totals now come from one pass over active fulfilments. Stock, invoice, and shipment checks are evaluated once per refresh instead of eight separate counts.
- A fulfilment with no metadata is treated as unmet without parsing JSON. JSON is read only when a metadata document is stored, and the result matches the previous check.
- The short-lived dashboard count cache is versioned. A fulfilment, serial, shipment, refund, or hardware workspace update bumps that version so the next read recomputes, and later polls inside the window reuse the new total.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.65 / `58b2e7c1614bd51f4f24ae2b891d13b46b91828d`.
- Merge commit (PR #521 squash): `0cf4d173d5cfde3d6a608371711db7e4abc4d62c`.

## 4.2.65 — 2026-12-07 — Hardware Review tab, atomic 5/day claim, and today's Hardware Orders KPI (P41 (2026-12-07) / PR #520)

- The hardware Delivered (7d) pill is now Review. It lists paid hardware orders created on or after 2026-12-07 00:00 IST, any active shipment status, newest first, and hides admin-dismissed follow-ups. Each row keeps its live status badge.
- Agents, admins, and superadmins can Claim inside a row lock, at most 5 per IST day. A second claim returns 409 Already claimed by that person. Admins and superadmins can Review Done (outcome plus optional note; the audit row is kept), Release, or Reassign. Agents receive 403 on those actions.
- Customer 360 shows a one-line Review Owner pill in the shipment journey header. The dashboard KPI is renamed to Hardware Orders and counts today's hardware orders in Asia/Kolkata.
- **Migration:** `2026_12_07_193000_create_hardware_review_followups_table` creates `hardware_review_followups` (unique on `hardware_fulfilment_id`) and adds `hardware_fulfilments.created_at` index `hw_fulfilments_created_at_idx` (`DEPLOY_RUN_MIGRATIONS=1`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.64 / `94e5819d63ec9fe5ae0aa0d080f78201ecd18f47`.
- Merge commit (PR #520 squash): `d0f86dac7fc0bb5643885552c122695b2f7faf38`.

## 4.2.64 — 2026-12-07 — Read-only hardware workspace, Delivered (7d) filter, and shipment journey (P39 (2026-12-07) / PR #519)

- Support agents can open the Hardware workspace and customer records to follow up on hardware buyers. Fulfilment changes stay limited to admins.
- Delivered (7d) lists hardware orders delivered in the last 7 days (IST), newest first.
- Customer 360 shows a 5-step shipment journey from the stored shipment, including serial, airway bill, tracking link, and delivered time. Service cases do not show the journey.
- The dashboard Refreshing pill sits inline beside the title so a live refresh does not shift the page.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.63 / `ef21400cef8255c8d4eb7b81eae7c072aaf193d9`.
- Merge commit (PR #519 squash): `4cbe2cd4f055f2bfb3f1c2d5f286686a3c9b4ae6`.

## 4.2.63 — 2026-12-07 — Smooth hardware 429 lock/retry and automated local backup prune (P35 (2026-12-07) / PR #518)

- Hardware queue row requests now wait up to 2 seconds for an in-flight request instead of returning an immediate 429, while the 40-per-minute per-user ceiling stays in place.
- Typing a search or switching a same-shell filter tab keeps the latest query (such as RDP184) and fires it as soon as the current request finishes. A single HTTP 429 is retried once after Retry-After (capped at 1 second) before the yellow retry banner is shown.
- Adds executable `bin/backup-prune-local.sh` for the 03:30 cron. It is dry-run by default, keeps runs from the last 7 days plus the newest 3 verified runs, and deletes an older run only when its manifest confirms `phase=cloud_uploaded`, `upload.status=completed`, and `upload.artifacts_verified=true`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.62 / `00a0f198ac4e5ea2ca1b1fb6aab06c9af90cb1a3`.
- Merge commit (PR #518 squash): `f283d8405ce310bf56e676d404dcc66210979a64`.

## 4.2.62 — 2026-12-07 — Hardware refresh storm guard, fast indexed search, and per-user in-flight lock (P30 (2026-12-07) / PR #517)

- The hardware workspace keeps one rows request in flight. Live updates no longer cancel that request; at most one follow-up refresh runs after it finishes, and only after a 5-second cooldown. An active search pauses those automatic reloads.
- Order id, serial, and phone searches use the existing indexes. A search such as RDP151 skips queues and counts that cannot match.
- Each person can have only one hardware-rows query running, and that endpoint allows 40 requests a minute. A tighter loop receives HTTP 429 before it reaches the database.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE` unset so the shipped 40-per-minute ceiling applies. Leave `DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS` unset so the 30-second in-flight lock applies. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.61 / `b4aac14919d996298d598b304aa22952710cf176`.
- Merge commit (PR #517 squash): `d0c517473164a1ee104a12107deb73431fde11ce`.

## 4.2.61 — 2026-12-07 — Permanent serial replacement addendum PDF and internal POS receipt footnote (P27 (2026-12-07) / PR #516)

- Authenticated staff with POS view can download a one-page Serial Replacement Addendum PDF for an executed POS serial swap (`pos.sales.serial-exchanges.pdf`). The slip uses the tax-invoice letterhead, logo, GSTIN, CIN, and Phil Technologies signature/stamp, and records the original invoice number and date, returned serial, replacement serial, active serial list, actor, and a statutory footnote. It does not write statutory invoice rows, snapshots, or tax-invoice PDFs.
- The POS sale page shows a Replacement Slip (PDF) link beside each executed swap. A cross-sale exchange id returns 404, and a user without POS view receives 403.
- The internal receipt `/pos/sales/{sale}/invoice` shows the current active serials and `Serial Replacement Note: Replaced <old> → <new> on <date>`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.60 / `0f0ebfe3b34f88e965c30d9db2e9db7a4d476c5e`.
- Merge commit (PR #516 squash): `13ce442c61062ca2d6ddb5deb49983818616424b`.

## 4.2.60 — 2026-12-07 — POS auto-branch, inventory live search, and finance live KPIs (P24 (2026-12-07) / PR #514)

- POS `/pos/counter` opens on the last-used session branch, or the active Delhi branch (otherwise the staff member's first active branch). The branch control is a one-click header switcher.
- Inventory `/inventory/stock` shows four summary cards (SKUs, available, reserved, low stock at 1–10), a live SKU/name search beside the branch filter, and one Pack column (`0.24 kg · 14×9×7 cm`) with a soft verified badge and tabular available quantities.
- Finance `/finance/dashboard` drops the placeholder banner and shows five read-only KPIs: cash book net balance, today's IST collection (cash-book income plus customer payments), today's recorded expenses, open refund count and amount, and draft expense count. Header actions link to Record Expense and Cash Book.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. No schema change.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.59 / `6eb5e09d8f1522b35db9688a6086e2550590688d`.
- Merge commit (PR #514 squash): `0936d7672d3455259cdebd51d055ab6066f2b12c`.

## 4.2.59 — 2026-12-07 — POS admin swap serial without GST or finance changes (P23 (2026-12-07) / PR #515)

- Admin and superadmin can swap one sold serial on a completed POS sale for an available, unreserved serial of the same branch, product, and variant. Agents are forbidden and do not see the control.
- The returned unit can go back to available stock (net available change 0) or be quarantined as damaged (available stock drops by 1). The issued GST invoice and posted finance journal are left unchanged.
- Access stays the existing `admin` / `superadmin` role plus POS view, so production does not need a `RolePermissionSeeder` run.
- **Migration:** `2026_12_07_120000_add_returned_unit_condition_to_pos_serial_exchanges` adds nullable `pos_customer_requested_serial_exchanges.returned_unit_condition` (`DEPLOY_RUN_MIGRATIONS=1`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.58 / `b37ad0c321b9b6bd6500a8698b8493d3de1109c5`.
- Merge commit (PR #515 squash): `357bcc483326b07f86eee0fa9d0ab5e31512faa8`.

## 4.2.58 — 2026-12-07 — Legacy Indian state and UT alias normalizer (P19 (2026-12-07) / PR #513)

- `IndianStates::canonical()` maps former official names onto the current registry: Orissa → Odisha, Pondicherry → Puducherry, Uttaranchal → Uttarakhand, Daman and Diu and Dadra and Nagar Haveli → Dadra and Nagar Haveli and Daman and Diu, NCT of Delhi, Delhi NCR, and New Delhi → Delhi, and Andaman and Nicobar → Andaman and Nicobar Islands. Matching is case-insensitive, extra whitespace is collapsed, and "&" and "and" are interchangeable. Free-text address lines are not parsed. Blank and unrecognised values stay fail-closed.
- Channel ingest and statutory billing rewrite a structured address state only when it is an exact known name, so GST issuance sees a recognised place of supply. Unknown state values are left unchanged and are not inferred from other fields.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.57 / `ddc6a2239b0650d1de8e1fb682a83d02284647cc`.
- Merge commit (PR #513 squash): `c9141ed5231effbc41a8ca0f4a7545fca782c27e`.

## 4.2.57 — 2026-12-07 — Weekly leaderboard Monday 10:05 IST and active percent on weekly, monthly, and FY boards (P16 (2026-12-07) / PR #512)

- `operations:send-agent-performance-telegram --period=weekly` runs Monday 10:05 IST (`5 10 * * 1`, Asia/Kolkata). Daily 18:30 IST Monday–Saturday, monthly 10:00 IST on the 1st, FY 10:15 IST on 1 April, the 09:50 IST leave notice, and the owner weekly mobile DM at 09:30 IST stay on their current clocks.
- Weekly, monthly, and FY group boards show active time as a percent of scheduled shift hours (`# Name Act %`, legend `% Active of shift`). Weekly offs, company holidays, and approved leave days, including half-days, are excluded. The cell is `—` when scheduled hours are 0 or active time was not measured. Daily and Sunday Duty boards still show `# Name Act L` and `L Logouts`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. The weekly group leaderboard is Monday 10:05 IST. The owner weekly mobile DM stays Monday 09:30 IST. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.56 / `9b09b594f8100802d1adb1d4622ab062d336be6e`.
- Merge commit (PR #512 squash): `2aac1e87738c844a43e97a897427f16ecbc28846`.

## 4.2.56 — 2026-12-07 — 09:50 IST leave notice and escalating monthly auto-leave (P12 (2026-12-07) / PR #511)

- `operations:send-daily-leave-telegram` runs at 09:50 IST Monday–Saturday (`50 9 * * 1-6`, Asia/Kolkata), ten minutes before the usual shift start.
- A missed desktop login is marked Auto Leave on a per-person, per-calendar-month grace from `shift_start`: +35, then +25, then +15, then +5 minutes. Mobile logins do not count. Approved leave, weekly off, holiday, and other off-duty days are skipped. The checker still runs every 5 minutes.
- The group gets one line per person per day: `• <Name> — Marked Auto Leave due to non-login`. A later tick or `--dry-run` does not send again or add another incident. A later desktop login does not clear Auto Leave.
- HR Admin and Super Admin can Mark Present (Override Auto Leave) on Attendance, with who, when, and an optional reason. The incident stays in the monthly count, so the next miss that month uses the tighter grace. The count resets on the 1st.
- **Migration:** `2026_12_07_145000_create_workforce_auto_leave_incidents_table` (`DEPLOY_RUN_MIGRATIONS=1`). Existing `workforce_attendance_days` rows are not rewritten.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 09:50 IST Monday–Saturday. The no-login checker runs every 5 minutes and marks Auto Leave on a monthly grace of 35, 25, 15, then 5 minutes after shift start. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.55 / `a2a88acf37777dcbf223883ab1c814d4b2eef543`.
- Merge commit (PR #511 squash): `13a53dea29855bae8645dfa3120b7d303df29b40`.

## 4.2.55 — 2026-12-07 — Mobile login exclusion and private weekly owner mobile usage DM (P9 (2026-12-07) / PR #510)

- Browsers are classified as desktop or mobile from the user agent plus a login and heartbeat hint. Request Desktop Site still counts as mobile. A normal laptop without that hint stays desktop.
- Mobile sessions can sign in. They do not create a shift login, mark attendance or presence, or add time to the 18:30 group leaderboard. Usage is stored on `staff_mobile_usage_days`. The login page keeps a hidden `desk_device_hint` field and does not show a mobile warning banner.
- `operations:send-weekly-mobile-usage-telegram` runs Monday 09:30 IST and DMs the previous Monday–Sunday summary only to the superadmin. It skips when nobody used mobile. `--dry-run` previews the message and does not call Telegram. A `weekly_mobile_usage` receipt stops a retry from sending twice.
- **Migration:** `2026_12_07_093000_create_staff_mobile_usage_days_table` (`DEPLOY_RUN_MIGRATIONS=1`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. No new environment setting is required. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.54 / `3f765de1bce2c0cc3ce7896cc3c93e7852bcc0a1`.
- Merge commit (PR #510 squash): `4df3ee0a6d65d9424189ad222a43e93473e46af8`.

## 4.2.54 — 2026-12-07 — Sidebar cleanup, unclipped tab bars, attendance layout, and Sunday Duty under-one-minute filter (P7 (2026-12-07) / PR #509)

- Incoming Emails is removed from the left sidebar. `/admin/incoming-emails` stays reachable by URL and from Control & Admin → System.
- Secondary POS, Finance, and Control & Admin tabs are grouped so laptop widths no longer clip labels. The duplicate Leave tab is dropped from the Control & Admin bar.
- Repeated Inventory and Finance eyebrow and breadcrumb headers are removed. Today's SA sits in the attendance KPI strip so the register is above the fold.
- Sunday Duty omits rows with under one minute of active time and zero actions (`0:00 | 0`). Brief accidental logins stay off that message. `--dry-run` previews the message and does not call Telegram.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.53 / `424ba0b7b4baed12c3c8010d985677ec1fa1d12f`.
- Merge commit (PR #509 squash): `4b6445dbb989b48b5420c1ff709f773b390e0b8e`.

## 4.2.53 — 2026-12-07 — Sunday Duty Telegram summary on Monday 18:30 IST (P3 (2026-12-07) / PR #508)

- Monday's 18:30 IST daily group run sends a Sunday Duty leaderboard first, covering Saturday 18:30 through Sunday 18:30 IST, and only for agents or admins who actually worked. Off-duty staff are omitted. If nobody worked Sunday, that message is skipped.
- Monday's normal daily leaderboard still follows and covers Sunday 18:30 through Monday 18:30 IST. The two windows meet at that instant and do not overlap.
- Tuesday–Saturday daily reports, Daily Leave, and Shift No-Login are unchanged.
- Sunday Duty uses its own receipt key, so a Monday retry does not send it twice. `--dry-run` previews both messages and does not call Telegram.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.52 / `9c706af3d74bb3a19877afe50d1e5eb759c3e724`.
- Merge commit (PR #508 squash): `bebe3de2c1fd0efc42c5c53683503d9cd072b177`.

## 4.2.52 — 2026-12-06 — Transparent logo and a single compact login alert (P31 (2026-12-06) / PR #507)

- The guest layout and statutory invoice PDFs use a transparent Radium wordmark at `public/brand/logo.png` (200×75 PNG).
- The login page shows one compact alert: plain text when there is a single message, and a short list only when several distinct errors exist.
- Duplicate field-level error text and red invalid borders are removed, including on the session-expiry notice.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.51 / `231c8166cfadf28a4a7cced98ddd949b3bf42fbc`.
- Merge commit (PR #507 squash): `291792d9b37ce80216eac08e15b513fe03a7b4d0`.

## 4.2.51 — 2026-12-06 — Dashboard open and live refresh use last-known counts instead of synchronous scans (P13 (2026-12-06) / RadiumDesk-P-06-15 / PR #506)

- `GET /dashboard` and `GET /dashboard/live` serve the Ready Queue hardware chip from the 24-hour last-known cache and refresh it in the background. They do not call `workspaceTotal()` on the request.
- Email Intake, including a stale 14,972, is served stale-while-revalidate from cache with an async refresh. The request does not load the needs-review population.
- Dashboard render no longer runs `COUNT(*)` on `audit_logs`. It uses the last-known slow scalar and refreshes that count in the background.
- Service-case chip classification loads `service_case_close_outcomes` with one `whereIn`. Dashboard row fulfilment links are primed once per page.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` for `2026_12_06_120000_add_notifications_notifiable_created_at_index` only. The index is `(notifiable_type, notifiable_id, created_at)` and is skipped when an equivalent index already exists. It is reversible.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_LAST_KNOWN_SECONDS` unset so the shipped 24-hour last-known defaults apply. Leave `DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS`, `DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS`, and `INBOUND_EMAIL_DASHBOARD_WIDGET_REFRESH_LOCK_SECONDS` unset so the 120-second refresh lock applies. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.50 / `aede394db50f4ac280c0da1c8674c873d856de21`.
- Merge commit (PR #506 squash): `726f7d21cc36411ad988b2dbbd04733f99baffb3`.

## 4.2.50 — 2026-12-06 — Hardware-workspace universal search opens dashboard results, and unpaid legacy orders stay out of Assign Ref. No. (P10 (2026-12-06) / RadiumDesk-P-06-12 / PR #505)

- Universal Search from `/dashboard?workspace=hardware` navigates to `/dashboard?q=<query>` and drops `workspace=hardware`, so a legacy order such as RD153045, a service case, or a customer renders immediately. The in-page "Search hardware..." box still filters hardware only.
- The legacy preview shows an Order Type badge: Hardware Order or Service Order, from the order prefix.
- Failed and unpaid payment status is shown in red, with the warning "Payment Failed / Unpaid — Do not assign Ref. No. until payment is received". Paid import and one-click confirm are hidden, and the server rejects those actions. Create New Inquiry Case opens a normal support case prefilled with the customer and "Failed/unpaid order <OrderID>".
- Paid legacy import, including RD153045 paid through Cashfree, is unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.49 / `56d14627235e1b1700a77a94830253e15c288a72`.
- Merge commit (PR #505 squash): `f13d798df700be41f28059e40a0872dad7f1826b`.

## 4.2.49 — 2026-12-06 — Hardware Workspace first rows load from a fast slice, and Load More keeps a bulk selection (P4 (2026-12-06) / RadiumDesk-P-06-02 / PR #504)

- Shipping and All Active progressive rows, and Load More slices, use a bounded `LIMIT` identifier query and the Redis tab total. They skip the full `COUNT(*)` and derived-table sort when search is empty and that total is already cached.
- Needs Action with an empty search reads an ordered identifier list from Redis (90 seconds, with a last-known fallback) and hydrates only the requested slice. The list is dropped when a hardware fulfilment, serial allocation, shipment, refund, or pre-shipment cancellation changes.
- The first paint stays at 4 rows, then 10. Load More appends the next page so a selection of fulfilment ids survives across more than 10 orders for bulk Manifest and Labels.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS` unset so the shipped default of 90 seconds applies. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.48 / `a5b6d3d602d8737932da5257edd433935b32ee01`.
- Merge commit (PR #504 squash): `026d85aa195363d6ef19d8239f9365dc8f55e039`.

## 4.2.48 — 2026-12-06 — Find Customer submits service requests to the real URL (P6 (2026-12-06) / RadiumDesk-P-06-09 / PR #503)

- Find Customer posts `#customerIntakeForm` to `/service-requests/quick`. A hidden input named `action` no longer sends the browser to `POST /[object HTMLInputElement]`.
- The hidden action field is unchanged, so legacy import and new contact still arrive as `action=legacy_import` or `action=new_contact`. One-click legacy confirm is unchanged.
- Legacy order RD153045, with a blank product and model, creates a service case and stores those fields empty.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.47 / `e9edab2a6d10adf3f883eb342ce2a570b83dc1b9`.
- Merge commit (PR #503 squash): `059c72896f6e175bcffc23c43397193e30cbad10`.

## 4.2.47 — 2026-12-05 — Background polls and channel re-auth no longer keep presence active (P14 (2026-12-05) / RadiumDesk-P-05-07 / PR #502)

- Notification polls, dashboard live and hardware probes, presence heartbeats, and session status no longer refresh work-session activity, so idle time can accrue while a tab stays open.
- `POST /broadcasting/auth` is a background route by name and by path, so silent channel re-authentication does not reset the 15-minute staff inactivity clock or the presence clock.
- Page navigation, business actions, and `POST /session/human-activity` still keep the session Active.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.46 / `1e96673f6213c5ab0d4d172f1714dee05758c397`.
- Merge commit (PR #502 squash): `b2aac295368e97bf6507da9b98eaae5f90310432`.

## 4.2.46 — 2026-12-05 — Replacement-cable variants map to their Desk SKUs (P5 (2026-12-05) / RadiumDesk-P-05-04 / PR #501)

- Box parent 1408 variants 1419 (Morpho Type-C, PIDMORCCBL), 1421 (FM220 Type-C, PACFMTCCBL), and 1422 (FM220 USB, PACFMUCBLE) now map to Desk SKUs RBMSOTYPEC, RBFMTYPECB, and RBFM220UCB.
- Existing maps stay in place: 1420 → RBMSOUSBCB, 1409 → RBMFSTYPEC, and 1410 → RBMFSUSBCB.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`. The seed command is not run by this release. Production `channel_sku_maps` are unchanged until an owner-approved seed.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.45 / `fd34f5386ddafafc27b059a85f7bb140232c8cea`.
- Merge commit (PR #501 squash): `748524b74423aed5bd3a4fbfeb64de16fd1b76ad`.

## 4.2.45 — 2026-12-05 — Service POS keeps the cart when place of supply follows billing (P1 (2026-12-05) / RadiumDesk-P-05-01 / PR #500)

- Sell Services starts with “Place of supply same as billing” checked. That choice stores the billing state, including a Rajasthan B2B sale, instead of failing with “Place of supply is required for B2B sales.”
- Clearing the checkbox shows the place-of-supply list. A B2C quote can use a different state. A B2B quote still requires that state to match billing, and billing must match the GSTIN.
- If saving the proforma fails validation, the service lines stay on the form.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.44 / `5ad1942c9c152014614c1561c5a40701ab5f27df`.
- Merge commit (PR #500 squash): `897071b5d324e9b3b17f01dcb4c009c7886aea66`.

## 4.2.44 — 2026-12-04 — Group performance message fits a phone and counts the night shift (P31 (2026-12-04) / RadiumDesk-P-04-28 / PR #499)

- The daily group leaderboard shows rank, name, active time as hours and minutes, and logouts. Each line stays within 27 characters.
- Closed and missed counts stay in the Super Admin message. The phone legend is "L Logouts".
- The 18:30 IST daily report covers the previous 24 hours, so evening and night-shift hours after 18:30 are included once.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. No new agent-performance setting is required. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.43 / `1d9647d8b36829b22522135ee67d04ab002564d7`.
- Merge commit (PR #499 squash): `724de1329becc62d8fc8cd8017b1df1f6496b9f6`.

## 4.2.43 — 2026-12-04 — Daily leave at 10:00 IST and a 30-minute no-login alert (P32 (2026-12-04) / RadiumDesk-P-04-27 / PR #498)

- Daily leave Telegram runs at 10:00 IST, Monday through Saturday.
- Staff who have not logged in are alerted 30 minutes after their own shift start. A 10:00 shift alerts at 10:30 IST.
- Each line reads "Name - Not Logged in (may be on sick leave)".
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. Daily leave Telegram is 10:00 IST Monday–Saturday. The no-login alert is 30 minutes after each person's shift start. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.42 / `45d88ed53d993eeda519b69bb16955da7d537b7a`.
- Merge commit (PR #498 squash): `d76cb57b05093629d779c0d5d84698c9ba055ed0`.

## 4.2.42 — 2026-12-04 — Hardware multi-item rows drop the browser button box (P28 (2026-12-04) / RadiumDesk-P-04-26 / PR #497)

- A hardware order with more than one product no longer shows a browser button box around the product name.
- Extra products appear as a small “+N more” pill. A partial serial allocation appears as a muted “Serials: N / N allocated” pill.
- Keyboard focus on those controls stays visible.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.41 / `e98f5ae77debc19eb6f1b1fe77800dea3abd0f8e`.
- Merge commit (PR #497 squash): `b03fd6a0ed2732673de824cf95a5777c8440115f`.

## 4.2.41 — 2026-12-04 — Customer 360 shipment actions and faster tracking refresh (P26 (2026-12-04) / RadiumDesk-P-04-24 / PR #496)

- Shipment action buttons on Customer 360 sit together on the left, including Open Fulfilment, Download Label, and Download Manifest.
- Track package appears for every Shiprocket order that has an airway bill, including older orders that never stored a tracking link.
- Active undelivered shipments refresh every 2 hours. Delivered and return-to-origin shipments stay out of that queue, and the same shipment is not asked again within 6 hours.
- Warehouse Steps stays closed until an operator opens it.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Leave `HARDWARE_SHIPMENT_TRACKING_*` unset so the shipped defaults apply: batch 50, 6-hour airway-bill cooldown, and a 2-hour schedule.
- Rollback target: v4.2.40 / `1e153277f3cc40b849d94f0a98b7942e91eb66d6`.
- Merge commit (PR #496 squash): `4176c6cb5a4da173c79e7505abb212b4ad5b068b`.

## 4.2.40 — 2026-12-04 — Hardware tab counts stay visible across refresh (P24 (2026-12-04) / RadiumDesk-P-04-22 / PR #495)

- Refreshing the hardware workspace keeps the last known tab counts instead of flashing ellipses every half minute.
- A tab shows an ellipsis only when Desk has never captured a count.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.39 / `a0b9bf488402d087be5a7a028d4a719ea148fb62`.
- Merge commit (PR #495 squash): `c25d0b5835ba43d653698e39bdedcf6562055a5c`.

## 4.2.39 — 2026-12-04 — Instant last-known hardware tab counts (P21 (2026-12-04) / RadiumDesk-P-04-19 / PR #494)

- Hardware workspace tabs show the last known Needs Action, Pickup, Shipping, Completed, and All counts immediately.
- A tab shows an ellipsis only when no cached count exists.
- The fresh count refresh waits until the hardware rows and primary KPI cards have loaded.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` unset so it stays on. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.38 / `921cedf56a2964ee6d6eadf9501d844811f98e30`.
- Merge commit (PR #494 squash): `1157f6667c301aca458f847137654557dbe5bf99`.

## 4.2.38 — 2026-12-04 — Instant last-captured KPIs and hardware workspace live refresh (P18 (2026-12-04) / RadiumDesk-P-04-16 / PR #493)

- Refreshing the hardware workspace shows the last captured KPI numbers and tab counts instead of dashes and ellipses.
- The page refreshes the open workspace first, then the main KPI cards, then refunds, email intake, to-dos, and stuck orders.
- When a hardware order changes, operators who are viewing Hardware see that tab update in the background. Search, filters, selection, and open dialogs stay in place.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. `REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED` defaults on when it is unset; do not disable it casually. Leave the Cashfree flags as already deployed. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.37 / `809b497c27b9ce834e81e5eda2015b3f29701573`.
- Merge commit (PR #493 squash): `bb5cbe50706c895ed32b601096fc4b200b9de245`.

## 4.2.37 — 2026-12-04 — Silent dropped Cashfree webhook watchdog and auto-heal (P16 (2026-12-04) / RadiumDesk-P-04-14 / PR #492)

- A watchdog alert can report paid Cashfree commerce orders that have no Desk order. It stays off until `CASHFREE_WATCHDOG_COMMERCE_MISSING_ORDER_ENABLED` is set.
- A scheduled command can recover those orders after live Cashfree verification. It stays off until `CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_ENABLED` is set.
- The recovery window is 10 minutes to 24 hours, at most 5 orders per run, and at most 3 failed attempts. Reserved historical RDS ids are skipped.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave both new Cashfree flags unset so they stay false. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.36 / `fd947fdaf341b4383ddc3930fc10aae8c5d43e8c`.
- Merge commit (PR #492 squash): `c0a349da7e6e5dfb45397974dcca7cafe80d1006`.

## 4.2.36 — 2026-12-04 — Hardware refund shipping stop (P12 (2026-12-04) / RadiumDesk-P-04-10 / PR #491)

- Pre-shipment-cancelled fulfilments, and fulfilments with a pending, approved, pending-execution, completed, or closed refund, leave Needs Action, Awaiting Serial, AWB Pending, Mapping Required, and Hardware Stuck Orders.
- Forward serial allocation, invoice issue, shipment, AWB, pickup, labels, and external shipment stop when the order is pre-shipment cancelled or a blocking refund exists.
- A standalone refund on an open unshipped hardware order must use Pre-Shipment Cancellation. Shipped hardware refunds and service-order refunds stay available.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.35 / `61e8a21f2f4dfb9d2dfd55e2e9eea6acc7e86598`.
- Merge commit (PR #491 squash): `090fb1ae3c2ba9e5f12a62c4753ba9b8bf17a2e5`.

## 4.2.35 — 2026-12-04 — Compact dashboard service-case rows (P-04-09 / RadiumDesk-P-04-07 / PR #490)

- The customer first name no longer sits under the order id on the dashboard service-cases table.
- Order id, priority, refund and restored-service icons, enquiry references, and fulfilment links stay on one line.
- A search for the customer name still finds the row.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.34 / `7b688e130264505bbb28e88ed9cd1bb643222e5c`.
- Merge commit (PR #490 squash): `adf753638dc48ddcbf0237fd38647bea1812b1a0`.

## 4.2.34 — 2026-12-04 — Order ID is the primary dashboard service-case column (P-04-02 / RadiumDesk-P-04-04 / PR #488)

- The dashboard service-cases table leads with the order id.
- The high-priority dot and the Refunded, Refund pending, and Service restored states sit on that line as icons.
- Enquiry and order-less rows show the case reference.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST` unset. The no-login alert stays as deployed. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.33 / `6ff9139f0116a3648d71964851c990854b983a3c`.
- Merge commit (PR #488 squash): `a1cd6ecb12b0e26b7b0b578dcdd2c7fda660faca`.

## 4.2.33 — 2026-12-04 — Fail-closed extra allowlist for missed Cashfree webhook heal (P-04-04 / RadiumDesk-P-04-03)

- `cashfree:heal-missed-batch` accepts a temporary operator allowlist from `CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST`.
- The list is empty by default. Named IDs are rejected until they are set, and they run only when `--order=` names them.
- The Aug 7 allowlist and the Aug 10 gap allowlist are unchanged.
- **Migrations:** none. `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env` in this release. Leave the extra allowlist unset so it stays empty. Do not run `--execute` until a separate owner gate.
- Rollback target: v4.2.32 / `51c4493f1a3c6ece3815e0f4cc87525173ef1d44`.

## 4.2.32 — 2026-12-03 — Editable quantity on the Sell Services counter (P-30-141 / P-30-142 / PR #487)

- Sell Services counter quantities can be entered from 1 to 9999.
- Line totals and GST use the entered quantity.
- A quote is not saved when a quantity or rounded amount cannot fit the existing columns.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. The no-login alert stays enabled and its two excluded employees stay unchanged. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.31 / `41a59efbdd0cf56711428cba4feae5357fe703fd`.
- Merge commit (PR #487 squash): `2819584f1fd0e2108baa3f0875ed00bedba57f23`.

## 4.2.31 — 2026-12-03 — Bound Cashfree reconciliation memory (P-30-137 / P-30-138 / PR #486)

- Evening owner reports count successful Cashfree payments without loading every webhook payload.
- Failed successful-payment processing is counted in bounded pages.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. The no-login alert stays enabled and its two excluded employees stay unchanged. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.30 / `0bce9bc251db9ab7161c8f3f1ff7fa899f61beab`.
- Merge commit (PR #486 squash): `d2b6f7bdee05e3efa20fc4619e4b3ee7d8d7fd8e`.

## 4.2.30 — 2026-12-03 — Bound dashboard and owner intelligence memory (P-30-134 / P-30-135 / PR #485)

- Dashboard live refresh loads only the columns used for queue counts, SLA, and case rows.
- KPI-only refresh keeps the counts and does not build case rows.
- Owner morning and evening reports count pending escalations and team session totals in the database.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. The no-login alert stays enabled and its two excluded employees stay unchanged. Existing Telegram schedules stay as deployed. Agent-performance, leave, and birthday flags stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.29 / `084bb5055713c2cfdda4f75bad65afa58b92d6fd`.
- Merge commit (PR #485 squash): `0dcd9cbe86cd4230f712d8e0c5caa81e854ab8a8`.

## 4.2.29 — 2026-12-03 — Compact group leaderboard and shift no-login alert (P-30-130 / P-30-131 / PR #484)

- The common group daily leaderboard uses a fixed-width table.
- Approved leave and staff who have not logged in are listed separately from the ranking.
- A shift-start no-login group alert is available and stays off.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. The no-login alert stays off and its excluded-email list stays unchanged. Existing Telegram schedules stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.28 / `8572472d67c4284ecb13139f3176e91ca0f23fc6`.
- Merge commit (PR #484 squash): `6719ed847e4fdc05aac2a1539c16ccfb5eb60fe6`.

## 4.2.28 — 2026-12-03 — Protect the production node_modules path during deploy (P-30-126 / P-30-127 / PR #483)

- Deploy rsync excludes a bare `node_modules` path the same way it excludes `vendor`.
- A deletion of the bare `node_modules` path is classified as protected.
- The rsync deletion gate stays enabled and still refuses unexpected deletions without interactive approval.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` for nullable `users.date_of_birth` only. That migration shipped in v4.2.27 and has not run on production.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave and birthday flags stay unset and default false. Existing agent-performance Telegram settings stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false.
- Rollback target: v4.2.26 / `11a64c350435b8a71e9667ab29051382292ee380`.
- Merge commit (PR #483 squash): `84ed368efee2a23593e0e317e8c3d63d79e74f85`.

## 4.2.27 — 2026-12-03 — Team leaderboard, leave list, and birthday wishes (P-30-123 / P-30-124 / PR #482)

- The common group leaderboard uses one line per agent and lists approved full-day leave separately.
- Half-day leave stays in the ranking when the agent has worked.
- Call Champion uses the existing Team Activity inbound call metrics.
- Daily leave and birthday messages stay off unless their flags are enabled.
- Staff date of birth can be saved from the admin user form.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` for nullable `users.date_of_birth` only.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** do not edit production `.env`. Leave and birthday flags stay unset and default false. Existing agent-performance Telegram settings stay as deployed. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true.
- Rollback target: v4.2.26 / `11a64c350435b8a71e9667ab29051382292ee380`.
- Merge commit (PR #482 squash): `c70749f359f0574d8b99446e466a12966c334148`.

## 4.2.26 — 2026-12-03 — Agent performance Telegram reports (P-30-117 / P-30-118 / PR #481)

- Staff performance can be rendered for the current day, the previous week, the previous month, and the previous Indian financial year.
- The common group receives a short leaderboard. The detailed report goes only to Super Admins resolved by the existing recipient service.
- Staff auto-logouts count away timeouts and staff inactivity, deduped by work session id.
- Reporting flags default off and the group chat id defaults to null.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` for `agent_performance_telegram_receipts` only.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve production flags and overlays. `CASE_AUTO_CLOSE_ENGINE_ENABLED` stays true. `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` stays false. Agent performance Telegram flags stay false and the group chat id stays null.
- Rollback target: v4.2.25 / `acc0c1e18178fc99df8bc8af386b40b7e5531d1a`.
- Merge commit (PR #481 squash): `d0e7a71a9b58548ae67efe02499ba14abd72339a`.

## 4.2.25 — 2026-12-03 — Closure attribution, timeout telemetry, and flag-gated auto-close (P-30-112 / PR #480)

- Case closures can record who closed a case and which rule applied.
- Staff and Super Admin inactivity timeouts record a separate telemetry event.
- The agent-miss auto-close engine and legacy cleanup apply path stay off unless their flags are enabled.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=1` for `service_case_closure_attributions` and `work_session_timeout_events` only.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.24. `CASE_AUTO_CLOSE_ENGINE_ENABLED` and `CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED` remain unset and default false.
- Rollback target: v4.2.24 / `2b7dfb21986f4c41426e12bc50c85af6fa25e021`.
- Merge commit (PR #480 squash): `f45b30dc5f8247ebf231cffb8fa6f43e38ab079a`.

## 4.2.24 — 2026-12-03 — Hardware Workspace SKU display and empty state (P-30-111 / PR #479)

- Hardware Workspace queues show the mapped Desk inventory SKU.
- The empty-state row stays visible only when that queue has no rendered rows.
- SKU lookup remains HardwareSkuMapService by channel and model id.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.23.
- Rollback target: v4.2.23 / `eea81656cea6117ee1f876fbc785e28215d8bbef`.
- Merge commit (PR #479 squash): `de90caa3a50e6bd16d318958523be2b935d8a8dc`.

## 4.2.23 — 2026-12-03 — Customer 360 drawer clutter cleanup (P-30-107 / PR #478)

- The owner appears as an icon and name on one line.
- Product and service details sit in one card, with the model and order on the same row.
- Conversation previews stay short for outbound and team messages, while customer messages remain readable.
- The timeline has one heading and a smaller control for the underlying events.
- Invoice, WhatsApp, email, tracking, label, manifest, and fulfilment actions stay on their existing controls.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.22.
- Rollback target: v4.2.22 / `aa9ea911a79283bfea950d66d9dcbc0ac8c23959`.
- Merge commit (PR #478 squash): `93838426b044a2d4ca12146aedef42cb465f80a8`.

## 4.2.22 — 2026-12-03 — Customer 360 full-height drawer polish (P-30-105 / PR #477)

- Customer 360 covers the full screen, including the Desk header.
- The Active Cases link appears only when a customer has two or more active cases.
- The owner is shown as an icon and name on the contact row.
- Product and service details use a smaller type size, and missing warranty or AMC shows as No.
- The Paid badge lines up with the payment amount and method.
- Invoice, WhatsApp, email, tracking, label, manifest, and fulfilment actions stay on their existing controls.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.21.
- Rollback target: v4.2.21 / `c2034c9700edb1197ecafa789b8e5fbe5a1992bc`.
- Merge commit (PR #477 squash): `ceecdbc138f5bd35dbce36792de4eed56853df62`.

## 4.2.21 — 2026-12-03 — Customer 360 Stitch flat-card drawer (P-30-102 / PR #476)

- Customer 360 opens as one scrolling page of flat cards for the reported issue, product and service, payment and invoice, shipment, conversations, and case activity.
- The header shows the case, Open or Closed, attention status, Actions, the customer, phone and email copy, and the owner, and it scrolls with the page.
- Invoice, WhatsApp, email, tracking, label, manifest, and fulfilment actions stay on their existing controls.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.20.
- Rollback target: v4.2.20 / `7e956e60fea32dffdf36ee9f9e5a9759c1e7ae8e`.
- Merge commit (PR #476 squash): `f6b52c73af1125bed78f2d23afe62af48cb9227f`.

## 4.2.20 — 2026-12-03 — Customer 360 drawer compact redesign (P-30-97 / PR #475)

- Customer 360 opens with a compact sticky header for the customer, case, status, contact copy, and Overview, Timeline, and Wallet.
- Overview is split into separate cards for the reported issue, product and service, payment and invoice, conversations, and hardware shipment.
- Invoice, WhatsApp, email, tracking, label, manifest, and fulfilment actions stay on their existing controls.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.19.
- Rollback target: v4.2.19 / `9be534b579c090c5a372210b6636401d2b4b8725`.
- Merge commit (PR #475 squash): `644b15d1ee8aad8891ca72bcd05e18d8e6a453b8`.

## 4.2.19 — 2026-12-02 — Consolidated Shiprocket manifest print (P-30-93 / PR #474)

- **PR #474 (P-30-93):** Hardware Fulfilment can download one consolidated Shiprocket manifest PDF for the selected manifested orders. Existing Download manifests ZIP, label download, and package download stay unchanged. Document download authorization and branch scope are unchanged.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.18.
- Rollback target: v4.2.18 / `65b038d3602c968574877bcda7fc083bbf072bfb`.
- Merge commit (PR #474 squash): `1c4b841dbcdf4f84bf443f8ad290be80062c89b3`.

## 4.2.18 — 2026-12-02 — Customer 360 UI cleanup and de-duplication (P-30-90 / PR #473)

- **PR #473 (P-30-90):** Fix Customer 360 Email thread modal stacking and visible open failures; remove Call menu item and intercepting **C** shortcut while preserving Cmd/Ctrl+K and native copy; add overflow menu icons for email, WhatsApp, and Communication; plain Agent name header; compact internal service-plan labels; deduplicate drawer fields (plan/device, warranty/AMC snapshot, RD Service only in Active Services). Admin-only Open Fulfilment and hardware-aware status chips preserved.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.17.
- Rollback target: v4.2.17 / `c8cc65585b388d42259833fde6838c61be6dfaee`.
- Merge commit (PR #473 squash): `eb63129b8b22df7809786c5efcfe2026779c2ee6`.

## 4.2.17 — 2026-12-02 — Confirmed WhatsApp invoice PDF and tracking updates (P-30-84 / PR #472)

- **PR #472 (P-30-84):** Confirm before sending a statutory invoice on WhatsApp, with a short-lived signed PDF, in-flight lock, masked audit, and Customer 360 timeline event. Hardware tracking WhatsApp uses the same confirmation when its template is configured, and keeps the existing manual WhatsApp composer when it is not. New template names stay empty until configured.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.16. Do not activate the new WhatsApp templates.
- Rollback target: v4.2.16 / `ccc5e4a94cd1b7a75e1d52d438d0d6a4d91a4e02`.
- Merge commit (PR #472 squash): `d0638bb7c816dc5a60116c59e6d58aef8541ff1b`.

## 4.2.16 — 2026-12-02 — Customer 360 Actions dropdown and compact header layout (P-30-81 / PR #471)

- **PR #471 (P-30-81):** Keep the Customer 360 Actions menu inside the visible drawer; replace the tall Actions tile with a compact inline control; tighten header metadata into a responsive grid; add an initials avatar slot with a neutral unassigned fallback. Preserve grouped Actions, C/W/E shortcuts, and Admin-only Open Fulfilment.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.15.
- Rollback target: v4.2.15 / `1c4f86a243aa7c094b0ad83202108cdb2958e2a0`.
- Merge commit (PR #471 squash): `f213ad9a7a9e8984f1d56edfb8a7109bfa1caec6`.

## 4.2.15 — 2026-12-02 — Customer 360 compact header actions and hardware-aware chips (P-30-79 / PR #470)

- **PR #470 (P-30-79):** Replace bulky Call/WhatsApp/Email toolbar with compact Actions dropdown; regroup overflow (Contact, Customer, Case, Order & Appointments); hardware orders suppress misleading service-case status chips (Awaiting Product Details, Verification overdue, open-case-only Needs Attention); preserve C/W/E shortcuts and P-30-76 admin fulfilment gates.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.14.
- Rollback target: v4.2.14 / `ba817fd47e89f32118c7f1bc8371a6d1985fb03b`.
- Merge commit (PR #470 squash): `32768b67492886a462197ea7663319d44d5f586e`.

## 4.2.14 — 2026-12-02 — Customer 360 hardware tracking icons, share, and admin gate (P-30-76 / PR #469)

- **PR #469 (P-30-76):** Icon-only Live Package Status refresh/copy actions; email tracking share with confirm modal, synchronous in-flight lock, masked audit (`hardware_tracking.email.sent`), and timeline event; WhatsApp share via `wa.me` prefilled composer (no provider auto-send); Admin-only Generate Manifest, label/manifest download, and Open Fulfilment (server-side + UI).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.13.
- Rollback target: v4.2.13 / `777d6bbaa4e160529c6034c7bedef6d040d7a84a`.
- Merge commit (PR #469 squash): `79c4c912d12ee838115a9ba0c5e7fa078d432cb7`.

## 4.2.13 — 2026-12-02 — Customer 360 hardware drawer date formatting hotfix (P-30-74 / PR #468)

- **PR #468 (P-30-74):** Fix HTTP 500 on Customer 360 hardware drawer Live Package Status by replacing invalid `AppDateFormatter::grid()` calls with `AppDateFormatter::format()` in `HardwareFulfilmentCustomer360Presenter`.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.12.
- Rollback target: v4.2.12 / `cdf3a6cb57ac35a6b16c50e1dfb9e7e6eeb2364c`.
- Merge commit (PR #468 squash): `0ab0b37dd06eb49fbfc2d1137c2adcf1c89f3195`.

## 4.2.12 — 2026-12-02 — Live hardware package tracking (P-30-71 / PR #467)

- **PR #467 (P-30-71):** Nullable live-tracking columns on `shipments`; Shiprocket track parsing and persistence (latest scan, EDD, delivered timestamp); stale-first scheduled sync (`desk:sync-shipment-tracking`) with overlap lock, batch cap and per-AWB cooldown; Customer 360 on-demand refresh and Live Package Status UI; AWB-assign pickup reconciliation fix (correct `ShipmentProviderTrackPersister` import).
- **Migration:** `2026_12_02_120000_add_shipment_live_tracking_columns.php` only (`DEPLOY_RUN_MIGRATIONS=1`).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.11.
- Rollback target: v4.2.11 / `9b7c64fb0512b1d092471cfc367c16dc7b79a14b`.
- Merge commit (PR #467 squash): `4d2f56f2f80075f9b31b9f5a6b664dbff052ea61`.

## 4.2.11 — 2026-12-02 — Customer 360 timeline actor attribution and invoice email audit (P-30-68 / PR #466)

- **PR #466 (P-30-68):** Persist masked `statutory_invoice.email.sent` audit events after successful Customer 360 invoice email; timeline source and business-milestone actor attribution; closure deduplication and protected system-update clustering.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.10.
- Rollback target: v4.2.10 / `7e0fb5c8e6ff840df057a5ef101416bacf166cfe`.
- Merge commit (PR #466 squash): `0c8be46d91c50272c43c0a3da3c07d5c22dced89`.

## 4.2.10 — 2026-12-02 — Customer 360 drawer revamp and RDS GST tolerance (P-30-64 / P-30-66 / PR #465 / PR #464)

- **PR #465 (P-30-64 / P-30-66):** Customer 360 minimal drawer revamp — Overview / Timeline / Wallet tabs (IRA tab removed from drawer UI); wallet tab disabled without ledger permission; hardware orders use canonical product-order classification; missing-invoice reasons; four timeline filters; statutory invoice email confirmation with in-flight send lock; compact invoice card presentation.
- **PR #464 (P-30-60):** One-paisa GST tolerance for qualifying **rdservice.in** RDS369+ paid service orders at statutory mint (presentation/eligibility helper only; no issuance replay).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.9.
- Rollback target: v4.2.9 / `9b795c8384802e441fd3973abe467ad962185da4`.
- Merge commit (PR #465 squash): `75da98cb9ce24e3ddab72dd3e805ab82f8495881`.

## 4.2.7 — 2026-11-30 — Client 401 handling and expired-session indicator (P-30-17 / PR #461)

- **PR #461 (P-30-17):** Consistent client-side HTTP **401** handling across Hardware dashboard async fetches (rows, counts, Shiprocket balance) and dashboard background pollers (ready-queue membership reconcile, activity refresh, team activity) via shared `handleHttpAuthStatus` before JSON parsing; human-activity `POST /session/human-activity` uses the same path; `radium:http-auth-expired` event and Reverb integration so an expired HTTP session cannot show a green **Connected** sidebar indicator while the WebSocket remains up (offline indicator, Echo disconnect, stale `connected` callbacks ignored until authenticated lifecycle reset). **JavaScript and Vitest only** — no PHP, middleware, routes, session-timeout policy, migrations, or backend behavior changes.
- **Tests:** Focused Vitest in `p30-17-client-401-hardening.test.js`; extended session-lifecycle and live-dashboard-reverb coverage.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.6.
- Rollback target: v4.2.6 / `a36d1d23ca528d0262a9e07be7e95ae30c369fb2`.
- Merge commit (PR #461): `544f4a8efbaeaf74a75c063d7ea22dc2b1230b92`.

## 4.2.6 — 2026-11-30 — Hardware compact single-line rows (P-30-13 / PR #460)

- **PR #460 (P-30-13):** Hardware workspace compact single-line rows — customer first name (Title Case) with full name in tooltip/`aria-label`; reused **`HardwareConfigurableVariantDisplay::label()`** short product labels per line (`short_label`) with monospace SKU pill, preserved `×N` qty badge, and `+N more` multi-item badge with full product/SKU tooltip; serial grid compaction (`…` + last 8) with full-value copy; visible **Ship & Label** action label (handlers unchanged); rebalanced DATE/action column widths and row-density CSS so every Hardware row stays single-line. **UI/CSS/Blade/presentation catalog only** — no API contract, fulfilment, serial allocation, shipment, migration, or config changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.5.
- Rollback target: v4.2.5 / `c4add45a51155a78d81cc988dfb7ac522d85d8f1`.
- Merge commit (PR #460): `4cb1b314045d4f7c5f6bfa269b3a9eec8730a1d5`.

## 4.2.5 — 2026-11-30 — Hardware workspace UI polish (P-30-11 / PR #459)

- **PR #459 (P-30-11):** Hardware workspace UI/UX polish — eight-card KPI skeleton parity on `?workspace=hardware`; SERIAL ↔ STATUS column spacing and tabular numerals; Desk TIMELINE ellipsis vs MODEL; Hardware timelines aligned to Desk `gridTimelineRange` style; compact product `×N` badge and one-line titles; single-line status pills and Next Action buttons; compact **Shiprocket ₹…** toolbar pill with freshness in tooltip/`aria-label`; **← Desk** navigation to `/dashboard`. **UI/CSS/Blade/JS only** — `compactTimelineDisplay()` delegates to `AppDateFormatter::gridTimelineRange()` for presentation only; no API, fulfilment logic, migrations, or config changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.4.
- Rollback target: v4.2.4 / `01f3334f673f1d0ccb15ac56be57842e39ef816e`.
- Merge commit (PR #459): `fa7aee4ad4a2efc7f3ed442c2518d72db54c7de4`.

## 4.2.4 — 2026-11-30 — Icon-only sidebar connection states (P-30-09 / PR #458)

- **PR #458 (P-30-09):** Icon-only dashboard connection indicator in collapsed and expanded sidebar footers — **7px** connected green dot with breathing glow; **12px** amber reconnecting sync SVG; **12px** red disconnected/offline SVG; tooltips **Live · Connected**, **Reconnecting...**, **Disconnected**; `aria-label` and visually-hidden screen-reader text; two-row expanded footer (title + build); `prefers-reduced-motion` support. **UI/CSS/JS only** — no backend, session, authentication, presence, heartbeat, or inactivity policy changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.3.
- Rollback target: v4.2.3 / `9b5609b3ece467ebbf6824a875648cc25fd655ea`.
- Merge commit (PR #458): `964224ab5f8ddba92e9b8c5e367708e039420b4f`.

## 4.2.3 — 2026-11-30 — Live indicator in both sidebar modes (P-30-07 / PR #457)

- **PR #457 (P-30-07):** Shared `.app-version-footer__content` host for the dashboard live connection indicator so it remains visible in collapsed and expanded sidebar modes; compact **7px** connected-state dot with subtle breathing glow; `prefers-reduced-motion` support; compact reconnecting/disconnected presentation on the narrow rail; preserved **Live · Connected** tooltip. **UI/CSS/JS only** — no backend, session, authentication, heartbeat, or inactivity policy changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.2.
- Rollback target: v4.2.2 / `53d6ad432efa398e756733ef9869149e0c2ff5b2`.
- Merge commit (PR #457): `9ce5d3e7e72cad82170d54fdc0bf97df39481288`.

## 4.2.2 — 2026-11-30 — Strict human inactivity and live status glow (P-30-03 / P-30-05 / PR #456)

- **PR #456 (P-30-03 / P-30-05):** Strict wall-clock human inactivity logout — **15 minutes** for authenticated non–Super Admin users, **60 minutes** for Super Admin; background polling and timer-only heartbeats do not advance `human_last_interaction_at`; genuine interaction via `POST /session/human-activity` and non-background app requests; one-time legacy session initialization when the key is missing; presence heartbeat records attendance only when human interaction is fresh per `presence.active_threshold_minutes`; animated connected-state sidebar emerald dot with reduced-motion support. **No** change to Laravel `SESSION_LIFETIME`, staff attendance away-timeout policy, or payment/wallet behavior.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.1.
- Rollback target: v4.2.1 / `bab6b97c9688aedab760751487720ee3e67663ba`.
- Merge commit (PR #456): `396725c693a7b23076255758b0fbace1ee1426d4`.

## 4.2.1 — 2026-11-30 — Stale-session redirect and connection indicator (P-30-02 / PR #455)

- **PR #455 (P-30-02):** Preserve last-page return via validated `SafeLocalRedirectPath` and login `intended` handling; away-timeout HTML uses `redirect()->guest()`; dashboard polling routes 401/419 through shared `handleHttpAuthStatus`; visible-tab `pageshow` resume probes; Option B sidebar emerald live-connection dot inline with version footer. **No** heartbeat, presence timeout, attendance, or `SESSION_LIFETIME` changes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.2.0.
- Rollback target: v4.2.0 / `39be0db37ea89a244111c7a950a238f560cbca22`.
- Merge commit (PR #455): `ef2d7101bde296b7900c644eebb0bc6f309a1594`.

## 4.2.0 — 2026-11-29 — Dashboard UI polish (P-29-31 / P-29-32 / PR #454)

- **PR #454 (P-29-31 / P-29-32):** Operations dashboard presentation polish — sidebar live connection indicator, removal of Recent Customers header strip, compact search, serial/timeline column balance, KPI grid layout and tabular numerals; KPI card subtitle cleanup (freshness on refresh tooltips); `AppDateFormatter::gridTimelineRange()` used only for dashboard timeline cells.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all production flags and overlays as on v4.1.136.
- Rollback target: v4.1.136 / `2460ec685583e8824a968b58dd0f48d085fff15d`.
- Merge commit (PR #454): `79c0c935996d3c2ecb96d9152e1b29190a32cf9a`.

## 4.1.136 — 2026-11-29 — Desk sole payment authority sender foundation (P-29-10 / P14-38 / PR #453)

- **PR #453 (P-29-10 / P14-38):** Desk-authoritative payment event factory, signer, outbox writer/processor, gateway resolver (`legacy_cashfree_via_box` vs `desk_authoritative_v1`), and `ConfirmRadiumBoxPaymentOnOrderPaid` integration. **Production payment contract remains `legacy_cashfree_via_box`** until separate Owner flag activation; no Cashfree behavior change while contract is legacy.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve `RADIUMBOX_PAYMENT_CONFIRM_CONTRACT=legacy_cashfree_via_box` and all existing production flags as on v4.1.135.
- Rollback target: v4.1.135 / `09a8ad2acaed129ec601f2b56ac5f5085eb742a6`.
- Merge commit (PR #453 squash): `41910c6fe6c07511f8baf0851e6d35caac4d01ae`.

## 4.1.135 — 2026-11-28 — Watchdog parity enrichment and wallet auto-approval spoke gates (P-28-27 / P-28-33 / PR #451 / PR #452)

- **PR #451 (P-28-27):** Watchdog alert hygiene design documentation, enriched read-only `watchdog:alert-parity` output (flags and buckets), and parity/DLQ classifier test coverage. No production hygiene flag changes in this release.
- **PR #452 (P-28-33):** Remove hardcoded `rdservice.net` exclusion from `RefundWalletAutoApprovalEvaluator`; `rdservice.net` eligibility is governed only by `REFUNDS_WALLET_AUTO_APPROVAL_SPOKES`. **Default/configured production allowlist remains `rdservice.in,radiumbox.com`** — `rdservice.net` is **not** enabled for auto-approval unless Owner explicitly changes spokes.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve production flags as on v4.1.134 (`REFUNDS_STATUTORY_ADJUSTMENT_ENABLED=false`; wallet auto-approval spokes unchanged; Watchdog hygiene flags unchanged).
- Rollback target: v4.1.134 / `937b1b0b3f99811a6f5d401f50c874ae7361a243`.
- Merge commits: PR #451 `7e1e55636dc3f7cadb35c5633d8bf565f67f79a6`; PR #452 squash `9adadda3914c378ec328e0873f6cdb212cb374fd` (code base); release-prep changelog only atop that SHA (P-28-41).

## 4.1.134 — 2026-11-28 — PSC refund automation and commercial-state hardening (P-28-21 / PR #450)

- **PR #450:** Permanent PSC post-commit refund auto-link, desk-first wallet auto-credit when both runtime flags are enabled, PSC `already_refunded_amount` reconciliation, Service Case commercial resolver hardening (`approved` no longer shows completed), and PSC operator refund status UI.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all ten production flags as on v4.1.133.
- Rollback target: v4.1.133 / `608efc3fba1105940c2ce88b9114bdfcc54f4efa`.
- Merge commit (PR #450): `dfc35c1757496cf093f586372f00852b6bfa9271`.

## 4.1.133 — 2026-11-28 — BluPrints SAMPANN Regular-2600 radiumbox_com SKU map config (P-28-16 / PR #448)

- **Hardware SKU map (PR #448 / P-28-16):** Add `hardware_fulfilment.radiumbox_com.sku_maps` row for **`model_id` 1507** (BluPrints SAMPANN Regular-2600): **`PBPSAMREG2`** → Desk **`RBBPSR2600`**; `channel_sku` **`1507`**. Production `channel_sku_maps` insert requires Owner-approved `desk:seed-radiumbox-hardware-sku-maps --apply` after deploy (P-28-17).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all ten production flags as on v4.1.132.
- Rollback target: v4.1.132 / `398d2f2600dc26ff2d3a942ab8c0ebe7dad6d6e4`.
- Merge commit (PR #448): `d188796009dc7d9668831fe8507718ff47583c2b`.

## 4.1.132 — 2026-11-28 — RNP rdservice.net hardware fulfilment + ingest hash (P-28-01 / P-28-05 / PR #447)

- **Hardware fulfilment (PR #447 / P-28-01):** Enable **`RNP*`** `rdservice.net` channel hardware fulfilment eligibility via `HardwareRnpIngestContract`; legacy Cashfree **`orders`** row correlation for payment linkage where applicable.
- **Channel ingest (PR #447 / P-28-05):** `ChannelIngestPayloadHasher::hash()` routes `rdservice.net` hardware requests to **`hardwareCanonical()`** so RNP hardware identity fields (`model_id`, `catalog_sku`, `shipping_line_kind`, line amounts) participate in ingest idempotency.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0` (no new schema in this release).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all ten production flags as on v4.1.131.
- Rollback target: v4.1.131 / `376543c6a5c1b1736fb13f159a1814411b7a1833`.
- Merge commit (PR #447): `0c4da609cbaf4abeb65d0fc5ef7236da3ac57b37`.

## 4.1.131 — 2026-11-27 — Pre-shipment `blocker_reason` storage fix (P-27-08 / PR #446)

- **Pre-shipment cancellation (PR #446 / P-27-08):** Widen `pre_shipment_cancellation_requests.blocker_reason` from **varchar(64)** to **TEXT** so `psc_meta:` JSON (wallet/OPM preference + operator notes) persists without MariaDB **22001** truncation (production incident **RBP1564**).
- **Migration:** `2026_11_27_170000_widen_preship_cancellation_blocker_reason_column.php` — **`DEPLOY_RUN_MIGRATIONS=1` required** on the P-27-10 deploy that applies v4.1.131; application code alone does not fix production.
- **Rollback:** Reverting application code without running migration `down()` leaves **TEXT** in place (harmless). Running `down()` restores **varchar(64)** and will **fail or truncate** if any row stores encoded metadata longer than 64 bytes — verify row lengths before rollback.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve all ten production flags as on v4.1.130.
- Rollback target: v4.1.130 / `b1d4b97e88c1e33f54bbcbe09b167c5aab8cd8dc`.
- Merge commit (PR #446): `5e5e63419e30aebde306ba22c401ab8c31145c5b`.

## 4.1.130 — 2026-11-27 — Hardware preship cancel JSON errors + centered modal (P-27-05 / PR #445)

- **Pre-shipment cancellation (PR #445 / P-27-05):** Include `orders.pre-shipment-cancellations.store` and `preflight` in `shouldRenderJsonWhen` so JSON clients receive **422** validation/eligibility bodies instead of **302** HTML redirects when `expectsJson()` or `ajax()`.
- **Hardware Dashboard:** Compact centered Bootstrap overlay for cancel submission; `workspaceFetch` with status-specific operator messaging (401/403/419/422/5xx), field-level errors, duplicate-submit guard, and focus restore.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0` (no new schema).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0` (no new permissions).
- **Protected configuration:** preserve all ten production flags as on v4.1.129, including `pre_shipment_cancellation.enabled` and P-01-60 / desk-first wallet flags.
- Rollback target: v4.1.129 / `7dcd90b273aa22950f182794a002a102f214f7ae`.
- Merge commit (PR #445): `9bdaf11abbdf35d2592737908a4b4a06abebf383`.

## 4.1.129 — 2026-11-27 — Hardware Dashboard pre-shipment cancel + Finance operator metadata (P-27-01 / P-27-02 / PR #444)

- **Hardware Dashboard (PR #444 / P-27-01):** `?workspace=hardware` selection toolbar **Cancel order** modal reusing Phase 2 pre-shipment cancellation (preflight JSON, refund preference wallet/OPM, operator notes); row reload via `hardware:request-reload`.
- **Finance display (PR #444 / P-27-02):** Central queue and show views surface refund preference and operator notes parsed from `psc_meta` operator metadata (`PreShipmentCancellationOperatorMetadataPresentation`); legacy/malformed payloads handled safely.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0` (no new schema).
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0` (existing `preship_cancellations.submit` RBAC only; no new permissions).
- **Protected configuration:** preserve all nine production flags as on v4.1.128, including `pre_shipment_cancellation.enabled` and P-01-60 spend flag (default off).
- Rollback target: v4.1.128 / `044096379b8a95c3cb2774659cc55267dd093036`.
- Merge commit (PR #444): `1daf74c1f731e9f3e136220d0c5fd53d02b30ef4`.

## 4.1.127 — 2026-11-26 — P-01-60 verified-email Central Wallet spend authorization (P-26-26 / PR #442)

- **Central Wallet (PR #442 / P-26-26):** Policy **P-01-60** verified-email spend authorization for integrated spokes. `WalletSpendEligibilityService` gates spendability; `ReservationSpendAuthorizationService` validates Desk-resolved wallet identity, balance, and eligibility at reservation create and binds immutable authorization metadata through commit.
- **Reservations:** Optional `spend_authorization` on reservation create when flag enabled; legacy trusted-link path unchanged when attestation omitted. Fail-closed on site mismatch, CWID mismatch, insufficient balance, unverified email, or disabled policy.
- **Idempotency:** Bounded InnoDB deadlock retries (`DB::transaction(..., 5)`) on `IdempotencyService::execute` (concurrent reservation/idempotency races).
- **Feature flag:** `CENTRAL_WALLET_P01_60_VERIFIED_EMAIL_SPEND_ENABLED` defaults **false** in `config/central_wallet.php`. **No production enablement** in this release.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0` (no new schema).
- Rollback target: v4.1.126 / `fe1aa4d7a045c4d3bd41f9150c45d0d2fb5369dc`.
- **Note:** Production continues on v4.1.126 until a separately authorized P-26-26G deployment.

## 4.1.126 — 2026-11-26 — Zero-side-effect watchdog alert parity (P-26-10 / PR #440)

- **Watchdog parity (PR #440 / P-26-10):** `ProductionWatchdogService::collectParityAlerts()` for the three hygiene streams only (`radiumbox:sync_failures`, `queue:dead_letter`, `bonvoice:webhook_failures`) without `recordUptimeProbe()`, alert-gate, or `OperationsRadiumBoxHealthService::widget()` cache writes. Legacy RadiumBox counts use `RadiumBoxWatchdogSyncFailureReadModel` (DB-only).
- **`watchdog:alert-parity`:** Compares legacy vs hygiene `affectedCount` via `collectParityAlerts(false|true)` plus read-only `WatchdogHygieneMetricsService::snapshot()`. Scheduled `collectCriticalAlerts()` behavior is unchanged until deployed.
- **Tests:** `WatchdogAlertParityImmutabilityTest` (cache/DB/queue/filesystem immutability under PHPUnit array cache — Redis driver not independently verified).
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Hygiene flags:** `IRA_WATCHDOG_RADIUMBOX_HYGIENE_ENABLED`, `IRA_WATCHDOG_DEAD_LETTER_HYGIENE_ENABLED`, `IRA_WATCHDOG_BONVOICE_HYGIENE_ENABLED` remain false/absent; no production enablement in this release.
- Rollback target: v4.1.125 / `bf1b84ce29b0a9cb80d7baaf03a1320b98552119`.
- **Note:** Production continues to run v4.1.125 until a separately authorized deployment; post-deploy production `watchdog:alert-parity` remains separately authorized.

## 4.1.125 — 2026-11-26 — Watchdog alert hygiene (default off) + dashboard tab removal (P-26-01 / P-26-03)

- **Watchdog hygiene (PR #437):** RadiumBox sync, queue dead-letter, and BonVoice classifiers; evening backlog metrics; read-only `watchdog:alert-parity`. All three `IRA_WATCHDOG_*_HYGIENE_ENABLED` flags default false; no production enablement in this release.
- **Dashboard (PR #438):** Remove horizontal Mission Control tab row on `/dashboard`; preserve KPI strip and service-case queue.
- **Migrations:** `DEPLOY_RUN_MIGRATIONS=0`.
- **Seeder:** `DEPLOY_RUN_ROLE_PERMISSION_SEED=0`.
- **Protected configuration:** preserve the four production flags as on v4.1.124; hygiene flags remain false/absent.
- Rollback target: v4.1.124 / `63165d5fb`.

## 4.1.124 — 2026-11-25 — Cashfree transaction stage-timing anchor correction (P-25-46 / PR #436)

- **Cashfree webhooks (PR #436 / P-25-46):** Correct **`CashfreeWebhookStageTiming`** transaction-stage anchors so **`transaction_persistence`** and **`transaction_commit`** measure independent intervals (persistence start before the DB closure; commit start immediately before **`DB::transaction()`**). Wrap **`markProcessed`** in stage measurement so **`mark_processed`** timing is recorded without reordering handler work. **Observability only** — **no** change to signature verification, idempotency, persistence semantics, **`OrderPaid`** dispatch, outbox behaviour, or payment outcomes.
- **Migrations:** **`DEPLOY_RUN_MIGRATIONS=0`** — none applied on this deploy.
- **Seeder:** **`DEPLOY_RUN_ROLE_PERMISSION_SEED=0`** — **`RolePermissionSeeder`** not run.
- **Protected configuration:** Preserve **`REFUNDS_WALLET_AUTO_APPROVAL_ENABLED`**, **`WORKFORCE_LEAVE_AUTO_APPROVAL_ENABLED`**, **`AW_ORDER_DAILY_TELEGRAM_ENABLED`**, **`PRE_SHIPMENT_CANCELLATION_ENABLED`** as on production.
- Rollback target: **v4.1.123** / `caabe8dd0`.
- Application baseline **`fbab234655d9681e57465f45787f95e669e25102`** (merge **#436**); release prep **P-25-52**. Deployed **v4.1.123** changelog entry lives on tag **`v4.1.123`** / `caabe8dd0` (not on **`main`** lineage).

## 4.1.119 — 2026-11-25 — Wallet refund auto-approval (dormant) + session lifecycle (P-25-06 / PR #429, PR #430)

- **Wallet refund auto-approval (PR #429 / P-24-41):** Phase 1 evaluator and Desk-First integration ships **dormant** behind **`REFUNDS_WALLET_AUTO_APPROVAL_ENABLED`** (default **false**). **No** automatic approval execution, ledger credit, or financial operation in production without separate Owner authorization.
- **Session lifecycle (PR #430 / P-25-02–05):** Read-only **`GET /session/status`** probe (no session DB write / no presence side effects); authenticated HTML **`Cache-Control`**; shared frontend **401/419/403** handling with multi-tab logout; attendance-tracked-only presence heartbeat; Customer 360 **`c360Fetch`** wiring fix and direct Vitest entry-point coverage.
- **Migrations:** **`DEPLOY_RUN_MIGRATIONS=0`** — none applied on this deploy.
- **Seeder:** **`DEPLOY_RUN_ROLE_PERMISSION_SEED=0`** — **`RolePermissionSeeder`** not run.
- **Protected configuration:** **`REFUNDS_WALLET_AUTO_APPROVAL_ENABLED=false`** (required); preserve **`WORKFORCE_LEAVE_AUTO_APPROVAL_ENABLED`**, **`AW_ORDER_DAILY_TELEGRAM_ENABLED`**, **`PRE_SHIPMENT_CANCELLATION_ENABLED`** as on production.
- Rollback target: **v4.1.118** / `c69fea249`.
- Release prep **P-25-06**; bundle with prior **v4.1.118** baseline for planned combined release record.

## 4.1.118 — 2026-11-24 — Phase 1 structural leave auto-approval (default off) (P-24-38 / PR #428)

- **Workforce leave (PR #428 / P-24-33):** Phase 1 structural auto-approval on submit when policy rules pass; per-user row serialization on submit/update; expanded PHPUnit coverage including MySQL concurrency harness for overlap races.
- **Feature flag:** **`WORKFORCE_LEAVE_AUTO_APPROVAL_ENABLED`** default **false** — production manual leave approval remains unchanged after this release; separate Owner authorization required before enablement.
- **Database:** **`DEPLOY_RUN_MIGRATIONS=0`** — no schema changes applied in production by this deploy; existing AW Telegram receipts migration index-name fix (**PR #427**) ships in code only until a separately authorized migrate step.
- **Protected configuration:** **`AW_ORDER_DAILY_TELEGRAM_ENABLED`** and **`PRE_SHIPMENT_CANCELLATION_ENABLED`** must remain **unchanged** (enabled on production per prior Owner authorization).
- Rollback target: **v4.1.117** / `3cd06ba93`.
- Release prep **P-24-38**; application baseline **`21aab73da`** (merges **#428**, **#427**).

## 4.1.115 — 2026-11-24 — Deploy gate fix, preship UAT evidence, hardware Needs Action (P-24-06)

- **Deploy tooling (PR #421 / P-23-18):** Tier **A** Hostinger snapshot gate persists **`HOSTINGER_SNAPSHOT_GATE_BASELINE_ID`** outside the initial gate subshell so final gate cannot lose baseline identity; regression test **`hostinger-snapshot-gate-baseline.test.sh`**.
- **Pre-shipment cancellation (PR #422 / P-23-22):** Local PHPUnit closes UAT evidence gaps — workspace CTA (**A1**), incident-job `failed()` exhaust (**E7**), feature-flag OFF→ON→OFF rollback sequence (**F**). **No production behaviour change**; **`PRE_SHIPMENT_CANCELLATION_ENABLED`** default remains **false**.
- **Hardware fulfilment (PR #423 / P-24-04):** **Needs Action** SQL aligned with **`HardwarePhysicalStockCommitment`** (quantity-only stock); terminal completed **`refund_requests`** excluded; **`provider_rejected`** AWBs classified to **Exceptions**; regression suite **`HardwareNeedsActionClassificationRegressionTest`**.
- **Migrations:** None since **v4.1.114**; plan **`DEPLOY_RUN_MIGRATIONS=0`**.
- **Feature flag:** **`PRE_SHIPMENT_CANCELLATION_ENABLED`** absent or **false** by default — this release does not enable pre-shipment cancellation in production.
- Rollback target: **v4.1.114** / `857259ad0`.
- Release prep **P-24-06**; PRs **#421**, **#422**, **#423**.

## 4.1.114 — 2026-11-23 — Pre-shipment cancellation operator workflow (default off) (P-23-16 / PR #419)

- **Pre-shipment cancellation (PR #419):** Phase 2 State **A+B** operator HTTP workflow — finance/operator routes, policy, middleware, queue views; **`ClosePreShipmentCancellationIncidentJob`** dispatched to the shared **`critical`** queue with idempotent incident-close retries.
- **CI:** MariaDB **11.8** ingest-race and incident-retry concurrency steps in **`preship-cancel-mariadb`**; extended sqlite operator/idempotency/route-security regression bundle.
- **Feature flag:** **`PRE_SHIPMENT_CANCELLATION_ENABLED`** remains default **false**; production is **not** enabled by this release alone.
- **Migrations:** None (schema from **v4.1.113** unchanged).
- Rollback target: **v4.1.113** / `57bb9b0b0`.

## 4.1.113 — 2026-11-23 — Deploy rsync safety, pre-shipment cancel foundation (default off), Shiprocket pickup reconciliation (P-23-06)

- **Deploy tooling (P-22-23 / PR #412):** Fail-closed KVM application rsync deletion inventory, staging-path constraints, and production backup verification before `--delete`.
- **Pre-shipment cancellation (PR #418):** Additive Phase 2 State **A+B** backend — `pre_shipment_cancellation_requests`, commerce ingestion block columns, services, operator API surface — **disabled in production** unless `PRE_SHIPMENT_CANCELLATION_ENABLED=true` (default **false** / absent).
- **Hardware fulfilment (PR #420 / P-23-04–05):** Shiprocket pickup reconciliation at AWB assignment and before manifest generation; `pickup_requested_at` aligned when provider track has advanced; idempotent locking on AWB assign.
- **Migrations (deploy with P-23-07):** `2026_11_22_230000_create_pre_shipment_cancellation_requests_table`, `2026_11_22_230001_add_preship_cancellation_block_to_commerce_orders` (MariaDB **11.8** CI on PR #418).
- Rollback target: **v4.1.112** / `0fb77b835`.
- Release prep **P-23-06**; PRs **#412**, **#418**, **#420**. **PR #419** (operator UI) **not** included.

## 4.1.112 — 2026-11-22 — Backup staging safety, inventory SSH fix, deploy rollback tooling (P-22-06 / P-22-14 / P-22-16 / P-22-17)

- **Backup (P-22-14):** Shared `bin/lib/backup-staging-paths.sh` restricts `chmod`/`setfacl` on backup output parents to validated `BACKUP_STAGING_ROOT` only (prevents accidental hardening of `/tmp` or paths outside staging).
- **Backup (P-22-14):** `ssh -n` on Cloud inventory/prune remote exec so bulk marker enumeration is not limited to a single path.
- **Backup:** Runbook staging-path rules; central backup/recovery policy document (P-22-09).
- **Deploy tooling (P-22-06):** Authorized KVM rollback validation for known-good release tags (`tools/lib/deploy-kvm-rollback.sh`, allowlist JSON).
- **Tests (P-22-16 / P-22-17):** Backup shell regression harness includes staging-paths lib; deterministic BackupWatchdog PHPUnit time control.
- **Migrations:** None.
- Rollback target: **v4.1.111** / `5b9cf72a8`.
- Prompts **P-22-06**, **P-22-14**, **P-22-16**, **P-22-17**; release prep **P-22-18**; PRs **#402–410**.

## 4.1.111 — 2026-11-21 — Desk-first refund recovery and ledger migration safety (P-21-10 / P-21-16)

- **Refunds (desk-first):** Durable Central Wallet credit under refund `lockForUpdate()`; records **`refund.desk_first_spoke_audit_failed`** when spoke audit fails after credit commit (recovery UI shows last spoke error).
- **Refunds:** Interrupted completion path preserves committed desk credit and rethrows for operator retry; completion gate unchanged (spoke audit still required).
- **Migrations:** `2026_11_21_170000_add_unique_business_reference_credit_to_central_wallet_ledger_entries` — idempotent on production (reuses existing `cw_ledger_business_ref_type_uq`; no redundant index on MariaDB 11.8).
- **Maintenance:** PHPUnit drift inventory alignment; inquiry lifecycle regression expectation fix (P-21-05).
- **Tests:** Desk-first recovery, interrupted audit, migration regression, MariaDB duplicate-index gate.
- Rollback target: **v4.1.110** / `0f089eeeb`.
- Prompts **P-21-10**, **P-21-16**; PRs **#399**, **#400**; merge **`683529a8a`**.

## 4.1.110 — 2026-11-21 — Closed-refund re-completion guard (P-21-01)

- **Refunds:** Reject completion when refund status is already **Closed** with validation error on `refund` (prevents silent no-op / duplicate ledger credit risk).
- **Tests:** Wallet refund execution and refund completion stability assertions aligned.
- **Migrations:** None.
- Rollback target: **v4.1.109** / `c46d6cf6b`.
- Prompt **P-21-03** (deploy of PR **#397** / `fdbfb4727`).

## 4.1.109 — 2026-11-20 — Archive provider manifest PDFs (P-20-53)

- **Hardware fulfilment:** After Shiprocket `POST /manifests/generate`, fetch the provider manifest PDF into private storage (`manifest_disk` / `manifest_path`); record `manifest_archived` provenance (SHA-256, source host).
- **UI:** **View Manifest** (inline) and **Download Manifest** serve the archived provider PDF when present; fallback redirect to `manifest_url` unchanged.
- **Config:** Allow `sr-core-cdn.shiprocket.in` for manifest PDF fetch host allowlist.
- **Migrations:** None.
- Rollback target: **v4.1.108** / `fe61f1376`.
- Prompt **P-20-53**.

## 4.1.108 — 2026-11-20 — Alternative courier reassignment idempotency (P-20-49)

- **Hardware fulfilment:** Allow one provider reassignment POST per target `courier_id` after a prior **rejected** attempt; block duplicate POSTs for the same courier; block further POSTs after successful **reassigned**.
- **Operations:** `desk:shiprocket-discover-reassign-courier-options` for read-only serviceability on allowlisted fulfilments.
- **Migrations:** None.
- Rollback target: **v4.1.107** / `2881c73d9`.
- Prompt **P-20-49**.

## 4.1.107 — 2026-11-20 — Shiprocket courier reassignment API (P-20-47)

- **Shipping:** Explicit `reassignCourierAwb` — `POST /courier/assign/awb` with `status: reassign`, separate from first-time AWB assignment; parses `awb_assign_status` and treats missing AWB as ambiguous (no auto-retry).
- **Hardware fulfilment:** `reassignCourierViaProviderApi` with row locks, single-POST idempotency via `provider_courier_reassign_post` events, and Desk AWB/courier/track sync after provider reassignment.
- **Operations:** Allowlisted command `desk:shiprocket-provider-courier-reassign` for HF **1530** / **1540** (RBP2281 / RBP2310 recovery).
- **Migrations:** None.
- **Production config:** `config/hardware_shiprocket_provider_recovery.php` allowlist only.
- Rollback target: **v4.1.106** / `e36d078c7`.
- Prompt **P-20-47**; PR **#394**; merge **`12feb069f`**.

## 4.1.106 — 2026-11-20 — Shiprocket tracking, audit logging, ops visibility (P-20-39 / P-20-40 / P-20-41)

- **Shipping (P-20-39):** `trackByShipment` requires provider `order_id`; clean merchant references for **new** hardware shipments (`{source_id}`); historical `HW-{source_id}` rows and dual search unchanged.
- **Shipping (P-20-40):** Sanitized `shiprocket_api` audit events on `shipment_events` (allowlisted `shiprocket_api_audit_v1`); audit persistence failures cannot break provider calls; `/auth/login` not audited.
- **Hardware fulfilment (P-20-41):** Shipment operations panel on fulfilment show — lifecycle from persisted evidence (AWB ≠ pickup requested), provider track freshness, sanitized API audit list.
- **Migrations:** None.
- **Production config:** No new env keys.
- Rollback target: **v4.1.105** / `e71c44a1a`.
- Prompts **P-20-39**, **P-20-40**, **P-20-41**; PRs **#390**, **#391**, **#392**.
- Application delta merges: `86aa26577`, `821955ac1`, `43b96b5d5`.

## 4.1.105 — 2026-11-20 — Shiprocket label recovery (P-20-30 / P-20-31 / P-20-32)

- **Hardware fulfilment:** Best-effort read-only Shiprocket track sync immediately before **Generate Label** for AWB-bound rows that predate P-19-22 track persistence (RBP2281 / RBP2310 recovery).
- **Shipping:** Surface Shiprocket label API rejection details (`response`, `label_created=0`, `not_created`) instead of the generic “did not return a label URL” when HTTP 200 returns no `label_url`.
- **Migrations:** None.
- **Production config:** No new env keys; existing shipping + Shiprocket credentials unchanged.
- Rollback target: **v4.1.104** / `d41685d42`.
- Prompts **RadiumDesk-P-20-30**, **P-20-31**, **P-20-32**; PRs **#388**, **#389**.
- **Post-deploy (separate authorization):** Label retry on existing AWBs only — no new shipment/AWB.

## 4.1.104 — 2026-11-20 — Permanent confirmed GST ineligibility → B2C (P-20-27)

- **Statutory:** When `STATUTORY_BUYER_GSTIN_VERIFICATION_ENABLED` is on, confirmed B2B-ineligible buyer GST outcomes (suspended/cancelled/invalid GSTIN, etc.) automatically convert to B2C **without** Stage B (`STATUTORY_BUYER_GSTIN_B2C_FALLBACK_ENABLED`).
- Provider timeout, pending, and other uncertainty outcomes remain on hold; Stage B still gates manual `approve()` / `reject()` for exceptional cases.
- Includes P-20-23 policy narrowing and P-20-24a PHPUnit Imagick preflight fix on `main` since v4.1.103.
- **Migrations:** None.
- Rollback target: v4.1.103 / `befc58e95`.
- Prompts **RadiumDesk-P-20-27**, **P-20-28**; preparation `docs/desk-p20-27-permanent-confirmed-b2c-release-preparation.md`.

## Unreleased — P-19-65 automatic GSTIN failure-to-B2C

- When `STATUTORY_BUYER_GSTIN_B2C_FALLBACK_ENABLED` is on, orders with B2B-ineligible buyer GSTIN outcomes convert to B2C automatically (`ensureAutomaticConversion`); manual approval is no longer a mint blocker.
- Provider/technical verification failures issue B2C with factual technical footer remarks (masked GSTIN).
- Classification matrix: `docs/desk-p19-65-gst-auto-b2c-classification.md`.

## 4.1.101 — 2026-11-19 — POS composite-supply shipping for e-Invoice (P-19-52)

- **Statutory:** Reconcile POS header `shipping_amount` GST for e-Invoice guards/mapper; synthetic shipping IRP line when snapshot reconciles.
- **Composite supply (gated):** `STATUTORY_POS_RETAIL_SHIPPING_COMPOSITE_SUPPLY` (default **false**); principal goods HSN/rate by highest taxable value; mixed GST rates and ambiguous principals fail closed.
- **Override:** `STATUTORY_POS_RETAIL_SHIPPING_HSN_SAC` for approved independent freight SAC when required.
- **Wallet:** Includes merged revoke/follow-up fix from PR **#363** (already on `main` before this squash).
- **Migrations:** None.
- **Out of scope until rollout:** Production flag enablement, IRN retry, invoice 23163 reprocessing.
- Rollback target: v4.1.100 / `13c13928f`.
- Prompts **RadiumDesk-P-19-47** through **P-19-52**; Owner approval **docs/desk-pos-composite-supply-owner-approval-p-19-52.md**.

## 4.1.99 — 2026-11-19 — Statutory service-mint outbox diagnostics (P-19-34)

- **Purpose:** Read-only Customer 360 visibility for statutory service-invoice mint outbox state (`statutory-service-mint:order:{pk}`): failed / queued / in-progress / completed-without-invoice / missing record, with sanitized failure reasons.
- **Application delta:** `Customer360StatutoryMintOutboxPresenter`, `ServiceStatutoryInvoiceMintOutboxErrorSanitizer`, Customer 360 statutory invoice partial; **no** retry/mint/IRN/outbox mutation controls.
- **Migrations:** **None**.
- **Evidence:** Focused PHPUnit **11/11 PASS** (`Customer360StatutoryMintOutboxDiagnosticTest`, sanitizer unit, C360 empty-invoice regression); PR **#357** CI **rip** + **release-rip** **PASS**. Full PHPUnit **NOT RUN**.
- **Rollback target:** **v4.1.98** / **`0d72c5919`**.

## 4.1.98 — 2026-11-19 — Shiprocket AWB/label state sync (P-19-22 / P-19-25)

- **Purpose:** Separate AWB-bound **Generate Label** from pre-AWB **Ship & Generate Label**; persist read-only provider track after AWB assign; surface and gate **Pickup Error** (status id 13) without Desk pickup API calls.
- **Application delta:** `HardwareShipmentEligibility`, `HardwareFulfilmentOperationalClassifier`, `HardwareShipmentOrchestrationService`, `HardwareShipmentService`, `HardwareShipmentDocumentsService`, `ShiprocketTrackingNormalizer`.
- **Migrations:** **None**.
- **Evidence:** Focused PHPUnit **10/10 PASS** (tracking, classifier, orchestration, P5 AWB/track/pickup gate). Full PHPUnit **NOT RUN**. PR **#354**.
- **Deploy gate:** Owner PRE-RIP + production deploy **NOT AUTHORIZED** in P-19-25 (stop before deploy).

## 4.1.97 — 2026-11-19 — Leave policy concurrency + amendment regressions (P-19-19)

- **Purpose:** Close MariaDB concurrency gaps on leave approval (coverage group locks, `READ COMMITTED` on approve/amendment transactions, approve-time peer-pending exclusion); portable MySQL/MariaDB regression harness; amendment coverage/idempotency tests.
- **Application delta:** `LeaveCoverageGuard`, `LeaveRequestService`, `LeaveRequestAmendmentService`; `LeavePolicyMysqlConcurrencyTest` + support workers; `LeavePolicyAmendmentCoverageTest`.
- **Migrations:** **None** (same schema as **v4.1.96**).
- **Tag note:** **`v4.1.96`** @ **`a016195a0`** remains the P-19-17 release anchor; **`v4.1.97`** tags this merge only (concurrency fixes not present at **`v4.1.96`**).
- **Evidence:** Focused PHPUnit **22/22 PASS** (MariaDB **11.8.8** disposable @ `127.0.0.1:33118` + SQLite suites). Full PHPUnit **NOT RUN**.
- **Deploy gate:** Owner PRE-RIP; MariaDB locking evidence from disposable harness (not substitute for prod drill). **No** production deploy in P-19-19.

## 4.1.96 — 2026-11-19 — Leave policy coverage activation + deployment gate (P-19-17)

- **Purpose:** Release bundle **P-19-15** / **P-19-16** leave policy for deploy: Owner triad identity configuration, coverage regression tests, staging/migration runbook. **Does not** set production env or deploy.
- **Application delta:** Triad coverage tests (`LeavePolicyTriadCoverageTest`); `docs/P-19-17-coverage-configuration.md`; `.env.example` leave coverage keys; P-19-15/P-19-16 doc alignment.
- **Includes merges:** **#350** @ `711173a4c` (P-19-15), **#351** @ `e7d80ae9c` (P-19-16), release metadata via P-19-17.
- **Migrations:** `2026_11_19_100000_add_leave_policy_columns_to_leave_requests_table.php` — short index names (`leave_req_*`) for MariaDB/MySQL 64-char limit; idempotent column/index guards (P-19-17). Staging **applied** on `radium_desk_uat`; **not** applied on production in P-19-17.
- **Configuration (deploy-time):** `WORKFORCE_LEAVE_COVERAGE_TRIAD_EMAILS`, `WORKFORCE_LEAVE_ADMIN_PAIR_LEAVE_EMAILS`, `WORKFORCE_LEAVE_AUTO_APPROVAL_ENABLED=false`.
- **Production baseline:** **`v4.1.94`** deployed (**`b6b39f081`** per live `release.json`); **`v4.1.95`** tag on **`711173a4c`**; **`main`** **`e7d80ae9c`** ahead of prod tree.
- **Rollback:** Redeploy prior tag; migration `down()` only on staging after isolated backup (drops policy columns).
- **Evidence:** `LeavePolicyControlsTest` **10/10**; `LeavePolicyTriadCoverageTest` **3/3**; `LeaveRequestNotificationWorkflowTest` **6/6**; UAT schema migration drill (isolated DB). Full PHPUnit **NOT RUN**.
- **Deploy gate:** Owner PRE-RIP; staging migration + triad env on target host; **no** auto-approval until leave-balance ledger exists.

## 4.1.95 — 2026-11-19 — Leave policy controls (P-19-15)

- **Purpose:** Company leave policy: full-day default; HR half-day exceptions; Sunday sandwich for Sat/Mon short notice; coverage groups (triad + admin pair); two manual exceptions per month; authorized overrides; auto-approval framework disabled without leave-balance ledger.
- **Migrations:** `2026_11_19_100000_add_leave_policy_columns_to_leave_requests_table.php`.
- **Configuration:** `config/leave_policy.php`, `WORKFORCE_LEAVE_COVERAGE_TRIAD_EMAILS`, `WORKFORCE_LEAVE_ADMIN_PAIR_LEAVE_EMAILS`.
- **Evidence:** `LeavePolicyControlsTest` **7/7**; leave notification/regression focused suites (full suite **NOT RUN**).

## 4.1.94 — 2026-11-19 — Dashboard search UI and exact order-ID lookup (P-19-07 / P-19-02)

- **Purpose (P-19-07):** Remove the duplicate **Customer service order history** panel from dashboard global search results; keep intake and Quick Create order-history panels and the `/search` `order_history` payload unchanged. Simplify multi-hit search actions to Customer 360 / Reopen only. Improve service-case row readability (order-id contrast, truncation, tooltips, search-match highlight).
- **Purpose (P-19-02):** For single-token business order identifiers, use indexed-friendly `order_id` equality and prefix matching in `UniversalSearchService` before broad `LIKE` filters; partial and multi-token searches unchanged.
- **Application delta:** `resources/js/universal-search.js`, `resources/css/app.css`, `resources/views/dashboard/partials/service-case-row.blade.php`, `app/Services/UniversalSearchService.php`, focused JS/PHP tests.
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.93`** / **`3ce24d840`** (P-18-82).
- **Source:** **`main`** merges **#348** @ **`8d2356d71`** (P-19-02), **#349** @ **`b63d99c28`** (P-19-07); release metadata via P-19-09.
- **Rollback:** Redeploy **`v4.1.93`** / **`3ce24d840`** or PRE-RIP from P-18-82 deploy (**`RIP-181126-2352-radium-desk-pre-p18-82-dashboard-2fdc7ab`**).
- **Evidence:** Vitest `dashboard-global-search` **46/46**; intake search-flow errors **2/2**; focused `UniversalSearchServiceTest` **11/11** (P-19-02); `npm run build` **PASS**; PR **#348**/**#349** and `main` push CI **rip**/**release-rip** **SUCCESS** @ **`b63d99c28`**. Production search latency **NOT CLAIMED** (P-19-05). Full PHPUnit **NOT RUN**.
- **Deploy gate:** Fresh PRE-RIP + Owner-authorized deploy (P-19-08); post-deploy smoke including authenticated dashboard search.

## 4.1.93 — 2026-11-18 — Dashboard drawer layout and stuck-order KPI (P-18-79 / P-18-76)

- **Purpose (P-18-79 / P-18-76):** Customer 360° drawer no longer clips under the fixed topbar; hardware stuck-order KPI shell stays visible during live metric refresh; cold `stuck-summary` uses bounded lock wait instead of premature **503** on cache contention.
- **Application delta:** `resources/css/app.css` (drawer `top: var(--topbar-height)`); `DashboardService` deferred KPI omit flag; `DashboardHardwareController` + stuck snapshot store/refresher blocking wait and SWR queue.
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.92`** / **`2fdc7ab4e`** (P-18-67).
- **Source:** **`main`** merges **#346** @ **`e42303a26`**, **#347** @ **`31fd60781`** (release tag on merge commit + changelog).
- **Rollback:** PRE-RIP **`RIP-181126-2352-radium-desk-pre-p18-82-dashboard-2fdc7ab`** or redeploy **`v4.1.92`**.
- **Evidence:** Vitest customer-360 drawer/more-menu/layout **36/36**; hardware stuck-summary SWR **4/4**; focused PHPUnit dashboard stuck suites **17/17**; Pint + build **PASS**. Full PHPUnit **NOT RUN**.
- **Deploy gate:** P-18-82 (Owner-authorized dashboard fixes).

## 4.1.92 — 2026-11-18 — Release-gate probe loopback Host header (P-18-62)

- **Purpose (P-18-62):** Shared HTTP transport for release-gate contract/synthetic probes; optional `CENTRAL_WALLET_RELEASE_GATE_PROBE_HOST_HEADER` for loopback base URLs with Desk vhost selection. Public HTTPS probe defaults unchanged when unset.
- **Application delta:** `CentralWalletReleaseGateProbeHttpTransport`, probe wiring in `CentralWalletContractProbe` / `CentralWalletSyntheticWalletProbe`, `CentralWalletReleaseGateConfiguration`, `config/central_wallet.php` (`release_gate.synthetic_probe.host_header`).
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.91`** / **`966567336`** (P-18-44).
- **Source:** **`main`** merge **#345** @ **`01332c81a`**.
- **Rollback:** PRE-RIP **`RIP-181126-1544-radium-desk-pre-p18-62-9665673`** or redeploy **`v4.1.91`**.
- **Evidence:** `CentralWalletReleaseGateProbeHttpTransportTest` **5/5 PASS** (focused PHPUnit only).
- **Deploy gate:** P-18-67 (Owner-authorized four-project P-18-62 rollout).

## 4.1.91 — 2026-11-18 — Wallet refund ledger concurrent idempotency (P-18-43 / P-18-44)

- **Purpose (P-18-43 / P-18-44):** When two refund-completion workers race on desk-first Central Wallet credit, the unique index `cw_ledger_business_ref_type_uq` must not surface as an unhandled duplicate; the loser must replay the existing credit for the same refund business reference.
- **Application delta:** `CentralWalletRefundLedgerCreditService::creditForRefund` catches `UniqueConstraintViolationException`, re-reads via `findExistingCredit()`, validates amount, returns `idempotent_replay: true`; MariaDB concurrent harness `RefundCompletionMysqlConcurrencyTest` (permanent regression).
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.90`** / **`c10d499a6`** (deployed 2026-11-18 P-18-41).
- **Source:** **`main`** merge **#341** @ **`910ba39fd`**; release metadata via P-18-44.
- **Rollback:** **`v4.1.90`** / **`c10d499a6`** (reverts race replay only; no schema; P-18-42 post-commit behavior unchanged).
- **Evidence:** `RefundCompletionMysqlConcurrencyTest` **3/3 PASS** (MariaDB 11.8.8 `127.0.0.1:33118`, **3×** wallet + **3×** bank); `RefundCompletionPostCommitStabilityTest` **7/7**; `CentralWalletRefundLedgerCreditServiceTest` **PASS**; PR **#341** CI **rip**/**release-rip** **SUCCESS**; Full PHPUnit **NOT RUN**.
- **Owner UAT:** Live concurrent refund completion **NOT AUTHORIZED** on production; regression is isolated MariaDB only.
- **Deploy gate:** P-18-44 (fresh backup + snapshot + pre-RIP).

## 4.1.90 — 2026-11-18 — Refund completion HTTP reliability (P-18-37)

- **Purpose (P-18-37):** Prevent refund **Complete** from returning HTTP **500** after a successful financial commit when post-commit case close, statutory workflow, and notifications exceed PHP `max_execution_time` (~35s prod on REF-67494 / refund **479**).
- **Application delta:** `RefundCompletionFollowUpJob` + `RefundCompletionFollowUpService` defer case close/holds/notifications via `afterResponse()`; idempotent **completed/closed** re-POST; refund-driven service case close uses `broadcast: false`.
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.89`** / **`41ccf222d`** (deployed 2026-11-17 P-17-65).
- **Source:** **`main`** merge **#338** @ **`ad42a57a4`** (fix **`fix/p18-37-refund-complete-postcommit`**).
- **Rollback:** **`v4.1.89`** / **`41ccf222d`** (reverts deferral; no schema).
- **Evidence:** `RefundCompletionPostCommitStabilityTest` + `RefundCompletionNotificationDecoupleTest` **14 PASS**; PR **#338** CI **rip**/**release-rip** **SUCCESS**; Full PHPUnit **NOT RUN**.
- **Owner UAT:** Refund complete redirect under slow follow-up **BLOCKED** without controlled staging/prod observation post-deploy.
- **Deploy gate:** P-18-38 / P-18-39 preflight (`RadiumDesk-P-18-38`, `RadiumDesk-P-18-39`).

## 4.1.89 — 2026-11-17 — Compact admin dashboard KPI strip (P-17-64)

- **Purpose (P-17-64):** Unified compact admin KPI cards (~56px strip height); Hardware Stuck Orders micro-badges plus accessible breakdown popover; Email Intake and To-Do aligned; support-agent KPI grid unchanged.
- **Application delta:** `.dashboard-kpi-strip--compact`, hardware stuck Blade/CSS/JS async re-bind, strip overflow for popovers.
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.88`** / **`6d0cc4008`** (deployed 2026-11-17 P-17-61).
- **Source:** **`main`** merge **#335** @ **`f45e45d28`** (feature **`feature/p17-64-kpi-compact`**).
- **Rollback:** **`v4.1.88`** / **`6d0cc4008`** (reverts compact UI; no schema).
- **Evidence:** Vitest **`hardware-stuck-summary-swr`** **4/4**; focused dashboard PHPUnit **3 suites**; Pint + `npm run build` **PASS**; PR **#335** CI **rip**/**release-rip** **PASS**; Full PHPUnit **NOT RUN**.
- **Owner UAT:** Dashboard KPI layout + hardware breakdown hover/keyboard/touch **BLOCKED** without authenticated browser session.
- **Deploy gate:** `docs/desk-p17-65-v4189-pre-deploy-gate.md`.

## 4.1.88 — 2026-11-17 — Assign modal serial Excel export (P-17-60)

- **Purpose (P-17-60):** Excel download beside **Copy All Serials** in Assign Service Reference modal; read-only export for Mantra `RDWarrantyCheckSampleSheet` (`SerialNo` column, text serials).
- **Application delta:** `RdWarrantyCheckSerialNumbersXlsxWriter`, `GET dashboard/components/batch-transaction/serial-export`, modal icon + client download handler.
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.87`** / **`72041beb9`** (deployed 2026-11-17 P-17-59).
- **Source:** **`main`** merge **#334** @ **`b1c12bc70`** (feature **`f7f311590`**).
- **Rollback:** **`v4.1.87`** / **`72041beb9`** (removes export; no schema).
- **Evidence:** PHPUnit **8/8** (writer + export feature); Vitest **3/3**; Pint + `npm run build` **PASS**; PR **#334** CI **PASS**; Full PHPUnit **NOT RUN**.
- **Owner UAT:** Mantra workbook upload **UNKNOWN** until operator test.
- **Deploy gate:** `docs/desk-p17-61-v4188-pre-deploy-gate.md`.

## 4.1.87 — 2026-11-17 — Bulk hardware document download (P-17-54 / P-17-55)

- **Purpose (P-17-54):** Hardware workspace bulk **read-only** download of persisted shipping labels, manifests, and a complete ZIP (labels + deduped manifests + `reconciliation.csv`) without Shiprocket generation or fulfilment/shipment mutation.
- **Application delta:** `HardwareShipmentBulkDownloadService`, URL allowlist fetcher, `POST hardware-fulfilments/bulk/download/*`, dashboard selection UX + reconciliation summary header.
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.86`** / **`c3d6bb969`** (deployed 2026-11-17; does **not** include PR **#332**).
- **Source:** **`main`** merge **#332** @ **`bd2c5e840`** (feature **`7e803cdb0`**).
- **Rollback:** **`v4.1.86`** / **`c3d6bb969`** (removes bulk download; no schema rollback).
- **Evidence:** P-17-55 focused PHPUnit bulk-download + hardware-shipment-documents RIP bundle; Vitest hardware selection; Pint + `npm run build` **PASS**; Full PHPUnit **NOT RUN**.
- **Owner UAT:** `docs/desk-p17-55-v4187-uat.md`.
- **Deploy gate:** `docs/desk-p17-55-v4187-pre-deploy-gate.md` — **fresh backup + snapshot BLOCKED** until post-**`bd2c5e840`** attestation (P-17-52 snapshot **459755** predates PR **#332**).

## 4.1.86 — 2026-11-17 — Package photo retirement + RBP gap recovery (P-17-40 / P-17-43)

- **Purpose (P-17-40):** Remove operator package-photo upload and both enforcement gates (user mark shipped, external dispatch) while preserving historical evidence rows, files, and audit events.
- **Purpose (P-17-43):** RBP hardware fulfilment gap monitor limit fix; Owner-gated `desk:recover-rbp-hardware-fulfilment-gaps` with Desk Cashfree authority (production data recovery already executed — deploy aligns artifact with hotpatch).
- **Application delta (P-17-40):** Remove `package_photo_pending` workspace filter/chip/actions; retire `POST` package-evidence; keep read-only `GET` package-evidence; classifier and SQL queues updated so ready-for-pickup rows without photos appear in Shipping.
- **Application delta (P-17-43):** See `docs/desk-p17-43-rbp-gap-recovery.md`.
- **Migrations:** **None**.
- **Production baseline:** **`v4.1.85`** / **`b87b10c6f`** (partial P-17-43 file rsync on prod — reconcile via deploy).
- **Source:** **`main`** merges **#328** @ **`c452967d3`**, **#329** / **#330** @ **`5dff026aa`**.
- **Rollback:** **`v4.1.85`** / **`b87b10c6f`** (restores upload workflow; does not undo P-17-43 HF rows).
- **Evidence:** P-17-46 focused PHPUnit **11+7** package/RBP cluster; `npm run build` **PASS**; Full PHPUnit **NOT RUN**.
- **Owner UAT:** `docs/desk-p17-46-v4186-uat.md`.
- **Deploy gate:** `docs/desk-p17-46-v4186-pre-deploy-gate.md` — **fresh backup BLOCKED** until attested run after current prod state.

## 4.1.85 — 2026-11-17 — Hardware dashboard performance (P-17-36 / P-17-37)

- **Purpose:** Reduce time-to-first hardware rows by deferring cold aggregate nav counts on the progressive first chunk; finish page 1 with one remainder request; idle page-2 prefetch; correct hardware KPI `kpis_only` workspace; optional `Server-Timing` on hardware rows API.
- **Application delta:** `HardwareDashboardCountsCache` presentation SWR + `RefreshHardwareDashboardNavCountsJob` (`afterResponse`, default queue, `ShouldBeUnique`); `GET /dashboard/hardware/counts`; client async/KPI updates; **no** migrations.
- **Production baseline:** **`v4.1.84`** / **`c4ed21f90`** (tag **`v4.1.84`**).
- **Source:** **`main`** merge **#325** @ **`2cd08018abab1c9fc6f779f09dae7e8210c091d8`** (implementation **`7d5da02b8`**).
- **Rollback:** **`v4.1.84`** / **`c4ed21f90`**.
- **Evidence:** Focused PHPUnit **36/36** hardware dashboard cluster @ **`2cd08018a`**; Vitest **12/12**; `npm run build` **PASS**; PR **#325** CI **PASS**; Full PHPUnit **NOT RUN**; production P95 targets **NOT VERIFIED** (pre-deploy).
- **Owner UAT:** `docs/desk-p17-37-hardware-dashboard-perf-uat.md` — **required** post-deploy; performance sign-off uses P-17-35 methodology.
- **Deploy gate:** `docs/desk-p17-37-v4185-pre-deploy-gate.md` — queue worker required for background nav-count warm.

## 4.1.84 — 2026-11-17 — POS bulk serial batch validation (P-17-31 / P-17-32)

- **Purpose:** Fix Admin POS counter **bulk serial** entry when many production-length serial numbers are pasted or typed together (e.g. ~30 units on one invoice line).
- **Application delta:** **POST** `pos.serials.match.post` with JSON body (shared `PosSerialMatchEvaluator` with existing GET match); counter textarea, **Validate and add**, and parsed/added feedback; **`parsed_count`** in API JSON. **No** migrations; **no** change to `completeSale`, payment verification, or Cashfree authority.
- **Production baseline:** **`v4.1.83`** / **`033d93b9f`**.
- **Source:** **`main`** merge **#323** @ **`18975cc25`** (implementation **`fe40bd65a`**).
- **Rollback:** **`v4.1.83`** / **`033d93b9f`**.
- **Evidence:** Focused PHPUnit **28/28** (`PosMultiSerialSelectionTest`, `PosSerializedCartMergeTest`, `PosSerialMatchEvaluatorTest`, `ReleaseSnapshotCommandTest`) @ **`18975cc25`**; PR **#323** CI **PASS**; Full PHPUnit **NOT RUN**.
- **Owner UAT:** `docs/desk-p17-32-pos-bulk-serial-uat.md` — **required** post-deploy; **BLOCKED** until isolated test serials available.

## 4.1.83 — 2026-11-17 — Single dashboard inline reference assign fast path (P-17-28 / P-17-29)

- **Purpose:** Extend P-17-25 batch defer pattern to **dashboard inline** assign (`POST orders/{order}/transaction` + `incident_id`) so HTTP does not wait for KPI strip HTML, admin notification fan-out, or driver-guide batch dispatch registration.
- **Application delta:** `assignTransactionIdWithDeferredDashboardFollowUp()`; reuses `assign_reference.batch_follow_up` outbox + `ProcessAssignReferenceBatchFollowUpJob`; `scheduleHybridKpiReconcile` in `dashboard.js`. **Synchronous statutory mint unchanged.** **No** migrations.
- **Production baseline:** **`v4.1.82`** / **`15fd092e3`** (deployed 2026-11-17).
- **Source:** **`main`** merge **#321** @ **`ec3450d30`** (implementation **`b7985751d`**).
- **Rollback:** **`v4.1.82`** / **`15fd092e3`**.
- **Evidence:** Focused PHPUnit **42/42** (OrderTransaction + AssignReferenceBatchFollowUp + QueueIntegrity + driver-guide cluster); Full PHPUnit **NOT RUN**.

## 4.1.82 — 2026-11-17 — Fast batch reference assignment (P-17-25 / P-17-26 / P-17-27)

- **Purpose:** Batch workspace reference assignment fast HTTP response with durable customer/admin follow-up via outbox (merged **#319**, **#320**); deployed from release metadata **`15fd092e3`** atop **`3230a3596`**.
- **Note:** Production **`v4.1.82`** is live; this entry documents the deployed release. **`main`** CHANGELOG was not updated until **4.1.83** metadata.

## 4.1.81 — 2026-11-17 — Dashboard optimization (P-17-20 / P-17-21 / P-17-22)

- **Purpose:** Ship dashboard performance UX: Hardware Stuck Orders KPI stale-while-revalidate; hardware workspace progressive rows + page cache; optimistic inline service reference saves; debounced global search.
- **Application delta:** Stuck KPI snapshot store/job/Ably; hardware row chunks + client cache; `inline-service-reference-optimistic.js`; universal search debounce. **No** migrations; **no** payment, Cashfree, fulfilment or order lifecycle changes.
- **Merge SHAs:** P-17-20 **`0aae38e2f`** (#316), P-17-21 **`b5df26fca`** (#317), P-17-22 **`bbd500140`** (#318); release tree **`bbd500140`**.
- **Rollback:** **`v4.1.80`** / **`d52b56afd`**.

## 4.1.80 — 2026-11-17 — ELIMO GPS + SAMPANN Economy hardware SKU maps (P-17-17 / P-17-18)

- **Purpose:** Ship Owner-approved `radiumbox_com` channel SKU map configuration for Box **`model_id` 1622** (`RBPELIMGPS` → `RBELIMOGPS`) and **1505** (`PBPSAMECO1` → `RBBPSE1100`) per PR **#312** / merge **`fc9e49038`**.
- **Application delta:** `config/hardware_fulfilment.php` only. **No** migrations, payment, Cashfree, or flag changes.
- **Production data:** `desk:seed-radiumbox-hardware-sku-maps --apply` is **separate** Owner approval (P-17-18 stops at `--dry-run`).
- **Rollback:** **`v4.1.79`** / **`c813c2f74`**; remove map rows from DB only if separately authorized after apply.
- **Runbook:** `docs/runbooks/product-sku-mapping.md`.

## 4.1.79 — 2026-11-17 — Morpho production deploy release (P-17-11)

- **Purpose:** Production deployment candidate for the merged Morpho browser workflow (PR **#302**, **#303**, **#304**, governance **#305**). Ships no new application logic beyond **`v4.1.78`** tree **`9d3d21107`** + documentation; enables Owner Desk validation after **separate** post-deploy flag activation.
- **Deploy authorization:** Owner **P-17-11** — deploy after pre-flight snapshot **`459755`**, backup **`20261117T034121Z`**, pre-RIP **`RIP-171126-0913-radium-desk-pre-p17-11-morpho-v4179-da7081c`**.
- **Post-deploy activation (not automatic):** Set **`DASHBOARD_OEM_HANDOFF_MORPHO_CAPTURE=true`** only after deploy smoke; keep **`MORPHO_OTBS_LIVE_ENABLED=false`**.
- **Rollback:** **`v4.1.77`** / **`da7081cf8`** + Morpho capture flag off.
- **Evidence:** Extension Vitest **61/61**; Desk OEM Vitest **42/42**; `DashboardOemHandoffSessionJourneyTest` **10/10**; Morpho PHPUnit focus **30/30**. Full PHPUnit **NOT RUN**. Live portal E2E **deferred to Owner** on prod after activation.
- **Plan:** `docs/desk-p17-11-morpho-production-deploy-plan.md`.

## 4.1.78 — 2026-11-17 — Morpho inline AW prefill (flag-default off) + Mantra CAPTCHA assist (P-17-05 / P-17-07)

- **Purpose:** Ship already-merged Morpho Desk path: `already_whitelisted` + `fields.expiry_date` → shared REF inline **`AW-DD-MM-YYYY`** prefill with **Asia/Kolkata +3 calendar-day** eligibility (same rules as Mantra P-17-03). Include OEM extension **v0.3.11** Mantra operator assistance (CAPTCHA focus/highlight; **no** CAPTCHA solve/submit).
- **Source (release tag target):** Annotated tag **`v4.1.78`** on application tree **`9d3d211075191a081dd16118ef709083490a8957`** — merges **PR [#302](https://github.com/radium-foundation/radium-desk/pull/302)** (Morpho inline, **`aecee3842`**) and **PR [#303](https://github.com/radium-foundation/radium-desk/pull/303)** (extension **`9b041e7eb`**). Prior release baseline **`v4.1.77`** / **`da7081cf8`**.
- **Feature flags (defaults unchanged):** `DASHBOARD_OEM_HANDOFF_MORPHO_CAPTURE` **false**; `MORPHO_OTBS_LIVE_ENABLED` **false**. **This release does not authorize production deploy, Morpho activation, or live OTBS HTTP.**
- **Application delta:** Dashboard JavaScript + docs + internal extension sources. **No** PHP/schema/migration changes in PR #302/#303. **No** payment, Cashfree, or customer-data changes.
- **Focused evidence (P-17-07):** Desk OEM Vitest **42/42** exit **0**; extension Vitest **61/61** exit **0**. Full PHPUnit **NOT RUN**. Live Morpho portal E2E **NOT RUN**. Staging **NOT AVAILABLE**.
- **Deploy:** **STOP** at deploy gate until separate Owner authorization (existing prod may remain **`v4.1.77`**).

## 4.1.77 — 2026-11-17 — Automatic AW Service Reference formatting and expiry eligibility (P-17-03)

- **Purpose:** After Mantra capture, format **`rd_expiry_date`** as **`AW-DD-MM-YYYY`** in the existing REF Service Reference input when expiry is at least **three calendar days** after today (**Asia/Kolkata**). Reject nearer or past dates with a concise warning; no auto-save.
- **Source (release tag target):** Annotated tag **`v4.1.77`** on application merge **`da7081cf8c17b2070a382e69de0c9aaebe201708`** — merge **PR [#300](https://github.com/radium-foundation/radium-desk/pull/300)** (**2026-11-17**). Feature **`35111bf5c`**.
- **Application delta:** Dashboard JavaScript only. **No** PHP/schema/migration changes. **No** payment, Cashfree, or feature-flag changes.
- **Focused evidence:** Vitest OEM bundle **35/35** exit **0**. GitHub **rip** + **release-rip** **SUCCESS** on PR **#300**. Full PHPUnit **NOT RUN**. Protected-journey E2E **NOT RUN**.
- **Production deploy:** Owner-authorized under **P-17-04** (separate from merge/tag).

## 4.1.76 — 2026-11-17 — Mantra RD expiry prefill in Service Reference input (P-17-01)

- **Purpose:** After Mantra OEM capture, prefill the existing REF **Service Reference** text input with **`rd_expiry_date`** as `d/m/Y` (caret at 0 for `AW- ` prefix). Remove separate date picker. **Does not authorize production deploy.**
- **Application delta:** Dashboard JavaScript + blade/CSS only. **No** PHP/schema changes.

## 4.1.75 — Unreleased — OEM RD expiry in REF inline workflow (P-16-53)

- **Purpose:** Remove the serial-column OEM administrator completion panel (table layout regression). Prefill **Mantra RD Expiry Date** (`rd_expiry_date`) in the existing **REF.** inline service-reference editor; single tick calls unchanged **`complete-assignment`** (P-16-51). **Does not authorize production deploy.**
- **Application delta:** Dashboard JavaScript + REF column blade/CSS only. **No** PHP/service/schema changes. **No** payment, Cashfree, fulfilment, or feature-flag changes.
- **Focused evidence:** Vitest `dashboard-oem-warranty-handoff.test.js` **10/10**, `dashboard-oem-rd-expiry-prefill.test.js` **6/6** (exit **0**). PHPUnit unchanged — reuse P-16-51 complete-assignment tests. Full PHPUnit **NOT RUN**. Live browser E2E **NOT RUN**.

## 4.1.74 — Unreleased — OEM administrator completion workflow (P-16-51)

- **Purpose:** Replace dashboard **Confirm result** / **Reject result** OEM review controls with administrator-entered **Service Reference Number** and **RD subscription Expiry Date**, single save action, and atomic case closure via existing **`OrderTransactionService::assignTransactionId`**. OEM capture remains informational evidence only. **Does not authorize production deploy.**
- **Application delta:** `POST .../complete-assignment`; `OemHandoffAdministratorCompletionService`; dashboard OEM panel JavaScript; confirm/reject API routes retained but no longer exposed in the primary dashboard workflow. **No** migrations. **No** payment, Cashfree, fulfilment, or feature-flag changes.
- **Focused evidence:** Targeted PHPUnit on complete-assignment journey; Vitest `dashboard-oem-warranty-handoff.test.js`. Full PHPUnit **NOT RUN**. Live browser E2E **NOT RUN**.

## 4.1.73 — Unreleased — OEM handoff status bridge + phase timeout diagnostics (P-16-50)

- **Purpose:** Diagnose “no Mantra tab” + generic timeout when **zero** OEM sessions are persisted — extend `HANDOFF_STATUS` `postMessage` to the Desk page bundle and split timeout codes (`timeout-awaiting-session` vs `timeout-awaiting-extension`). **Does not authorize production deploy.**
- **Operator prerequisite unchanged:** extension **v0.3.9+** and hard-refresh remain mandatory for session handoff.

## 4.1.72 — 2026-11-16 — OEM session handoff phased timeouts (P-16-48 / PR #294)

- **Purpose:** Fix false **“OEM handoff timed out”** when Mantra session **`POST`** and extension tab open together exceed the legacy single **12s** watchdog; add **`RADESK_OEM_HANDOFF_SESSION_PENDING`** so the content script re-arms per phase. **Does not authorize deploy, production flags, or migrations.**
- **Production baseline (pre-deploy):** KVM **`v4.1.71`** / **`71ff0e6fb`**. **Application merge:** PR **#294** @ **`a3a8b095fee1af9d5a70f1c8a1ffa3a527f7e1b5`**; feature **`896df529d9fb05efbe1d15d83a7675a7a09c64ba`**.
- **Application delta:** `dashboard-oem-warranty-handoff.js` posts **`SESSION_PENDING`** before authenticated session creation; extension **`desk-handoff.js`** uses per-phase **12s** timers (re-arm on **`SESSION_PENDING`** and **`SESSION_READY`**). Internal OEM extension **`v0.3.9`** (`radium-desk-v0.3.9.zip`, SHA **`d7b2f51ad9b5df1d5b8ac07cfc01563efc5aba6ef2347021d0781471acbadc73`**) with Desk **4.1.72+**; **v0.3.8** remains minimum for isolated-world bridge (**4.1.71**). Manual Mantra CAPTCHA/Check unchanged. **No** payment, Cashfree, or migration changes.
- **Focused evidence:** Extension vitest **56** pass; `dashboard-oem-warranty-handoff.test.js` **8** pass; GitHub **rip** + **release-rip** **SUCCESS** on PR branch. **Live browser E2E NOT RUN.**

## 4.1.71 — 2026-11-16 — Mantra OEM handoff isolated-world bridge (P-16-43 / PR #292)

- **Purpose:** Release **PR [#292](https://github.com/radium-foundation/radium-desk/pull/292)** — fix session-mode Mantra OEM handoff **timeouts** when **`DASHBOARD_OEM_HANDOFF_ENABLED`** and **`DASHBOARD_OEM_HANDOFF_MANTRA_CAPTURE`** are on. Desk page bundle and extension content script live in separate Chrome **isolated worlds**; **`document` CustomEvents** did not coordinate session creation with extension **`chrome.runtime.sendMessage`**. **This entry does not authorize deployment, production flag changes, queue restart, or migrations.**
- **Production baseline (pre-deploy):** KVM **`v4.1.70`** / **`2b6746f62`** (post–P-16-40 deploy). **`main`** application merge **PR [#292](https://github.com/radium-foundation/radium-desk/pull/292)** @ **`f3dd931ecd195d384b8aeda0580f1de3cc6d1fb2`** (**2026-11-16**). Feature commit **`59890eb418ae26136e5e0bfdd8f8e48f604d13c7`**.
- **Application delta:** Validated **`window.postMessage`** bridge (`RADESK_OEM_HANDOFF_*`) between **`dashboard-oem-warranty-handoff.js`** and extension **`desk-handoff.js`**; **origin/source** checks preserved; authenticated session POST + **CSRF** unchanged; **handoff_token** correlation on draft unchanged. **Manual Mantra CAPTCHA and Check** remain operator-only — **no** automation. Internal OEM extension **`v0.3.8`** (`radium-desk-v0.3.8.zip`, SHA **`61a8451cdfc14592dd7444f9bd29d1b2bf5f2be0c012349975b43ac8d6bd032a`**) required for corrected browser workflow; **v0.3.7** insufficient for session mode. **No** database migrations. **No** Cashfree, payment authority, Central Wallet, or statutory path changes.
- **Feature flags (unchanged by this release metadata):** Production may already have Mantra session/capture **enabled** (P-16-42); **`DASHBOARD_OEM_HANDOFF_MORPHO_CAPTURE`**, **`EXPIRY_PERSIST`**, **`SERVICE_REFERENCE_SUGGEST`**, and **`PRUNE`** remain **false** unless separately authorized.
- **Focused evidence (reused):** Extension vitest **53** pass; **`dashboard-oem-warranty-handoff.test.js`** **8** pass on PR **#292**. GitHub **rip** + **release-rip** **SUCCESS** on **`f3dd931ec`**. Full PHPUnit **NOT RUN** for this metadata prompt. **`known-good` Mantra E2E NOT claimed.**
- **Deployment prerequisites (Owner, separate authorization):** Fresh encrypted DB backup; Hostinger snapshot validity; pre-deploy RIP on live **`release.json`** **`2b6746f62`**; annotated tag **`v4.1.71`** on verified **`main`** tip; **`DEPLOY_RUN_MIGRATIONS=0`**; redistribute extension **v0.3.8** to operator workstations; post-deploy RIP + browser evidence (session POST **&lt; 1s**, Mantra tab opens). **Merge and tag are not deployment.**
- **Rollback target (application):** **`v4.1.70`** / **`2b6746f62`** redeploy; extension **v0.3.7** or **v0.3.4** for legacy prefill-only if flags disabled. **No** DB rollback for this release.
- **Validation:** Prompts **RadiumDesk-P-16-43**, **P-16-44**, **P-16-45** (metadata). **Not** `deployed` / `smoke-verified` / `known-good`.

## 4.1.70 — 2026-11-16 — OEM expiry-based Service Reference suggestions (`AW-DD-MM-YY-NN`) (P-16-34 / PR #287)

- **Purpose:** Release **PR [#287](https://github.com/radium-foundation/radium-desk/pull/287)** — after OEM warranty handoff **confirm**, when enabled, generate an **advisory** Service Reference suggestion in canonical form **`AW-DD-MM-YY-NN`** from the confirmed RD subscription expiry (day/month/year + per-expiry-day sequence). **Administrators must still assign** the Service Reference through the existing **`OrderTransactionService::assignTransactionId`** flow; suggestion generation does **not** auto-assign or replace assignment gates, audit history, or downstream side effects. **This entry does not authorize deployment, production migration, feature-flag activation, or payment operations.**
- **Production baseline (pre-deploy):** KVM **`v4.1.69`** / **`50d43ada1`**. **`main`** before merge @ **`7be00f164ee5833b90d062d5d75c9aceb9b5c164`** (includes P-16-31 OEM expiry persistence merge **#285** and ledger **#286**).
- **Source (release tag target):** Annotated tag **`v4.1.70`** on **`main`** with this CHANGELOG row. **Application merge:** **`0fe4a964cf890242cd0b5efc934ab770eaf02054`** — merge **PR [#287](https://github.com/radium-foundation/radium-desk/pull/287)** into **`main`** (**2026-11-16**). **PR branch head:** **`8f09765a7a037ed3ecafc3f825d99a3199e6d1ab`**. Deploy bundle ancestry **`50d43ada1`..`0fe4a964`** is **P-16-34 application only** (OEM suggestion stack on post–**4.1.69** metadata).
- **Application delta (OEM handoff, advisory only):** `RdExpiryServiceReferenceFormatter` and concurrency-safe `RdExpiryServiceReferenceSequenceAllocator` (`rd_expiry_service_reference_sequences`, row lock + deadlock retry); `OemHandoffServiceReferenceSuggestionService` on OEM confirm; dashboard prefill presenter and OEM handoff JavaScript; audit event **`service_reference.suggestion_generated`**. Optional P-16-31 expiry persistence tables/columns ship in the same merge ancestry but remain inactive while **`DASHBOARD_OEM_HANDOFF_EXPIRY_PERSIST`** is **false**. **No** edits to Cashfree webhook processors, payment authority contracts, Central Wallet execution, statutory mint, or RadiumBox payment confirmation paths in **`7be00f164..0fe4a964`** application range.
- **Feature flags (Owner decision — remain OFF for this release metadata):** `DASHBOARD_OEM_HANDOFF_SERVICE_REFERENCE_SUGGEST` (**`service_reference_suggestion_enabled`**) default **false**; `DASHBOARD_OEM_HANDOFF_EXPIRY_PERSIST` (**`expiry_persist_enabled`**) default **false**; core OEM handoff flags unchanged (**`DASHBOARD_OEM_HANDOFF_ENABLED`**, capture flags **false**). Enabling suggestions requires separate Owner authorization after deploy.
- **Migrations (deploy planning, not automatic):** Six additive OEM-related migrations in ancestry (**`2026_11_13_230000`**, **`2026_11_16_100000`**, **`2026_11_16_120000`**, **`2026_11_16_120001`**, **`2026_11_16_130000`**, **`2026_11_16_130001`**). Production may still show only **`2026_11_13_230000`** **Pending** until code **≥ `0fe4a964`** is deployed; apply with **`DEPLOY_RUN_MIGRATIONS=1`** only immediately before Owner-authorized deploy. Rollback of application code to **`v4.1.69`** does **not** require DB restore (P-16-35).
- **PHPUnit / focused evidence (existing, reused where SHA/scope match):** **P-16-34** focused bundle (formatter, suggestion feature, MariaDB parallel allocation probe, config defaults, order-transaction serial gates) **PASSED** on PR branch; **P-16-36** reuse on **`0fe4a964`** worktree (**26** tests, exit **0**). **Full PHPUnit NOT RUN** per policy. **Owner restore-drill exception** — recovery **not known-good**.
- **Deployment prerequisites (Owner, separate authorization):** Fresh encrypted DB backup with attested **`backup_id`**; pre-deploy RIP on live **`storage/app/private/release.json`** `build` (**`50d43ada1`** baseline); annotated tag **`v4.1.70`** after Owner approves this CHANGELOG on **`main`**; **`deskd`** only after P-16-36/P-16-37 gates and final deployment approval. **Merge and tag are not deployment.**
- **Rollback target (application):** **`v4.1.69`** / **`50d43ada1`** via git redeploy or verified post–v4.1.69 RIP; disable OEM suggestion/expiry flags if set; **no** DB import for routine app rollback.
- **Validation (scoped, existing evidence only):** GitHub **rip** + **release-rip** **SUCCESS** on merge **`0fe4a964`** (PR **#287**). **Not** `deployed` / `smoke-verified` / `known-good`. Prompts **RadiumDesk-P-16-34**, **P-16-35**, **P-16-36**, **P-16-37** (metadata).

## 4.1.69 — 2026-11-16 — Assignment ownership, inquiry commerce, hardware unpaid gates, and P-15-30 regression (P-15-37 / PR #277)

- **Purpose:** Release **PR [#277](https://github.com/radium-foundation/radium-desk/pull/277)** — remediate **P-15-30** full-suite failures for agent/admin assignment ownership, Customer 360 inquiry-only commerce actions, operations dashboard KPI routing, unpaid hardware fulfilment ingest gates, RBP channel concurrency, and permanent regression protection (**P-15-37**, **P-16-01**, **P-16-02**). **This entry does not authorize deployment, production data changes, payment capture, or migrations.**
- **Production baseline (pre-deploy):** KVM **`v4.1.67`** / **`02cae82ac`**. **`main`** before merge @ **`3f5805637879feba7a33f963c95e8106b9eb3467`** (includes **4.1.68** metadata and P-15-22–P-15-29 ledger/docs commits not in PR branch).
- **Source (release tag target):** Annotated tag **`v4.1.69`** on **`main`** with this CHANGELOG row. **Application merge:** **`509954f0a9c9d90e521aa19833787748d10c5d37`** — merge **PR [#277](https://github.com/radium-foundation/radium-desk/pull/277)** into **`main`** (**2026-11-16**). **PR branch head** at merge integration: **`a82c2c3b191042d51893a2fbaef7f4de46e4ed94`** (includes **`merge(main)`** + **`4.1.69`** docs). **Pre-merge `main` tip:** **`3f5805637879feba7a33f963c95e8106b9eb3467`**. Deploy bundle ancestry **`02cae82ac`..`509954f0a`** includes unreleased **4.1.68** application on **`main`** plus **4.1.69** (PR #277).
- **Application delta (service/UI, no payment processor changes):** Manual reassignment to the same assignee upgrades **Auto → Manual** origin; protected **Manual** same-assignee reassign is a true no-op (no duplicate audits/notifications); Customer 360 inquiry orders hide buy actions via **`InquiryCommercialPurchaseActionPolicy`**; unpaid commerce/RBP channel ingest does not open **`hardware_fulfilments`**; operations dashboard section bundles/KPI deep-link parameters; assignment eligibility memo invalidation; **`JulyLeaveReconcileCommand`** test scheduling alignment. **No new migration files** in PR delta. **No** edits to Cashfree webhook processors, payment authority contracts, Central Wallet execution, statutory mint, or RadiumBox payment confirmation application paths in **`origin/main...PR`** range.
- **Payment architecture (invariants):** Desk remains sole payment-state authority; Cashfree remains the gateway; channel **`payment_status` alone is not proof of verified payment** — hardware fulfilment and commerce tests reinforce paid vs unpaid gates only; **no** weakening of Cashfree-verified payment requirements.
- **PHPUnit full suite (reused evidence, documented exception):** Owner **P-16-02** @ **`a115ae139a6140d58e25c7285f4b1859236d1b59`** — **P1010_RESULT=PASSED**, child exit **0**, **8298** tests, JUnit **failures=0 errors=0 skipped=39**, **2026-11-16 10:45:18→12:37:38 +0530** (~112m); artifacts **`.worktrees/p16-01-p1544-resolve/.artifacts/p16-02-full-suite/20261116T104518+0530/`** (**preserved**). **`git diff a115ae139..509954f0a -- app/`** is **empty** (**VERIFIED**). Per **`docs/RADIUMWEBSITES_TESTING_AND_VALIDATION_POLICY.md`** §13 *reuse verified baseline evidence* with §10 documented exception; **Owner restore-drill exception** (**P-16-15**) — recovery **not known-good**. Full suite **not** re-executed on post-merge **`main`**.
- **Focused / MariaDB evidence:** **`#[Group('permanent_regression')]`** bundle per **`docs/desk-p16-02-permanent-regression-invariants.md`**; **P-16-03** disposable MariaDB **11.8.8** @ **`127.0.0.1:33118`** concurrency ceremonies (**VERIFIED** on PR branch before suite). **`npm run build`** green on PR branch during **P-16-02** prep.
- **Migrations (deploy planning, not PR scope):** PR introduces **no** schema changes. Production may still have **`2026_11_13_230000_create_dashboard_oem_handoff_sessions_table`** **Pending** from **4.1.67** stack — apply only with **`DEPLOY_RUN_MIGRATIONS=1`** immediately before Owner-authorized deploy; flags **`DASHBOARD_OEM_HANDOFF_*`** default **false** so default deploy does not require this table for core agent/admin journeys in this release.
- **Deployment prerequisites (Owner, separate authorization):** Fresh encrypted DB backup with attested **`backup_id`**; demonstrated DB restorability **not claimed here**; pre-deploy RIP on live **`storage/app/private/release.json`** `build`; annotated tag **`v4.1.69`** only after Owner approves merge **and** this CHANGELOG row on **`main`**; **`deskd`** only after all gates. **Merge is not deployment.**
- **Rollback target (application):** **`v4.1.67`** / **`02cae82ac`** via git redeploy; **no** PR migration to reverse. If OEM migration was applied separately, Owner plans table retention/drop outside this PR.
- **Validation (scoped, existing evidence only):** GitHub **rip** + **release-rip** **SUCCESS** on merge **`509954f0a`** and metadata tip on **`main`** (**2026-11-16**). **No** formal PR review recorded. **Not** `deployed` / `smoke-verified` / `known-good`. Prompts **RadiumDesk-P-15-37** through **P-16-16** (metadata).

## 4.1.68 — 2026-11-15 — Operations Ready queue, spoke lookup transport, and PHPUnit preflight (P-15-09 / P-15-19)
- **Purpose:** Release **PR [#268](https://github.com/radium-foundation/radium-desk/pull/268)** (**P-15-09**) and **PR [#270](https://github.com/radium-foundation/radium-desk/pull/270)** (**P-15-19**) — remediate **P-15-07** Pass B focused validation failures for Admin Ready visibility, scheduled appointment dual membership, manual support identity republish, and related operator-queue classification; bound pathological PHPUnit hangs; and use subprocess **`curl`** for unfaked spoke order lookup GETs within configured connect/total timeouts while preserving **`Http::fake()`** contracts.
- **Production baseline (pre-deploy):** **`v4.1.67`** / **`02cae82ac`**. **This entry does not authorize deployment, production data changes, or payment operations.**
- **Source (release tag target):** Merge commit **`08363558d1397dce7356a34485c3c6e6fdc60443`** on **`main`** — **Owner-approved v4.1.68 application source** (**P-15-29**). Ancestry includes **P-15-09** merge **`e75dba5a2d6c147e4730306286a8cab429f7917c`** (application **`e1f9d7e9de78ab00e7e09a459cf3ade4f13085fb`**) and **P-15-19** merge **`55ed661e0f92e3560453a5b1d823724e56c5ecc5`** (application **`9d20cbc2d9d51745cfcf188c92f358408ab7e5a1`**). **`main`** commits after **`08363558d`** through **`a183ad074`** (P-15-22–P-15-27 ledger, backup docs, test-harness only) are **not** part of this application source SHA. Annotated tag **`v4.1.68`** must reference **`08363558d`** when Owner authorizes tagging.
- **Application delta:** Service-layer operations queue and identity lifecycle (**P-15-09**); **`SpokeOrderClient`** outbound lookup transport for production paths uses executable **`curl`** via **`proc_open`** when the HTTP client is not faked (**P-15-19**); PHPUnit preflight, per-method test budgets, and P1010 wall-cap tooling (**P-15-19**, test/dev entry points only). **No new migrations**; **no** changes to payment authority, Cashfree signature verification, webhook idempotency rules, wallet ledger execution, statutory mint, or production financial execution paths beyond spoke HTTP lookup behavior above.
- **Admin Ready / manual support:** Record manual identity republish before eligibility re-evaluation; preserve manual support ownership when validation succeeds; invalidate assignment validation and automation status request caches on serial/model identity change; treat identity-resolved orders as non–waiting-customer for queue classification when automation status was memoized earlier in the same request.
- **Appointments:** Ready-eligible **Scheduled** cases mirror into the Admin Ready overlay (dual membership) without blocking legitimate Ready promotion.
- **Tests (focused, existing evidence only):** **P-15-09:** `AdminReadyIdentityRepublishTest` **29/29**, `AppointmentDoesNotBlockReadyPromotionTest` **8/8**, `CashfreeHistoricalRecoveryCommandTest` **6/6** (test enables `cashfree.deferred_dashboard_broadcast_enabled` to match recovery contract), `Customer360DrawerTest` fragment assertion aligned to current `c360-ops-header` markup. **P-15-19:** DeskFirst wallet/reservation regression bundle and spoke lookup timeout tests per ledger **RadiumDesk-P-15-19**; **P-15-20** disposable MariaDB ceremony **5/5** on isolated host/port. **P-15-26 / P-15-27:** spoke transport review and loopback test-harness stabilization on **`main`** after **`08363558d`** (test-only). **Full PHPUnit NOT RUN** for this release source — separate Owner gate required.
- **Assets:** Standard KVM deploy expects **`npm run build`** before `deskd` when UI assets are included in the deploy bundle (per existing release workflow).
- **Deployment prerequisites (Owner, separate authorization):** Fresh encrypted DB backup on current live build with attested `backup_id`; pre-deploy RIP matching live `release.json` `build`; demonstrated DB restorability **not claimed by this entry**; tag **`v4.1.68`** only after Owner approval; `deskd` only after all release gates.
- **Rollback target (application):** **`v4.1.67`** / **`02cae82ac`**. Git redeploy rollback does not require schema rollback for this release.
- **Validation (scoped, existing evidence only):** GitHub **rip** + **release-rip** **SUCCESS** on **`e75dba5a2`**, PR head **`e1f9d7e9d`**, and **P-15-19** merge **`55ed661e0`** (per **P-15-19** / **P-15-21** evidence). **Not** `deployed` / `smoke-verified` / `known-good`. Prompts **RadiumDesk-P-15-09**, **P-15-12**, **P-15-19**, **P-15-29** (metadata only).

## 4.1.67 — 2026-11-14 — Full mainline (OEM handoff + Hostinger deploy gates + RBP2138 recovery)

- **Purpose:** Single production release candidate from live **`v4.1.65`** to **`main`** @ **`ecc98a9d590ff6fa6aa1863c8416fc97a3254a17`** — **44 commits** (`5475d8a6..ecc98a9d5`, assessed **P-14-69**). Combines the unreleased **4.1.66** OEM dashboard stack, Hostinger snapshot / deploy-gate tooling (**PR #258, #259, #260**), and Owner-gated **RBP2138** existing-commerce hardware fulfilment recovery (**PR #262**).
- **Production baseline (pre-deploy):** **`v4.1.65`** / **`5475d8a6`**. **This entry does not authorize deployment, production recovery, serial allocation, invoice generation, dispatch, or payment operations.**
- **Explicit out of scope in application delta (`5475d8a6..ecc98a9d5`):** **No** changes under payment authority, Central Wallet, statutory invoice mint/issue, POS checkout, or RadiumBox payment/outbox application code; **`composer.json` / `composer.lock` unchanged** in range.
- **OEM / Morpho / Mantra (included from v4.1.66 stack, PR #255–#257 @ `73f849f7`):** Mock-only Morpho OTBS adapter (`UnavailableLiveMorphoTransport`), dashboard OEM warranty handoff UI + MV3 extension sources under `tools/oem-warranty-extension` (not a browser-store distribution), Mantra draft return with recovery and opt-in session pruning. **Feature flags default false:** `DASHBOARD_OEM_HANDOFF_ENABLED`, `DASHBOARD_OEM_HANDOFF_MANTRA_CAPTURE`, `DASHBOARD_OEM_HANDOFF_PRUNE_ENABLED` (`config/dashboard_oem_handoff.php`).
- **Hostinger / deploy tooling (PR #258, #259, #260):** Read-only VPS preflight (`tools/lib/hostinger_vps_preflight.py`), verify-only and fail-closed snapshot gate hooks in `deploy-kvm.sh` (optional when env gates enabled), RIP Hostinger recovery manifest validation. **Does not** create production snapshots or mutate VPS unless an operator runs approved tooling — **not** part of default `deskd` side effects beyond configured gates.
- **Hardware — RBP2138 (PR #262):** Owner allowlist profile **RBP2138** / **CO-022155**; `desk:authorize-existing-commerce-fulfilment`; isolated existing-commerce ingest path; runbook `docs/p14-59-rbp2138-hardware-fulfilment-recovery-runbook.md`. **Fail-closed RBP** channel classification preserved. **`desk:authorize-existing-commerce-fulfilment` and `desk:fulfil-hardware` recovery steps do not run during deployment** — require separate Owner authorization after deploy smoke.
- **Migrations:** **`2026_11_13_230000_create_dashboard_oem_handoff_sessions_table.php`** (`dashboard_oem_handoff_sessions`) — **optional**; requires **`DEPLOY_RUN_MIGRATIONS=1`** immediately before Owner-authorized deploy (default deploy **skips** migrations). **RBP2138 recovery adds no migration files** (uses existing `hardware_recovered_fulfilment_authorizations`).
- **Roles / seeders:** Default deploy **skips** `RolePermissionSeeder` unless **`DEPLOY_RUN_ROLE_PERMISSION_SEED=1`**.
- **Assets:** Dashboard OEM JavaScript/CSS changes require a **local Vite build** before `deskd` (standard KVM deploy).
- **Deployment prerequisites (Owner, separate authorization):** Fresh encrypted DB backup on **current** live build with Owner-attested `backup_id`; **demonstrated DB restorability** (isolated rehearsal) **not claimed by this entry**; pre-deploy RIP on live `release.json` `build`; Hostinger snapshot tier when `HOSTINGER_SNAPSHOT_GATE` (or successor) is enabled; annotated tag **`v4.1.67`** on commit matching this changelog; post-deploy smoke (`/up`, `release.json`, command registration) **not** claimed here.
- **Rollback target (application):** **`v4.1.65`** / **`5475d8a6`**. If OEM migration was applied, Owner must decide whether to retain or drop `dashboard_oem_handoff_sessions`. If RBP recovery artisan steps were executed, rollback requires operational/DB planning beyond git redeploy.
- **Source (release tag target):** Full **`main`** through merge **#262** @ **`ecc98a9d590ff6fa6aa1863c8416fc97a3254a17`** — includes OEM **#255–#257** (`73f849f7` stack), Hostinger **#258–#260**, and RBP recovery **#262**. Prior tag **`v4.1.66`** (`28e33f8d`) is an ancestor but **not** deployed to production as of **P-14-68** evidence.
- **Validation (scoped, existing evidence only):** OEM PHPUnit + extension vitest per **4.1.66** notes; Hostinger/RIP script unit tests + GitHub **Release RIP** / **Availability sync RIP** **SUCCESS** on `ecc98a9d5`; RBP2138 focused hardware battery **41/41** (**P-14-65**). Full PHPUnit (**P-14-29**) **NOT RUN** / **BLOCKED** on environment. Backup decrypt/restore drill for pre-deploy backup ID **NOT RUN**. **Not** `deployed` / `smoke-verified` / `known-good`.

## 4.1.66 — 2026-11-14 — Dashboard OEM warranty handoff (Morpho + Mantra, flags default off)

- **Purpose:** OEM warranty handoff for service-case serials on the hardware dashboard: Morpho OTBS adapter foundation (mock-only transport), dashboard trigger UI + desk bridge, MV3 extension sources under `tools/oem-warranty-extension` (not a distribution release), and Mantra session draft return with recovery and opt-in retention pruning.
- **Production baseline (pre-deploy):** **`v4.1.65`** / **`5475d8a6`**. **Does not authorize deployment by itself.**
- **Merged stack:** PR **#255** (`42437fbd`), **#256** (`f9e7d80f`), **#257** (`73f849f7`) — application source commit **`73f849f74f61f2279d97fcbac43ebfe92d4e82da`**.
- **Feature flags (defaults):** `DASHBOARD_OEM_HANDOFF_ENABLED`, `DASHBOARD_OEM_HANDOFF_MANTRA_CAPTURE`, and `DASHBOARD_OEM_HANDOFF_PRUNE_ENABLED` default **false** (`config/dashboard_oem_handoff.php`). Live Morpho HTTP remains disabled (`UnavailableLiveMorphoTransport`).
- **Migration:** **`2026_11_13_230000_create_dashboard_oem_handoff_sessions_table.php`** creates `dashboard_oem_handoff_sessions`. Requires **`DEPLOY_RUN_MIGRATIONS=1`** immediately before an Owner-authorized deploy; default deploy entry points do **not** run migrations.
- **API / routes:** Authenticated dashboard OEM handoff session start, draft submit/review, and recover endpoints (JSON error contract on handoff paths). No wallet, refund, or payment path changes in this delta.
- **Console:** `dashboard-oem-handoff:prune-sessions` scheduled only when `prune_enabled` is true.
- **Deployment prerequisites (Owner, separate authorization):** Fresh encrypted DB backup on **current** live build, **demonstrated DB restorability** (isolated rehearsal — not claimed by this entry), verified pre-deploy RIP on live `release.json` `build`, scoped OEM + wallet regressions, then KVM deploy from annotated tag **`v4.1.66`** with migrations only when explicitly enabled. Post-deploy RIP and smoke are **not** claimed here.
- **Rollback target (application):** **`v4.1.65`** / **`5475d8a6`**. After migration, rollback planning must include whether to retain or drop `dashboard_oem_handoff_sessions` under Owner direction.
- **Source (application):** **`main`** ancestry through **`73f849f7`**. Release tag **`v4.1.66`** is on the CHANGELOG metadata commit (deploy guard requires HEAD === latest semver tag with matching `## 4.1.66` entry).
- **Validation (scoped, P-13-97–101 / P-14-03):** OEM-focused PHPUnit (**35** tests), extension vitest (**22** tests), CI Release RIP on merge commit **SUCCESS**. Full PHPUnit, wallet/Central Wallet journey regressions, production smoke, decrypt/restore drill **NOT RUN** — **not** `deployed` / `smoke-verified` / `known-good`.

## 4.1.65 — 2026-11-13 — Operations workspace + CA monthly refund reporting (P-13-60)

- **Purpose:** Release mainline since **`v4.1.64`**: WS-10 operations/hardware dashboard reliability, channel-ingest replay correctness, support and customer-waiting fixes, POS UPI statutory snapshot fields, statutory PDF rendering, and CA monthly report selection for refund-driven credit notes with cancellation initiation eligibility.
- **Production baseline (pre-deploy):** Owner must record live `release.json` before deploy. **Not verified in P-13-60.**
- **Statutory / finance (CA monthly):** `CaMonthlyReportCancellationReportingScope` selects credit notes by real `statutory_invoices.issued_at` in the report period. Eligible rows require cancellation initiation on or after **`2026-09-07`** (inclusive), from succeeded refund statutory adjustment refund `executed_at` or, when no succeeded adjustment exists, `statutory_invoice_cancellations.completed_at` on the original invoice. Paired original invoices are included when a linked credit note qualifies; credit note issuance timestamps are **not** backdated. Config: `ca_monthly_report.refund_cancellation_eligible_on_or_after` (env override supported). **Owner validation:** focused `CaMonthlyReportRefundCancellationReportingTest`, `RefundStatutoryAdjustmentTest`, and CA monthly credit-note tests — **not** production smoke.
- **Operations / dashboard:** Hardware progressive row loading, dashboard classification/snapshot updates, operations queue classifiers, hardware counts cache/TTL (`config/dashboard.php` optional env: `DASHBOARD_HARDWARE_ROWS_*`, `DASHBOARD_HARDWARE_SEARCH_DEBOUNCE_MS`).
- **Channel ingest:** Legacy RDP payload hash restoration on replay (`ChannelIngestPayloadHasher`).
- **Customer 360 / service cases:** Timeline presentation; assignment routing validation via focused support/assignment tests.
- **POS UPI:** `PosUpiIntentService` persists statutory billing **city, state, and pincode** on intent payload (in addition to existing billing address / GSTIN fields). **Owner validation required:** `PosUpiPaymentIntentTest` (and statutory snapshot tests touching UPI intents) — **not** live payment execution.
- **Statutory PDF:** `SimplePdfRenderer` adjustments; validate with `StatutoryInvoicePdfPresentationTest` / related PDF regression tests.
- **Platform:** Backup watchdog and platform health snapshot services (monitoring only).
- **Console — prohibited on deploy:** Do **not** run `BackfillRadiumBoxOrdersCommand`, `BackfillReadyQueueCommand`, or other backfill/sync commands during release or deploy windows unless separately Owner-authorized.
- **Migrations:** **No new migration files** in this release delta (`v4.1.64` → release cut). Production `migrate:status` relative to historical **4.1.62** pending migrations remains **unknown** in prep; `DEPLOY_RUN_MIGRATIONS` defaults **0**.
- **Deployment:** Annotated tag **`v4.1.65`** on clean tree; KVM `deploy-kvm.sh`; `DEPLOY_RUN_MIGRATIONS` / `DEPLOY_RUN_ROLE_PERMISSION_SEED` default **0**. Fresh encrypted DB backup + verified pre-deploy RIP on **current** live build required before separately authorized deploy. Post-deploy smoke is **not** claimed by this entry.
- **Rollback target (application):** **`v4.1.64`** / **`c16262987022c374974224905c4574221b0a769c`** (annotated tag commit).
- **Source:** **`main`** @ **`e4326ad5088fc55afb099a374a5330034a665e31`** (tag to be created on approved merge commit after P-13-60 gates).
- **Validation (scoped, P-13-60):** Statutory-cancellation PHPUnit bundle (refund statutory + CA monthly), hardware dashboard feature tests, `DashboardClassificationIndexTest`, `ChannelIngestPayloadHasherTest`, `PosUpiPaymentIntentTest`, statutory PDF presentation tests, deploy guard shell tests, Pint on CHANGELOG-only diff. Full PHPUnit **NOT RUN**. **Status:** `deployed` / `smoke-verified` / `known-good` **not** claimed.

## 4.1.64 — 2026-11-11 — Deployment migration/seeder safeguards (P-11-21 / P-11-23)

- **Purpose:** Operational safety release — prevent accidental full or targeted database migrations and `RolePermissionSeeder` runs from supported deploy entry points unless Owner sets explicit opt-in flags immediately before the operation.
- **Scope:** Deploy tooling only (`tools/`). **No application runtime, schema, or permission changes** in this release cut.
- **KVM + legacy deploy (`desk deploy`, `desk deploy-legacy`):** `DEPLOY_RUN_MIGRATIONS` and `DEPLOY_RUN_ROLE_PERMISSION_SEED` default **0** (P-11-21).
- **Legacy rollback (`desk rollback-legacy`):** `DEPLOY_RUN_MIGRATIONS` default **0**.
- **Special-purpose overlays:** `deploy-catalog-price-sync-kvm.sh` requires `DEPLOY_RUN_CATALOG_PRICE_SYNC_MIGRATION=1` for the `catalog_price_sync_logs` migration; `phase-b1-storefront-controls-kvm8.sh` requires `DEPLOY_RUN_PHASE_B1_STOREFRONT_MIGRATION=1` for storefront columns migration. Both support `DRY_RUN=1` (no remote mutations).
- **KVM rollback:** `desk rollback` remains **disabled** on KVM (redeploy known-good tag).
- **Production baseline (pre-deploy):** **`v4.1.63` / `f8a781c4`**.
- **Production notes:** This CHANGELOG entry **does not authorize deployment by itself**. Fresh backup + RIP pre-checkpoint required before deploy. Do **not** set migration/seeder flags unless Owner authorises schema or permission work.
- **Rollback target (application):** **`v4.1.63` / `f8a781c4`**.
- **Source:** **`main`** @ tag **`v4.1.64`** (after merge).
- **Validation (scoped):** `tests/scripts/deploy-post-sync.test.sh`, `tests/scripts/deploy-entrypoints-guards.test.sh`, `tests/scripts/deploy-kvm.test.sh`; `desk deploy --dry-run`; full PHPUnit **NOT RUN**.

## 4.1.63 — 2026-11-11 — Production deploy bundle (P-11-18) — same application scope as 4.1.62

- **Purpose:** Authoritative deploy tag after verified encrypted backup **`20261111T053533Z`**, isolated restore drill, and ledger rows **P-11-17** / **P-11-18**. Application scope unchanged from **4.1.62** ( **`bc8fdbdc`** fulfilment + dashboard + admin UX on top of **4.1.57** prod).
- **Production baseline (pre-deploy):** KVM **`v4.1.57` / `e85068a9`**.
- **Migrations:** **`2026_11_07_*`** remain **pending** — **not run** in this deploy.
- **Production notes:** Deploy from annotated tag **`v4.1.63`**. Pre-RIP for **`e85068a9`** required. **No** RBP2010 processing.
- **Rollback target:** **`v4.1.57` / `e85068a9`**.
- **Source:** **`main`** @ tag **`v4.1.63`**.
- **Validation (scoped):** `HardwareMixedSerializedFulfilmentTest` + `HardwareNonSerializedFulfilmentTest` **15/15**; backup restore **PASS**; full PHPUnit **NOT RUN**.

## 4.1.62 — 2026-11-11 — Hardware dashboard async shell + mixed serial fulfilment + admin queue UX (P-11-17)

- **Production delta:** Deploy from **`v4.1.57` / `e85068a9`** to **`bc8fdbdc`** (includes unreleased **4.1.58–4.1.61** mainline scope plus **P-11-16**).
- **Hardware dashboard (PR #140 / P-10-11):** Fast hardware shell and paginated **`GET /dashboard/hardware/rows`**; async row hydration; reduces initial **`queue=hardware`** load vs synchronous full-queue inspect on legacy production.
- **Hardware fulfilment (PR #139, #142, P-10-07):** Mixed serialized + quantity-only allocation; idempotent serial allocation; MariaDB concurrency regressions; **P-11-16** UI regression assertions for single required serial on scanner+cable orders.
- **Admin UX (PR #148–#150):** Stuck-order deep links; Open fulfilments assignee filter; waiting-reason chips.
- **Deploy tooling (PR #136–#137, #145):** KVM rsync dry-run safety; tmp/vendor symlink fixes.
- **Migrations:** **`2026_11_07_120000_add_hybrid_return_exchange_workflow_columns`** and **`2026_11_07_170000_create_pos_customer_requested_serial_exchanges_table`** remain **pending on production** — **not applied in P-11-17 deploy** (Owner authorization required). Hybrid/POS exchange admin routes may error until migrated; hardware fulfilment and dashboard paths do not require these columns.
- **Production notes:** Annotated tag **`v4.1.62`** on merge commit containing this row. Pre-deploy encrypted DB backup + verified RIP required. **No** RBP2010 mutation. **No** POS-6754 / customer serial exchange execution.
- **Rollback target (application):** **`v4.1.57`** / **`e85068a9`** via RIP + redeploy.
- **Source:** **`main`** @ **`bc8fdbdcd162790d3af128c3cca93ca33779c402`** (PR **#151** merge).
- **Validation (scoped):** `HardwareMixedSerializedFulfilmentTest` **11/11**; `HardwareNonSerializedFulfilmentTest` **4/4**; CI **rip** + **release-rip** on PR **#151**. Full PHPUnit **NOT RUN**.

## 4.1.61 — 2026-11-10 — Hardware fulfilment completion bundle (P-10-39 / PR #138–#142) atop unreleased 4.1.58–4.1.60 mainline

- **Purpose:** Release metadata for the **approved merged source** at **`cecdb6d6cb794b8cc31aa12bf3d3e38308408950`** (merge PR **#142**). **This CHANGELOG entry does not authorize production deployment by itself.**
- **Production baseline (pre-deploy):** KVM **`/var/www/radium-desk`** @ **`v4.1.57`** / build **`e85068a9`**. This cut includes all **`main`** commits after **`v4.1.57`** through **`cecdb6d6`** not yet on production.
- **Hardware fulfilment (PR #139–#142):** Mixed serialized + quantity-only lines allocate per serialized unit; post-allocate statutory invoice idempotency; `InvoiceIssued` contract; shipment gating on committed stock + invoice; MariaDB concurrency harness for mixed fulfilment and auto-invoice paths; HTTP invoice tests aligned with stock-commitment gates.
- **Hardware dashboard (PR #140):** Async hardware queue shell and paginated rows API; dashboard test alignment.
- **Deploy / test tooling (PR #141):** Vitest drift alignment; PHPUnit full-suite wrapper tooling (memory probe; **full suite not claimed green**).
- **Includes unreleased application scope from CHANGELOG 4.1.58–4.1.60 on `main`:** hybrid return/exchange admin UI (**#133**), customer-requested POS serial exchange foundation (**#134**), mandatory testing policy doc (**#135**), KVM rsync dry-run safety fixes (**#136**, **#137**). **No** live POS-6754 execution, **no** customer serial exchange execution, and **no** invoice/finance/payment/wallet mutation in deploy scope without separate Owner authorization.
- **Migrations (apply once post-deploy when Owner authorizes):** **`2026_11_07_120000_add_hybrid_return_exchange_workflow_columns`**, **`2026_11_07_170000_create_pos_customer_requested_serial_exchanges_table`**. Run **`RolePermissionSeeder`** with standard KVM deploy.
- **Deploy tooling (P-10-41):** Dry-run deletion inventory writes **`release:snapshot`** before rsync analyze (parity with live deploy); explicit protected classification for **`storage/app/private/release.json`**.
- **Production notes:** Deploy only from annotated tag **`v4.1.61`** on the merged **`main`** commit that includes this CHANGELOG row (prep **`f662501f`** atop **`cecdb6d6`**). Requires pre-deploy encrypted DB backup, verified RIP checkpoint for live build, rsync deletion gate, and **`RIP_REQUIRE_PRE_DEPLOY_CHECKPOINT=1`**. **No POS-6754.**
- **Rollback target (application):** **`v4.1.57`** / **`e85068a9`** via RIP + redeploy; DB rollback only with Owner/CA (hybrid + POS exchange DDL may remain).
- **Source:** Application merge PR **#142** @ **`cecdb6d6cb794b8cc31aa12bf3d3e38308408950`**; release-metadata and deploy-safety commit **`49556ebc`** (P-10-41) adds **4.1.61** CHANGELOG and rsync dry-run snapshot parity. **Tag `v4.1.61` must point at the commit that contains both application scope and this release-metadata row before deploy.**
- **Validation (scoped):** P-10-39 focused hardware journeys + MariaDB concurrency; statutory-cancellation-phpunit on PR **#142**; deploy safety script tests; **full PHPUnit NOT RUN.**
- Cursor prompts **P-10-34** through **P-10-41**; merge PR **#142**.

## 4.1.60 — 2026-11-08 — v4.1.59 deploy bundle + KVM dry-run safety fixes (P-08-09 / PR #136 + PR #137)

- **Includes 4.1.59 application scope** (PR **#134** customer-requested POS serial exchange + PR **#135** mandatory testing policy) unchanged from tagged **`v4.1.59`** @ **`2cbba7d8`**. **Deploy tooling fixes below are required** for macOS operators to complete documented **`deploy-kvm.sh --dry-run`** deletion-inventory gates before a future authorized production deploy. **This CHANGELOG entry does not authorize deployment.**
- **KVM deploy dry-run (PR #136 / P-08-07):** Inline **RETURN** trap for KVM staging cleanup under **`set -u`** — fixes **`staging_cleanup_done: unbound variable`** when nested trap handlers lost parent locals (**TEST H**).
- **KVM deploy dry-run (PR #137 / P-08-08):** **`deploy_rsync_ssh_exec_argv`** runs remote GNU rsync under **`bash -lc`** with **`printf %q`** so multi-word **`--filter`** protect rules (e.g. **`P vendor/**`**) are not split by OpenSSH remote exec — fixes **`unexpected end of filter rule: P`** (rsync exit **1**) and **`Deletion safety analysis failed`** (**TEST I**). Deletion classification and rsync exit-**23** rejection unchanged.
- **Migrations:** Same as **4.1.59** — **`2026_11_07_170000_create_pos_customer_requested_serial_exchanges_table`**; hybrid migration **`2026_11_07_120000_*`** InnoDB/FK naming alignment when not already applied from **4.1.58**. **No migrations** in PR **#136** / **#137** (tooling/tests/docs ledger only).
- **Production notes:** **Not deployed** as of this release-metadata commit. When Owner authorizes deploy: tag **`v4.1.60`**, pre-deploy backup + RIP gates, migrate + **`RolePermissionSeeder`**, run **`deploy-kvm.sh --dry-run`** successfully, then live KVM deploy. **No** live customer serial exchange, **no** POS-6754, **no** invoice/finance/payment/wallet mutation without separate authorization.
- **Rollback target (application):** **`v4.1.59`** / **`2cbba7d8`** (tag unchanged; application-only rollback) or **`v4.1.58`** / **`3330c152`** via RIP + redeploy if serial-exchange DDL must be avoided (Owner/CA). Tooling-only rollback: redeploy prior **`main`** build without **#136**/**#137** is insufficient for production if **4.1.59** app code is already live — coordinate app + DB state.
- **Source:** **`main`** @ merges **`213c6881f448653a257e92a404b6bc3dd212df8c`** (PR **#136** on **`dbe15876`**) and **`9f0108c1cb9effbf395ee2517233faf94c935fa8`** (PR **#137** on **`aa9a1a67`**), atop **`2cbba7d8`** (tagged **`v4.1.59`**).
- **Validation (scoped):** **`deploy-rsync-safety.test.sh`** (through **TEST I**), **`deploy-kvm.test.sh`**, **`deploy-rsync-dry-run-args.test.sh`**, **`deploy-rsync-vendor-protect.test.sh`** **PASS**; **`deploy-kvm.sh --dry-run`** exit **0** with completion message (P-08-08). **Full local PHPUnit BLOCKED** (not claimed green).
- Cursor prompts **P-08-07**, **P-08-08**, **P-08-09**.

## 4.1.59 — 2026-11-08 — Customer-requested POS serial exchange service + mandatory testing policy (P-07-27 / PR #134; P-08-04 / PR #135)

- **POS serial exchange (customer-requested):** **`PosCustomerRequestedSerialExchangeService`**, model **`PosCustomerRequestedSerialExchange`**, status/statutory enums, and inventory movement types **`pos_cust_serial_ex_*`** for controlled one-unit serial replacement on eligible POS sale rows. Fail-closed statutory treatment when an issued invoice gate applies. **Not** hybrid case completion, **not** POS-6754 execution, and **not** automatic invoice/finance mutation in application scope.
- **Operations:** Artisan **`pos:customer-serial-exchange`** (authorization-hardened; blocks **`production`** environment). Permissions **`pos.customer_serial_exchange.execute`**, **`.attest`**, **`.statutory`** in **`RolePermissionSeeder`** (post-deploy seed as part of standard KVM deploy).
- **Migrations:** **`2026_11_07_170000_create_pos_customer_requested_serial_exchanges_table`** (new exchange audit/state table). **`2026_11_07_120000_add_hybrid_return_exchange_workflow_columns`** — same migration id as **4.1.58**; PR **#134** tightens hybrid FK index naming for MariaDB/InnoDB identifier limits (safe no-op when **4.1.58** hybrid DDL already applied). Run migrate once post-deploy.
- **Documentation (PR #135):** **`docs/RADIUMWEBSITES_TESTING_AND_VALIDATION_POLICY.md`** v**1.0** — mandatory RadiumWebsites testing and validation policy (SHA256 **`b642c70c5bb1f1d93855fa3e0f4d5d24f6f95ff3a5fc33336adf396e68b32667`**). **No** application behavior change from this doc-only merge.
- **Production notes:** Deploy from tagged **`v4.1.59`**. Run migrate + **`RolePermissionSeeder`** as part of documented KVM deploy gates. **No** live customer serial exchange, **no** POS-6754 resolution, and **no** invoice/finance/payment/wallet mutation in deploy scope without separate Owner authorization.
- **Rollback target (application):** **`v4.1.58`** / **`3330c152`** via RIP + redeploy; DB rollback via migration `down()` on **`2026_11_07_170000_*`** only if no exchange rows persisted (Owner/CA). Policy doc removal is optional on rollback (documentation only).
- **Source:** merge **`978f02b6ddd51d57ff5e168378097dc9b74efbc4`** (PR **#134** on **`f638a2c2`**) and merge **`855d6b77671635f67185d16eb74b69f0fbdd8633`** (PR **#135** policy on **`ae1ec037`**).
- **Validation (scoped):** PR **#134** CI **rip**, **release-rip**, **driver-management-rip**, **statutory-cancellation-phpunit** **SUCCESS** on **`f638a2c2`**; MariaDB disposable concurrency **4/4×2 PASS** (P-07-30); focused exchange + command + hybrid subset **34/34 PASS** (sqlite). **Full local PHPUnit suite remains BLOCKED** (not claimed green for this release cut).
- Cursor prompts **P-07-27** through **P-07-30**, **P-08-01**, **P-08-04**, **P-08-05**, **P-08-06**.

## 4.1.58 — 2026-11-07 — Hybrid Return & Exchange admin management UI (P-07-06 / PR #133)

- **Return & exchange (hybrid policy):** Permission-gated **`return-exchange-management`** area for administrators: case list and filters, hybrid case creation (five replacement categories including customer-requested product/variant exchange), duplicate open-case guard, approval recording (business, goodwill, price difference, statutory, finance), planned replacement **intent only** (no stock allocation or sale-row swap), documents/finance read-only panel, readiness checklist, and **POS-6754 read-only demo** (no production case or data mutation).
- **Completion / orchestration:** Sale-row exchange completion remains **deliberately disabled** (`mayAttemptCompletion` false; completion POST returns blocking error). **No** serial exchange execution, automatic financial reconciliation, invoice edit/cancel, refund posting, or POS-6754 resolution in this release.
- **Permissions:** New `returns.cases.manage`, `returns.cases.hybrid.plan_replacement`, and `returns.cases.hybrid.approve.*` grants (admin / superadmin / operations_admin blocks in `RolePermissionSeeder`).
- **Navigation:** Finance menu context for return/hybrid routes; **Hybrid management** link on legacy return-case index when authorized.
- **Migrations:** **`2026_11_07_120000_add_hybrid_return_exchange_workflow_columns`** — hybrid workflow columns on **`return_exchange_cases`** and new **`return_exchange_case_hybrid_approvals`** table (run once post-deploy).
- **Production notes:** Deploy from tagged **`v4.1.58`**. Run migrate + `RolePermissionSeeder` as part of standard KVM deploy. **No** live POS-6754 execution, stock allocation, or financial/document mutation in deploy scope.
- **Rollback target (application):** **`v4.1.57`** via RIP + redeploy; DB rollback via migration `down()` only if no hybrid approval rows and UI not relied upon (Owner/CA).
- **Source:** merge **`56fba254af96cce6b4d51ae6c60ee0e6a0b1e3fc`** (PR **#133** on **`e133cd73`**). PR **#29 not merged.**
- **Validation (scoped):** Hybrid management PHPUnit **27/27**; return-case regression subset **59/59**; PR CI **rip**, **release-rip**, **driver-management-rip**, **statutory-cancellation-phpunit** **SUCCESS** on **`e133cd73`**. Full ReturnExchange OPM allocation suite remains **23 documented baseline defects** on `main` (not claimed green).
- Cursor prompts **P-07-06**, **P-07-10**, **P-07-17**, **P-07-19**, **P-07-21**.

## 4.1.57 — 2026-11-03 — Shiprocket document URL persistence (P-03-54 / PR #131)

- **Hardware fulfilment / Shiprocket:** Migration **`2026_10_27_120000_widen_shipment_document_urls`** widens **`shipments.label_url`** and **`shipments.manifest_url`** to nullable **TEXT** with safe rollback guard when URLs exceed 1,024 characters. **`ShipmentDocumentPersistence`**, **`ShiprocketManifestAlreadyGenerated`**, single and bulk document services, and **`hardware-shipment-documents-rip`** CI regression bundle.
- **Migrations:** **`2026_10_27_120000_widen_shipment_document_urls`** only (run once post-deploy).
- **Production notes:** Deploy from tagged **`v4.1.57`**. **No** live Shiprocket API calls, manifest retry, or RBP1697/shipment **436** reconciliation in deploy scope.
- **Rollback target (application):** **`v4.1.56`** / **`8717ec47`** via RIP + redeploy; **DB columns remain TEXT** if migration already applied.
- **Source:** merge **`af4e9780abb561a57ceb92909ffd94f0b2a1ef8d`** (PR **#131**).
- Cursor prompts **P-03-54**, **P-03-55**, **P-03-56**; session **`75de9a35-8329-4e1b-91ad-1ebbda09c56d`**.

## 4.1.56 — 2026-11-03 — Shiprocket legacy redundant line2 payload normalization (P-03-50 / PR #129)

- **Shiprocket adhoc only:** `ShiprocketAdhocAddressNormalizer` omits redundant **`line2`** from create/adhoc payloads when `StatutoryBillingStructured::isRedundantLine2` shows it is already represented in **`line1`**. Existing trailing state/PIN suffix stripping and fail-closed **190 UTF-8 character** combined Address 1 + Address 2 limit unchanged. **No** stored customer/order address mutation.
- **Migrations:** none.
- **Production notes:** Deploy from tagged **`v4.1.56`**. **No** live Shiprocket API calls or shipment creation in deploy scope. RBP1697-class legacy rows (**240** stored combined → **131** adhoc when redundant).
- **Rollback target (application):** **`v4.1.55`** / **`d455c408`** via RIP + redeploy.
- **Source:** merge **`e37925d900d0f9ea04845ee5cf11f257b361c529`** (PR **#129** on **`dde8613c`**).
- Cursor prompts **P-03-50**, **P-03-51**; session **`75de9a35-8329-4e1b-91ad-1ebbda09c56d`**.

## 4.1.55 — 2026-11-03 — Statutory billing-address remediation (P-03-43 / PR #128)

- **Statutory billing address:** Migration **`2026_11_03_120000_widen_statutory_invoices_billing_address`** widens **`statutory_invoices.billing_address`** to **TEXT** (empty **`down()`** — do not narrow on rollback). **`StatutoryBillingAddressComposer`** dedupes/flattens structured addresses at channel ingest and statutory mint (hardware fulfilment structured snapshot wired). Config **`billing_address_max_length`** in **`config/statutory_invoices.php`**. Validation failures return **422 JSON** instead of uncaught SQL **22001**.
- **Includes:** PR **#127** channel-order GET reconciliation fields (already partially overlaid on production).
- **Migrations:** **`2026_11_03_120000_widen_statutory_invoices_billing_address`** only (pending on first deploy of this line from **`fb380d82`**).
- **Production notes:** Deploy from tagged **`v4.1.55`** @ **`main`**. Run migrate once post-deploy. **No automatic RBP1697 invoice retry** in deploy scope. Box handoff dedupe is a **separate** RadiumBox overlay (**P-03-43** PR **#125**).
- **Rollback target (application):** **`v4.1.54`** / **`fb380d82`** via RIP + redeploy; **DB column remains TEXT** if migration already applied.
- **Source:** merge **`a783b3a915daa2e2b330d6637fc1750cfe6ac819`** (PR **#128** on **`2d369428`**).
- Cursor prompts **P-03-43**, **P-03-44**, **P-03-45**, **P-03-47**; session **`75de9a35-8329-4e1b-91ad-1ebbda09c56d`**.

## 4.1.54 — 2026-11-01 — INV-0767698 deploy bundle + KVM rsync deletion safety (PR #101)

- **Includes 4.1.53 application code** (PR #100 INV-0767698 B2C→B2B remediation) plus **PR #101** KVM deploy tooling: **`P vendor/**`** / **`P node_modules/**`** rsync protect filters; macOS operators run application deletion dry-run on **KVM GNU rsync** via **`/tmp/desk-rsync-dryrun-*`** staging with cleanup trap; **`docs/runbooks/kvm-deploy-linux-operator.md`**. **Do not deploy tag `v4.1.53` without this fix.**
- **Migrations:** **`2026_10_31_170000_create_statutory_invoice_remediation_records_table.php`** (from 4.1.53; apply on first deploy of this line).
- **Production notes:** Linux KVM operator checkout recommended for **live GNU rsync**. Post-deploy: dry-run remediation → Owner-approved **`--execute`** → **`desk:einvoice-backfill --invoice=16507 --recover --generate`**. **`STATUTORY_EINVOICE_WORKER_MAY_MINT=false`** blocks automatic worker mint only.
- **Rollback target:** **`v4.1.52`** / **`1f11540a`** (app + RIP **`RIP-311026-2357-radium-desk-pre-v4153-inv0767698-1f11540`**, backup **`20261031T182616Z`** or successor). Executed buyer remediation is **not** reversed by redeploy alone.
- **Source:** **`main`** @ merge **`56065a74`** (PR **#101** on **`0b9a1486`** / **`v4.1.53`**).
- ChatGPT prompts **P-01-01**–**P-01-03**; Cursor ledger **`1765d9f8-5622-40fa-9c17-d5770d8ce685`**.

## 4.1.53 — 2026-10-31 — INV-0767698 B2C→B2B buyer remediation (PR #100)

- **Statutory remediation:** Single-invoice controlled B2C→B2B buyer correction for **INV-0767698** (statutory id **16507**) via **`desk:remediate-inv-0767698-b2b-buyer`** and **`Inv0767698B2bBuyerRemediation`**. Dry-run by default; **`--execute`** requires explicit operator **`--actor`** (not the prompt id). Uses **`DB::table`** updates under row locks and immutable **`statutory_invoice_remediation_records`** audit rows; does **not** weaken global Eloquent issued-invoice immutability for other invoices.
- **Migrations:** **`2026_10_31_170000_create_statutory_invoice_remediation_records_table.php`** (append-only remediation audit table).
- **Tests:** **`Inv0767698B2bBuyerRemediationTest`** (10 cases).
- **Production notes:** Deploy only; **no automatic invoice correction or IRP submission**. After deploy: migrate → dry-run → Owner-approved **`--execute`** → PDF regen → e-invoice re-eval / **`desk:einvoice-backfill --invoice=16507 --recover --generate`** as applicable. **`STATUTORY_EINVOICE_WORKER_MAY_MINT=false`** on prod today blocks **automatic outbox/worker** GENERATE only; **operator backfill GENERATE** uses **`generateAfterConfirmedAbsent`** and does **not** require worker_may_mint.
- **Rollback target:** **`v4.1.52`** / **`1f11540acd54f381ebb95bf965e2f33f35ed76ce`** (redeploy prior tag/build). Remediation table is additive; executed buyer correction is **not** rolled back by redeploy alone.
- **Source:** Merged **PR #100** @ **`a3d0207b`** on **`main`** (merge **`1ae38f09`**).
- ChatGPT prompts **P-31-108**, **P-31-109**, **P-31-110**–**P-31-113**; Cursor ledger **`1765d9f8-5622-40fa-9c17-d5770d8ce685`**.

## 4.1.51 — Unreleased — Statutory coverage reconciliation (PR #95)

- **Statutory coverage reconciliation:** Read-only CLI **`desk:reconcile-statutory-coverage`** with **`StatutoryCoverage/*`** services, **`config/statutory_coverage.php`**, and cross-spoke obligation list integration for **`rdservice_in`** and **`radiumbox_com`** (HTTP **`GET /api/integrations/v1/statutory-obligations`** via existing **`order_lookup.spokes.*`** credentials). Classifies desk vs source populations (issued, pending, ineligible, sync-unknown, and related buckets). **No `--apply` flag**; service always reports **`dryRun: true`**. Does **not** mint invoices, mutate commerce, ingest channel orders, or call IRP.
- **Migrations:** **None** in this release (application + config only).
- **Configuration:** Optional env **`STATUTORY_COVERAGE_TIMEZONE`**, **`STATUTORY_COVERAGE_SPOKE_MAX_PAGES`**, **`STATUTORY_COVERAGE_SPOKE_MAX_RECORDS`**. Requires spoke base URLs/tokens already used for Desk order lookup.
- **Tests:** **`tests/Feature/StatutoryCoverage/`** (reconciliation + spoke integration + RadiumBox obligation integration).
- **Production notes:** Deploy adds reporting only. October 2026 dry-run is a **separate Owner-authorized ops step** after deploy (see **`docs/desk-v4.1.51-statutory-coverage-release-procedure.md`**). **rdservice.in** obligation API on production is a **separate dependency** for authoritative rd.in source population (Desk fail-closed or partial until rd.in deploy). RadiumBox full-window pagination may exceed HTTP timeouts—use bounded **`--per-page`**, **`--channel`**, and multi-page runs.
- **Rollback target:** **`v4.1.50`** / **`3ece0364bb8a1d4194e1fbecdab3209bab2e9462`** (redeploy prior tag/build).
- **Source:** Merged **PR #95** @ **`c9ff9919`** on **`main`**; release docs **P-31-19**.
- ChatGPT prompts **P-30-115**–**P-30-132**, **P-31-18**, **P-31-19**; Cursor ledger **RadiumDesk-P-31-19**.

## 4.1.50 — Unreleased — rdservice.net statutory auto-issuance gate

- **Statutory auto-issuance (rdservice.net):** Require explicit per-order approval before **automatic** service statutory mint (workflow, reconciliation, outbox). Fail closed when commerce is missing (`auto_issuance_commerce_unlinked` / `auto_issuance_approval_required`). Superadmin CLI `desk:approve-statutory-auto-issue {order_id} --actor=`. Config `service_statutory_invoice.auto_issuance`; default **`SERVICE_STATUTORY_INVOICE_AUTO_ISSUANCE_ENFORCE=true`** (Owner-approved for production). `issueFromSupportOrder` always runs the unified gate (null trigger coalesces to `invoice_retry` for audit — no bypass).
- **Statutory unchanged:** Finance Hub manual `issueFromCommerceOrder`; rdservice.in / radiumbox.com service automatic paths; hardware fulfilment exclusions; channel ingest auto-mint remains disabled (foundation guard if enabled).
- **Migrations:** `2026_10_30_120000_add_statutory_auto_issue_approval_to_commerce_orders_table.php` (nullable approval columns on `commerce_orders` only). Apply before or in the same deploy window as this build (see `docs/desk-v4.1.50-release-deployment-procedure.md`).
- **MariaDB:** Explicit composite index name on `inventory_availability_sync_logs` for fresh migrate compatibility (PR **#93**); **no production DDL** when migration 211 is already applied under the existing index name.
- **Tests:** `ServiceStatutoryAutoIssuancePolicyTest`, service mint retry regression, `InventoryAvailabilitySyncLogsMigrationIndexTest`.
- **Production notes:** Do not retroactively approve orders; unlinked RN backlog and existing failed service-mint outbox rows are out of scope for this release (separate investigation). Post-deploy hardware seed dry-run should show model **1506** `unchanged` only.
- **Rollback target:** v4.1.49 / `af77d628`, or set `SERVICE_STATUTORY_INVOICE_AUTO_ISSUANCE_ENFORCE=false` without removing approval columns (see statutory release doc).
- ChatGPT prompts **P-30-59**, **P-30-76**, **P-30-87**–**P-30-91**; deployment procedure **`docs/desk-v4.1.50-release-deployment-procedure.md`**.

## 4.1.49 — 2026-10-30 — RBP1407 SAMPANN Regular-1200 hardware SKU map

- **Hardware fulfilment:** Add verified radiumbox.com **`model_id` 1506** (`PBPSAMREG1`) → Desk inventory SKU **`RBBPSR1200`** in `config/hardware_fulfilment.php` (aligns Git with production overlay applied for order **RBP1407**).
- **Tests:** Extend `SeedRadiumboxHardwareSkuMapsCommandTest` and `RadiumboxHardwareSkuMapResolutionTest` with catalog helper; assert **1506** resolution and **1505** remains unmapped.
- **Documentation:** `docs/p30-39-rbp1407-production-execution.md` (execution record and deploy safeguard).
- **Production note:** Shipped as annotated tag **`v4.1.49`** @ **`af77d628`** (P-30-65). `channel_sku_maps.id=37` from P-30-42; seed dry-run should show **1506** `unchanged` only—do not re-apply without Owner gate.
- **Rollback target:** v4.1.48 / `009d3e3c`, subject to verification of live `release.json` and mapping row rollback procedure in execution doc.
- ChatGPT prompts **P-30-39** through **P-30-47**, **P-30-52**, **P-30-54**, **P-30-61**, **P-30-65**; Cursor ledger **RadiumDesk-P-30-47** through **P-30-65**.

## 4.1.48 — 2026-10-29 — E-invoice outbox retry and PDF billing locality

- **E-invoice:** Safely reopen a completed or failed `statutory-irn:{invoice_id}` outbox row when the e-invoice record is queued, eligibility and payload guards pass, and the mapped payload is submittable—without resubmitting issued IRNs or bypassing ambiguous/processing recovery boundaries.
- **Operations:** After a successful payload-only sync that queues the record, requeue the existing outbox entry for normal worker processing (no manual `--generate` backfill required for the incomplete-payload skip class).
- **Statutory PDF:** Render city, state, and PIN from the invoice’s stored `billing_address_structured` snapshot when they are not already present in the free-text billing address line.
- **Tests:** Outbox retry, payload-sync requeue, PDF locality, and stabilized presentation/pagination regression fixtures.
- **Migrations:** None.
- **Rollback target:** v4.1.47 / `49c8d451`, subject to verification of live release identity and database compatibility.

## 4.1.47 — 2026-10-28 — Payload-only e-invoice request sync

- **Operations:** Add `desk:einvoice-sync-request-payload {invoice_id}` to recompute and persist one invoice’s e-invoice request payload.
- **Safety:** Does not submit IRNs, call Get-IRN, finalize PDFs, dispatch jobs, or modify the outbox. Refuses invoices in protected or recovery-required states.
- **Data integrity:** Does not modify invoice headers or line items.
- **Tests:** Add feature coverage for payload synchronization and side-effect boundaries.
- **Migrations:** None.
- **Rollback target:** v4.1.46 / `a8f0d4b5`, subject to verification of the live release identity and database compatibility.

## 4.1.46 — 2026-10-28 — Service POS consultancy SAC 998312 e-invoice classification

- **Service POS (`desk_service`):** Add `service_sac.desk_consultancy` for SAC **998312** (consultancy lines) with **`is_servc=Y`** and UQC **`OTH`** per **Owner instruction 2026-10-28**. Independent **CA confirmation is not evidenced** in repository documentation; this is not CA sign-off.
- **E-invoice:** Clears IRP readiness gaps **`missing_uqc`** and **`missing_is_servc`** for configured consultancy lines via explicit classification (no change to stored invoice amounts, GST, buyer/seller snapshots, or invoice numbers).
- **Tests / CI:** `DeskServiceConsultancySac998312ClassificationTest` and clean-checkout statutory workflow bundle (classification + existing cancellation/IRN regression).
- **Migrations:** None.
- Rollback target: v4.1.45 / `683f8c0c` (verify live `release.json` and DB compatibility before rollback).
- ChatGPT prompts **P-29-64** through **P-29-69**; merge **PR #86** @ **`76811591`**.

## 4.1.45 — 2026-10-28 — Service POS branch invoice issuer

- **Service POS (Sell Services):** Manual service orders now bill from the **admin-selected branch** (seller GSTIN, invoice numbering series, and GST split follow that branch). Fixes cases where a Delhi branch selection still issued under Maharashtra commerce issuer rules.
- **Unchanged:** Online commerce checkout issuer rules, product POS, wallet/OPM, and historical mis-issued invoices (no automatic correction).
- **Migrations:** None.
- Rollback target: v4.1.44 / `a6350ff1`.
- ChatGPT prompts **P-29-43**, **P-29-45**, **P-29-48**; merge **PR #85**.

## 4.1.44 — 2026-10-28 — Dashboard search customer order history

- **Global search:** When a service case matches, attach `order_history` from `CustomerOrderHistoryService` (requires `orders.view`) so staff see all verified customer orders (e.g. `RB1046` and prior `RD*`) in the dashboard search banner without opening Customer 360 first.
- **UI:** Reuses intake order-history rendering in `universal-search.js`; service-case rows and Customer 360 / reopen actions unchanged.
- **Migrations:** None.
- Rollback target: v4.1.43 / `472b28c1`.
- ChatGPT prompts **P-29-32**, **P-29-34**.

## 4.1.43 — 2026-10-28 — Service POS customer billing autofill

- **Customer lookup:** `PosCustomerLookupService` resolves billing address, city, state, PIN, and place of supply from the latest non-vacuous snapshot across service orders, service quotes, and completed product sales (not product sales alone).
- **Service counter UI:** Shared POS customer lookup clears billing fields when switching to a customer without billing history; billing state select includes an empty “Select billing state” option (avoids defaulting to the first state list entry).
- **Migrations:** None.
- Rollback target: v4.1.42 / `b36dd2e6`.
- ChatGPT prompts **P-29-31**, **P-29-33**.

## 4.1.42 — 2026-10-28 — Repeat RD order reference and customer service order history

- **Customer order history:** Shared identity resolution (Cashfree `customer_id`, normalized phone, email) lists service orders across spokes; `GET customer-order-history` (requires `orders.view`).
- **Repeat RD reference:** Valid, non-expired prior RD completion surfaces as **reference-only** serial and service details on intake/search (does not assign `orders.serial_number` when another order owns the serial).
- **Expiry gate:** Uses spoke-sourced `amc_status` and enrichment warranty/AMC metadata (see `docs/rdservice-desk-order-api-integration.md`); expired or unknown validity is not reused.
- **Intake search:** `BusinessOrderId` parsing recognizes `RB*` order IDs (e.g. `RB1046`); multi-match desk search unchanged.
- **Serial ownership:** Legacy RadiumBox intake and RadiumBox enrichment skip cross-order serial assignment; records `serial_assignment_conflict` metadata when enrichment serial is owned elsewhere.
- **Migrations:** None.
- Rollback target: v4.1.41 / `ce0b84f8`.
- ChatGPT prompts **P-29-28**, **P-29-29**.

## 4.1.41 — 2026-10-27 — Statutory invoice cancellation reliability (+ wallet refund authority on main)

- **Statutory cancellation (PR #72):** Durable `statutory_invoice_cancellations` lifecycle; bounded live IRN CANCEL dispatch with atomic row reservation (`lockForUpdate`, commit before provider HTTP); Get-IRN reconciliation before retry (`failed_retryable`, `irn_pending`); `desk:statutory-cancellation-reconcile` CLI; Finance cancel UI gated by `finance.invoices.cancel`; manual-review `Log::warning` (`statutory_invoice_cancellation.manual_review_required`). Runbook: `docs/desk-statutory-cancellation-reliability-runbook-p-27-30.md`.
- **Migrations:** `2026_10_27_083000_add_lifecycle_to_statutory_invoice_cancellations_table` — additive columns + backfill `status=completed`. **Migration must succeed before relying on new cancellation code.**
- **CI:** GitHub Actions `statutory-cancellation-phpunit` (focused 118-test bundle; PHP 8.4; SQLite `:memory:`).
- **Also on `main` since tag v4.1.40 (not yet on production):** Desk-authoritative central-wallet refund / RDNET guard alignment (merged PRs **#68–#70**). Production remains **v4.1.40** / `9b4b52f4` until this release deploys. Review wallet flags and Owner scope separately from statutory cancellation.
- **Operational limits:** Does not enable statutory e-invoice issuance by itself. Does not replace Finance/CA approval for live IRN CANCEL. Get-IRN **2154** alone does not prove cancellation. Manual-review delivery is log-only until monitoring is configured.
- **Rollout:** Owner-approved fresh DB backup + pre-deploy RIP at current production build, migration verification, then `desk deploy` from tag **v4.1.41**. **Application rollback:** redeploy **v4.1.40** / `9b4b52f4` only with a documented DB assessment if lifecycle migration has run. **NIC/IRN:** app rollback **does not** reverse an IRN cancelled at the provider.
- ChatGPT prompts **P-27-30** through **P-27-58** (release documentation).

## 4.1.40 — 2026-10-26 — Central Wallet account-link desk customer integrity

- **Central Wallet:** Prevent new active account links without `desk_customer_id`; ceremony and identity-ensure paths ensure a `central_customers` row; read-only resolver for safely mappable incomplete links (visibility and refund-destination parity).
- **Tooling:** Read-only classify/repair scripts for NULL-FK active links (narrow guards; no balance/ledger writes).
- **Migrations:** None. Application deploy only.
- **Rollout:** Deploy application only. Rollback: redeploy **v4.1.39** / build `da9de735`.
- ChatGPT prompts **P-26-53** through **P-26-56**.

## 4.1.39 — 2026-10-25 — Map RadiumBox `reject` commerce order status to FAILED badge

- **Dashboard:** When RadiumBox spoke `payment_status` is empty and billing order status is `reject` / `rejected` (documented unpaid checkout failure), legacy preview shows red **FAILED** instead of **STATUS UNKNOWN**.
- **Migrations:** None. Display-only.
- **Rollout:** Application deploy only. Rollback: **v4.1.38** / build `671592f6`.
- ChatGPT prompt **P-25-40**.

## 4.1.38 — 2026-10-25 — Dashboard legacy-order payment status indicators

- **Dashboard:** Universal search legacy-order preview card shows accessible payment status badges (PAID / PENDING / FAILED / CANCELLED / STATUS UNKNOWN) with icon + text; styling does not infer paid from shipment or invoice fields.
- **Migrations:** None. Display-only; no payment webhook or order mutation changes.
- **Rollout:** Deploy application only (`public/build` included). Rollback: redeploy **v4.1.37** / build `c923c703`.
- ChatGPT prompt **P-25-38**.

## 4.1.37 — 2026-10-24 — IND reduced-copy print layout (DUPLICATE footer)

- **Finance:** IND reduced-copy **print** view shows a single footer notice (`DUPLICATE — Reprint copy generated from stored order data.`) instead of repeated disclaimer blocks in the invoice body. On-screen historical disclosure and INV/INVS print paths unchanged.
- **Migrations:** None. No feature-flag or integration env changes required for this release.
- **Rollout:** Deploy application only. Rollback: redeploy **v4.1.36** / build `b60fd367`.
- Merge PR **#67** (`5c1f2961`). Prompts **P-24-24**, **P-24-26**.

## 4.1.36 — 2026-10-24 — IND reduced-copy historical invoice reprint (default-off)

- **Finance:** Hardware `RDE*` orders with legacy `IND…` invoice codes can retrieve a clearly disclosed reduced-copy reprint from Box order data when `HISTORICAL_INVOICE_IND_REDUCED_COPY_ENABLED=true` (default **false**). No statutory invoice minting.
- **Regression:** `RDE152000` / `IND567881` production-shaped fixture.
- **Migrations:** None.
- **Rollout:** Deploy application only; enable flag only after Owner authorization (P-24-21). Rollback: disable flag or redeploy **v4.1.35** / build `d6a46b00`.
- Merge PR **#66** (`d776240f`). Prompts **P-24-16** through **P-24-21**.

## 4.1.35 — 2026-10-23 — KVM RIP pre-deploy gate baseline fix (ships with 4.1.34 scope)

- **RIP deploy gate:** KVM `rip-pre-deploy-gate.sh` delegates production-baseline matching to `php artisan rip:verify-pre-deploy-gate` so checkpoint ID **7-character** commit suffixes match `release.json` **build** values that may be **8** characters (e.g. `34477beb` vs `…-34477be`). Merge PR **#64** (`96603d0e`).
- **Release content:** This tag is the production deploy vehicle for **v4.1.34** application changes (Pragati `model_id` **1503** mapping configuration, driver management, availability scheduler, RIP tooling, permissions/seeder updates, and other commits since production build **`34477beb`**). Tag **v4.1.34** remains on **`f93497e8`** without the gate fix; do not move or retag **v4.1.34**.
- **Migrations:** Same as 4.1.34 scope — deploy runs `migrate --force` and `RolePermissionSeeder` per `deploy-kvm.sh`; confirm pending migrations on production before deploy.
- **Pre-deploy RIP:** Use verified checkpoint **`RIP-221026-1048-radium-desk-p22-16-driver-media-pre-34477be`** with `RIP_REQUIRE_PRE_DEPLOY_CHECKPOINT=1`.
- **SKU maps:** Still requires separate Owner-approved `desk:seed-radiumbox-hardware-sku-maps --apply` after dry-run (not part of this deploy).
- Rollback target: **v4.1.32** / `34477beb` (last verified live `release.json` before this deploy) or redeploy tag **v4.1.34** only if gate fix is not required.
- Prompts **P-23-33**, **P-23-34**, **P-23-35**.

## 4.1.34 — 2026-10-23 — RadiumBox hardware SKU mapping (Pragati Regular, model 1503)

- Add Owner-approved radiumbox.com hardware fulfilment seed configuration for Box `model_id` **1503** (catalog SKU **PBPPRAREG2**) → Desk inventory SKU **RBPRAGATI2** (`channel_sku` wire value `1503`; serialized).
- **Economy variant:** `model_id` **1502** / `PBPPRAECO2` remains **unmapped** in this release.
- **Migrations:** None in this release.
- **Production mapping:** Deploying this configuration alone does **not** insert `channel_sku_maps` rows. After deploy, run `php artisan desk:seed-radiumbox-hardware-sku-maps --dry-run`, review JSON, then apply only under separate Owner approval (`--apply`). Verify `channel_sku_maps` for `model_id` **1503** resolves to inventory SKU `RBPRAGATI2` (expected production `inventory_product_id` **96** — confirm on server before apply).
- **Verification journey:** Order **RBP1183** is the target post-deploy hardware queue check (expect **Allocate Serial** once map + seed are correct); not confirmed unblocked until production mapping and queue state are verified.
- **CI:** Path-scoped `hardware-sku-map-rip` workflow runs `RadiumboxHardwareSkuMapResolutionTest` and `SeedRadiumboxHardwareSkuMapsCommandTest`.
- **Deploy note:** KVM `desk deploy` syncs the current `main` tree; production `release.json` at preparation time reported **v4.1.32** / build **`34477beb`**, which is behind current `main` (includes merged PR **#62** and other commits since that build). Review full release diff and smoke scope before authorizing deployment — not limited to this mapping line item alone.
- Rollback target: **v4.1.32** / `34477beb` (production `release.json` at preparation time); prior Git tag on `main` is **v4.1.33** / `7441de0d`. Redeploy a verified prior tag/build per `docs/release-workflow.md`.
- Merge PR **#62** (`8a16425e`). Prompts **P-23-20** through **P-23-26**.

## 4.1.33 — 2026-10-19 — Scheduled RadiumBox availability refresh

- **Availability refresh:** `radiumbox:backfill-catalog-availability` runs every 10 minutes at :02/:12/:22/:32/:42/:52 while `RADIUMBOX_AVAILABILITY_SYNC_ENABLED` is true, with scheduler overlap locking. Active `radiumbox_com` maps only. Stale window and enforcement flags are unchanged.
- **Sync log retention:** `radiumbox:prune-availability-sync-logs` daily at 03:40 deletes logs older than 14 days. It does not change snapshots, stock, or mappings.
- **Out of scope:** inventory quantities, product data, Box enforcement, and Cloudflare cache.
- Rollback target: v4.1.32.
- Prompt **P-18-110**.

## 4.1.30 — 2026-10-18 — Return / refund stack (schema) + MariaDB migration-order fix

- **Return / exchange cases:** Case intake, lines, goods receipt and inspection, serial replacements, and inventory movement linkage for hardware return workflows.
- **POS return refunds:** `pos_return_refund_requests` operational sequence and Finance review flow (execution remains gated by existing permissions and feature flags).
- **Online return refunds:** Allocation requests/lines, tender guards, and schema for line-level execution and OPM conversion records (Cashfree / wallet executor fields).
- **Desk-first integration (PR #45):** Return-stack code merged on `main` with desk-first wallet refund gates; production deploy brings migrations and application code together for the first time since v4.1.29.
- **Migrations (12× `2026_10_17_*`, PR #46):** Reordered and renamed three migrations so `online_return_refund_allocation_opm_conversions` is created after allocation, line, and line-execution tables; shortened MariaDB index/FK names for 64-character limits; rollback-safe `down()` methods. Verified on disposable MariaDB 11.8.8 (P-18-3 rehearsal).
- **Schema deploy:** `desk deploy` runs `migrate --force` — applies all pending return-stack migrations on production. Pre-deploy: confirm no long-lived database applied **pre-rename** migration filenames; query `migrations` for `2026_10_17_%` on every environment you migrate.
- **Feature flags (default off):** `RETURN_EXCHANGE_ONLINE_REFUND_ALLOCATION_EXECUTION_ENABLED` and `RETURN_EXCHANGE_ONLINE_REFUND_ALLOCATION_OPM_CONVERSION_ENABLED` remain **false** — Finance may approve allocations but execution and OPM conversion endpoints stay fail-closed until owner enables.
- **Out of scope:** Enabling return execution/OPM in production, desk-first wallet refund flag enablement, RadiumBox/spoke deploys, financial mutations.
- Rollback target: v4.1.29 / `cb9c53af` (redeploy prior tag; DB rollback only via approved backup restore).
- Prompts **RadiumDesk-P-12-10-171** through **P-12-10-181**, **P-18-2** through **P-18-9**.

## 4.1.31 — 2026-10-18 — Spoke wallet display API (balance visibility and ledger history)

- **Central Wallet:** Wallet visibility responses include `central_wallet_id` for authorized spokes; customer ledger-history supports active Desk account bindings and email-attested display fallback (display ≠ spend).
- **Authorization:** Tightened ledger-history scope checks (site, local user, CWID, and session email attestation) for spoke read paths.
- **Out of scope:** No wallet spend, reservation, migration, or spoke checkout changes.
- Rollback target: v4.1.30 / `2effc871`.
- Prompts **RadiumDesk-P-12-10-133** through **P-12-10-134**; release **P-18-44**.

## 4.1.29 — 2026-10-13 — Desk-first wallet refund RC (authority gate + production C360 overlay parity)

- **Wallet refunds:** Fail-closed `DeskFirstWalletRefundCompletionGate` verifies posted Central Wallet credit, amount/currency, customer CWID, execution binding, and spoke audit metadata before `RefundRequestService::complete` when `CENTRAL_WALLET_DESK_FIRST_WALLET_REFUND_ENABLED` is true. Legacy path unchanged when flag is false.
- **Central Wallet (read/reporting):** Production-parity overlay for discrepancy classifier, C360 wallet tab, authoritative credit guard, integration ledger gate, and historical reconciliation cohort tooling (integrated from main overlay commits **85ab898b**, **ad9ac106**, **d576d0df**).
- **Schema:** Unique index on `(business_reference, entry_type)` for `central_wallet_ledger_entries` to block duplicate refund credits under concurrency (migration present in source; **not** executed in application-only deploy).
- **Production cutover:** Deploy with desk-first flag **off**; enable `CENTRAL_WALLET_DESK_FIRST_WALLET_REFUND_ENABLED=true` only after owner-authorized migration + verification (no staging platform).
- **Deploy safety:** Rsync excludes `.env.bak*`; `release.json` written only by `release:snapshot` at deploy time.
- Rollback target: v4.1.28 / `0404bb3d` (current production identity).
- Prompts **RadiumDesk-P-12-10-031** through **P-12-10-041**.

## 4.1.28 — 2026-10-13 — RadiumBox hardware SKU mapping (Bluprints Vriddhi L1)

- Add Owner-approved radiumbox.com `channel_sku_maps` seed configuration for `model_id` **1616** (`RBBPVRIDL1` → Desk inventory SKU `RBBPVRIDL1`; `channel_sku` wire value `1616`).
- Resolves **Product mapping required** for Box hardware fulfilment lines carrying Vriddhi L1 `model_id` 1616 (main PDP product id 1615 unchanged).
- **Migrations:** None in this release.
- **Out of scope:** RadiumBox `products.sku_code` update, Desk-first/Central Wallet, Customer 360, Gmail, refund routing.
- Production requires `php artisan desk:seed-radiumbox-hardware-sku-maps --dry-run` then `--apply` after deploy (separate Owner gate). Verify `channel_sku_maps` row for `model_id` 1616 points at inventory SKU `RBBPVRIDL1` (expected production `inventory_product_id` **50** — confirm on server before apply).
- Rollback target: v4.1.27 / `d576d0df`.
- Prompts **RadiumDesk-P-12-10-008** (isolate on release line), **P-12-10-009** (release-readiness review).

## 4.1.27 — 2026-10-13 — Wallet refund reconciliation safeguards and Customer 360 clarity

- **Central Wallet:** `WalletRefundAuthoritativeCreditGuard` blocks unpaired desk-first and integration API refund credits when spoke execution exists without reconciled migration evidence.
- **Central Wallet:** `IntegrationRefundLedgerCreditGate` on `POST /wallets/{cwid}/ledger-entries` for external refund `business_reference` values tied to Desk `refund_requests`, including blocking duplicate posted credits when a different idempotency key is used.
- **Customer 360:** Wallet tab distinguishes true empty ledger, filter-no-match, and unavailable states; authority-gap copy warns against duplicate credits without inflating balance.
- **Operations:** `central-wallet:wallet-refund-discrepancy-report --reconciliation-cohort` read-only eligible/blocked cohort analysis with unresolved migration journal states excluded from execution-ready.
- **Tests:** REF-67395-shaped paired-migration regression, integration ledger-append gate, and expanded Customer 360 wallet-tab coverage.
- **Migrations:** None in this release.
- **Out of scope:** Desk-first enablement, production migration execute, RDIN deploy, global cohort batch execution.
- Rollback target: v4.1.26 / `0d41ee1c`.
- Prompts **RadiumDesk-P-04-10-208**, **P-04-10-209** (review), **P-04-10-210** (release blockers), **P-04-10-211** (integration duplicate-refund-credit guard).

## 4.1.26 — 2026-10-13 — Customer 360 wallet authority-gap notices

- **Customer 360:** Wallet tab shows an authoritative **₹0** balance when the Desk ledger has no posted credits, plus a **reconciliation notice** when closed wallet refunds have spoke execution evidence without a matching Desk ledger credit (does not inflate displayed balance).
- **Reconciliation prep:** `tests/fixtures/cw-pilot-refund-ref-67395-manifest.json` and regression tests for pilot migration journal import (no execution).
- **Classifier:** `WalletRefundAccountingDiscrepancyClassifier::authorityGapsForDeskOrder()` for order-scoped gap detection.
- **Migrations:** None in this release.
- **Out of scope:** Desk-first enablement, spoke deploys, financial migration execute, global policy completion.
- Rollback target: v4.1.25 / `69a6d67b`.
- Prompt **RadiumDesk-P-04-10-205** (implementation), **P-04-10-206** (release/deploy).

## 4.1.25 — 2026-10-13 — Central Wallet refund discrepancy inventory (read-only)

- **Central Wallet policy:** `docs/central-wallet-ownership-policy.md` — Desk-authoritative contract, legacy-path inventory, compliance matrix (partial).
- **Read-only tooling:** `WalletRefundAccountingDiscrepancyClassifier` and `php artisan central-wallet:wallet-refund-discrepancy-report` (`--limit`, `--after-refund-id`, `--violations-only`). No wallet/refund/ledger writes; no migration execution.
- **Migrations:** None in this release.
- **Out of scope:** Desk-first flag enablement, spoke deploys, pilot migration execute, REF-67395 correction, global policy completion.
- Rollback target: v4.1.24 / `6ccaf445`.
- Prompt **RadiumDesk-P-04-10-203** (implementation), **P-04-10-204** (release/deploy).

## 4.1.24 — 2026-10-13 — Desk-first wallet refunds (flag off by default)

- **Wallet refunds:** Desk Central Wallet as spendable authority when `CENTRAL_WALLET_DESK_FIRST_WALLET_REFUND_ENABLED=true` (default **false**). Idempotent Desk CW ledger credit, then spoke audit via `central_wallet_ledger_entry_id` on supported integrations.
- **Policy:** `DeskFirstWalletRefundSpokePolicy` defaults to **`rdservice.in` only** (fail-closed for RDNET/RadiumBox until spoke audit contract is verified). Legacy wallet refund execution (spoke spendable credit) unchanged when the flag is off.
- **Recovery:** Refund detail banners and recovery inspector for partial complete/revoke; desk-first revoke coordinator (RDIN-only spoke retirement in this release).
- **Docs:** `docs/desk-first-wallet-refund-release-plan.md`, `docs/desk-first-wallet-refund-state-machine.md`, `docs/release/desk-first-wallet-refund-v4.1.24-rc.md`.
- **Migrations:** None in this release.
- **Out of scope:** Production flag enablement, spoke allowlist expansion, Gmail/C360, REF-67395 pilot migration bundle.
- Rollback target: v4.1.23 / `da7f221b`.
- Prompts **RadiumDesk-P-12-10-004** through **P-12-10-007**, **P-12-10-011** (merge PR #26).

## 4.1.23 — 2026-10-12 — Historical invoice search eligibility (RD2579)

- **Global search / finance:** Pending live `RD*` orders no longer surface the historical invoice banner or reprint entry point from identifier shape alone; `RD*` fallback requires `canReprint()` via spoke lookup (`HistoricalInvoiceLookupService::shouldExposeHistoricalFinanceFallback`). **INV/INVS** behavior unchanged.
- **Regression:** RD2579 pending-order case, spoke not-found/timeout negatives, statutory index redirect, Customer 360 mapping, and dashboard search banner JSON contract tests.
- **Migrations:** None in this release.
- Rollback target: v4.1.22 / `ea1a232`.
- Prompts **RadiumDesk-P-04-10-227** through **P-04-10-232**.

## 4.1.22 — 2026-10-11 — Legacy Cashfree payment discovery, linking, and import reconciliation

- **Discovery (read-only):** `cashfree:discover-legacy-order-payments` classifies legacy Desk orders with missing payment authority vs Cashfree PG (order/payments/refunds GET). Refunds lookup failures classify as **AMBIGUOUS**, not `NO_CASHFREE_PAYMENT`.
- **Gated link (operator):** `cashfree:link-legacy-safe-payments` links only explicit approved `SAFE_TO_LINK` discovery report rows via existing `CashfreeWebhookProcessorService` / `order_payment:{id}` journal idempotency (P-04-10-194 path). Includes Cashfree 429 retry/throttle.
- **Future imports:** Post-import reconciliation queue (`legacy_cashfree_payment_reconciliations`), job, and `cashfree:reconcile-legacy-payments` (dry-run by default). **Disabled by default** via `CASHFREE_LEGACY_PAYMENT_RECONCILIATION_ENABLED` / `EXECUTION_ENABLED`.
- **Importer protection:** Legacy import does not set Desk payment authority; payments tab shows “Payment not verified in Desk” for legacy orders without verified payment.
- **Migration:** `2026_10_11_200000_create_legacy_cashfree_payment_reconciliations_table`.
- **Out of scope in this release:** Auto-processing historical 118 AMBIGUOUS / 15 NO_CASHFREE_PAYMENT cohorts; enabling reconciliation execution in production without separate approval.
- Rollback target: v4.1.21 / `04f16a54`.
- Prompts **RadiumDesk-P-04-10-195** through **P-04-10-198**.

## 4.1.21 — 2026-10-10 — C360 Central Wallet tab visibility (support roles)

- **Permissions:** Grant display-only `finance.wallet.view` to `escalation_specialist`, `support_specialist`, and `customer_coordinator` (matches agent C360 Wallet Ledger access; does not grant `finance.view` or wallet financial operations).
- **Migration:** `2026_10_10_094500_grant_c360_wallet_view_to_support_roles`.
- Rollback target: v4.1.20 / `b040cd98`.
- Prompt **RadiumDesk-P-04-10-186**.

## 4.1.20 — 2026-10-09 — Cashfree existing-order customer binding

- **Cashfree lifecycle:** `CashfreeOrderCentralCustomerBindingService` binds `orders.customer_id` on new-order create, **existing-order payment link**, and safe processed-payment replay (including duplicate-order-id recovery via link path).
- **Identity:** Unchanged exact-email / fail-closed semantics via `CashfreeCentralCustomerBinder`; optional Cashfree payload email when order email is blank and not identity-locked.
- **Out of scope:** Historical identity repair CLI (`cashfree:repair-historical-identity`); no ledger/refund/spoke behavior change.
- Rollback target: v4.1.19 / `5089d9e2`.
- Prompt **RadiumDesk-P-04-10-182**.

## 4.1.19 — 2026-10-09 — Pilot REF-67392 gated re-prepare recovery

- **Central Wallet:** Owner-gated `central-wallet:pilot-refund-migration-reprepare` for refund **387** only (`reconciliation_required` → `prepared`); records new balance cutover attempt identity without mutating aborted operation **bf9f4dda-…**.
- **Schema:** `source_wallet_attempt` on `central_wallet_balance_migrations` so historical aborted attempt **0** and future attempt **1+** can coexist for the same spoke wallet row.
- **No financial execution** in this release.
- Rollback target: v4.1.18 / `fc31513f`.
- Prompt **RadiumDesk-P-04-10-173**.

## 4.1.18 — 2026-10-09 — REF-67392 false-reconcile repair + idempotency hardening

- **Central Wallet:** Treat **aborted** balance migrations as failed idempotency replay (not HTTP 200 success); require destination ledger + source retirement evidence before refund migration may reach **reconciled**.
- **Pilot repair:** `central-wallet:pilot-refund-migration-repair-false-reconcile` state-only repair for falsely reconciled pilot rows (confirm token gated).
- **Pilot import:** Persist `identity_class` as `cashfree` (fits `string(8)` schema).
- **No pilot re-execution** in this release.
- Rollback target: v4.1.17 / `596ce477`.
- Prompt **RadiumDesk-P-04-10-171**.

## 4.1.17 — 2026-10-09 — Pilot REF-67392 deploy prerequisites

- **KVM deploy:** Rsync includes only `storage/app/private/cw-pilot-refund-ref-67392-manifest.json` (pilot allowlist `[387]`) alongside `release.json`; other private storage remains excluded.
- **Ops:** Document spoke migration env (`CENTRAL_WALLET_MIGRATION_SPOKE_BASE_URL` / `CENTRAL_WALLET_MIGRATION_SPOKE_TOKEN` ↔ rdservice.in `DESK_ORDER_API_TOKEN`).
- **No financial execution:** balance/refund migration execution flags unchanged (default false).
- Prompt **RadiumDesk-P-04-10-168**.

## 4.1.16 — 2026-10-09 — Pilot single-refund Central Wallet migration engine

- **Central Wallet:** Gated pilot Type-1 refund migration path for individually owner-authorized refunds (REF-67392 fixture manifest); restores lane-1 executor, rollback, and spoke `restoreSourceCredit`; preflight/import/execute/rollback CLI; execution disabled by default.
- **Financial firewall:** No production migration execution in this release; owner approval and manifest hash gates required before any future execute.
- Rollback target: v4.1.15 / `83d3cea3`.
- Prompt **RadiumDesk-P-04-10-166**.

## 4.1.15 — 2026-10-09 — Cashfree Central Customer binding

- **Production baseline:** v4.1.14 / `f855fcf9` (Sales Report quantity and Excel line formatting preserved).
- **Central Wallet:** Full provider stack from `origin/main` @ `ed30d807` integrated into the production release line (same managed overlay inventory as production, plus CHANGE 1+2 application paths).
- **CHANGE 1 — Cashfree bind:** On Cashfree **new order create** webhook path only, bind `orders.customer_id` to exactly one Central Customer and Central Wallet using exact normalized email; reuse existing customer; idempotent; ambiguous/invalid fail-closed; **no** historical bind on `linkPaymentToExistingOrder`.
- **CHANGE 2 — Customer 360 display:** Resolve wallet from authoritative `orders.customer_id` before legacy verified `desk_email`; conflict veto unchanged; spend gates unchanged.
- **Preserved:** v4.1.13 hardware-order service-case routing; v4.1.14 Sales Report behavior; existing refund/spoke/reservation/debit gates; no schema migration.
- **Not in scope:** CHANGE 3–5, historical backfill, refund destination changes.
- **Release gate:** Non-blocking aggregate classification for documented Desk provider `customer_display` WARN (P-04-10-153).
- Rollback target: v4.1.14 / `f855fcf9`.
- Prompt **RadiumDesk-P-04-10-154**.

## 4.1.14 — 2026-10-09 — Sales Report order-line quantities

- **Total Quantity on parent row:** CA Monthly / Sales Report (`finance/reports/ca-monthly`) sums statutory invoice line `qty` for each invoice group and shows **Total Quantity** on the parent register row.
- **Product / Quantity preview:** Single-line orders show product name and quantity; multi-line orders show **Total Quantity** on the parent row with per-line quantities on expand.
- **Excel export:** Parent sheet includes **Total Quantity** column; existing financial columns and totals unchanged.
- **No schema change:** Reporting and export only. No Central Wallet, hardware routing, or wallet behavior change.
- Regression (verified on release candidate): CaMonthlyReport suite **199** passed; quantity cases **1**, **10**, and **16 + 10 = 26**; XLSX **Total Quantity** present.
- Rollback target: v4.1.13 / `9d2ff84c`.
- Prompt **RadiumDesk-P-04-10-143**.

## 4.1.13 — 2026-10-09 — Hardware order service-case routing

- **Capability-based hardware routing:** Paid hardware product orders awaiting internal serial allocation route to an active user with `hardware.fulfilment.operate`, not generic Support round-robin.
- **Defer until ingest:** When hardware fulfilment is not yet ingested, routing defers (`service_case.hardware_routing_deferred`) and retries after fulfilment becomes ready.
- **Fail closed:** When no eligible hardware operator exists, the case stays unassigned and records `service_case.hardware_routing_unresolved`.
- **Manual assignments preserved:** Existing manual or valid hardware fulfilment assignments are not overwritten by automated retry.
- **Config fail-safe:** Default `SERVICE_CASE_HARDWARE_ORDER_ASSIGNEE_EMAIL` is empty; optional email is honored only when that user can operate hardware fulfilment.
- **No historical reassignment:** This release does not backfill or reassign existing service cases.
- **No schema change:** No migration. No Central Wallet, finance, or wallet behavior change.
- Regression (verified on release candidate): hardware order service-case routing **21** passed; ServiceCaseOrderAssignmentRouting **14** passed.
- Rollback target: v4.1.12 / `aae7ddcd`.
- Prompt **RadiumDesk-P-04-10-133**.

## 4.1.12 — 2026-10-07 — Customer 360 identity credential backfill

- **Linked ensure backfill:** When a spoke calls wallet-refund-destination with attested email or mobile and an active account link already exists, Desk adds the missing verified `desk_email` or `desk_mobile` credential to that linked Desk customer only.
- **Fail-closed on conflict:** If another Desk customer already owns the same verified credential, Desk skips the backfill and does not overwrite or duplicate identity.
- **No new wallet provisioning:** Existing linked customers do not get a new Desk customer, Central Wallet, account link, ledger entry, or refund from this path.
- **Customer 360 unchanged:** Case email still requires exactly one verified `desk_email` credential. Account links, migration anchors, raw order email, and browser-supplied wallet ids are not used as identity proof.
- **No schema change:** No migration. No wallet balance change. The 50 migration-cohort credential backfill is a separate Owner gate and is not performed by this deploy.
- Regression (verified on release candidate): Customer 360 wallet tests **21** passed. Wallet refund destination identity **12** passed. Central Wallet **205** passed, **4** skipped.
- Rollback target: v4.1.11 / `997493ad`.
- Prompt **RadiumDesk-P-04-10-121**.

## 4.1.11 — 2026-10-07 — Customer 360 wallet drawer layout

- **Compact wallet rows:** The Customer 360 wallet tab uses compact transaction rows instead of a wide eight-column table. Type, amount, and business reference stay on the first line. Website, posted time, and ledger id stay on the second line.
- **Secondary details preserved:** Reservation id, source reference, correlation id, reversal linkage, status, currency, and posted time remain available under Details. Long identifiers are shortened on screen and stay copyable in full.
- **Security unchanged:** Customer 360 still requires exactly one verified Desk customer. Account links do not bypass identity. A browser-supplied wallet id is ignored. An unresolved customer does not show ₹0.
- **No wallet or schema change:** No migration. No ledger write. No refund change. No customer, credential, or account-link change. RD9064 remains wallet-unavailable until Owner identity remediation.
- Regression (verified on release candidate): Customer 360 wallet tests **19** passed. Central Wallet **205** passed, **4** skipped. Frontend build succeeded.
- Rollback target: v4.1.10 / `4875d076`.
- Prompt **RadiumDesk-P-04-10-119**.

## 4.1.10 — 2026-10-07 — RadiumBox Central Wallet refund references

- **Wallet refund reference:** When RadiumBox returns a Central Wallet credit reference, Desk keeps `CW:` followed by the positive ledger id. `CW:86` stays `CW:86` and is not rewritten to `RD86`.
- **Existing references preserved:** Numeric references and legacy `RD{id}` references remain valid. A response that omits the reference can still derive `RD{id}` from the local transaction id.
- **Invalid references rejected:** A zero id, leading zeros, lowercase `cw:`, and other malformed references are rejected instead of being rewritten.
- **No wallet or schema change:** No migration. No new credit. No `users_wallet` write. Refund completion stays on Desk. The RadiumBox Central Wallet destination flag is not enabled.
- Regression (verified on release candidate): RadiumBox wallet client, wallet refund execution, refund reference guard, and Central Wallet destination tests **60** passed.
- Rollback target: v4.1.9 / `87471510`.
- Prompt **RadiumDesk-P-04-10-117**.

## 4.1.9 — 2026-10-07 — Customer 360 Central Wallet

- **One customer wallet:** The Customer 360 wallet tab shows one verified Desk customer's Central Wallet: available balance, active reservations, and posted history from radiumbox.com, rdservice.in, and rdservice.net.
- **Identity stays on the server:** The case email only finds that one verified customer. The wallet id comes from the Desk customer record. A browser-supplied wallet id is ignored. A conflicting customer id, or a customer with no wallet id, leaves the wallet unresolved and does not show ₹0.
- **Agent access:** An agent with wallet view permission can open the tab. That permission does not open the Finance module.
- **No wallet or schema change:** No migration. No ledger write. No refund change. No `users_wallet` write.
- Regression (verified on release candidate): dedicated 360 wallet tests **17** passed. Central Wallet **166** passed, **4** skipped. Wallet/refund **78** passed and **1** pre-existing parent failure. Customer 360 **25** passed and **1** pre-existing parent failure.
- Rollback target: v4.1.8 / `ca6d59fd`.
- Prompt **RadiumDesk-P-04-10-113**.

## 4.1.8 — 2026-10-07 — Central Wallet customer transaction history

- **Customer wallet history:** RadiumBox can again show a customer's Central Wallet transaction history, including posted entries from other Radium sites on the same wallet.
- **Balance unchanged:** This release restores the history read only. It does not change wallet balances, ledger entries, reservations, or refunds.
- **Site reads preserved:** A site's own ledger read remains limited to that site. A valid wallet with no posted entries returns an empty history.
- **No schema change:** No migration. No `users_wallet` write. No refund completion.
- Regression (verified on release candidate): customer-history API **15** passed; Central Wallet plus wallet/refund regression **231** passed, **4** skipped.
- Rollback target: v4.1.7 / `7ba534c3`.
- Prompt **RadiumDesk-P-04-10-105**.

## 4.1.7 — 2026-10-07 — rdservice.in wallet refund references

- **Wallet refund completion:** rdservice.in wallet refunds can complete when the Central Wallet reference is `CW:` followed by a positive ledger id. Existing credits that already returned this reference can finish through the normal refund completion flow.
- **Existing references preserved:** Numeric wallet references and `RD` order references continue to be accepted.
- **Invalid references still rejected:** Malformed Central Wallet references, including a zero id, leading zeros, lowercase `cw:`, spaces, and other punctuation, remain rejected.
- **Checks unchanged:** Amount, currency, source, and refund-reference validation are unchanged. Replaying the same refund does not create a second Central Wallet credit.
- **No wallet or schema change:** No migration. No new credit, no `users_wallet` write, and no change to rdservice.in or payment flows.
- Regression (verified on release candidate): wallet/refund suite **65** passed, including the rdservice.in wallet refund client (**15**) and wallet refund execution (**20**).
- Rollback target: v4.1.6 / `584dd066`.
- Prompt **RadiumDesk-P-04-10-102**.

## 4.1.6 — 2026-10-07 — CA Sales Report e-invoice / IRN evidence columns

- **E-invoice evidence columns:** Sales Report parent sheet adds **E-Invoice / IRN Generation Status**, **E-Invoice / IRN Response Code**, and **E-Invoice / IRN Response Reason** after Acknowledgement. Values are read from persisted `e_invoice_records` via `StatutoryInvoice.eInvoiceRecord` — provider codes/messages are exported verbatim from stored `response_payload`; skip reasons and IRP field gaps are exported for non-submitted cases; invoices without an e-invoice record show an explicit not-available status/reason rather than implying failure.
- **GSTIN Format Status preserved:** Local GSTIN format validation remains a separate column and is unchanged.
- **Accounting behavior preserved:** Invoice grain, GST totals, Credit Note handling, payment channel logic, permissions/routes, and wallet/refund accounting unchanged. No migration. No IRN regeneration, wallet, refund-journal, statutory-adjustment, invoice cancellation, or Credit Note changes.
- Regression (verified on release candidate): CaMonthly unit + feature suite; AST300 export regression; Pint PASS.
- Rollback target: v4.1.5 / `08d30030`.
- Prompt **RadiumDesk-P-04-10-97**.

## 4.1.5 — 2026-10-07 — CA Sales Report State, Date_of_order, and GSTIN format

- **Shared State resolver:** `CaMonthlyReportStateResolver` centralizes buyer State for the Sales Report register. Precedence: invoice billing snapshot structured state → linked commerce order structured billing state → commerce `billing_state` → invoice `place_of_supply_state` → linked POS inventory sale structured billing state → linked service order structured billing state → service `billing_state` / `place_of_supply_state`. **GSTIN is not used as a State source.**
- **Preflight alignment:** Preflight State warnings now evaluate the exported register State column (same resolver as XLSX/CSV), not invoice snapshot alone.
- **Service Date_of_order fix:** Service invoices with non-numeric source IDs (e.g. `SVC-*`) resolve order date and order ID through `service_orders.order_number` instead of incorrectly casting `source_id` to integer zero.
- **GSTIN Format Status column:** Parent sheet adds **GSTIN Format Status** after GSTIN with values **Not present**, **Format valid — registration not verified**, or **Format invalid**. Uses local GSTIN format validation only — **does not verify GST registration status** and does not call an external GST taxpayer API.
- **Accounting behavior preserved:** Invoice grain, GST totals, Credit Note handling, payment channel logic, permissions/routes, and wallet/refund accounting unchanged. No migration. No wallet, refund-journal, statutory-adjustment, invoice cancellation, or Credit Note changes.
- Regression (verified on release candidate): CaMonthly unit + feature suite **186** passed; Pint PASS.
- Rollback target: v4.1.4 / `ad5047ac`.
- Prompt **RadiumDesk-P-04-10-91**.

## 4.1.4 — 2026-10-06 — Sales Report export correction

- **Sales Report filename:** XLSX/CSV/email downloads now use `sales-report-%s-%s.%s` instead of `ca-monthly-report-*`.
- **Main sheet columns:** Customer Type removed from the Sales Report parent sheet (remains on Refund & CN Review where applicable). **Product Name** added as a parent column sourced from `statutory_invoice_items.description`.
- **Desk State preserved:** Invoice billing snapshot → linked order structured billing state → `commerce_orders.billing_state`.
- **Branch Name preserved:** Existing `CaMonthlyReportBranchResolver`; column title **Branch Name**.
- **XLSX page setup:** `fitToPage` moved under `pageSetUpPr` (Excel-compatible); no longer on invalid `pageSetup` node.
- **Refund & CN Review preserved:** Second worksheet unchanged in scope.
- **Accounting behavior preserved:** Invoice grain, GST totals, Credit Note handling, permissions/routes, wallet/refund accounting unchanged. No migration. No wallet, refund-journal, or statutory-adjustment changes.
- Regression (verified on release candidate): focused Sales Report suite **52** passed (`CaMonthlyReportSalesReportTest`, `CaMonthlyReportPaymentChannelTest`, `CaMonthlyReportCaReadyExportTest`, `CaMonthlyReportPartialPaidToleranceTest`, `CaMonthlyReportXlsxCompatibilityTest`).
- Rollback target: v4.1.3 / `fe47927f`.
- Prompt **RadiumDesk-P-04-10-84**.

## 4.1.3 — 2026-10-06 — Central Wallet wallet-refund destination recovery + deploy safety

- **Central Wallet wallet-refund destination (source restore):** Reintroduces `GET /api/central-wallet/v1/wallet-refund-destination` and its dependency chain after the endpoint was lost during the v4.1.2 recovery overlay. Resolves Desk CWID for spoke wallet refund credits via canonical customer identity ensure — **read-only destination resolution; no ledger credit or refund execution in this endpoint.** Spending authorization and wallet refund execution remain separate.
- **Customer identity support:** Adds customer-identity tables, credential hashing, historical contact-index matching, and `desk_customer_id` on account links required by the destination endpoint. Migrations are additive; MariaDB production semantics unchanged. SQLite test compatibility restores ceremony partial unique indexes after the identity migration table rebuild.
- **Feature flags (defaults unchanged for production overlay):** `CENTRAL_WALLET_HISTORICAL_WALLET_VISIBILITY_ENABLED` defaults **false** — endpoint returns 503 until explicitly enabled post-deploy with contact index configured. `CENTRAL_WALLET_CUSTOMER_IDENTITY_ENSURE_ENABLED` and `CENTRAL_WALLET_WALLET_REFUND_DESTINATION_ENABLED` default **true** in source. **Not deployed; production remains v4.1.2 until a separate authorized deploy.**
- **Wallet/refund execution preserved:** No changes to `WalletRefundExecutor`, refund status transitions, CN flows, ledger debit/reservation APIs, or direct-ledger-debit gate behavior.
- **Deployment rsync safety:** Extends KVM deploy tooling with centralized deletion safety gate, dry-run `--dry-run` enforcement, read-only dry-run preflight separation from live release-tag validation, and hardened rsync excludes for local dev artifacts (`.env.sqlite`, `database/*.sqlite`, `.git`, `.DS_Store`, `.cursor/`). Filter-leak regression test added.
- **Service POS:** Inline Ex-GST price editing on Service POS catalog lines (included in release history).
- **Source-only release note:** This changelog describes repository capability at tagged release time. **Does not imply production deployment, production endpoint activation, or execution of pending wallet refunds (e.g. REF-67372).**
- Regression (previously verified on `8d5d88f0`): Central Wallet **151** passed / **4** skipped; WalletRefund **73/73**; WalletRefundDestination **20/20**; extended wallet-refund bundle **72/72**; security **8/8**; idempotency **6/6**; deployment-safety scripts PASS; Pint PASS.
- Rollback target: v4.1.2 / `59b717e7`.
- Prompts **RadiumDesk-P-04-10-64** through **RadiumDesk-P-04-10-71**.

## 4.1.2 — 2026-10-05 — CA-ready Sales Report

- **CA-ready Sales Report XLSX:** Sheet 1 adds CA handoff columns — Customer Type, Total GST, Payment Status, Credit Note Number/Status; Payment Channel renamed to **Payment Method**; line detail adds Unit Price, Discount, and GST Rate. Parent invoice grain, expandable product detail, and CSV parent-only export unchanged.
- **Refund & CN Review sheet:** Second XLSX sheet lists exception-only refunds completed in the reporting period that require CA/Finance review (not a full refund register). Scope documented in the sheet period row.
- **Product detail preserved:** Product Name (`statutory_invoice_items.description`) and Product Code / SKU (`statutory_invoice_items.sku`) remain on expandable line rows and web preview.
- **Refund review timing:** IRN age for CA classification is measured at **refund completion time** (`executed_at` / `closed_at`), not current time. Neutral review flags only — potential statutory Credit Note treatment (B2B + submitted IRN + full refund + no linked CN beyond cancellation window); refund-before-invoice timeline anomaly.
- **Refund vs Credit Note separation:** Refund amounts are reported separately from Credit Note Number, Status, and Amount. Refunds are not labelled as GST Credit Notes.
- **Accounting behavior preserved:** Invoice-level totals, GST calculations, Credit Note display on original invoices, permissions/routes, and wallet/refund accounting unchanged. No migration. No wallet, refund-journal, or statutory-adjustment changes.
- Regression (previously verified): CaMonthly report suite **146** passed; `CaMonthlyReportCaReadyExportTest` **7** passed; `CaMonthlyReportXlsxCompatibilityTest` **9** passed; Pint PASS.
- Rollback target: v4.1.1 / `77276772`.
- Prompt **RadiumDesk-P-04-10-41**.

## 4.1.1 — 2026-10-05 — Sales Report (CA Monthly register rename + product detail)

- **User-facing rename:** CA Monthly Report is now presented as **Sales Report** (navigation, page title, export email, XLSX sheet/title, audit label). Internal route identifiers (`finance.reports.ca-monthly.*`) and report ID (`statutory.ca_monthly`) unchanged for backward compatibility.
- **Product detail:** XLSX expandable line detail and web preview now expose **Product Name** (`statutory_invoice_items.description`) and **Product Code / SKU** (`statutory_invoice_items.sku`, blank when null).
- **Accounting grain preserved:** One invoice-level parent row per statutory invoice (22 columns); invoice totals, GST, and Credit Note aggregation unchanged. Multi-product invoices remain one parent row with expandable line detail in XLSX; CSV remains parent-only.
- **Credit Note behavior preserved:** Status column and separate credit-note rows unchanged; no refund-amount columns added.
- **No migration.** No wallet, refund-journal, or statutory-adjustment changes.
- Regression: `CaMonthlyReportSalesReportTest`, CA Monthly report suite, `FourMenuNavigationTest`.
- Rollback target: v4.1.0 / `8212bbc8`.
- Prompt **RadiumDesk-P-04-10-38**.

## 4.1.0 — 2026-10-02 — rdservice.net Central Wallet refund destination (companion, flag OFF)

- **rdservice.net wallet refunds:** When `RDSERVICE_NET_WALLET_REFUND_CREDIT_ENABLED=true` and the `rdservice_net` order-lookup spoke is configured, Desk wallet approvals and execution for RN/RA/RNP orders POST to rdservice.net `/api/integrations/v1/wallet-refunds`. The spoke resolves trusted identity and credits the authoritative Desk Central Wallet ledger — not a local spoke wallet.
- **Central Wallet hotfix:** `WalletController::appendLedgerEntry` closure now captures `$entryType` correctly (regression from v4.0.168 direct-debit gate refactor). Restores external ledger credit/debit append after gate check.
- **Fail-closed defaults:** Both `RDSERVICE_NET_WALLET_REFUND_CREDIT_ENABLED` and `RDSERVICE_NET_LOOKUP_ENABLED` remain **false**. With flags off, rdservice.net wallet approval/execution continues to reject with the existing Cashfree/other payout guidance.
- **Preserved:** rdservice.in and RadiumBox wallet refund clients/executors, Cashfree and bank-transfer payout paths, refund approval/outbox gates, and Central Wallet ledger SSOT unchanged. Desk does not trust spoke-provided CWIDs or create identity from contact fields alone.
- **Companion:** Requires rdservice.net `CENTRAL_WALLET_REFUND_DESTINATION_ENABLED` (also default **false**) from commit `c975940` (RDServiceNet-P-02-10-01). **Not deployed to production in this release.**
- Regression: `WalletRefundExecutionTest`, `WalletRefundRdServiceNetApprovalGuardTest`, `RdServiceNetWalletRefundClientTest`, `WalletRefundDestinationResolverTest`. Prompt **RadiumDesk-P-02-10-02**.
- Rollback target: v4.0.168 / `013ec2c6`.

## 4.0.168 — 2026-09-30 — Central Wallet external direct debit safety gate (default ON)

- **Safety gate:** `CENTRAL_WALLET_DIRECT_LEDGER_DEBIT_ENABLED` (default **true**) controls whether external site callers (`X-Site-Code`) may POST `entry_type=debit` to `/wallets/{cwid}/ledger-entries`. When false, rejects with **503** before idempotency/ledger mutation.
- **Preserved:** Reservation commit debits, credits, adjustments, reversals, balance migration, internal `central_wallet_service` callers, and all existing Central Wallet auth/source-system behavior unchanged.
- **Production intent:** Flag remains **true** — no change to current direct-debit availability until checkout cutover explicitly sets false.
- Regression: `CentralWalletDirectLedgerDebitGateTest` (**14**) + Central Wallet suite PASS. Prompt **RadiumDesk-P-30-09-14**.
- Rollback target: v4.0.167 / `f826d9e3`.

## 4.0.167 — 2026-09-30 — Central Wallet reservation lifecycle foundation (additive, flag OFF)

- **Reservation foundation:** State machine, `ReservationService`, API routes/controllers, expiry job, source-system security, and reversal linkage for Central Wallet holds (reserve → commit/release/expire).
- **Migrations (additive only):** `central_wallet_reservations` table with wallet/state/expiry indexes; `original_ledger_entry_id` reversal-linkage column on `central_wallet_ledger_entries`. No balance backfill, no historical wallet migration.
- **Feature flag:** `CENTRAL_WALLET_RESERVATIONS_ENABLED` remains **false** in production — reservation endpoints gated; no operational reservation activity.
- **Preserved:** Existing ledger debit/credit, wallet refund, ceremony, M2, cross-site linking, and balance-migration infrastructure unchanged. No RadiumBox or rdservice.in changes.
- Regression: `CentralWalletReservationTest` and Central Wallet suite **127** tests (**123** pass / **4** skip). Prompt **RadiumDesk-P-30-09-11**.
- Rollback target: v4.0.166 / `6b1ee86d`.

## 4.0.166 — 2026-09-30 — Login page rectangular logo

- **Login:** Guest layout now uses canonical transparent rectangular `brand/logo.png` (196px max-width, Invoice-aligned) instead of compact `brand/icon.svg`.
- **Preserved:** Sidebar expanded/collapsed branding, outgoing email `logo.png` header, authentication flow, canonical logo assets. No migrations.
- Regression: `PlatformIdentityTest` login branding PASS; `EmailMasterLayoutTest` PASS. Prompt **RadiumDesk-P-30-09-07**.
- Rollback target: v4.0.165 / `b8fa4104`.

## 4.0.165 — 2026-09-30 — Desk branding logo fixes

- **Email:** Outgoing notification headers use email-safe `brand/logo.png` instead of `brand/icon.svg` (SVG blocked by many mail clients).
- **Login:** Transparent compact `icon.svg` on the guest login card.
- **Sidebar:** Expanded state shows rectangular `logo.png` on a white brand header; collapsed state keeps compact `icon.svg`. Removed CSS `brightness(0) invert(1)` filter that rendered an unreadable white blob.
- **Preserved:** Authentication flow, sidebar expand/collapse, email master layout, canonical logo assets. No migrations.
- Regression: branding/email/platform identity tests PASS. Prompt **RadiumDesk-P-30-09-05**.
- Rollback target: v4.0.164 / `48d14d49`.

## 4.0.164 — 2026-09-30 — Incoming email OOM + automation sync label hotfix

- **Incoming email OOM:** `IncomingEmailAttentionCategoryService::knownCustomerEmails()` now uses database-side `DISTINCT` before `pluck('customer_email')`, so repeat customer orders no longer materialize one PHP string per order row (verified 128MB production OOM on dashboard email-intake KPI path).
- **Automation snapshot:** `AutomationOperationsValidationCollector::radiumBoxSyncLabel()` delegates to `RadiumBoxEnrichmentSyncStatus::label()` for all seven sync statuses, fixing `UnhandledMatchError` on `HandoffPending`, `HandoffFailed`, and `ReconciliationRequired` during `automation:snapshot`.
- **Preserved:** Soft-delete scope on order lookup, intake categorization semantics, and existing labels for the original four sync statuses. No `memory_limit` change. `OrderIdentityValidationAnalyzerService` unchanged.
- Regression: `IncomingEmailAttentionCategoryServiceTest` (**3/3**), `AutomationOperationsValidationCollectorSyncLabelTest` (**3/3**). Prompt **RadiumDesk-P-30-09-04**.
- Rollback target: v4.0.163 / `88a9c7dc`.

## 4.0.163 — 2026-09-30 — Central Wallet cross-site linking + migration safety infrastructure

- **Cross-site ceremony:** `CrossSiteCeremonyResolver` resolves existing CWID across sites via verified phone hash when `CENTRAL_WALLET_CROSS_SITE_CEREMONY_ENABLED=true` and explicit `cross_site_link_authorization_ref` is supplied; `provision_action: resolved_cross_site_existing`.
- **Cohort gate:** `CENTRAL_WALLET_CROSS_SITE_CEREMONY_COHORT_ENABLED` + `CENTRAL_WALLET_CROSS_SITE_CEREMONY_COHORT_LOCAL_USER_IDS` fail-closed before cross-site resolution (default **OFF** / empty).
- **Migration safety:** `central_wallet_balance_migrations` table, cutover service/controller, state machine; `CENTRAL_WALLET_BALANCE_MIGRATION_EXECUTION_ENABLED` default **false** (no money movement).
- **Spoke client:** `HttpWalletMigrationSpokeClient` for rdservice.in lock/retire/status APIs; reconciliation verify before `RECONCILED`.
- **Preserved:** M2 confirm, ceremony complete, revoke, ledger, wallet refund flows unchanged. No production migration execution in this release.
- Regression: Central Wallet suite **132** tests (**128** pass / **4** skip). Prompt **RadiumDesk-P-28-09-07**.
- Rollback target: v4.0.162 / `efceb854`.

## 4.0.162 — 2026-09-30 — Central Wallet account-link revoke API

- **Revoke endpoint:** `POST /api/central-wallet/v1/account-links/{link_id}/revoke` exposes `AccountLinkService::revokeLink` through the established Central Wallet API boundary.
- **Authorization:** Bearer integration token plus caller `X-Site-Code`; `local_user_id` in request body must match the link row; cross-site and cross-user revoke rejected.
- **Idempotency:** Uses existing idempotency service; already-revoked links return **200** without duplicate audit events.
- **Preserved:** CWID, Central Wallet ledger, ceremony identity, M2 confirm, ceremony complete, balance, and wallet refund flows unchanged. No migration.
- Regression: `CentralWalletApiTest` (**24/24** PASS), Central Wallet feature suite (**76** tests, **72** passed, **4** skipped), `AccountLinkServiceTest` (**2/2** PASS). Prompt **RadiumDesk-P-28-09-02**.
- Rollback target: v4.0.161 / `cfafd2e9`.

## 4.0.161 — 2026-09-29 — Central Wallet ceremony wallet uniqueness MariaDB 11.8.8 fix

- **Migration fix:** `active_site_wallet_uniq_key` STORED generated column now wraps `central_wallet_id` with `RTRIM()` so MariaDB 11.8.8 accepts the wallet active-link uniqueness index (`CHAR(36)` in `CONCAT()` previously failed with error 1901).
- **Production resume:** Idempotent against current partial state where `active_site_user_uniq_key` and `cw_account_links_site_user_active_uq` already exist but wallet column/index are absent after the failed v4.0.160 deploy attempt.
- **Invariants preserved:** One active account link per `(site_code, local_user_id)` and per `(site_code, central_wallet_id)`; multiple inactive links permitted; different site codes remain independent.
- **Unchanged:** Ceremony complete API, M2 confirm, ledger, wallet refund, hardware shipping migration, and existing site-user generated column/index.
- Regression: `CentralWalletCeremonyMigrationTest` (**8/8**), `CentralWalletCeremonyMariaDbMigrationTest` (**5/5** on MariaDB 11.8.8), full Central Wallet regression (**85/85** PASS). Prompt **RadiumDesk-P-25-09-127**.
- Rollback target: v4.0.160 / `c0057afc`.

## 4.0.160 — 2026-09-29 — Central Wallet ceremony migration MariaDB compatibility fix

- **Migration fix:** `2026_09_28_150000_create_central_wallet_ceremony_tables` now uses idempotent table/index creation and MariaDB-compatible STORED generated columns for partial unique active-link constraints (replaces unsupported functional `IF()` unique indexes that failed on MariaDB 11.8.8).
- **Production resume:** Safe to re-run on partial state where ceremony tables already exist but migration remained Pending after v4.0.159 deploy attempt.
- **Invariants preserved:** One active account link per `(site_code, local_user_id)` and per `(site_code, central_wallet_id)`; multiple inactive links permitted.
- **Unchanged:** Ceremony complete API, M2 confirm, ledger, wallet refund, and already-applied `2026_09_28_120000_add_hardware_external_shipping` migration.
- Regression: `CentralWalletCeremonyMigrationTest` (**6/6**), `CentralWalletCeremonyCompleteTest`, Central Wallet API/ledger, and `WalletRefundExecutionTest` (**79/79** PASS). Prompt **RadiumDesk-P-25-09-124**.
- Rollback target: v4.0.156 / `c7ec5c5e` (pre-ceremony production baseline).

## 4.0.159 — 2026-09-29 — Central Wallet ceremony complete API on mainline

- **Mainline integration:** Merge `release/central-wallet-ceremony-v4.0.158` (reviewed @ `8ebabab1` / tag `v4.0.158`) into `main` for deploy-ready Central Wallet automatic linking.
- **Ceremony complete endpoint:** `POST /api/central-wallet/v1/ceremony/complete` atomically validates Box-signed ceremony proof, resolves or creates CWID by `(site_code, local_user_id)`, and creates an active account link in one transaction.
- **Proof validation:** Per-site HMAC-SHA256 ceremony verification ref with 5-minute TTL, single-use JTI consumption, and `verified_phone_e164_hash` as evidence only (not identity).
- **Identity model:** Ceremony identity keyed by site-local account (`site_code` + `local_user_id`); phone hash is verification evidence, not the primary identity key.
- **Migration:** `2026_09_28_150000_create_central_wallet_ceremony_tables` adds `central_wallet_ceremony_identities` and `central_wallet_ceremony_proof_consumptions` (additive; no changes to existing CW tables).
- **Config support:** `CENTRAL_WALLET_CEREMONY_SIGNING_SECRET_RADIUMBOX_COM` and `CENTRAL_WALLET_CEREMONY_SIGNING_SECRET_RDSERVICE_IN` (env-only; not provisioned in this release).
- **Preserved:** Existing M2 confirm API, ledger read/write APIs, wallet refund orchestration, and unrelated Desk functionality unchanged.
- Regression: `CentralWalletCeremonyCompleteTest` (**19/19** PASS) plus Central Wallet, wallet refund, and ledger regression suites. Prompt **RadiumDesk-P-25-09-122**.
- Rollback target: v4.0.156 / `c7ec5c5e`.

## 4.0.158 — 2026-09-29 — Central Wallet ceremony complete API (automatic linking)

- **Ceremony complete endpoint:** `POST /api/central-wallet/v1/ceremony/complete` atomically validates Box-signed ceremony proof, resolves or creates CWID by `(site_code, local_user_id)`, and creates an active account link in one transaction.
- **Proof validation:** Per-site HMAC-SHA256 ceremony verification ref with 5-minute TTL, single-use JTI consumption, and `verified_phone_e164_hash` as evidence only (not identity).
- **Identity model:** Ceremony identity keyed by site-local account (`site_code` + `local_user_id`); phone hash is verification evidence, not the primary identity key.
- **Migration:** `2026_09_28_150000_create_central_wallet_ceremony_tables` adds `central_wallet_ceremony_identities` and `central_wallet_ceremony_proof_consumptions`.
- **Config support:** `CENTRAL_WALLET_CEREMONY_SIGNING_SECRET_RADIUMBOX_COM` and `CENTRAL_WALLET_CEREMONY_SIGNING_SECRET_RDSERVICE_IN` (env-only; not provisioned in this release).
- **Preserved:** Existing M2 confirm API, ledger read/write APIs, wallet refund orchestration, and unrelated Desk functionality unchanged.
- Regression: `CentralWalletCeremonyCompleteTest` (**19/19** PASS) plus Central Wallet, wallet refund, and ledger regression suites. Prompt **RadiumDesk-P-25-09-116**.
- Rollback target: v4.0.156 / `c7ec5c5e`.

## 4.0.156 — 2026-09-28 — Shiprocket courier reassignment reconciliation (RBP611)

- **Reconcile Courier Reassignment:** When Shiprocket Admin reassigns a bound AWB shipment to a new courier/AWB, Desk can realign local shipment state from provider search without calling assign, pickup, label, or manifest APIs.
- **Audit trail:** Prior AWB, courier, and label URL are preserved in `shipment_events` (`source=reconcile`, `activity=awb_reassigned`); stale labels are cleared; `pickup_requested_at` is retained.
- **Safety:** Verifies `external_shipment_id` and `external_order_id`; idempotent when already aligned; refuses when manifest exists or identity mismatches. Existing AWB bind/reconcile overwrite guards unchanged.
- Regression: `HardwareFulfilmentP5ShipmentTest` reconcile filter (**9/9** PASS). Prompt **RadiumDesk-P-25-09-110**.
- Rollback target: v4.0.155 / `d5ffc924`.

## 4.0.155 — 2026-09-28 — GraceExpired validation-failure shift-admin fallback

- **Assignment:** When automation grace expires with serial validation failure and Support round-robin has no eligible agents, assign the configured shift-admin fallback (`ReadyQueueAdmin` / `AfterHoursSupport`) instead of leaving the case permanently unassigned.
- Reuses the existing capability fallback resolver and `assignment.day_shift_admin_user_id` configuration; does not weaken serial validation or normal Support workforce eligibility rules.
- Audit event: `assignment.grace_expired_validation_failed_fallback` with override reasons `grace_expired_validation_failed_shift_admin` / `grace_expired_validation_failed_after_hours_shift_admin`.
- **Preserved:** Validation-success Ready Queue path, validation-failure Support RR when agents are available, intake/missed-call fallback, and safe unassigned behavior when fallback is disabled.
- Regression: `GraceExpiredValidationFailedAssignmentFallbackTest` (**8/8**), assignment regression suite (**41/41**), `SerialValidationTest` (**4/4**) PASS. Prompt **RadiumDesk-P-25-09-106**.
- Rollback target: v4.0.153 / `cca1a6e2` (production pre-release) or v4.0.154 / `fe1acd9b` (includes AST300 SKU mapping only).

## 4.0.154 — 2026-09-28 — RadiumBox hardware SKU mapping (RBP556 AST300 L1)

- Add Owner-approved radiumbox.com `channel_sku_maps` seed configuration for `model_id` **1412** (`PAAST300L1` → `RBAST300L1`).
- Resolves **Product mapping required** for hardware fulfilment order RBP556 and other Box orders carrying AST300 L1 `model_id` 1412.
- Production requires `php artisan desk:seed-radiumbox-hardware-sku-maps --apply` after deploy (separate Owner gate).
- Regression: `SeedRadiumboxHardwareSkuMapsCommandTest`, `RadiumboxHardwareSkuMapResolutionTest` (**12/12** PASS). Prompt **RadiumDesk-P-25-09-104**.
- Rollback target: v4.0.153 / `cca1a6e2`.

## 4.0.153 — 2026-09-28 — Central Wallet M2 account-link confirm API (inert; flags OFF)

- **M2 Desk confirm endpoint:** `POST /api/central-wallet/v1/account-links/{link_id}/confirm` binds Box-verified OTP ceremony to Desk-authoritative account-link confirmation.
- **Verification method binding:** Rejects confirm when `verification_method` does not match the pending link (fail-closed).
- **Owner-approved M2 definition:** authenticated RadiumBox session + explicit Connect Wallet intent + single Interakt WhatsApp OTP + server-side verification + Desk confirm — **no second OTP channel**.
- **Feature flags OFF by default:** `CENTRAL_WALLET_ENABLED`, `CENTRAL_WALLET_API_ENABLED`, and `CENTRAL_WALLET_RECONCILIATION_ENABLED` remain `false`. No account linking enablement in this release.
- **No activation in this release:** No deploy, production migrations, shadow projection, reconciliation runs, or customer-visible Central Wallet behavior.
- **Preserved:** v4.0.152 Central Wallet foundation, existing `users_wallet` ledger, Desk wallet refund credit/reversal, statutory refund adjustment (flagged OFF), rd-orders, and Cashfree-only checkout behavior unchanged.
- Regression: Central Wallet API **17/17**, wallet refund execution **16/16**, broader Central Wallet|WalletRefund filter **100/100** PASS; Pint on changed files PASS.
- Rollback target: v4.0.152 / `e4f115bc`.
- Prompt **RadiumDesk-P-25-09-101** (isolated release branch construction gate).

## 4.0.152 — 2026-09-28 — Central Wallet Phase 1 foundation (inert; flags OFF)

- **Central Wallet hub (Desk):** Phase 1 foundation module under `app/CentralWallet/` — UUID v4 CWID, account links, append-only ledger, 90-day idempotency, audit events, reconciliation scaffold, and integration API v1 routes.
- **Desk-R4.a read API:** Read-only `GET` ledger query endpoints with caller isolation (`source_system === X-Site-Code`), keyset pagination, and filters for RadiumBox shadow reconciliation.
- **Feature flags OFF by default:** `CENTRAL_WALLET_ENABLED`, `CENTRAL_WALLET_API_ENABLED`, and `CENTRAL_WALLET_RECONCILIATION_ENABLED` default to `false`. API middleware is fail-closed (503) while disabled; scheduled reconciliation and idempotency purge jobs are gated off.
- **No activation in this release:** No wallet balance migration, account auto-linking, shadow projection, reconciliation runs, spoke checkout wiring, or customer-visible Central Wallet behavior.
- **Migrations (additive):** `central_wallet_*` foundation tables (7 tables) + ledger read indexes. **Not production-run in this release gate.**
- **Preserved:** Existing `users_wallet` ledger, Desk wallet refund credit/reversal, idempotency, authentication, rd-orders, and Cashfree-only checkout behavior unchanged.
- Regression: Central Wallet **47/47**, R4.a read API **13/13**, wallet/refund regression **48/48** (`--filter=WalletRefund`) PASS; Pint + `npm run build` PASS.
- Rollback target: v4.0.151 / `7d565746`.
- Prompt **RadiumDesk-P-25-09-97** (merge + release-prep gate).

## 4.0.151 — 2026-09-27 — Full refund statutory adjustment (feature-flagged OFF)

- **Post-refund statutory adjustment (v1):** On `RefundCompleted`, enqueue asynchronous statutory adjustment for **completed full refunds only** via `refund_statutory_adjustments` + outbox → `RefundStatutoryAdjustmentService` → existing `StatutoryInvoiceCancellationOrchestrator`.
- **Eligibility guards:** Requires linked issued tax invoice, cumulative full-refundable amount, idempotent skips for partial refunds, POS boundary, already-cancelled invoices, and existing credit notes.
- **Refund safety:** Refund completion remains financially successful even if statutory processing fails; IRN/CN work is outside the refund transaction.
- **Feature flag OFF by default:** `refunds.statutory_adjustment.enabled` / `REFUNDS_STATUTORY_ADJUSTMENT_ENABLED` defaults to `false`. **Not production-enabled in this release.**
- **Migration:** additive `refund_statutory_adjustments` table only.
- **Excluded:** partial-refund automatic CNs, POS automatic adjustment, historical September backfill, live WhiteBooks/NIC verification.
- Regression: `OrderStatutoryInvoiceResolverTest`, `RefundStatutoryAdjustmentTest`, refund/statutory/CN suites (**105** focused tests PASS).
- Rollback target: v4.0.150 / `10ffad34`.
- Prompt **RadiumDesk-P-25-09-79**, release gate **P-25-09-80**.

## 4.0.150 — 2026-09-27 — Refund reference and execution ID separation

- **System-generated refund references:** Canonical `reference_no` remains allocated by `RefundReferenceService`; create requests reject manual `reference_no` overrides.
- **Execution input guards:** `RefundExecutionInputGuard` blocks Desk `REF-*` values from being submitted as `execution_reference_no` or `execution_transaction_id` on manual completion.
- **Wallet execution:** Manual execution reference/transaction inputs are stripped for wallet-approved refunds; provider-generated wallet transaction IDs and payout references remain authoritative.
- **UI clarity:** Execute and revoke panels distinguish Desk refund reference, wallet transaction ID, and external payout reference.
- **No migration.** No wallet/Cashfree executor changes. Historical refund records unchanged.
- Regression: `RefundExecutionReferenceGuardTest` + focused refund/wallet/revoke suites (**60** focused tests PASS).
- Rollback target: v4.0.149 / `aa1cb053`.
- Prompt **RadiumDesk-P-25-09-71**.

## 4.0.149 — 2026-09-27 — Cashfree refund GET lookup

- **Read-only PG API:** `CashfreeApiClient::getOrderRefunds()` and `getRefund()` add GET-only refund lookup for Cashfree orders; shared list parsing with existing payment lookup; `isPgApiConfigured()` separates PG API credentials from webhook HMAC config.
- **No refund execution:** No POST/PUT/PATCH/DELETE provider calls; no Desk refund mutations.
- Regression: `CashfreeApiClientRefundLookupTest` + existing Cashfree config tests (**20** focused tests PASS).
- Rollback target: v4.0.148 / `4340a93b`.
- Prompt **RadiumDesk-P-25-09-61**.

## 4.0.148 — 2026-09-27 — Refund execution-method re-route

- **Controlled re-route:** `RefundExecutionMethodRerouteService` adds an explicit audited action to move `pending_execution` wallet-approved refunds to `approved_refund_method=cashfree` when no automated wallet destination exists for the order source (e.g. legacy `rdservice.net` rows like REF-67329).
- **Permission:** `refunds.reroute_execution_method` granted to admin, operations_admin, and superadmin only; dedicated ops panel on refund show. No provider/API calls during re-route.
- **Safety:** Requires original payment evidence; idempotent when already Cashfree; amount/order/payment state unchanged; audit event `refund.execution_method_rerouted` records previous/new method, operator, reason, order/refund references, and original payment reference.
- **Post re-route:** `RefundExecutorResolver` selects `ManualRefundExecutor` for Cashfree completion (manual UTR/txn attestation; no Cashfree API).
- **Preserved:** v4.0.147 `rdservice.net` wallet approval guard and supported wallet routing for `rdservice.in` / `radiumbox.com`.
- **No migration.** Seeder adds permission only.
- Regression: `RefundExecutionMethodRerouteTest` + wallet guard suites (**22** focused reroute/guard tests PASS).
- Rollback target: v4.0.147 / `3c9fa39e`.
- Prompt **RadiumDesk-P-25-09-65**.

## 4.0.147 — 2026-09-27 — rdservice.net wallet-approval guard

- **Refund approval guard:** `WalletRefundDestinationResolver` rejects `approved_refund_method=wallet` for `rdservice.net` orders (RN/RA/RNP) at review time with a clear validation error; Cashfree and other supported payout methods remain available.
- **Execution fail-closed preserved:** No `RdServiceNetWalletRefundClient`; unsupported wallet execution returns an explicit message that no automated wallet-credit destination is configured and the refund must use a supported payout method.
- **Supported wallet routing unchanged:** `rdservice.in` → `RdServiceInWalletRefundClient`; `radiumbox.com` → `RadiumBoxWalletRefundClient`.
- **No migration.** Does not execute, approve, delete, or mutate REF-67329, REF-67347, or any production refund records.
- Regression: `WalletRefundRdServiceNetApprovalGuardTest`, wallet destination resolver, and wallet execution suites (**32** focused guard tests PASS).
- Rollback target: v4.0.146 / `fbb696bd`.
- Prompt **RadiumDesk-P-25-09-63**.

## 4.0.146 — 2026-09-27 — Credit note billing-address inheritance

- **Credit note IRN readiness:** `StatutoryBillingStructuredResolver` resolves authoritative structured billing from the original invoice’s commerce/POS/service sources when minting a >24h B2B credit note; fail-closed if IRN-complete billing cannot be snapshotted (prevents `missing_buyer_pin` / `missing_buyer_loc` skips on `CancellationAdjustment` credit notes).
- Regression: commerce fallback (INV-0767138 pattern), POS sale fallback, idempotency, outbox submit path, hardware historical duplicate beyond-window CN.
- Prompt **RadiumDesk-P-25-09-59**.

## 4.0.145 — 2026-09-27 — Statutory cancellation workflow and credit note foundation

- **Unified cancellation orchestrator:** Canonical policy-driven statutory cancellation for Finance, POS, and historical duplicate fulfilment paths with idempotency and audit trail.
- **B2B IRN &lt;24h:** EWB stub → IRN cancellation (fail-closed) → original invoice **Cancelled**; no credit note.
- **B2B IRN &gt;24h:** Original invoice remains **Issued**; GST credit note issued and linked; CN IRN queued; CA Monthly nets credit-note amounts.
- **B2C:** Local invoice cancellation without IRN workflow.
- **Historical duplicate protection:** Hardware historical duplicate cancellation routes through the orchestrator; regression coverage for IRN age and provider-failure paths.
- **Credit note foundation:** `original_statutory_invoice_id` migration + DB unique constraint (one CN per original); application idempotency and race handling.
- **WhiteBooks CANCEL adapter:** `POST /einvoice/type/CANCEL/version/V1_03` integration (code-derived; **live contract not verified**).
- **CN IRN payload:** CRN mapper, `RefDtls`, and eligibility fixtures (**live CRN GENERATE not verified**).
- **Migrations:** `2026_09_26_220000_add_original_statutory_invoice_id_to_statutory_invoices`, `2026_09_26_230000_add_unique_credit_note_original_statutory_invoice_id`.
- **Provider configuration unchanged by this release:** `STATUTORY_EINVOICE_PROVIDER` remains `none` until a separate operational gate enables WhiteBooks. With provider `none`, B2B IRN-required cancellations fail closed (no local cancel).
- Regression: statutory cancellation gate suite (**195** tests), CA Monthly paired original+CN netting, WhiteBooks CANCEL `Http::fake` coverage, historical duplicate IRN regressions.
- Rollback target: v4.0.144 / `d0323e79`.
- Prompts **RadiumDesk-P-25-09-47** through **P-25-09-51**.

## 4.0.144 — 2026-09-26 — Deprecate legacy deployed-commit release marker

- **Release identity:** Document that `storage/app/private/release.json` is the sole authoritative deployed release manifest on KVM. `storage/app/deployed-commit.txt` is deprecated legacy metadata and must not be used by operators.
- **KVM deploy:** Post-deploy cleanup removes orphaned `storage/app/deployed-commit.txt` if present (does not sync or recreate it).
- Rollback target: v4.0.143 / `fdf5e57f`.
- Prompt **RadiumDesk-P-25-09-44**.

## 4.0.143 — 2026-09-26 — CA Monthly header-discount reconciliation

- **CA Monthly preflight:** Invoice-grain reconciliation now subtracts statutory header `discount` from the identity check (`taxable − discount + shipping + IGST + CGST + SGST + rounding = invoice_value`). Fixes false non-reconciling preflight for POS invoices such as INV-076768 where header discount bridges line gross to invoice total. Reporting/export 22-column contract unchanged; no statutory invoice mutations.
- Regression: CA Monthly suite (**148** tests incl. header-discount and rounding preflight cases); 22-column Payment Channel contract preserved.
- Rollback target: v4.0.142 / `1851472a`.
- Prompt **RadiumDesk-P-25-09-43**.

## 4.0.142 — 2026-09-26 — AST300 rdservice.in zero-value statutory invoice prevention

- **Root cause fix:** AST300 L1 paid rdservice.in renewals with Cashfree evidence but support-only commerce ingest (`RD Technical Support — included` at ₹0) now repair into an authoritative billable service line before statutory mint, using existing inclusive GST (`GstSplitService`) and product metadata (`rd_service_name`, serial, AST300 identity).
- **Ingest guard:** Paid rdservice.in channel ingest rejects support-only zero-value payloads at validation; unpaid support-only payloads remain accepted but not invoice-eligible.
- **Mint protection preserved:** `NO_BILLABLE_LINES` gate unchanged — included-only orders stay ineligible; repaired paid AST300 orders become eligible only after billable commerce lines exist.
- **Idempotent:** Repeated ingest/repair/mint does not duplicate billable lines, statutory invoices, or companion support rows; commerce orders already linked to a statutory invoice are not repaired.
- **No migration.** Does not alter the nine historical corrected invoices (P-25-09-41), payment records, or customer identity.
- Regression: new `RdServiceInAst300CommerceSnapshotTest` (**14** scenarios), channel ingest guard tests, statutory mint/GST/hardware/RadiumBox protected suites, CA Monthly export channel checks; Pint + build PASS.
- Rollback target: v4.0.141 / `2bb2e8c7`.
- Prompt **RadiumDesk-P-25-09-42**.

## 4.0.141 — 2026-09-26 — CA Monthly XLSX Excel Desktop compatibility

- **Excel Desktop fix:** CA Monthly XLSX export now packages a complete OOXML workbook for Microsoft Excel Desktop — adds minimal `xl/styles.xml`, workbook `bookViews`, worksheet `dimension`, valid `pageSetup`, and correct content-type/relationship wiring. Fixes production export unreadable-content failure on full-period workbooks (e.g. export #11, 7264 invoice rows).
- **Package validation:** New `CaMonthlyReportXlsxPackageValidator` runs after every XLSX write; generation fails fast if Excel-required parts are missing.
- **Contract preserved:** 22-column CA Monthly register unchanged (Payment Channel only; no Payment Method / Payment Reference). Reporting period subtitle, payment-channel logic, cancelled-invoice inclusion/exclusion, and all statutory row values unchanged.
- **No migration.** XLSX writer, validator, tests, and docs only.
- Regression: CA Monthly suite (**141** tests incl. XLSX compatibility), payment channel / Partial Paid tolerance / cancellation / GST / identity protected suites unchanged vs v4.0.140 baseline.
- Rollback target: v4.0.140 / `adda4806`.
- Prompts **RadiumDesk-P-25-09-34** through **P-25-09-36**.

## 4.0.140 — 2026-09-26 — CA Monthly Partial Paid tolerance and payment column simplification

- **Partial Paid rule:** Inclusive ₹1.00 tolerance — differences at or below ₹1.00 are treated as fully paid; actual channel (CF / HDFC M / HDFC D / Cash) retained when determinable. Fixes INV-67642, INV-67643, and INV-67506 (₹0.01 difference → **CF**, not Partial Paid).
- **CA export contract (22 columns):** Payment Channel only; Payment Method and Payment Reference removed from CA-facing XLSX/preview (underlying data and internal resolvers unchanged).
- **No migration.** Reporting layer, views, docs, and tests only.
- Regression: CA Monthly suite (**131** tests), statutory cancellation/GST/reconciliation/identity protected suites unchanged vs v4.0.139 baseline.
- Rollback target: v4.0.139 / `061970bc`.
- Prompts **RadiumDesk-P-25-09-31** through **P-25-09-32**.

## 4.0.139 — 2026-09-26 — CA Monthly reporting corrections (branch, status, payment channel, goods)

- **CA Monthly export contract (24 columns):** Branch normalization (`radium_delhi` / `DELHI-RETAIL` → `Delhi`; blank when no authoritative source); **Status** (Issued / Cancelled / Credit Note); Order Type **Goods** for POS hardware; **Payment Channel** (`CF`, `HDFC M`, `HDFC D`, `Cash`, `Unpaid`, `Partial Paid`) with Payment Method and Payment Reference retained for reconciliation.
- **Reporting period:** Filter remains `statutory_invoices.issued_at`; XLSX subtitle displays `Reporting period (invoice issue date): DD-MMM-YYYY to DD-MMM-YYYY`.
- **Cancelled invoices:** Included at invoice grain with original values and Status = Cancelled; excluded from summary totals only.
- Preserves exact statutory invoice amounts (no cosmetic rounding); does not modify statutory financial records, product/category master data, or production v4.0.138 behavior.
- **No migration.** Reporting layer, views, docs, and tests only.
- Regression: CA Monthly suite (**114** tests incl. corrections + payment channel), statutory reconciliation/GST/identity protected suites unchanged vs v4.0.138 baseline.
- Rollback target: v4.0.138 / `24542963`.
- Prompts **RadiumDesk-P-25-09-25** through **P-25-09-29**.

## 4.0.138 — 2026-09-26 — CA Monthly Report preflight, export hardening, and Super Admin download audit

- **CA Monthly Report (Gate 1):** Super Admin-only async preflight endpoint; ordinary Admin page load skips the full preflight scan; non-reconciling invoice diagnostics preserved (not suppressed); download readiness gating until preflight/export complete; XLSX cell XML sanitization (`CaMonthlyReportXmlCellEncoder`) and DOM validation before packaging.
- **CA Monthly Report (Gate 2):** Super Admin-only paginated **Report Download History**; sync quick downloads create `ca_monthly_report_exports` records; `audit_logs` event `ca_monthly_report.download_response_initiated` records user identity, timestamp, reporting period, format, row count, export ID, generation duration, and status without duplicate polling noise or false positives on failed exports.
- **Login security:** Hide What's New modal and version footer from unauthenticated guest layout (`guest.blade.php`); regression in `PlatformIdentityTest`.
- Preserves v4.0.137 service statutory GST B2B/B2C issuance rule, reconciliation backlog fix, customer identity protection, sale-time buyer snapshot, IRN/idempotency, Finance manual invoice, and checkout/payment behavior.
- **No migration.** Code, views, routes, config, and tests only.
- Regression: `CaMonthlyReportTest` + export/reconciliation/XML encoder suites (**91** focused CA Monthly tests), `PlatformIdentityTest` login metadata gate, protected statutory/GST/identity suites unchanged vs v4.0.137 baseline.
- Rollback target: v4.0.137 / `bea9a28f` (application); production overlay rollback restores pre-overlay backup `p-25-09-22-ca-monthly-20260926T071705Z`.
- Prompts **RadiumDesk-P-25-09-21** through **P-25-09-23**.

## 4.0.137 — 2026-09-26 — Service statutory GST B2B/B2C issuance rule

- At service statutory mint, classify paid orders with valid GSTIN and consistent billing state as B2B; invalid, incomplete, or state-mismatched GSTIN issues immediate B2C via the existing mint path (no customer verification workflow).
- Customer 360 shows a concise note on issued GST-based B2C invoices (`GSTIN invalid`, `GSTIN incomplete`, or `GSTIN/state mismatch`).
- Preserves v4.0.136 service statutory reconciliation backlog fix, hardware serial immutability, Finance manual issue, IRN/idempotency, and checkout/payment behavior.
- **No migration.** Code and tests only. Does not auto-remediate historical B2B GSTIN/state mismatches (e.g. RD993, RD2304, RD3646, RD4070, RD6277).
- Regression: `ServiceStatutoryInvoiceReconciliationBacklogTest` (13), `ServiceStatutoryGstB2bB2cIssuanceTest` (6), `ServiceStatutoryIssuanceTest` (31). Prompts **RadiumDesk-P-25-09-15** through **P-25-09-17**.
- Rollback target: v4.0.136 / `b35e8ca8`.

## 4.0.136 — 2026-09-25 — Service statutory invoice reconciliation backlog fix

- Fix reconciliation starvation caused by a static first-100 candidate row limit: scan the full online-service candidate set with a mint-attempt budget instead of capping the query at 100 rows.
- Narrow reconciliation candidates at SQL level to online service source ids and exclude `hardware_fulfilment` rows so hardware/non-service backlog does not consume scan budget.
- Clarify `batch_limit` as maximum mint attempts per scheduler run; add `max_scan_per_run` safety bound (default 10,000).
- Resolve rdservice.net RA/RN service orders to the correct commerce channel when minting via support-order reconciliation.
- Preserve B2B GSTIN/state validation, hardware serial immutability, Finance manual issue, IRN/idempotency, and v4.0.135 customer identity behavior.
- **No migration.** Code and config only. Does not auto-remediate B2B GSTIN/state mismatches (e.g. RD993, RD2304).
- Regression: `ServiceStatutoryInvoiceReconciliationBacklogTest` (13), statutory mint retry, Finance manual issue, customer identity, issuance, and hardware serial gate suites.
- Rollback target: v4.0.135 / `74bfbaa5`.

## 4.0.135 — 2026-09-25 — POS customer identity conflict handling

- Block silent legal-identity overwrite when an existing customer phone matches a different company name or GSTIN at POS checkout.
- Require explicit `sale_only` or `update_master` resolution before completing a conflicting sale.
- Snapshot `buyer_name` on `inventory_sales` for sale-time buyer identity; historical POS views use statutory fallback when `buyer_name` is absent (INV-076769 regression).
- Preserves v4.0.134 POS unpaid/payment-pending workflow, payment reconciliation, statutory invoice generation, and PDF layout.
- Additive migration only: nullable `inventory_sales.buyer_name`.
- Regression: `PosCustomerIdentityTest` (12), resolver unit tests, POS unpaid workflow suites.
- Rollback target: v4.0.134 / `a9e90519`.

## 4.0.134 — 2026-09-24 — Payment reconciliation and allocation-backed payment status

- Add cancellation → refund review bridge (read-only/explicit; no automatic Wallet/OPM refund).
- Add canonical `customer_payments` / `payment_allocations` evidence for Desk POS and Service POS with allocation-backed payment status on Finance and statutory PDFs.
- Add historical POS payment reconciliation scope (Desk POS + Inventory Sale + issued from 2026-09-01) with Admin-only backfill workflow, audit/idempotency, and `finance.invoices.payment_backfill` permission.
- Preserves `SimplePdfRenderer` layout (A4, serials, annexure, footer), cancellation orchestrator, Wallet/OPM refund executors, service statutory reconciliation, and protected invoices INV-0767292 (6347) / INV-0767294 (6397).
- **No automatic historical backfill on deploy.** Admin backfill is explicit-only.
- Regression: payment/backfill/cancellation/refund/PDF suites (152+ focused tests). Prompts **RadiumDesk-P-23-09-48** through **P-23-09-50**, **P-23-09-53**.
- Rollback target: v4.0.133 / `2e436f9b`.

## 4.0.133 — 2026-09-24 — Statutory invoice cancellation orchestrator

- Add `StatutoryInvoiceCancellationOrchestrator` as the canonical Finance/Admin cancellation entry point with idempotency, audit trail, IRN pre-check (fail-closed), and linked DeskPos inventory/finance reversal via `PosSaleService::cancelSale()`.
- Add Finance invoice show cancel UI (`finance.invoices.cancel` permission) with mandatory reason and confirmation.
- Add additive migration `statutory_invoice_cancellations` for cancellation persistence/idempotency.
- Credit-note minting intentionally **not** implemented (current-release policy §23.4). WhiteBooks IRP cancellation intentionally **not** implemented (fail-closed when submitted IRN exists).
- Preserves v4.0.132 PDF layout (A4 footer, measured serials, annexure, logo spacing), service statutory retry/reconciliation, GST guards, POS/hardware cancellation paths, and INV-0767292 presentation.
- Regression: `StatutoryInvoiceCancellationOrchestratorTest` (14), existing cancellation/statutory suites. Prompt **RadiumDesk-P-23-09-44** / **P-23-09-45**.
- Rollback target: v4.0.132-logo-seller-gap / `894ee39e`.

## 4.0.128 — 2026-09-23 — Zero-tax-line-safe intra-state CGST/SGST allocation

- Harden `IntraStateCgstSgstRules::allocateLineHalfPaise` so invoice-level ±1 paise adjustments apply only to eligible positive-tax lines; zero-tax/zero-value lines remain exactly zero and no CGST/SGST component can become negative.
- Fail closed via existing `assertMintSnapshot` when the target header half cannot be reached safely under these constraints.
- Add governed snapshot remediation commands for historical B2C (70), B2B IRP-2227 (6), and INV-2767116/RD3787 corrections (production data already remediated under P-23-09-18/20/21; **this release does not re-run remediation**).
- Preserves v4.0.127 invoice-level CGST/SGST reconciliation, v4.0.126 RD Service 1-paisa tolerance, RBP415 hardware inclusive GST, e-invoice guards, and all corrected production snapshots.
- Regression: `IntraStateCgstSgstRulesTest`, `GstSplitServiceTest`, `IntraStateCgstSgstIssuanceTest`, `EInvoiceStoredGstGuardIntraStateTest`, remediation unit tests. Prompts **RadiumDesk-P-23-09-18** through **P-23-09-22**.
- Rollback target: v4.0.127 / `b90458f8`.

## 4.0.127 — 2026-09-23 — Statutory eligibility + intra-state CGST/SGST IRP compliance

- Align statutory mint eligibility with billable commerce lines: require ≥1 line with `includesOnStatutoryInvoice()`; GST pre-check runs on billable lines only; four zero-billable support-only orders (RD3513756, RD2916, RD3162, RD7478) fail eligibility instead of mint.
- Close intra-state B2B CGST/SGST multi-line drift: invoice-level `allocateLineHalfPaise` reconciles line ideals to authoritative `tax_total` (NIC IRP 2227/2234); header CGST == header SGST == sum(line halves); max 1-paise invoice-level drift (non-cumulative).
- Fail-closed `EInvoiceStoredGstGuard` and pre-persist `assertIntraStateMintTotals` on stored statutory snapshots; IRP mapper remains read-only.
- Preserves v4.0.126 RD Service 1-paisa tolerance, RBP415 hardware inclusive GST, IGST/inter-state, B2C, and all historical invoice/e-invoice snapshots. **No historical remediation.**
- Regression: `StatutoryMintEligibilityBillableLinesTest`, `IntraStateCgstSgstRulesTest`, `GstSplitServiceTest`, `IntraStateCgstSgstIssuanceTest`, `EInvoiceStoredGstGuardIntraStateTest`, and related statutory suites (157/159 PASS; 2 pre-existing UQC). Prompts **RadiumDesk-P-23-09-12** through **P-23-09-14**.
- Rollback target: v4.0.126 / `8ae150e4`.

## 4.0.126 — 2026-09-23 — rdservice.in RD Service 1-paisa GST tolerance

- Allow exactly **1 paisa** exclusive GST identity tolerance for `rdservice_in` **RD*** service orders with commercial date on/after **2026-09-01**, via consolidated `PublishSellingExclusiveGstTolerance` (publish-minus-selling inclusive catalog splits).
- Preserves fail-closed behaviour for >1 paisa; does not apply to RDP/RIN hardware, does not use hardware inclusive reconciler, does not rewrite commerce rows.
- Regression: `RdServiceInPublishSellingGstToleranceTest`, `ServiceGstSplitIssuanceTest`. Prompt **RadiumDesk-P-23-09-06**.
- Rollback target: v4.0.125 / `55ccd76c`.

## 4.0.125 — 2026-09-23 — RD Service statutory display name (effective 2026-09-01)

- Canonical RD service statutory line description **IT Consulting & Support Service** for SAC **998313**, applied only when commerce commercial date is on/after **2026-09-01** (`ordered_at` → `paid_at` → `received_at` via `StatutoryMintEligibility::commercialDate()`).
- Strip embedded `(SAC - 998313)` from Item description at new-mint presentation only; SAC remains in the dedicated HSN/SAC column.
- Service POS catalog display and quote defaults for `rd_service` + SAC 998313 unchanged.
- Does not rewrite `commerce_order_items.description`, existing `statutory_invoice_items`, or stored PDF snapshots. Prompt **RadiumDesk-P-23-09-03**.
- Rollback target: v4.0.124 / `1e283b93`.

## 4.0.124 — 2026-09-23 — RadiumBox hardware SKU mapping (RBP447/RBP449)

- Add Owner-approved radiumbox.com `channel_sku_maps` seed configuration for `model_id` **625** (`PMTMFS500Z` → `RBMFS500FP`) and **1420** (`PIDMORUCBL` → `RBMSOUSBCB`).
- Resolves **Product mapping required** for hardware fulfilment orders carrying these Box model IDs (e.g. RBP449, RBP447).
- Production requires `php artisan desk:seed-radiumbox-hardware-sku-maps --apply` after deploy.
- Regression: `SeedRadiumboxHardwareSkuMapsCommandTest`, `RadiumboxHardwareSkuMapResolutionTest`. Prompt **RadiumDesk-P-23-09-02**.
- Rollback target: v4.0.123 / `5473288b`.

## 4.0.123 — 2026-09-23 — Hardware inclusive GST multi-qty reconciliation (RBP415)

- Fix `HardwareInclusiveGstReconciler` to project invoice GST from authoritative line gross when stored taxable + tax exactly equals gross but exclusive identity drifts beyond one paisa after multi-qty accumulation (e.g. RBP415 qty 12 @ ₹3048).
- Preserves fail-closed behaviour when gross does not reconcile to stored taxable + tax; commerce rows are not rewritten.
- Regression: `HardwareInclusiveGstReconcilerTest`, `HardwareInclusiveGstInvoiceTest` (RBP415 fixture). Prompt **RadiumDesk-P-23-09-01**.
- Rollback target: v4.0.122 / `935ce1f6`.

## 4.0.122 — 2026-09-22 — CA Monthly Report invoice-level register

- Redesign CA Monthly Report export from 27-column line-grain dump to a 21-column invoice-level accounting register with expandable XLSX line detail (9 detail columns).
- Parent rows use authoritative `statutory_invoices` totals (taxable, shipping, IGST/CGST/SGST, short/excess, invoice total); CSV exports parent rows only.
- Branch resolution: invoice branch → inventory sale branch → commerce `branch_code` (no GSTIN/state inference).
- Payment mode resolution: hardware evidence → support order → commerce → allocation → invoice snapshot; provider aliases (e.g. cashfree, payu) filtered.
- Exclude zero-value included support lines from expandable detail; remove Status and Document Type from export/preview.
- XLSX workbook: title/period rows, frozen header, AutoFilter, outline-grouped hidden child rows, summary totals.
- Regression: `CaMonthlyReportInvoiceRegisterTest` + updated `CaMonthlyReportTest` / `CaMonthlyReportExportTest` (70 CA report tests). Traceability: `radiumbox.com-P-22-09-09`, `RadiumDesk-P-22-09-28`. **No database migration.**
- Rollback target: v4.0.121 / `dd83acc6`.

## 4.0.121 — 2026-09-22 — RadiumBox wallet refund response parsing (REF-67330)

- Fix `RadiumBoxWalletRefundClient` to parse verified Box wallet-refunds API response variants: numeric `wallet_reference`, `txnid` alias, and `RD{id}` derivation when `wallet_transaction_id` is present.
- Show explicit **Missing** for absent wallet ledger reference and refund detail serial number.
- Regression: `RadiumBoxWalletRefundClientTest`, `WalletRefundExecutionTest`, `Customer360WalletLedgerTest`. Prompt **RadiumDesk-P-22-09-27**. No refund execution in this release.
- Rollback target: v4.0.120 / `359fb11d`.

## 4.0.120 — 2026-09-22 — Hardware serial allocation multi-serial search (RBP415)

- Fix bulk serial search in Allocate Serials: parse comma/newline-separated serial lists with exact-match lookup instead of a single `LIKE` on the pasted string.
- Relax search validation: keep 80-character limit for single partial searches; allow up to 50 serial tokens per multi-serial query (4096 raw chars max).
- UI: paste/Enter bulk entry auto-selects matched available serials; qty 12+ orders no longer blocked around ~10 pasted serials.
- Regression: `HardwareFulfilmentSerialAllocationUiTest`, `hardware-action-dialog.test.js`. No allocation persistence changes beyond existing guards.
- Rollback target: v4.0.119 / `c79f0291`.

## 4.0.119 — 2026-09-22 — Invoice PDF horizontal rule clearance

- Move product-table row separators above each row so horizontal rules no longer intersect wrapped product text or the next row's glyphs.
- Add targeted vertical clearance in payment details, totals, serial preview, and e-Invoice verification bordered blocks.
- Presentation-only PDF changes; no statutory snapshot, tax, e-invoice payload, IRN, serial allocation, or pagination logic mutation. Regression: `StatutoryInvoicePdfPaginationTest`, `StatutoryInvoicePdfPresentationTest`, and related serial grouping suites (65 focused).
- Rollback target: v4.0.118 / `bb6697b3` (application only).

## 4.0.118 — 2026-09-22 — Invoice PDF Annexure packing and service density

- Pack grouped Annexure A serials across product/model boundaries on the same page when vertical capacity remains, instead of starting a new Annexure page for each model group.
- Flow the statutory closing block after sparse invoice content for compact single-line service invoices, while preserving bottom-anchored footer behavior for dense invoices.
- Presentation-only PDF changes; no statutory snapshot, tax, e-invoice payload, IRN, or serial allocation mutation. Regression: `StatutoryInvoicePdfPaginationTest` (88 targeted statutory PDF suites).
- Rollback target: v4.0.117 / `7f4acbd3` (application only).

## 4.0.117 — 2026-09-22 — Invoice PDF pagination: statutory footer on page 1

- Keep totals, payment details, e-Invoice verification (IRN/QR), and authorized signatory on the main invoice page instead of pushing them to a closing-only continuation page when serial preview content is present.
- Decide Annexure A from available main-page serial area capacity (complete serial set cannot fit), not from the per-model preview limit alone; preview remains capped at 10 per group when Annexure is required.
- Presentation-only PDF changes; no statutory snapshot, tax, e-invoice payload, IRN, or serial allocation mutation. Regression: `StatutoryInvoicePdfPaginationTest` plus existing serial grouping, SKU, Option B, and presentation suites (85 targeted).
- Rollback target: v4.0.116 / `a1456433` (application only).

## 4.0.116 — 2026-09-22 — Invoice PDF Annexure completeness and customer-facing SKU removal

- Fix grouped Annexure A to include every invoice-line serial group when any model requires an annexure (e.g. INV-0767211 100+5 → Annexure total 105, not 100).
- Remove catalog SKU prefixes from customer-facing PDF product and serial-group labels; stored statutory line descriptions and internal SKU data remain unchanged.
- Presentation-only PDF changes; no statutory snapshot, tax, e-invoice payload, or IRN mutation. Regression: `StatutoryInvoicePdfSerialGroupingAndServicePoTest`, `StatutoryInvoicePdfCustomerFacingSkuTest`, plus existing Option B/presentation suites.
- Rollback target: v4.0.115 / `657625cc` (application only).

## 4.0.115 — 2026-09-22 — Invoice PDF serial grouping and Service POS PO header

- Group statutory invoice PDF serial numbers by POS sale line / product model instead of flattening multi-model sales into one list.
- Preserve Option B layout: up to 10 serials per model on the main page; complete per-model lists in Annexure A when a line exceeds 10.
- Show Service POS buyer PO/reference as **PO Number** directly below **Order ID** in the invoice header; suppress duplicate **Reference No.** in Payment Details for `desk_service`.
- Presentation-only PDF changes; no statutory snapshot, tax, e-invoice payload, or IRN mutation. Regression: `StatutoryInvoicePdfSerialGroupingAndServicePoTest` plus existing Option B/presentation suites.
- Rollback target: v4.0.114 / `c7ab6f6b` (application only).

## 4.0.114 — 2026-09-22 — Service POS e-invoice parity

- Add structured service billing (city, PIN, JSON snapshot) on service quotes/orders, propagated to statutory invoice minting for B2B IRP readiness.
- Capture buyer PO/reference via existing `payment_reference` (quote → order → statutory invoice).
- Classify `desk_service` SAC 998311 for e-invoice (`UQC=OTH`, `is_servc=Y`) using existing statutory classification; reuse Product POS e-invoice pipeline.
- Add Service Sales history at `/service-pos/sales` (commerce workspace navigation).
- Add finance action to re-evaluate skipped e-invoice records without auto-submitting to IRP.
- Migration: `billing_address_structured` and `payment_reference` on `service_quotes` / `service_orders`. Regression: `ServicePosEinvoiceParityTest`.
- Rollback target: v4.0.113 / `489940ee` (application); schema rollback drops new nullable columns only.

## 4.0.113 — 2026-09-22 — Purchase Order detail tab navigation

- Fix non-functional PO detail tabs (Products, Receiving, Payments, Activity): replace disabled placeholder spans with Bootstrap 5 tab panes on the existing show page.
- Support deep links via `?tab=products|receiving|payments|activity`; PO Details remains the default tab.
- Preserve received-PO immutability: no edit routes added; released POs show an informational notice on the Details tab.
- Regression: `PurchasingPurchaseOrderDetailTabsTest`. No database migrations or PO lifecycle/pricing changes.
- Rollback target: v4.0.112 / `9169cf7a` (application only).

## 4.0.112 — 2026-09-22 — Hardware Fulfilments work queue performance

- Fix slow default Hardware Operations work queue (`/inventory/hardware-fulfilments?queue=work`): production baseline was ~15.5s server time and 12,722 DB queries because the queue loaded all ~1,003 fulfilments and ran full shipment `inspect()` per row before paginating 40 in PHP.
- Preload `channel_sku_maps` once per request (request-scoped singleton) and use lightweight operational-queue inspect for common fulfilment states, skipping Shiprocket quote/courier machinery on list rows. Detail/shipment flows still use full inspect.
- Avoid redundant per-row statutory invoice lookups when invoices are eager loaded. Regression: `HardwareFulfilmentWorkQueuePerformanceTest`.
- Rollback target: v4.0.111 / `d9aa2835` (application only).

## 4.0.111 — 2026-09-22 — POS Sales list statutory invoice display

- Fix POS Sales list Invoice column to show authoritative GST invoice numbers from `statutory_invoices.invoice_number` (via `statutoryInvoice` relation) instead of internal POS receipts (`inventory_sales.invoice_number`).
- Extend Sales list search to match statutory invoice numbers. Sales without a minted statutory invoice show `—`.
- Regression: `PosSalesListInvoiceDisplayTest`. No database migrations or invoice numbering changes.
- Rollback target: v4.0.110 / `b90ab4ec` (application only).

## 4.0.110 — 2026-09-22 — Five-destination primary navigation

- Replace the seven-group primary sidebar with five destination-only entries: Home / Desk, Commerce, Inventory, Finance, and Control & Admin.
- Consolidate detailed functions into existing workspace navigation (Commerce, Inventory, Finance, Control & Admin) without adding a third navigation tier; preserve all routes, permissions, and deep links.
- Remove Service Desk, Service Cases, and To-Dos from primary sidebar icons; move Hardware under Commerce; move Attendance, Leave, Cash Book, and Refunds into their respective workspace tabs. CA Monthly Report implementation untouched.
- Rollback target: v4.0.109 / `f458e6f0` (application only).

## 4.0.109 — 2026-09-22 — Sidebar scroll accessibility fix

- Fix primary sidebar exceeding the viewport after the v4.0.108 navigation expansion: constrain `.app-sidebar` to the viewport and make the inner `nav` region scrollable (`min-height: 0`, `overflow-y: auto`).
- Scroll the active nav link into view on load. Subtle scrollbar styling on the nav scroller for discoverability. CSS/JS only; no navigation IA, route, or permission changes.
- Rollback target: v4.0.108 / `c485c282` (application only).

## 4.0.108 — 2026-09-22 — Compact seven-group primary navigation

- Replace nine top-level sidebar groups with the approved business-oriented IA: Home, Customers & Service, Sales & Purchasing, Inventory, Finance, Workforce, and Control & Admin.
- Surface previously orphaned workflows (Purchasing, Service POS, Orders, Incidents, Refunds) via existing routes and permission gates; move Cash Book under Finance; retire Personal as a top-level group (items under Workforce).
- Presentation/navigation only: no route, schema, permission, or CA Monthly Report implementation changes.
- Rollback target: v4.0.107 / `feb5572b` (application only).

## 4.0.107 — 2026-09-22 — CA Monthly Report presentation refresh

- Refine Finance CA Monthly Report UI: prominent reporting period header, compact grouped preflight summary with expandable full metrics, unified Export Report workflow, improved recent exports and invoice preview layout. Presentation only; no export logic, permissions, or schema changes.
- Rollback target: v4.0.106 / `f8fce220` (application only).

## 4.0.106 — 2026-09-22 — CA Monthly Report page memory hotfix

- Fix production HTTP 500 on Finance CA Monthly Report index for large date ranges: preflight now processes invoices in bounded chunks instead of loading every line into memory at once.
- Default missing `date_from` / `date_to` to the current calendar month through today so the index page never queries an unbounded dataset.
- Rollback target: v4.0.105 / `1ba78ddf` (application only).

## 4.0.105 — 2026-09-22 — CA Monthly Report export hardening

- Stream chunked CSV/XLSX generation for CA Monthly Report exports; synchronous downloads up to `CA_MONTHLY_REPORT_SYNC_MAX_LINES` (default 500), larger ranges queue asynchronously.
- Async exports: `ca_monthly_report_exports` table, maintenance-queue generation job, notifications-queue email delivery, private artifact storage, signed download links for large attachments, 72h retention prune.
- Finance UI: export status polling, recent exports table, email delivery. No POS/shipping/PDF/statutory minting changes.
- Migration: `2026_09_21_150000_create_ca_monthly_report_exports_table` (new table only).
- Rollback target: v4.0.104 / `159031b8` (application); schema rollback drops `ca_monthly_report_exports` only.

## 4.0.104 — 2026-09-21 — CA Monthly Report

- Add read-only Finance **CA Monthly Report** with invoice-date filtering (`issued_at`), invoice-grain preview (expand/collapse multi-line invoices), and line-grain CSV/XLSX export.
- **27-column** Owner contract (Branch through Document Type); Ordertype Hardware/Service/Bundled; cancelled invoices included; IRN/acknowledgement from e-invoice records; invoice-level `shipping_amount` on first line only (consumes v4.0.103 schema; no POS/shipping code changes).
- Permissions: view via Finance invoices access; export via `finance.reports.export`. No database migrations.
- Rollback target: v4.0.103 / `b407e8cd` (application only).

## 4.0.103 — 2026-09-21 — POS retail Hardware shipping

- Capture pre-tax customer shipping on POS retail Hardware sales (`inventory_sales.shipping_amount`) and propagate through `issueFromPosSale` to `statutory_invoices.shipping_amount` and invoice totals/GST split.
- Counter UI: Shipping (pre-tax) field and totals row; UPI intent/verification quotes include shipping. Commerce, Service, RDService, fulfilment, and Shiprocket paths unchanged.
- Migrations: `2026_09_21_130000_add_shipping_amount_to_inventory_sales`, `2026_09_21_140000_add_shipping_amount_to_statutory_invoices` (PO sequence migration `2026_09_21_120000_initialize_purchase_order_operational_sequence` unchanged).
- Rollback target: v4.0.102 / `82b3031b` (application only; schema rollback requires separate migration plan).

## 4.0.102 — 2026-09-21 — Statutory invoice PDF serial layout (Option B)

- Fix statutory invoice PDF serial rendering for high-volume hardware invoices: main page shows the first 10 serial numbers with an Annexure A notice; Annexure A lists the complete serial set.
- Fix long production serial numbers being clipped in the PDF grid by rendering index and serial text on separate lines.
- Presentation-only renderer change; no database migrations, invoice minting, or transaction workflow changes.
- Rollback target: v4.0.101 / `721b4540`.

## 4.0.101 — 2026-09-21 — POS multi-serial selection for serialized products

- Product POS counter supports multiple serials on one invoice line: scan/paste/Enter/Tab entry, selected-serial chips, and browse filter separated from entry input.
- Batch serial validation via `GET pos.serials.match` (`PosSerialMatchEvaluator`); quantity remains synced to selected serial count through existing cart merge and `PosSaleLineNormalizer`.
- Regression: `PosSerialMatchEvaluatorTest`, `PosMultiSerialSelectionTest`, browser QA runners. No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.100 / `92ec96de`.

## 4.0.100 — 2026-09-21 — Purchasing PO release wording, FY numbering, GR complete fix

- Rename draft PO action from “Send PO” to **Release PO** (Draft → Sent only; no supplier email/transmission).
- New purchase orders use FY operational numbering: FY 2026-27 → `PO-671`, `PO-672`, … via `reference_sequences` (legacy `PO-07-*` and `PO-2026-*` preserved).
- Fix goods receipt completion HTTP 500: use `InventoryMovementType::StockIn`, remove invalid `recordMovement()` argument, idempotent replay for completed receipts.
- Migration: `2026_09_21_120000_initialize_purchase_order_operational_sequence.php`.
- Rollback target: v4.0.99 / `7bba1155`.

## 4.0.99 — 2026-09-21 — Purchase Order line keyboard entry UX

- Stop re-rendering PO product rows on every keystroke so Tab focus is preserved across Qty, Unit cost, Tax %, and Discount fields.
- Autofocus Qty when a product line is added; select-on-focus for quick value replacement; Enter advances fields without submitting the form.
- No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.98 / `fc93ce55`.

## 4.0.98 — 2026-09-21 — Purchase Order product search UX

- Replace preloaded product rows on New Purchase Order with server-side SKU/name/HSN search and add-to-lines workflow.
- Reuse `purchasing.products.search` JSON endpoint; debounced search UI with editable Qty, Unit cost, Tax %, and Discount per line.
- Duplicate product+variant selection increments quantity instead of creating a second line.
- No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.97 / `46b2d9f6`.

## 4.0.97 — 2026-09-21 — Qty-1 quantity-stock parcel packaging

- Resolve allocated inventory products from quantity-stock commitment when serial rows are absent, so non-serialized hardware fulfilments can evaluate catalog packaging correctly.
- Allow operator measured parcel entry for single-SKU qty-1 quantity-only fulfilments when verified catalog packaging is unavailable and no complete ingest parcel exists.
- Preserve parcel safety: incomplete ingest dimensions are not invented; verified catalog packaging remains preferred when present; multi-SKU and serialized qty-1 paths unchanged.
- No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.96 / `22fc39d4`.

## 4.0.96 — 2026-09-21 — RDP legacy payload-hash replay compatibility

- Accept the pre-v4.0.95 **service** canonical payload hash on channel-ingest replay for qualifying rdservice.in **RDP** `hardware_direct_buy` orders whose stored hash predates RDP hardware classification.
- `matchesStored()` still prefers the current hardware canonical hash; legacy fallback is limited to `^RDP\d+$` and exact service-hash equality.
- RIN, Box, service, and tampered payloads remain unchanged. No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.95 / `31cef0d2`.

## 4.0.95 — 2026-09-21 — RDP hardware fulfilment eligibility

- Allow paid rdservice.in `hardware_direct_buy` **RDP** orders to open Hardware Fulfilment on channel ingest, using the same RdService.in guardrails as **RIN** (`hardware_direct_buy` metadata, physical merchandise, fail-closed ingest contract).
- Preserve existing **RDE**, **RBP**, and **RIN** hardware paths unchanged.
- No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.94 / `18aea967`.

## 4.0.94 — 2026-09-20 — Refund Hold lifecycle fix

- Fix stale Refund Hold when refund completion runs on an already-closed service case: completion now clears the refund-specific active hold before marking the refund closed.
- Fix revoke/restoration path to reconcile stale refund holds via `clearRefundHoldForRefund()` after successful desk revoke.
- Wallet credit/reversal behavior unchanged; no wallet client, ledger, or API changes.
- No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.93 / `7eb52a5b`.

## 4.0.93 — 2026-09-20 — Ship & Generate Label orchestration

- Add hardware fulfilment **Ship & Generate Label** orchestration after invoice, reusing existing courier selection, shipment create, AWB assignment, and label generation services.
- Default operator flow is **2-click**: Confirm Recommended Courier → Ship & Generate Label; legacy shipment/AWB/courier endpoints preserved.
- Optional **1-click** auto-selection when `SHIPROCKET_AUTO_SELECT_RECOMMENDED_COURIER=true` (default `false`).
- Fix orchestration eligibility so ambiguous provider create timeouts can retry via existing search reconciliation.
- No database migrations. Vite assets built at deploy time.
- Rollback target: v4.0.92 / `7e197bd6`.

## 4.0.92 — 2026-09-20 — Leave notifications, Team Activity Agent DC, serial reallocation, refund timeline

- Harden leave-request notifications: designated approver receives submission alerts; requester receives approval/rejection alerts with review notes on rejection; duplicate workflow attempts do not re-notify. Uses `WORKFORCE_LEAVE_APPROVER_EMAIL` / default `shipra@radiumbox.com`.
- Team Activity: show per-agent total inbound calls plus Agent DC count (`callType=2`, `HangupBy=agent`) with disconnect icon and accessibility labels. **Calls primary metric changes from answered to total inbound.**
- Fix released hardware fulfilment serial reallocation: `released` serial rows no longer block reuse; `pending` / `reserved` / `allocated` rows still block; historical released rows retained.
- Fix Customer 360 refund timeline classification: refund audit events no longer render as “Payment received”; legitimate payment milestones unchanged.
- Catalog-price-sync unchanged; no database migrations.
- Rollback target: v4.0.91 / `45407047`.

## 4.0.91 — 2026-09-20 — RadiumBox storefront catalog price sync

- Add queued Desk → RadiumBox storefront catalog price sync on inventory product save for mapped SKUs (`POST /api/integrations/v1/catalog-prices`).
- Add B-1 storefront eligibility controls on inventory products (`sell_on_radiumbox`, `rd_service_available`, `amc_available`) with product UI status and manual retry route.
- Feature flag `RADIUMBOX_CATALOG_PRICE_SYNC_ENABLED` defaults off; restore migration files for schema already applied on production (no new reconciliation migration).
- Preserve v4.0.90 Shiprocket wallet balance banner and existing fulfilment workflows unchanged.
- Rollback target: v4.0.90 / `9a5ffa5b`.

## 4.0.90 — 2026-09-20 — Shiprocket wallet balance on Hardware dashboard

- Show a cached, read-only Shiprocket wallet balance banner on the Hardware workspace for fulfilment operators.
- Balance is informational only in Phase 1; shipping actions and fulfilment gating remain unchanged.
- Graceful degradation when Shiprocket is unavailable — never displays a false ₹0 balance.
- Rollback target: v4.0.89 / `4b8fd365`.

## 4.0.89 — 2026-09-19 — RDE legacy grouped preview

- Dashboard and Quick Create show grouped legacy preview sections for RDE hardware orders (order, customer, delivery address, product, payment, invoice, shipment) before Create Service Request.
- Preview uses radiumbox.com checkout-address snapshot with explicit PIN mismatch note when profile PIN differs.
- Dashboard legacy card layout stacks sections vertically with Create Service Request below the preview.
- Rollback target: v4.0.88 / `c2b24169`.

## 4.0.88 — 2026-09-18 — RB* service duration and invalid-GSTIN statutory support

- Represent RadiumBox RB* express `duration_price` as a separate statutory line with ₹18 GST on the ₹100 add-on when `duration_price > 0`.
- Expose `duration`, `duration_price`, `base_taxable_value`, and corrected aggregate `taxable_value` through commerce lookup mapping for statutory snapshots.
- Sanitize invalid buyer GSTIN values to B2C statutory mint; normalize legacy billing state `Dadra and Nagar Haveli` to `Dadra and Nagar Haveli and Daman and Diu`.
- Companion to deployed RadiumBox.com `service_commerce` duration fields. No production backfill in this release.
- Rollback target: v4.0.87 / `4aadf66a`.

## 4.0.87 — 2026-09-18 — RB* service GST 1-paisa reconciliation

- Allow exactly one paisa of exclusive GST drift on RadiumBox RB* service statutory invoices when authoritative publish-minus-selling tax differs from `round(taxable × rate, 2)`.
- Gate tolerance only on `radiumbox_com` RB* service mint and eligibility checks; preserve authoritative source tax without upward recalculation.
- rdservice.in RD* service, hardware inclusive GST, and global service tolerance remain unchanged.
- Rollback target: v4.0.86 / `98cfb26a`.

## 4.0.86 — 2026-09-18 — Purchasing permission constants hotfix

- Restore seven `PERMISSION_PURCHASE_*` class constants and admin-team role assignments in `RolePermissionSeeder` so authenticated Purchasing routes no longer fatal on `PurchasingAccess`.
- Add `PurchasingPermissionAccessTest` regression coverage for constants, seeder registration, and authorization gates.
- No production database seeder run required for the fatal-error fix.
- Rollback target: v4.0.85 / `487a5088`.

## 4.0.85 — 2026-09-18 — RB* service statutory invoicing integration

- Route RB* service orders to `radiumbox_com` for statutory commerce snapshots via RadiumBox `service_commerce` lookup.
- Add `RadiumBoxServiceCommerceSnapshotService`, lookup mapper, and SAC routing guard for goods HSN on service channel.
- Statutory PDF uses black logo asset; suppress unselected zero-value optional service lines on invoice presentation.
- Rollback target: v4.0.84 / `c6d55ab6`.

## 4.0.84 — 2026-09-18 — Ready for Pickup top-level hardware dashboard tab

- Add Ready for Pickup as a top-level peer tab beside Needs Action on the hardware dashboard.
- Reuse existing `readyForPickupQuery()` and workspace filter logic; no shipment/provider workflow changes.
- Preserve Shipping lifecycle sub-navigation and legacy Ready for Pickup URLs.
- Rollback target: v4.0.83 / `0a7ce286`.

## 4.0.83 — 2026-09-18 — RDE318338 historical duplicate fulfilment cancellation

- Add owner-controlled historical duplicate fulfilment cancellation for verified Desk duplicates opened after historical Admin completion (`desk:cancel-historical-duplicate-fulfilment`).
- Cancel duplicate Desk statutory invoices through the existing `StatutoryInvoiceService::cancel()` workflow; release allocated serials back to inventory; preserve Shiprocket shipment/provider error evidence without provider cancellation.
- Exclude cancelled historical duplicates from Needs Action, Ready Queue, and active shipment/AWB workflows.
- Regression lock and tests for RDE318338 / fulfilment 932 safety contract. Rollback target: v4.0.82 / `5186f4a6`.

## 4.0.82 — 2026-09-18 — RBP222 pickup-state reconciliation

- Reconcile local pickup state when Shiprocket tracking shows pickup already advanced (e.g. Out for Pickup / status 19) without calling `/courier/generate/pickup`.
- Recover from HTTP 400 `Invalid Status for pickup generation` only after a read-only provider track confirms pickup-advanced movement; otherwise preserve the provider error.
- Block Request Pickup eligibility when persisted provider track indicates pickup already advanced, even if local `pickup_requested_at` is still null.
- Add idempotent `reconcilePickupFromProviderTrack()` for controlled one-record production recovery.
- Preserve manual courier selection (recommended courier remains display-only), existing Already in Pickup Queue reconciliation, AWB/label/invoice/serial/parcel workflows, RBP103 measured parcel, WM112 mapping, Hardware Dashboard P-302, and Service Ready Queue contracts.
- Rollback target: v4.0.81 / `9e00a510`.

## 4.0.81 — 2026-09-18 — RBP222 serialized invoice state-transition fix

- Transition hardware fulfilments to `invoice_issued` immediately after durable statutory invoice mint/link, before PDF asset generation.
- Log statutory PDF and e-invoice queue failures without leaving a linked invoice stuck in `serials_allocated` (RBP222 / fulfilment 948 class).
- Preserve idempotent invoice retry: existing correlation IDs and invoice numbers are reused; duplicate mint is not attempted on retry.
- Regression tests lock PDF failure recovery, Start Shipment **Get Courier Options** modal workflow, Needs Action exclusion, and successful PDF path unchanged.
- Preserve v4.0.80 multi-SKU measured parcel, WM112 mapping, operator cable labels, Hardware Dashboard P-302, and Service Ready Queue contracts.

## 4.0.80 — 2026-09-18 — Multi-SKU quantity-stock measured parcel + WM112 mapping

- Fix parcel snapshot product resolution for quantity-stock hardware fulfilments so multi-SKU non-serialized orders (e.g. RBP103 dual replacement cables) reach **Enter Package Dimensions** in the Hardware action modal instead of a dead-end Start Shipment blocker with Open Fulfilment navigation.
- Preserve genuine parcel validation: measured outer-carton dimensions remain required when quantity > 1 or multiple SKUs are present; catalog attach rules unchanged for serialized single-SKU qty 1.
- Add verified WM112 (`model_id` 340 / Box `PDLWM112MZ`) to `desk:seed-radiumbox-hardware-sku-maps` configuration targeting Desk SKU `RBWM112MZ` (non-serialized; not `RBDKM3322W`).
- Preserve v4.0.79 operator-label vs invoice-description isolation, Hardware Dashboard P-302, Service Ready Queue, and serialized fulfilment contracts.

## 4.0.79 — 2026-09-18 — Hardware Ready Queue replacement-cable operator label

- Append an explicit `Cable` designation to verified replacement-cable model_ids (1409, 1410, 1419–1422) on the Hardware Ready Queue and hardware fulfilment workspace via `operatorLabel()`.
- Preserve exact Mantra MFS110 Type-C vs USB variant text and existing quantity formatting (`· 1 Q`, `· 1 Q +1`).
- Keep invoice and statutory PDF line descriptions unchanged through `label()` / `invoiceDescription()` (no `Cable` suffix on invoices).
- WM112 model_id 340 remains blocked (`Product mapping required`); no channel-map, inventory, or fulfilment-state changes.
- Regression tests lock operator queue labels, invoice description isolation, Hardware Dashboard P-302, and Service Ready Queue contracts.

## 4.0.78 — 2026-09-18 — Hardware product mapping and Ready Queue variant display

- Allow non-serialized Desk inventory products through Owner-approved `channel_sku_maps` with quantity stock allocation instead of serial allocation.
- Preserve serialized hardware fulfilment gates, statutory invoice guards, and existing POS/Service POS behavior.
- Show exact hardware model/variant labels on the Hardware Ready Queue from stored `model_id` and variant metadata (including Mantra MFS110 Type-C vs USB cables).
- Add idempotent `desk:seed-radiumbox-hardware-sku-maps` for verified radiumbox.com mappings (347, 1749, 1409, 1410); model_id 340 / WM112 remains blocked pending Desk catalog.
- Regression tests lock variant display, non-serialized fulfilment, seed idempotency, Hardware Dashboard P-302, and Service Ready Queue contracts.

## 4.0.77 — 2026-09-18 — Shiprocket AWB courier reliability

- Re-quote Shiprocket serviceability with `order_id` immediately before AWB assignment instead of reusing a stale stored courier.
- Keep the operator-selected courier when it is still listed; otherwise select from the fresh quote using configured preferred IDs, matching provider mode, then Shiprocket’s recommended courier.
- Recover from a definitive HTTP 400 `Given courier not serviceable` with one alternate eligible courier attempt — never reuse the rejected id, never create a duplicate shipment, and never overwrite an existing AWB.
- Cache Shiprocket login tokens across AWB requests with one bounded login retry on DNS/connect timeout; do not retry AWB after timeout or generic provider rejection.
- Regression tests lock pre-AWB re-quote, alternate recovery, idempotency, and rejection-class distinction.

## 4.0.76 — 2026-09-18 — Service Ready Queue permanent capability fix

- Restore Service Ready Queue visibility for hybrid `hardware_team` operators via `dashboard.ready_queue.view` or the settings-driven `ReadyQueueAdmin` capability, without requiring a manual admin role assignment.
- Default eligible operators to the Ready Queue workspace instead of Hardware when they have admin-queue or Ready Queue capability access.
- Add a fail-closed deployment contract (`ready-queue-service.manifest`) so `desk deploy` stops before rsync if protected Ready Queue files or markers are missing.
- Regression tests lock permission grants, capability-based visibility, hybrid default routing, and RD service task access.

## 4.0.75 — 2026-09-17 — Hardware Dashboard P-302 mainline

- Restore Hardware Dashboard P-07-09-302 into mainline: Needs Action default filter, shipping sub-filters (Ready for Pickup, Out for Pickup), received/last-activity timeline, workspace navigation, and live hardware endpoint.
- Add a fail-closed deployment contract so `desk deploy` stops before rsync if protected Hardware Dashboard files or markers are missing.
- Shiprocket tracking columns migration is included for repository parity; production schema was already applied in batch 23.

## 4.0.74 — 2026-09-17 — Independent operational reference series

- Refunds: new operational references `REF-67315+` (historical `REF-YYYY-*` preserved).
- Service orders: new operational references `SVC-671+` (legacy `SVC-000xxx` preserved).
- Product POS: new operational references `POS-6720+` (legacy `POS-000xxx` preserved).
- Dedicated `reference_sequences` counters with transactional allocation; statutory `INV-*` numbering unchanged.
- Regression tests lock generators, coexistence parsing, and concurrency safety.

## 4.0.73 — 2026-09-17 — Product POS B2B billing address propagation

- Product POS counter accepts and persists structured billing city, state, and PIN for B2B sales.
- Customer lookup restores city/state/PIN from the latest completed sale snapshot (`billing_address_structured`).
- Place of supply continues to backfill billing state when GSTIN is present and billing state is blank.
- Regression tests lock B2B address validation, customer lookup propagation, and serialized cart merge.

## 4.0.72 — 2026-09-17 — POS serialized cart merge

- Multiple serial selections for the same product/variant accumulate on one cart line with quantity equal to unique serial count.
- Server-side `PosSaleLineNormalizer` enforces the same invariant on sale completion and UPI intent creation.
- Regression tests lock same-model merge, duplicate-serial protection, and separate lines for different products.

## 4.0.71 — 2026-09-17 — Statutory GST PDF branding asset fix

- Restore `public/brand/stamp-bgr.png` and add raster `public/brand/logo.png` so statutory PDF generation does not depend on Imagick SVG rasterization under the web PHP user.
- Point invoice branding config at `brand/logo.png` instead of `brand/logo.svg`.

## 4.0.70 — 2026-09-17 — POS customer search restore

- Restore `inventory_customers` autocomplete for Product POS and Service POS counters (name, phone, email).
- Reintroduce `PosCustomerLookupService` and dedicated lookup API endpoints removed during prior route regressions.
- Service POS sellers can search customers without hardware POS view permission.

## 4.0.69 — 2026-09-17 — Production stability hotfix

- Restore overlay-dependent controllers and services required by existing routes: HistoricalOrder, LegacyCash, Purchasing, and hardware bulk documents.
- Add Purchasing models, enums, and views so restored Purchasing routes are runnable from a clean checkout.
- Fix KVM deploy preflight: ensure deploy-user ownership before rsync and rebuild route cache after deploy.
- No Service POS financial or payment behavior changes.

## 4.0.68 — 2026-09-17 — Service POS and Finance receivables

- Service Master (`/services/*`) for synthetic dev catalog management: categories, SAC, GST, pricing, and active/inactive items.
- Separate Service POS counter (`/service-pos/*`) for internal proforma quotes, service order conversion, and statutory invoice issuance via `DeskService` channel — isolated from hardware `/pos/counter`.
- Finance Hub receivables and customer payment allocation for service invoices (unpaid / partial / paid); finance journals remain disabled.
- Includes wallet refund revoke, rdservice.in wallet parse fix, and merged main-line handoff/WhiteBooks changes required for a complete production route set.
- Synthetic `ServiceCatalogSeeder` only; no Old Admin catalog import.

## 4.0.67 — 2026-09-04 — POS UPI intent and bank verification

- UPI on the POS counter creates a persisted unpaid payment intent and a local `upi://pay` QR. The QR is an instruction only and is never treated as payment confirmation.
- An authorized verifier checks the live bank account, enters the UTR, and only then does existing `completeSale()` run once.
- Cash, Card, and Bank Transfer still complete immediately. Cashfree stays on the existing non-POS orders path.
- Receiving accounts reuse `finance_bank_accounts` plus a 1:1 UPI profile. Production bank rows and `pos.payments.verify` assignments are a separate gate.
- The UPI profile receiving-account foreign key uses the explicit MariaDB-safe name `fba_upi_profiles_account_fk`.
- Desk cancel/return of a completed UPI sale still reverses stock and the journal only. It does not refund UPI.

## 4.0.66 — 2026-09-04 — Desk Inventory and POS

- Inventory and POS are available in Desk: products, branches, serial and quantity stock, transfers, adjustments, reservations, and the sales counter.
- Opening inventory can be previewed and applied from the owner Excel workbook without inventing branches or GSTINs.
- Cash, UPI, Card, and Cashfree checkout post to Finance; only Cash uses the cash account, and Cashfree uses bank clearing.
- Cancel and return restore stock and reverse the POS journal. Receipts are internal Desk receipts, not GST tax invoices.
- This release does not import opening stock, assign operators, or turn on GST e-invoice.

## 4.0.65 — 2026-09-03 — Channel Order Hub (Phase 1)

- Desk can receive paid channel orders from rdservice.net and rdservice.in via HMAC-authenticated ingest (disabled until channel secrets are configured).
- Commerce orders persist for manual statutory tax-invoice issuance; automatic invoice minting remains off.
- Finance can issue statutory invoices and private PDFs for eligible September-2026 onward orders.
- B2B invoices queue IRN foundation work only; no live IRN provider is enabled.

## 4.0.64 — 2026-08-31 — Desk Order Lookup Independence (Admin Default)

- Desk still looks up missing order details from Admin by default, so live support behavior is unchanged.
- Desk can later prefer its own saved order data, then RDService.net, then Admin, once RDService is explicitly enabled.
- Hardware (RDE/RIN) and inquiry (INQ) orders continue to use Admin.
- RDService.net stays off until production configuration is set; Cashfree remains the source of truth for payment fields.

## 4.0.63 — 2026-08-30 — RDService Order Enrichment

- After Cashfree payment, new RD orders can be enriched from RDService.net when the integration is configured.
- Cashfree remains the source of truth for payment fields; enrichment only fills missing order identity and commercial details.
- Admin lookup remains the fallback when RDService is unconfigured, unavailable, or incomplete.
- The RDService integration stays inactive until production environment configuration is set.

## 4.0.62 — 2026-08-29 — Incoming Call Lifecycle Fix

- Incoming call cards now appear when the call starts ringing, instead of waiting until hangup.
- Answered calls are recognized as soon as the caller is connected, not only after the call ends.
- A late ringing update can no longer overwrite a call that already ended as missed, busy, or answered.
- Busy, cancelled, and could-not-connect hangups are treated as missed outcomes; answered calls stay answered.

## 4.0.61 — 2026-08-29 — Team Activity Session Selection Hotfix

- Team Activity no longer shows Auto Logged Out when an open WorkSession exists for the same calendar day alongside a closed duplicate that shares the same login_at.
- Presence session selection now prefers an open session, then the latest login_at, then the highest session id, so away-timeout duplicates cannot mask an active desk session.
- Genuine Auto Logged Out after the real open session times out, and Ready Queue digest behavior, are unchanged.

## 4.0.60 — 2026-08-28 — Ready Queue Telegram Digest

- IRA Ready Queue assignments to Admin no longer send an immediate Telegram; operational Admins receive a 30-minute Ready Queue digest during their working hours instead.
- Human Admin assignment and reassignment Telegrams are unchanged.
- The digest uses the Ready Queue count and the latest Service Reference, and is not sent when the queue is empty.

## 4.0.59 — 2026-08-22 — Backup Schedule Exit Code Fix

- Fixed backup schedule status JSON so successful runs record `exit_code: 0` instead of incorrectly serializing zero as failure.

## 4.0.58 — 2026-08-22 — Backup Failure Alerting

- Production watchdog now alerts via Telegram when scheduled backups fail, stall, overlap, or become unreadable.
- Added a backup schedule wrapper and last-run status file so backup health can be monitored without shell access.
- Backup cron cutover to the new wrapper is documented in the Backup Runbook but not enabled in this release.

## 4.0.57 — 2026-08-22 — WhatsApp Outbound Cutoff

- Added an optional WhatsApp outbound cutoff so historical customer journeys do not send after Interakt credentials are restored.
- When configured, journeys that started before the cutoff skip new WhatsApp dispatches only; email and Telegram are unchanged.
- Cutoff is disabled until explicitly set in environment configuration.

## 4.0.56 — 2026-08-21 — Order Telegram Deep Link Fix

- Order identifiers in operational Telegram messages now open the Dashboard with Customer-360 auto-loaded, instead of an unstyled fragment page.
- Case and refund Telegram deep links are unchanged; text_link entity behavior is unchanged.

## 4.0.55 — 2026-08-21 — Clickable Operational Identifiers

- Authorized case, refund, and order business identifiers in operational Telegram messages are now tappable using Telegram text_link entities.
- URLs are no longer shown as separate “Open Case/Refund/Order” lines; unauthorized recipients still see plain identifiers only.
- No parse_mode changes; incoming-call, Admin, and Super Admin notification behavior is unchanged.

## 4.0.54 — 2026-08-21 — Telegram Deep Link Clickability

- Operational Telegram links (case, refund, order) now use bare HTTPS URLs that Telegram auto-links without requiring parse_mode.
- Order identifiers are shown when no authorized canonical route is available.
- Existing incoming-call, Admin, and Super Admin notification behavior is unchanged.

## 4.0.53 — 2026-08-21 — Admin Telegram Notification Policy

- Routine Admin operational alerts (staffing, unassigned scheduled work) are suppressed from 18:30 to 09:00 IST; assignments and reassignments remain immediate 24/7.
- Admin morning and evening operations summaries replace the duplicate 08:15/18:30 digests, scheduled at 10:00 and 20:30 IST with attendance, workload, SLA, and refund totals.
- Admin/Ops refund-submitted Telegram remains immediate; Super Admin notification policy from v4.0.52 is unchanged.
- Case, refund, and order Telegram messages now include authorization-safe deep links where available.

## 4.0.52 — 2026-08-21 — Super Admin Telegram Notification Policy

- Super Admin no longer receives standalone hourly SLA-risk or open-case Telegram alerts; these remain covered in morning and evening Owner Intelligence summaries.
- Super Admin no longer receives immediate Telegram when a refund request is submitted; refund pending counts and daily submission totals are now included in Owner Intelligence summaries.
- Critical watchdog alerts and existing overnight quiet-hours behavior are unchanged.

## 4.0.51 — 2026-08-21 — Super Admin Telegram Quiet Hours

- Routine overnight operational risk alerts to Super Admin are suppressed from 21:00 to 08:00 IST, including high-priority SLA and open-case alerts.
- Critical watchdog alerts continue at any time.
- Quiet-hours timing follows the pinned scheduler timezone (Asia/Kolkata).

## 4.0.50 — 2026-08-20 — Scheduler Timezone Hardening

- Pinned Laravel scheduler evaluation to Asia/Kolkata using a dedicated schedule timezone configuration.
- Added regression coverage to ensure scheduled Telegram and other IST-based jobs do not drift to UTC execution times.

## 4.0.49 — 2026-08-20 — KVM Deploy Ownership Hardening

- KVM ownership traversal now skips excluded storage/logs and node_modules paths.
- This prevents deployment failure on Supervisor-owned logs and legacy dangling node_modules symlinks.
- Regression coverage was extended for the excluded-path ownership handling.

## 4.0.48 — 2026-08-20 — KVM Deploy Hardening

- Excluded bootstrap/cache from deployment rsync so production-generated Laravel caches are preserved until optimize rebuilds them after deploy.
- Fixed KVM deploy ownership handling to skip storage/logs and apply ownership using the configured SSH user, avoiding failures on Supervisor-owned log files.
- Added regression tests for bootstrap/cache rsync protection and Supervisor-safe ownership handling.

## 4.0.47 — 2026-08-20 — Worktree-Safe Release Snapshot

- Fixed release snapshot Git metadata detection so it works correctly from linked Git worktrees used during KVM deployment.

## 4.0.46 — 2026-08-20 — KVM Doctor Redis Quoting Fix

- Fixed the KVM doctor Redis connectivity check so remote shell quoting is handled correctly and healthy Redis no longer fails preflight.

## 4.0.45 — 2026-08-20 — KVM Doctor Redis Check

- Fixed the KVM doctor Redis connectivity check so it reliably reports Laravel Redis connectivity instead of failing when Redis is healthy.

## 4.0.44 — 2026-08-20 — Backup Status, Cloud Inventory & KVM Deployment

- Added Backup Status in Administration to review local and cloud backup health, last-run outcomes, and manifest visibility without shell access.
- Improved backup manifest read access so completed runs can be verified while encrypted backup artifacts remain protected.
- Added a read-only Cloud backup inventory table in Administration, built from a sanitized local index (no credentials or remote paths exposed).
- After deployment, operators must run the Cloud inventory script on the KVM to populate the table; until then the page shows that inventory is not yet available.
- Added manual restore guidance in Administration and the Backup Runbook; restore is not available from Desk.
- Added KVM-native deployment via desk deploy using local Git and rsync to production, without remote git pull.
- desk doctor now runs KVM-specific checks for public assets, /up health, the Supervisor queue worker, Redis, and database connectivity.
- desk deploy and rollback routing block legacy shared-hosting git operations on KVM; recovery is by redeploying a known-good release tag (automated KVM rollback is not included).

## 4.0.43 — 2026-08-19 — Cloud Backup Retention

- Added a standalone Cloud backup retention tool that reports what would be kept or removed without deleting anything by default.
- Completed Cloud backups can be pruned only with an explicit execute step after a dry-run review.
- Backup scheduling and automated production prune runs are not enabled in this release.

## 4.0.42 — 2026-08-18 — Production Backup Staging

- Added encrypted local backup staging for the database and critical application secrets.
- Added optional off-server backup upload to Hostinger Cloud via SSH/rsync when explicitly enabled.
- Backup scheduling, retention pruning, and automated restore drills are not enabled in this release.

## 4.0.41 — 2026-08-18 — Historical Unknown Customer Inspection

- Added a read-only inspection command for pre-July ignored unknown_customer emails using a fixed received_at cutoff through 2026-06-30, with explicit safety exclusions before any cleanup is considered.

## 4.0.40 — 2026-08-18 — Audit Log Retention Inspection

- Added a read-only inspection command to review audit log growth, age cohorts, event categories, and retention safety before any cleanup is considered.

## 4.0.39 — 2026-08-18 — Customer Waiting Audit Event Fix

- Fixed automation scheduler failures when clearing customer waiting on already-closed service cases caused by audit log event names exceeding database limits.

## 4.0.38 — 2026-08-18 — Historical Gmail Prune Memory Fix

- Fixed historical Gmail noise prune execute mode exhausting PHP memory by batching deletes using IDs only instead of loading full email payloads.

## 4.0.37 — 2026-08-18 — Historical Gmail Noise Prune (Dry-Run)

- Added a dry-run-first prune command for pre-July historical ignored Gmail noise, reusing the inspection safety predicate with explicit --execute required for deletion.

## 4.0.36 — 2026-08-18 — Historical Gmail Noise Inspection

- Added a read-only inspection command to identify pre-July historical ignored Gmail noise by received date, with explicit safety exclusions.

## 4.0.35 — 2026-08-18 — Database Retention Prune (Dry-Run)

- Added dry-run retention prune commands for expired cache rows and completed outbox events older than 14 days.
- Added read-only database retention inspection to review growth candidates before any cleanup.
- New webhook events no longer store duplicate raw request bodies alongside parsed payloads.
- Gmail promotional, social, spam, and trash messages are skipped earlier during email intake.

## 4.0.34 — 2026-08-14 — Dead-Letter Watchdog Alerts

- Stabilized dead-letter queue Telegram alerts so the same failed jobs no longer repeat after deploy or cache clears.
- Unified watchdog dead-letter messaging across Platform Health and legacy probe paths.

## 4.0.33 — 2026-08-13 — Dashboard Navigation

- Improved Email Intake KPI hover so the full breakdown is visible.
- Removed redundant “View all service cases” dashboard links.
- Removed Orders, Refunds, and Service Cases from the left sidebar.
- Routes, permissions, dashboard workflows, and existing functionality remain available.
- Ready Queue operation was not changed.

## 4.0.32 — 2026-08-13 — Bonvoice Intake Prevention

- Unmatched Bonvoice missed calls without customer IVR input no longer create service cases.
- Known customers with matched orders still get missed-call recovery cases without requiring IVR input.
- Valid DTMF and IVR menu selections continue to create enquiry cases for unknown callers.
- Suppressed missed-call intake is recorded in audit logs for operations visibility.

## 4.0.31 — 2026-08-13 — Ready Queue Refunded Exclusion

- Refunded cases no longer appear in the Ready Queue.
- Commercial service restoration and revoke refresh Ready Queue membership in realtime.

## 4.0.30 — 2026-08-12 — Dashboard Reliability & Payment Hardening

- Fixed dashboard snapshot cache growth that could prevent operators from logging in.
- Reduced dashboard CPU by caching queue classification and batching KPI broadcasts.
- Stopped unnecessary full dashboard reloads during healthy realtime heartbeat ticks.
- Ready Queue tab counts reconcile correctly after hybrid assignment and lifecycle events.
- Added a lightweight Ready Queue membership heartbeat to keep queue badges accurate without heavy polling.
- Ready Queue rows catch up when counts change without a matching row update.
- Re-clicking the active Ready Queue tab refreshes the case list without resetting pagination.
- Removed the duplicate Ready Queue heading when queue navigation tabs are visible.
- Total Active Cases and Refunds KPIs now refresh from lightweight count endpoints with stale-aware and manual refresh controls.
- Cashfree payments link to existing orders when legacy imports and webhooks race on mixed-case order IDs.
- Cashfree reprocess tooling correctly reports existing orders instead of false recovery candidates.
- Deferred Cashfree dashboard broadcasts are disabled by default to reduce post-payment CPU load.
- Customer 360 business timelines show cleaner, deduplicated milestones with fewer noisy duplicate events.
- Gmail inbound sync uses single-flight locking to prevent overlapping sync runs.
- Platform health dead-letter queue alerts use stable fingerprints to reduce repeated Telegram noise.
- Fixed legacy service request creation from global search and legacy order intake flows with clearer validation errors.

## 4.0.29 — 2026-08-09 — Navbar Alignment

- Anchored notifications, To-Dos, and the profile menu to the far-right of the topbar.
- Constrained search width so it no longer crowds or runs into Customer 360 when the drawer is open.

## 4.0.28 — 2026-08-09 — Dashboard To-Do Layout

- Tightened the dashboard To-Do KPI card so it matches other compact KPI cards.
- Improved topbar breathing room between search, notifications, To-Dos, and the user menu.
- Cleaned Recent Customers chip spacing without changing Customer 360 behavior.

## 4.0.27 — 2026-08-09 — Contextual To-Do Modal

- Open To-Dos from the navbar, sidebar, and dashboard without leaving the current page.
- Create, edit, complete, reopen, cancel, and assign To-Dos inside a centered modal.
- Escape and stacking stay correct when Customer 360 is also open.

## 4.0.26 — 2026-08-09 — To-Dos and Reminders

- Added personal and assigned To-Dos with priority, due dates, completion, and cancel support.
- Added optional reminders that fire into the existing notification center with deep links.
- Added a minute scheduler that safely dispatches due reminders without duplicate notifications.

## 4.0.25 — 2026-08-09 — Dashboard Queue Snapshot Performance

- Operations and dashboard queue/SLA counts now reuse precomputed metrics from the active-incident snapshot cache, avoiding repeated case classification on cache hits.
- Snapshot cache default TTL increased from 20 to 30 seconds (still capped at 30) for better alignment with dashboard refresh cadence.

## 4.0.24 — 2026-08-09 — Outbox Cashfree Claim Guard

- Prevented the global outbox processor from stealing Cashfree deferred jobs while a payment's scoped drain is in flight.
- Preserved Interakt, email, and other unrelated outbox processing, plus cron recovery for true leftovers.

## 4.0.23 — 2026-08-09 — Cashfree Missed Webhook Batch Heal

- Added a Cashfree missed-webhook batch heal command for allowlisted paid orders that did not receive webhook delivery.
- Defaults to dry-run preview; writes only when `--execute` is explicitly passed.
- Recovers through the existing Cashfree webhook processor pipeline using synthetic PAYMENT_SUCCESS logs.

## 4.0.22 — 2026-08-09 — Missing Serial Scheduler Performance

- Ran missing-serial automation in the background so schedule:run is no longer blocked during outreach runs.
- Reduced skip-heavy batch work by filtering to due request, reminder, and escalation windows in SQL instead of scanning not-yet-due candidates in PHP.
- Removed duplicate eligibility checks on the skip path while preserving existing timing rules, prioritization, and customer messaging behavior.

## 4.0.21 — 2026-08-09 — Cashfree Health & Performance

- Reduced evening health report CPU by using scalar Cashfree reconciliation instead of a full payment reconcile scan.
- Optimized Platform Cashfree health warm refresh to reuse the operations cache and avoid expensive probe work on cache miss.
- Batched Ready Queue admin audit visibility queries to reduce repeated database lookups.
- Removed live slow-count queries from dashboard snapshot refresh.
- Added scheduler timing telemetry to improve CPU spike attribution in production logs.

## 4.0.20 — 2026-08-09 — Cashfree Paid-Without Discovery

- Reduced Cashfree paid-without-order integrity CPU by checking only unmatched payment candidates instead of scanning the full webhook history.
- Preserved reconcile completeness, assessment rules, and handling of payments with a missing payment-id column.

## 4.0.19 — 2026-08-09 — Automation Snapshot Hydration

- Reduced Automation Snapshot full-rebuild CPU cost by loading only the incident, order, and assignee columns required for dashboard health and queue classification.
- Preserved snapshot payload semantics, quiet-reconcile skip behavior, and periodic full-rebuild safety nets.

## 4.0.18 — 2026-08-09 — CPU Optimization Batch

- Reduced Cashfree integrity CPU cost by deduplicating alert calculation, narrowing hydrate queries, and bounding missing-order recovery discovery per run.
- Staggered overnight scheduler workloads across the hour to cut clock-aligned CPU spikes without skipping required recovery or reconciliation jobs.
- Skipped full Automation Snapshot rebuilds during quiet reconciliation when nothing changed, while preserving dirty-state and periodic full-rebuild safety nets.

## 4.0.17 — 2026-08-08 — RadiumBox Recover-Sync Scan Optimization

- Reduced unnecessary RadiumBox recover-sync candidate scanning by filtering out orders already beyond automatic recovery limits.
- Preserved stale-PENDING handling and the existing recovery, retry, enrichment, and scheduler behavior.

## 4.0.16 — 2026-08-08 — Cashfree Scoped Outbox Processing

- Scoped Cashfree deferred outbox processing to the payment incident instead of draining unrelated global pending jobs.
- Preserved processing of the payment's three deferred operations, dashboard broadcast, enrichment, and the global cron safety net.

## 4.0.15 — 2026-08-08 — Scheduler Automation Pending Limit

- Limited automation-pending grace processing per scheduler light-tick so large expired backlogs cannot run unbounded in one minute.
- Preserved Ready Queue unassigned pickup behavior after grace processing.

## 4.0.14 — 2026-08-08 — IRA Cashfree Cache-Read Briefing

- Made IRA Operations Live Cashfree health highlights cache-read-only so normal briefing never rebuilds Cashfree integrity.
- Preserved on-demand Cashfree health widget rebuild behavior for full/health surfaces.

## 4.0.13 — 2026-08-08 — BonVoice Outgoing Retirement

- Retired Desk-initiated BonVoice click-to-call and outbound live-status functionality.
- Preserved incoming BonVoice IVR, call events, live-assist, missed-call recovery, history, and reprocessing.
- Scoped incoming BonVoice webhook outbox processing to its own aggregate to prevent unrelated outbox work from running during webhook requests.

## 4.0.12 — 2026-08-08 — Ready Queue Incremental Updates

- Added incremental Ready Queue count updates for proven case additions and removals without triggering unnecessary full count reconciliation.
- Added membership-state protection to prevent duplicate or stale Ready Queue count changes across queue switches and authoritative count refreshes.
- Preserved existing Ably row updates and absolute reconciliation as the safety mechanism.

## 4.0.11 — 2026-08-08 — Ready Queue Reconcile Performance

- Optimized Ready Queue KPI reconciliation to return counts and KPI data without rebuilding Ready Queue rows.
- Reduced unnecessary database queries, PHP processing, and response payload during event-driven dashboard reconciliation.
- Preserved existing Ready Queue row updates, Ably events, heartbeat behavior, and full dashboard refresh behavior.

## 4.0.10 — 2026-08-08 — Dashboard Broadcast Performance

- Removed synchronous per-recipient KPI rebuilding from Operations dashboard service-case broadcasts.
- Preserved row and SLA broadcasts while allowing clients to reconcile KPIs through the existing dashboard refresh mechanism.
- Reduced dashboard broadcast processing from 25–38 seconds to approximately 200ms in the local 12-viewer benchmark.

## 4.0.9 — 2026-08-07 — Cashfree-First Enrichment

- Implemented Cashfree-first enrichment for paid orders, using webhook order tags to complete eligible orders without RadiumBox lookup.
- Added automatic fallback to RadiumBox enrichment only when required order data is incomplete.
- Reduced unnecessary queue jobs and external API calls while preserving existing manual sync, recovery, and legacy repair workflows.

## 4.0.8 — 2026-08-07 — Operations Live Query Efficiency

- Eliminated repeated waiting-state and order database queries during Operations Live team performance evaluation by batching operational queries and eager-loading related data.
- Optimized team performance quality scans to remove N+1 query patterns while preserving existing dashboard behavior and business logic.
- Improved cold Operations Live performance through more efficient database access with no UI or functional changes.

## 4.0.7 — 2026-08-07 — Operations Live Performance

- Optimized Operations Live full refresh to load only the bundles required for requested dashboard sections instead of rebuilding all bundles.
- Reduced unnecessary Platform Health processing during full refresh by skipping unused payment and integration diagnostics while preserving on-demand health endpoints.
- Reduced unnecessary bundle execution and SQL workload during full refresh with no UI or business logic changes.

## 4.0.6 — 2026-08-07 — Performance Hardening & Production Reliability

### Infrastructure

- OPcache max file size corrected so large PHP files are eligible for caching again
- LiteSpeed and PHP worker configuration audited against production CPU load

### Performance

- Driver Guide batch sends now process in configurable chunks to reduce long queue monopolization
- Scheduler cadence consolidated to cut unnecessary background wake-ups
- Automation snapshots refresh incrementally with event-driven invalidation
- Assign Reference batch work coalesces side effects and Driver Guide dispatch

### Reliability

- Platform Health heartbeat file no longer tracked in Git, preventing deploy pull failures
- Dashboard KPI zero-display regression investigated and root-caused
- Production CPU spikes attributed across HTTP workers, queues, and request paths
- Redis migration readiness assessed against current cache and queue usage
- Operations Live architecture mapped for safe follow-on optimization

## 4.0.5 — 2026-08-06 — Platform Email Operations

- Platform adds an Email Operations section for inbound email health, pipeline, exceptions, and recent activity
- Email Operations metrics open existing Learning Center, case, and Gmail failure screens — no duplicate tools
- IRA Learning Center row expand always shows subject and preview, with retry for extra details
- Working a Spam email (assign, create case, or link) returns it to Needs Review instead of staying in Spam
- Auto Processed renamed to Completed Automatically for operators, with clearer Handled By / Result columns
- Completed Automatically shows grouped breakdown: System Notifications, Auto Replies, Own Outbound, Bounces, Duplicate Notifications
- Review Suggested queue surfaces emails IRA is uncertain about without changing routing

## 4.0.4 — 2026-08-05 — Email Intake, Dashboard Performance & Reliability

### ✨ New

- Inbound email automatically reopens eligible closed service cases on the same order instead of creating duplicates
- Smart routing for new actionable email sends Support, Sales, and Refund enquiries to the right team with round-robin assignment
- Email Intake KPI card on the dashboard showing Needs Attention total with Sales, Orders, and Escalations breakdown on hover

### ⚡ Performance

- Faster dashboard loads with shared caching for active service case snapshots
- Team Activity panel defers roster loading until expand, improving dashboard first paint
- Faster Team Activity refresh when supervisors expand the roster
- Email Intake dashboard widget cached for smoother KPI strip updates
- Live dashboard polls patch KPIs and case rows in place when unchanged, reducing flicker and tooltip resets

### 💳 Payments

- Cashfree payment webhooks validate the configured automation user before creating paid orders
- Platform Health and Operations show Cashfree webhook secret, system user, queue, and outbox status
- Failed payment webhooks record a clear error when the automation user is missing or inactive

### 🛠 Improvements

- Customer 360 timeline shows one unified card when email reopens a closed case, with action chips and collapsed technical details
- Email Intake dashboard labels Escalations instead of Priority in the attention breakdown
- Email Intake KPI hover tooltip displays the full attention and ignored-mail breakdown again
- Customer 360 IRA Overview uses clearer agent language — RO overdue labels, Case Delay, Assigned To, and simplified status chips
- Completed refunds always close the linked service case and clear refund holds even when customer notification is unavailable

### 🐞 Fixes

- Refund completion no longer leaves service cases open when WhatsApp or email confirmation cannot be sent
- Cashfree paid orders no longer fail silently when the system automation user is misconfigured

## 4.0.3 — 2026-07-29 — Context Transparency & Commercial State

- BR-03 Context Transparency foundation
- ContextScope enum, ContextBadge, and Customer360 card catalog
- Context transparency feature flag and presenter scope metadata
- BR-02 and BR-03 documentation
- BR-04 Commercial State
- CommercialStateResolver and CommercialStateSnapshot
- Sticky Commercial State card in Customer 360
- Dashboard commercial badges and resolved-duration status label
- Commercial workflow guards for service reference, paid service, paid appointment, and charge customer
- BR-04 documentation
- Context transparency and commercial state tests

## 4.0.2 — 2026-07-28 — Deployment Tag Synchronization

- Fetch Git tags during deployment before writing the release snapshot

## 4.0.1 — 2026-07-28 — Team Activity & Customer 360 Call Intelligence

- Fix Customer 360 call status presentation for missed IVR calls
- IVR call summaries in Customer 360 communication intelligence (answered, no answer, busy, failed, and related statuses)
- BonVoice call timeline event source alignment for IVR call status handling
- Team-wide inbound IVR calls received today in the Team Activity panel
- Team Activity call metrics inbound direction filter consolidation
- Team Activity agent row and panel display updates for team-wide IVR totals
- Team Activity call metrics and Customer 360 call intelligence tests

## 4.0.0 — 2026-07-26 — P09 Workforce Platform Update

- Workforce availability intelligence
- Role management improvements
- Better assignment accuracy
- IVR foundation improvements
