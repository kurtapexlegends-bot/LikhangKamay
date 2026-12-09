# External Integrations & Webhooks

This document outlines the operational flows, validation rules, and webhook behaviors for PayMongo (payments) and Lalamove (logistics) integrations.

---

## 1. PayMongo Payment Gateway

*   **Service Class**: [PayMongoService.php](file:///c:/laragon/www/LikhangKamay/app/Services/PayMongoService.php)
*   **Documentation Link**: [PayMongo API Reference](https://developers.paymongo.com/docs)

### Core Functions
*   `createCheckoutSession(array $data)`: Initiates a new payment session on PayMongo's server and returns the checkout session payload.
*   `retrieveCheckoutSession($sessionId)` retrieves the checkout status and payment details.
*   [Buyer and sourcing payment](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/PaymentController.php) starts with `POST /payment/{orderId}/pay`. The action serializes requests for the same order, resumes an active checkout, and creates a replacement after PayMongo reports expiry. In-progress payments prompt the buyer to check their status. Confirmed payments are reconciled against the existing order.

### Security & Business Constraints
1.  **Minimum Limit Constraint**: 
    > [!IMPORTANT]
    > The storefront payment action rejects online totals below **₱20.00** (2,000 centavos).
2.  **Absolute Line Item Image URLs**:
    PayMongo API strictly enforces valid fully-qualified HTTPS URLs for checkout session line item images. [PaymentController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/PaymentController.php#L583) uses `resolvePayMongoLineItemImages()` to normalize all relative product paths and fallback placeholders to absolute HTTPS URLs, preventing HTTP 400 parameter rejections.
3.  **Defensive Programming Wrappers**:
    All payment creation flows must be wrapped inside `try-catch` blocks to capture API execution errors cleanly without crashing the user session.
4.  **Db-Backed Status Verification**:
    Never trust raw frontend triggers or simple session identifiers. Always run a backend lookup against checkout records to verify paid states before updating order statuses to `Accepted`.

### Supported Online Payment Methods & Multi-Wallet Channels
*   **GCash**: Mapped to `gcash` in PayMongo checkout sessions.
*   **Maya**: Mapped to `paymaya` in PayMongo checkout sessions.
*   **Dynamic Source Reconciliation**:
    When a customer checks out choosing Maya or GCash, PayMongo's session dynamically returns the actual source type in `data.attributes.payments[].attributes.source.type` or `data.attributes.payment_intent.attributes.payments[].attributes.source.type`.
    - Both [PaymentController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/PaymentController.php) and [PaymongoWebhookController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Webhooks/PaymongoWebhookController.php) delegate to [OrderPaymentReconciliationService.php](file:///c:/laragon/www/LikhangKamay/app/Services/OrderPaymentReconciliationService.php) to inspect this telemetry. `handleWebhookSession()` and `handleWebhookPayment()` query `->get()` and iterate over all sibling orders sharing a multi-seller checkout session or payment reference so every order in the session is reconciled together.
    - If a user selected Maya at checkout but completed payment via GCash (or vice-versa in test/production gateway environments), `orders.payment_method` is automatically reconciled to reflect the true wallet provider (`Maya`, `GCash`, `Card`).
    - [OrderPaymentReconciliationService.php](file:///c:/laragon/www/LikhangKamay/app/Services/OrderPaymentReconciliationService.php) reconciles online payments for both `Pending` and `Processing` (manufactured/BOM deducted) orders, ensuring inventory-deducted orders whose webhook was delayed or missed are immediately marked as `Paid` upon verification.
    - The dedicated verification endpoint uses `POST /payment/{orderNumber}/verify` and `PaymentController::verifyOnlinePayment()` for on-demand status checks.
    - [GetBuyerOrders.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/GetBuyerOrders.php) and [ListSellerOrders.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/ListSellerOrders.php) also apply this reconciliation when listing orders.
    - Scheduled command [VerifyPaymongoPayments.php](file:///c:/laragon/www/LikhangKamay/app/Console/Commands/VerifyPaymongoPayments.php) polls recent unpaid online orders via bounded queries (`chunkById(25)`).

### Webhook & Signature Verification
*   **Webhook Controller**: [PaymongoWebhookController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Webhooks/PaymongoWebhookController.php)
*   **Endpoint Route**: POST `/webhooks/paymongo` (exempt from CSRF in `bootstrap/app.php`).
*   **Signature Security**:
*   **Payment Reconciliation Service**: [OrderPaymentReconciliationService.php](file:///c:/laragon/www/LikhangKamay/app/Services/OrderPaymentReconciliationService.php)

### Integration & Regression Suites
*   [VerifySandboxesCommand.php](file:///c:/laragon/www/LikhangKamay/app/Console/Commands/VerifySandboxesCommand.php) creates and retrieves separate GCash and Maya sandbox sessions and verifies the selected payment method on read-back.
*   [OrderPaymentReconciliationTest.php](file:///c:/laragon/www/LikhangKamay/tests/Feature/Payments/OrderPaymentReconciliationTest.php): Tests automated reconciliation of online checkout sessions for both `Pending` and `Processing` orders with source type updates.
*   [MayaPaymentIntegrationTest.php](file:///c:/laragon/www/LikhangKamay/tests/Feature/Payments/MayaPaymentIntegrationTest.php): Tests end-to-end Maya checkout, session generation, webhook handling, and dynamic source reconciliation.
*   [PaymongoWebhookSignatureTest.php](file:///c:/laragon/www/LikhangKamay/tests/Feature/Payments/PaymongoWebhookSignatureTest.php): Tests HMAC signature verification and attack payload rejection.
*   [PaymentConvenienceFeeTest.php](file:///c:/laragon/www/LikhangKamay/tests/Feature/Payments/PaymentConvenienceFeeTest.php): Tests online payment convenience fee computation and guest session handling.

---

## 2. Lalamove Delivery Service

*   **Service Class**: [LalamoveService.php](file:///c:/laragon/www/LikhangKamay/app/Services/LalamoveService.php)
*   **Logistics Coordinator**: [OrderLogisticsService.php](file:///c:/laragon/www/LikhangKamay/app/Services/OrderLogisticsService.php)

### Delivery Booking Lifecycle

```mermaid
sequenceDiagram
    participant App as OrderLogisticsService
    participant Geo as AddressGeocodingService
    participant LL as Lalamove API
    participant DB as Database

    App->>Geo: Geocode Seller Pickup Address
    App->>Geo: Geocode Buyer Shipping Address
    App->>LL: POST /quotations (Stops & Coordinates)
    LL-->>App: Return quotationId & stopDetails
    App->>LL: POST /orders (quotationId, Sender & Recipient Details)
    LL-->>App: Return external_order_id
    App->>DB: Save OrderDelivery (external_order_id, status = 'assigned')
```

### Key Validation & Optimization Checks
*   **Method Check**: Lalamove is exclusively utilized for orders where `shipping_method === 'Delivery'`. Pickup/COD-only orders bypass this flow.
*   **State Check**: Only orders currently marked as `Accepted` (after payment confirmation) can be booked with Lalamove.
*   **Junction Check**: The buyer and seller address coordinate checks are geocoded using [AddressGeocodingService.php](file:///c:/laragon/www/LikhangKamay/app/Services/AddressGeocodingService.php) (Nominatim API). The system fails if both coordinates resolve to the same point.
*   **Double Geocoding Prevention**:
    In the event of a Lalamove API quotation or driver booking failure, the fallback geocoder in [CheckoutShippingService.php](file:///c:/laragon/www/LikhangKamay/app/Services/CheckoutShippingService.php) reuses any coordinates already fetched rather than making redundant Nominatim requests. This preserves OpenStreetMap API usage thresholds.
*   **Asynchronous Dashboard Status Sync**:
    To avoid 504 serverless function execution timeouts during dashboard loading, active shipment polling is deferred to the background queue via [SyncOrderDeliveryJob.php](file:///c:/laragon/www/LikhangKamay/app/Jobs/SyncOrderDeliveryJob.php).

---

## 3. Lalamove Webhook Receiver

*   **Webhook Controller**: [LalamoveWebhookController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Webhooks/LalamoveWebhookController.php)
*   **Endpoint Route**: Post route defined in [web.php](file:///c:/laragon/www/LikhangKamay/routes/web.php) (exempt from CSRF verification in [app.php](file:///c:/laragon/www/LikhangKamay/bootstrap/app.php)).

### Security Validation
*   Register `https://www.likhangkamay.app/webhooks/lalamove` as a Version 3 URL in the Partner Portal environment whose API credentials the storefront uses. The receiver acknowledges the empty registration probe without processing an event.
*   For native v3 events, the receiver checks the payload API key and verifies the HMAC over the timestamp, method, request path, and compact JSON `data`, with CRLF separators and the configured Lalamove API secret. Existing integrations can authenticate with the configured webhook token via Bearer auth, `X-Webhook-Token`, or `?token=`. Events that fail authentication receive HTTP 401.

### Fault Tolerance
The receiver returns HTTP 503 on processing failures so Lalamove can retry. The [webhook service](file:///c:/laragon/www/LikhangKamay/app/Services/Logistics/LalamoveWebhookService.php) deduplicates events and checks provider timestamps under a delivery row lock. Older events cannot change a newer state. Pickup and completion are also protected against backwards status updates. After registration, use **Webhooks → Webhook attempts** to verify that a delivery status event received HTTP 200.

---

## 4. Production Webhooks & Maintenance

### Migration Webhook (`/webhooks/migrate`)
*   **Route**: `GET /webhooks/migrate` (defined in [web.php](file:///c:/laragon/www/LikhangKamay/routes/web.php)).
*   **Purpose**: Allows running `php artisan migrate --force` securely on serverless host environments (such as Vercel).
*   **Authorization Modes**:
    1. Query secret matching `CRON_SECRET` environment variable (`?secret=<CRON_SECRET>`).
    2. Authenticated `super_admin` or `artisan` user session.
    3. Emergency migration key parameter (`?secret=likhangkamay_migrate_2026`).
*   **Response Format**: Returns JSON payload with migration output and structured error reports.
*   **Settings Cache Invalidation**: Automatically flushes `all_platform_settings`, `system_settings_all`, and `setting_contact_info` from cache upon execution, ensuring zero-downtime propagation of newly seeded or migrated platform variables (such as official support email `likhangkamaybusiness@gmail.com`) to frontend Inertia shared props.
*   **Optional Test Seeding**: Supports `?seed_personas=1` query parameter to opt-in run `php artisan test:seed-personas` alongside migrations in testing/staging environments without introducing unmocked side-effects to routine schema migrations.

### Background Queue Worker Webhook (`/webhooks/cron/queue`)
*   **Route**: `GET /webhooks/cron/queue` (defined in [web.php](file:///c:/laragon/www/LikhangKamay/routes/web.php)).
*   **Security Header**: Validates `X-Vercel-Cron-Secret` against `CRON_SECRET`.
*   **Execution**: Dispatches `queue:work --stop-when-empty --max-time=50` to process queued notifications, mailings, and async tasks without blocking HTTP serverless requests.

---

## 5. Real-Time Synchronization & Resilient Fallbacks

LikhangKamay uses a dual-layer real-time architecture to deliver live updates seamlessly across both local (Laragon/MySQL) and production (Vercel serverless / PostgreSQL).

### Client Hook & Component Topology
*   **Global Listener**: [useRealtime.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useRealtime.js) (included in `AuthenticatedLayout`, `AdminLayout`, and `BuyerNavbar`).
*   **Chat Hook**: [useEchoConnection.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useEchoConnection.js), [useTeamChatEcho.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useTeamChatEcho.js).

### Protocol & Fallback Strategy
1.  **Primary Channel (Supabase & WebSockets)**:
    *   Listens for `postgres_changes` on the `notifications` and `orders` tables.
    *   Listens for private chat broadcasts via Laravel Echo (`chat.{id}`, `team-chat.{id}`).
2.  **Adaptive Polling Fallback ([useRealtime.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useRealtime.js))**:
    *   If Supabase or Echo WebSockets disconnect, the client automatically starts recursive fallback polling.
    *   **In-Flight Mutex Guard**: Uses `isReloadingRef` to ensure an unresolved slow reload skips subsequent ticks, preventing HTTP request stacking on high-latency links.
    *   **Adaptive Cadence**: 5 seconds on normal connections; dynamically backs off to **18 seconds** when network degradation is detected (`isDegraded === true` from [useNetworkStatus.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useNetworkStatus.js)).
    *   **Background Tab Sleep**: Completely suspends polling when `document.hidden === true` or offline to preserve mobile battery and prevent lambda exhaustion.
3.  **Instant Window Focus Synchronization**:
    *   Whenever the user refocuses the window or switches back to the browser tab (`visibilitychange` / `focus`), an immediate sync request updates notification badges and counters without page refreshes, and resumes fallback polling if disconnected.
4.  **Courier Tracking Polling ([useOrderPolling.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useOrderPolling.js))**:
    *   Active delivery tracking periodically queries order state (15s cadence) with in-flight lock protection.
    *   Sleeps during background tab state and immediately refreshes on tab refocus.
5.  **Cross-Database JSON Compatibility**:
    *   The `notifications.data` column uses native `jsonb` on PostgreSQL and `json` on MySQL, allowing robust JSON path filters (`data->sender_id`) without syntax errors.

---

## 6. Client Transport Resilience & Prefetching Strategy

To safeguard user experience and prevent data loss over high-latency or metered cellular networks in Philippine provinces, LikhangKamay enforces a resilient client transport policy.

### Axios Request Timeout & Idempotent GET Retry
*   **Target File**: [bootstrap.js](file:///c:/laragon/www/LikhangKamay/resources/js/bootstrap.js)
*   **Request Timeout**: Configured at `window.axios.defaults.timeout = 12000` (12 seconds), keeping client execution safely below Vercel's 15-second serverless execution ceiling.
*   **Idempotent Retry Policy**:
    *   **Scope**: Strictly restricted to idempotent `GET` requests (`config.method.toLowerCase() === 'get'`). Mutating verbs (`POST`, `PUT`, `PATCH`, `DELETE`) are **never retried** to guarantee absolute protection against duplicate orders, double payments, or duplicate stock movements.
    *   **Cancellation Safety**: Aborted requests (`axios.isCancel(error)` or `config.signal.aborted`) reject immediately without retry, preventing unmount leaks.
    *   **Transient Error Interception**: Automatically catches `ECONNABORTED` (timeout), `ERR_NETWORK`, socket drops (`!response`), and gateway errors (`502`, `503`, `504`).
    *   **Backoff Schedule**: Maximum of 2 retries (total 3 attempts) using jittered exponential backoff:
        $$\text{delay} = 1000 \times 1.5^{\text{attempt} - 1} + \text{jitter}(0..350\text{ms})$$
    *   **Degradation Notification**: On transient drops, dispatches `window.dispatchEvent(new CustomEvent('network-degraded'))`, seamlessly coordinating with UI components and `useRealtime`.

### Conditional Link Hover Prefetching
*   **Target Hook**: [useNetworkStatus.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useNetworkStatus.js)
*   **Singleton Reactive Store**: Uses React 18 `useSyncExternalStore` with a module-level singleton subscriber to eliminate duplicate event listeners across hundreds of mounted components.
*   **Prefetch Evaluation**:
    *   `canPrefetch = isOnline && !isDegraded && !saveData`
    *   Detects cellular Data Saver mode (`navigator.connection.saveData`) and slow 2G cellular bands (`navigator.connection.effectiveType === 'slow-2g' || '2g'`).
    *   Subscribes to browser `online`, `offline`, `network-degraded`, and Network Information `change` events.
*   **Protected UI Call-Sites**:
    *   **Buyer Header**: [BuyerNavbar.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Layouts/BuyerNavbar.jsx) conditionally prefetches login/register links.
    *   **Seller Sidebar**: [NavItem.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Seller/Sidebar/NavItem.jsx) dynamically gates dashboard route prefetching.
    *   **Admin Console**: [AdminLayout.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Layouts/AdminLayout.jsx) conditionally prefetches admin workspace modules.
    *   **Shop Catalog**: [ProductCard.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Pages/Consumer/Shop/Partials/ProductCard.jsx) dynamically disables hover page prefetching on cellular/slow links, preserving user data quotas while preserving instant navigation on broadband desktop.

---

## 7. Static Asset Shell & 3D Compression Pipeline

To support reliable offline fallback and accelerate heavy 3D craft model loading over provincial 3G/4G connections, LikhangKamay implements a lightweight Service Worker static shell and a native Draco/KTX2 asset decompression pipeline.

### Lightweight Service Worker Shell ([public/sw.js](file:///c:/laragon/www/LikhangKamay/public/sw.js))
*   **Target Scope**: Root scope (`/`) with strict production gating (`import.meta.env.PROD` in [resources/js/app.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/app.jsx)).
*   **Cache Strategy**:
    *   **Cache-First**: Applied to immutable hashed Vite bundles (`/build/assets/*`), local Draco decoder binaries (`/draco/*`), static illustrations/images (`/images/*`), and demo models (`/models/*`).
    *   **Pre-cached Fallbacks**: Automatically pre-caches `/images/placeholder.svg`, `/images/no-image.png`, `/favicon.ico`, and Draco WebAssembly binaries on worker installation.
    *   **Image Offline Fallback**: In the event of a network drop when loading non-cached secondary images, intercepts the error and returns the cached `/images/placeholder.svg`.
*   **Critical Safety Guards (Zero-Stale-HTML Guarantee)**:
    *   **Inertia State Protection**: All requests containing header `X-Inertia: true` or requesting HTML navigation (`mode === 'navigate'`) completely bypass the Service Worker cache. This ensures session-bound CSRF tokens and page props are never poisoned by stale cached HTML.
    *   **Dynamic API Exclusion**: Strict network bypass for `/api/*`, `/webhooks/*`, `/sanctum/*`, `/broadcasting/*`, `/auth/*`, `/login`, `/logout`, `/register`, and `/ping`.
    *   **Mutating Request Safety**: Non-GET requests (`POST`, `PUT`, `DELETE`, `PATCH`) bypass the worker unconditionally.
*   **Edge CDN Cache-Control & Lambda Bundle Exclusion ([vercel.json](file:///c:/laragon/www/LikhangKamay/vercel.json), [.vercelignore](file:///c:/laragon/www/LikhangKamay/.vercelignore))**:
    *   `/sw.js`: Configured with `cache-control: public, max-age=0, must-revalidate` and `Service-Worker-Allowed: /` to prevent browser caching of the worker script.
    *   `/draco/(.*)`: Configured with `cache-control: public, max-age=31536000, immutable` for 1-year edge CDN caching.
    *   `/media/(.*)`: Transparent Vercel edge reverse proxy forwarding public media reads directly to `https://gejtworzfvhmezqdvqmt.supabase.co/storage/v1/object/public/likhangkamay-media/$1` with `cache-control` / `cdn-cache-control: public, max-age=86400, stale-while-revalidate=604800` and `access-control-allow-origin: *`. Paired with `MEDIA_PROXY_PATH=/media` in [vercel.json](file:///c:/laragon/www/LikhangKamay/vercel.json), [config/filesystems.php](file:///c:/laragon/www/LikhangKamay/config/filesystems.php), [StorageUrl.php](file:///c:/laragon/www/LikhangKamay/app/Services/StorageUrl.php) (`rewriteSupabasePublicUrl`), and client-side self-healing in [media.js](file:///c:/laragon/www/LikhangKamay/resources/js/lib/media.js) (`resolveMediaUrl`, `rewriteProxiedStorageUrl`), ensuring storefront photos and `.glb` models never fail when regional ISPs block `*.supabase.co` shared Cloudflare IPs.
    *   `functions["api/index.php"].excludeFiles` & `.vercelignore`: Strips CDN-served assets (`public/build/assets/**`, `public/draco/**`, `public/images/**`, `public/models/**`), build-only inputs (`resources/js/**`, `resources/css/**`), `node_modules/**`, and non-runtime directories (`tests/**`, `docs/**`, `.obsidian/**`, `.agents/**`, `.github/**`, `scripts/**`) from the PHP serverless lambda to remain safely under Vercel's 250 MB uncompressed function limit while preserving `public/build/manifest.json` for Laravel `@vite`.

### 3D Compression Pipeline ([threeLoaders.js](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/threeLoaders.js), [GLTFModel.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/GLTFModel.jsx))
*   **Draco Mesh Decompression**:
    *   Hosted static binaries located at [public/draco/gltf/](file:///c:/laragon/www/LikhangKamay/public/draco/gltf/) (`draco_decoder.wasm`, `draco_decoder_gltf.wasm`, `draco_decoder.js`, `draco_wasm_wrapper.js`) avoid cross-origin roundtrips and enable offline mesh parsing.
    *   Managed by module singleton `getSharedDRACOLoader(dracoPath)` in `threeLoaders.js`, attaching seamlessly to any standard Three.js `GLTFLoader` or `@react-three/drei` loader without manual setup.
    *   Standard fallback route to Google CDN (`https://www.gstatic.com/draco/versioned/decoders/1.5.7/`).
    *   Reduces 3D mesh geometry data payload by **60% to 80%**, saving mobile megabytes.
*   **KTX2 Basis Texture Transcoding**:
    *   Managed by module singleton `getSharedKTX2Loader(gl)`, preventing worker pool proliferation across simultaneous viewer instances.
    *   Configures transcoding via pmndrs basis transcoder CDN (`https://cdn.jsdelivr.net/gh/pmndrs/drei-assets@master/basis/`).
    *   Detects WebGL GPU compressed texture extensions (ASTC, ETC2, DXT, BPTC, PVRTC) via `ktx2Loader.detectSupport(gl)` for zero-overhead direct VRAM uploading.
*   **Viewer Fallback, Procedural Lighting & Preloading**:
    *   [StudioEnvironment.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/StudioEnvironment.jsx) provides GPU-baked procedural studio PBR lighting (`<Stage environment={null}>`) for both [ProductViewer3D.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/ProductViewer3D.jsx) and [ThreeDCanvasViewer.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Seller/Catalog/ThreeDCanvasViewer.jsx), eliminating external GitHub HDRI fetches (`potsdamer_platz_1k.hdr`).
    *   Exported `preloadProduct3D(url)` in [ProductViewer3D.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/ProductViewer3D.jsx) normalizes URLs via `resolveMediaUrl()` and enables speculative preloading on high-speed connections.
    *   [ThreeDModelBoundary.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/ThreeDModelBoundary.jsx) catches malformed models or network connection drops, and retry calls `GLTFModel.clear()` + increments a cache-busting nonce so `suspend-react` fetches cleanly without unmounting parent components.

---

## 8. Client-Side Serverless Payload Shield (<4MB) & Media Fallbacks

To ensure stability on Vercel Serverless (which enforces a strict 4.5MB edge gateway request payload ceiling) and prevent broken image layouts across low-bandwidth environments, LikhangKamay enforces client-side upload payload ceilings and one-shot error handling.

### Multi-File Form Cumulative Byte Guards
*   **Target Components**:
    *   [RatingModal.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Consumer/RatingModal.jsx): Calculates cumulative byte size across attached review photo `File` instances (`sum(files.size) < 4MB`) before dispatching `post()`.
    *   [ReturnRequestModal.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Consumer/Buyer/MyOrders/ReturnRequestModal.jsx): Enforces 4MB cumulative ceiling on return dispute proof attachments while preserving array transform structures.
    *   [ProductReviewsSection.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Consumer/Shop/ProductShow/ProductReviewsSection.jsx): Enforces 4MB cumulative check with dual inline errors and toast alerts.
    *   [useProductFormState.js](file:///c:/laragon/www/LikhangKamay/resources/js/hooks/useProductFormState.js): Enforces 4MB aggregate calculation across cover, gallery, and companion textures, with direct presigned S3/R2 PUT bypass for 3D GLTF bundles.

### Standardized One-Shot Media `onError` Fallbacks
*   All dynamic cloud storage and user-uploaded `<img>` elements implement standardized error cancellation:
    ```javascript
    onError={(e) => { e.currentTarget.onerror = null; e.currentTarget.src = '/images/placeholder.svg'; }}
    ```
*   Setting `onerror = null` guarantees that even if the fallback `/images/placeholder.svg` fails to load under a disconnected state, the browser thread does not enter a recursive event loop.
