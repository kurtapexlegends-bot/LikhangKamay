# Core Domain Entities & Rules

This document details the core Laravel Eloquent models, their database relations, and key business rules for LikhangKamay.

---

## 1. Product Management

*   **Model File**: [Product.php](file:///c:/laragon/www/LikhangKamay/app/Models/Product.php)
*   **Database Table**: `products` (supports Soft Deletes)
*   **Category Model**: [Category.php](file:///c:/laragon/www/LikhangKamay/app/Models/Category.php) (Categorizes products via `category` string column, supports Soft Deletes)

### Key Attributes
*   `sku` (string, unique product identification)
*   `name`, `slug` (auto-generated from name on creation)
*   `status` (Active, pending_review, Draft, rejected, flagged, Archived)
*   `stock` (current inventory count)
*   `sold` (lifetime item sales count)
*   `price`, `cost_price` (currency amount values)
*   `height`, `width` (numeric dimensions in cm, min 0.1, max 200)
*   `weight` (numeric mass in grams for retail crafts, min 1, max 100,000 / 100 kg)
*   `model_3d_path` (path to glb/gltf asset file)

### Form Requests
*   [StoreProductRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Seller/StoreProductRequest.php), [UpdateProductRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Seller/UpdateProductRequest.php): Enforce dimensional boundaries (0.1–200 cm), weight bounds (1–100,000 g), required media checks, tier quotas, and BOM tracking permission gates.

### Core Rules & Hooks
1.  **3D Model Requirement**: Active seller products must have a registered 3D model path (`model_3d_path`), otherwise they are forced to `Draft` status.
2.  **Auto-Slug Generation**: Slugs are generated during the Eloquent `creating` boot event using:
    `Str::slug($product->name . '-' . Str::random(6))`
3.  **Review Gating**: Products created by `artisan` or `staff` users default to `pending_review` status before becoming public.
4.  **Resilient Artisan Association**: The `user()` relation uses `->withTrashed()` to allow catalog browsing and checkout resolution even if the artisan account is vacated or deactivated.
5.  **Catalog Column Projection Pruning (F.1)**: Catalog browse grids, home feeds, related products, and storefront lists strictly select minimal card projection columns (`CatalogService::CATALOG_CARD_COLUMNS`) and scope artisan relations to `id,name,shop_name,shop_slug,city`. Heavy columns (`description`, `colors`, `dimensions`, `gallery_paths`, `model_3d_path`) are excluded from listing payloads and loaded only on individual product detail views (`product.show` via [ProductDetailResource.php](file:///c:/laragon/www/LikhangKamay/app/Http/Resources/Consumer/ProductDetailResource.php)).
6.  **Mobile Pagination Density Guard (F.2)**: Catalog endpoints dynamically adapt per-page density based on client hints (`Sec-CH-UA-Mobile: ?1`) and mobile User-Agent regex (`android|iphone|ipod|ipad|mobile...`), defaulting mobile cellular links to 12 items/page and desktop to 24 items/page (with safe bounds `[6, 48]` for explicit `per_page` query inputs). Page 1 cache keys partition by density (`shop_catalog_default_page_1` for 24, `shop_catalog_default_page_1_12` for 12).
7.  **Intent-Based 3D Model Preloading**: Product detail views ([ProductImageGallery.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Consumer/Shop/ProductShow/ProductImageGallery.jsx) and [ProductImageLightboxModal.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Consumer/Shop/ProductShow/ProductImageLightboxModal.jsx)) preload the 3D chunk and GLTF asset on hover, focus, or touch via `ProductViewer3D.preload(modelUrl)`. Wrapped with an `isLowBandwidth` check (`Save-Data` header or 2G/slow-2g connections) to avoid unwanted cellular consumption, yielding near-instant 3D rendering upon tab switch or modal open with zero initial LCP penalty.
8.  **Real-Life Scale Comparison & Spatial Camera Framing**: In [ProductViewer3D.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/ProductViewer3D.jsx) and [RealWorldScaleBenchmark.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/ThreeD/RealWorldScaleBenchmark.jsx), 3D benchmark references (Human, Desk, iPhone, Coffee Mug) employ native camera distance framing ($Z = \max(Z_h, Z_w, 5.8)$) and vertical clearance offsets rather than artificial digital zoom downscaling. This eliminates fisheye FOV distortion and prevents occlusion from the top bar and bottom dock. The benchmark group is mounted outside Drei's `<Stage>` with dedicated grounded contact shadows at $y = -0.999$, ensuring the craft model remains rock-solid without jumping, while `CameraController` smoothly interpolates transitions via `useFrame` (~300ms glide) and yields immediately upon user touch/drag.

### Core Business Actions
*   [ActivateProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/ActivateProduct.php), [ArchiveProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/ArchiveProduct.php), [BulkActivateProducts.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/BulkActivateProducts.php), [BulkUpdateProductStatus.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/BulkUpdateProductStatus.php), [CreateProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/CreateProduct.php), [ImportProductsCsv.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/ImportProductsCsv.php), [ManualDeductProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/ManualDeductProduct.php), [RestockProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/RestockProduct.php), [ResubmitProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/ResubmitProduct.php), [SyncProductRecipes.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/SyncProductRecipes.php), [UpdateProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/UpdateProduct.php): Execute single-responsibility product management processes.

### Controllers & HTTP Resources
*   [Controller.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Controller.php): Base framework controller class.
*   [BuyerOrderController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/BuyerOrderController.php), [CartController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/CartController.php), [GlobalSearchController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/GlobalSearchController.php), [PaymentController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/PaymentController.php), [ReviewController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/ReviewController.php), [SearchController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/SearchController.php): Public marketplace and consumer transaction controllers.
*   [DashboardController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/DashboardController.php), [ProductController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/ProductController.php), [ShopController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/ShopController.php), [ProfileController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Core/ProfileController.php), [NotificationController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Core/NotificationController.php), [ImageProxyController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Core/ImageProxyController.php), [ThreeDManagerController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/ThreeDManagerController.php): Handles seller product management, dashboards, user settings, notifications, Supabase image transformations, and 3D asset bundles.
*   [ProductDetailResource.php](file:///c:/laragon/www/LikhangKamay/app/Http/Resources/Consumer/ProductDetailResource.php), [SellerProductResource.php](file:///c:/laragon/www/LikhangKamay/app/Http/Resources/Seller/SellerProductResource.php): Transforms Eloquent products into JSON formats.

### Product & Catalog Services
*   [CatalogService.php](file:///c:/laragon/www/LikhangKamay/app/Services/CatalogService.php): Orchestrates high-level listing queries, categories filtering, status gating, ANSI out-of-stock deprioritization (`CASE WHEN products.stock > 0 THEN 0 ELSE 1 END ASC`), search relevance boosting (direct shop name/title priority), and default popularity ranking.
*   [ProductMediaService.php](file:///c:/laragon/www/LikhangKamay/app/Services/Catalog/ProductMediaService.php): Handles supabase file uploads and metadata updates.
*   [ThreeDAssetService.php](file:///c:/laragon/www/LikhangKamay/app/Services/Catalog/ThreeDAssetService.php): Manages GLB/GLTF file checks and validation.
*   [LocalImageTransformer.php](file:///c:/laragon/www/LikhangKamay/app/Services/LocalImageTransformer.php): Image optimization service.

### Product Model Traits
*   [Searchable.php](file:///c:/laragon/www/LikhangKamay/app/Traits/Searchable.php): Implements generic full-text indexing and database query scopes for search endpoints.
*   [HandlesThreeDModelBundles.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Concerns/HandlesThreeDModelBundles.php), [ValidatesThreeDModelUploads.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Concerns/ValidatesThreeDModelUploads.php), [ProductControllerHelpers.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/Concerns/ProductControllerHelpers.php): Shared controller trait utilities for processing GLB/GLTF assets.

### Product Mails & Notifications
*   [ProductModerationNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/ProductModerationNotification.php) | [ProductModerationResult.php](file:///c:/laragon/www/LikhangKamay/app/Mail/ProductModerationResult.php): Informs artisan of product approval or rejection results.
*   [ProductPendingReviewNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/ProductPendingReviewNotification.php): Alerts admin when a new product requires review.

---

## 2. Order Processing

*   **Model File**: [Order.php](file:///c:/laragon/www/LikhangKamay/app/Models/Order.php)
*   **Database Table**: `orders` (supports Soft Deletes)

### Key Attributes
*   `status` (Pending, Accepted, Shipped, Delivered, Completed, Cancelled)
*   `payment_method` (COD, GCash, Maya)
*   `payment_status` (Pending, Paid, Failed)
*   `merchandise_subtotal`, `voucher_id`, `voucher_code`, `voucher_discount_amount`, `shipping_fee_amount`, `platform_commission_amount` (0.00), `seller_net_amount` (`max(0, merchandise_subtotal - voucher_discount_amount)`)

### Core Rules & Hooks
1.  **Stock Restoration on Cancellation**:
    > [!IMPORTANT]
    > When an order status transitions to `Cancelled`, the system must increment the product `stock` count and decrement the product `sold` count by the cancelled item quantities.
2.  **Daily Analytics Invalidation**:
    On order model `saved` or `deleted` events, the daily sales analytics cache for the target artisan is forgotten:
    `seller_{artisan_id}_analytics_daily_rollup_{date}`
3.  **Order Flow Stages**:
    `Pending` ➔ `Accepted` ➔ `Shipped` / `Ready for Pickup` ➔ `Delivered` ➔ `Completed`.
4.  **Pending Delivery Suppression & Auto-Purge**:
    Orders in `Pending` state are strictly forbidden from maintaining attached delivery records or active tracking cards. The `Order::booted()` lifecycle hook purges orphaned `order_deliveries` whenever an order saves in `Pending` status.

### Core Business Actions
All order operations are processed through dedicated single-responsibility Action classes:
*   [UpdateOrderStatus.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/UpdateOrderStatus.php): Orchestrates order status transitions, stock management triggers, and notification deliveries. Synchronizes attached courier deliveries to `CANCELED` upon rejection or cancellation, and purges orphaned deliveries when transitioning out of `Pending`.
*   [ApproveOrderRefund.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/ApproveOrderRefund.php): Handles refund requests and financial allocations.
*   [ApproveOrderReplacement.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/ApproveOrderReplacement.php): Manages replacement flow approvals.
*   [MarkOrderAsPaid.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/MarkOrderAsPaid.php): Records manual cash payments.
*   [ListSellerOrders.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/ListSellerOrders.php): Fetches and scopes orders for the active seller.
*   [OrderWorkflowHelper.php](file:///c:/laragon/www/LikhangKamay/app/Support/OrderWorkflowHelper.php): Validates and authorizes transitions along the Order status flow stages, acting as the state-machine validator for order modifications. Suppresses courier delivery payloads and timeline events while orders are in `Pending` state.
*   [CancelOrder.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/CancelOrder.php), [CancelOrderReturn.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/CancelOrderReturn.php), [GetBuyerOrders.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/GetBuyerOrders.php), [PlaceOrder.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/PlaceOrder.php), [PrepareCheckout.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/PrepareCheckout.php), [QuoteCheckoutShipping.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/QuoteCheckoutShipping.php), [ReceiveOrder.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/ReceiveOrder.php), [RequestOrderReturn.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/RequestOrderReturn.php), [ExportOrdersCsv.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/ExportOrdersCsv.php): Handles end-to-end checkout processing, buyer cancellation flows, and order queries. In `PlaceOrder.php`, an atomic cache lock (`checkout:user:{$buyer->id}`, 15s) guards execution against concurrent duplicate checkouts and double inventory decrements. The finally block wraps `$lock->release()` inside `rescue(fn () => $lock->release(), report: false)` to protect committed checkout transactions from cache connection drops that would otherwise cause 500 errors and duplicate order retries. In `CancelOrder.php`, database mutations and row locks commit immediately (`refund_pending`), releasing row locks before invoking external PayMongo refund APIs and queued mailer dispatches. Active attached courier deliveries are synchronized to `CANCELED`.

### Order Controllers
*   [SellerOrderController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/SellerOrderController.php): Orchestrates seller-side viewing and updating of incoming sales orders.

### Order Form Requests
*   [CheckoutRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/CheckoutRequest.php): Sanitizes and verifies buyer checkout parameters.
*   [UpdateOrderStatusRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Seller/UpdateOrderStatusRequest.php): Sanitizes seller status update requests.
*   [QuoteShippingRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Consumer/QuoteShippingRequest.php), [RequestReturnRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Consumer/RequestReturnRequest.php), [ApproveReturnRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Seller/ApproveReturnRequest.php), [UpdatePaymentStatusRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Seller/UpdatePaymentStatusRequest.php): Sanitizes logistics quotations and return request forms.

### Financial & Order Transaction Services
*   [OrderFinanceService.php](file:///c:/laragon/www/LikhangKamay/app/Services/OrderFinanceService.php): Computes net earnings and platform cuts.

### Order Mail & Notifications
*   [OrderPlaced.php](file:///c:/laragon/www/LikhangKamay/app/Mail/OrderPlaced.php) | [OrderAccepted.php](file:///c:/laragon/www/LikhangKamay/app/Mail/OrderAccepted.php): Dispatches buyer transactional update emails.
*   [NewOrderNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/NewOrderNotification.php): Dispatches in-app alerts on new order checkout logs.
*   [PaymentConfirmedNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/PaymentConfirmedNotification.php): Confirms successful checkout capture.
*   [RefundRequestNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/RefundRequestNotification.php) | [RefundProcessed.php](file:///c:/laragon/www/LikhangKamay/app/Mail/RefundProcessed.php): Dispatches refund workflow statuses.
*   [ReplacementResolutionNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/ReplacementResolutionNotification.php) | [ReturnRequested.php](file:///c:/laragon/www/LikhangKamay/app/Mail/ReturnRequested.php) | [ReturnRequestRejected.php](file:///c:/laragon/www/LikhangKamay/app/Mail/ReturnRequestRejected.php): Manages return disputes and workflow alerts.
*   [OrderDelivered.php](file:///c:/laragon/www/LikhangKamay/app/Mail/OrderDelivered.php) | [OrderShipped.php](file:///c:/laragon/www/LikhangKamay/app/Mail/OrderShipped.php) | [OrderCancelled.php](file:///c:/laragon/www/LikhangKamay/app/Mail/OrderCancelled.php): Dispatches logistics progression updates to buyers.

---

## 3. User & Authorization Roles

*   **Model File**: [User.php](file:///c:/laragon/www/LikhangKamay/app/Models/User.php)
*   **Database Table**: `users` (supports Soft Deletes for legal audit and accounting preservation)

### Roles
*   `artisan`: Sellers creating and managing ceramic products.
*   `buyer`: Consumers browsing the marketplace and purchasing items.
*   `staff`/`admin`: Operators handling moderation, payroll approvals, and stock requests.

### Core Capabilities
*   **Split Names**: Supports `first_name` and `last_name` columns.
*   **Avatar Handling**: Dynamic avatar retrieval with Supabase CDN image width transformation (defaults to webp, 200x200).
*   **Support Utilities**: [PersonName.php](file:///c:/laragon/www/LikhangKamay/app/Support/PersonName.php) helper.
*   **Suspension / Banning**: Enforces direct account bans and disables staff access using the `banned_at` column.
*   **Subscription Period Fields**: `subscription_expires_at` (expiry timestamp for active tier benefits), `subscription_cancelled_at` (timestamp when auto-renewal cancellation was requested), and `pending_downgrade_tier` (target tier upon period expiration).
*   **Walk-In POS & Supervisor Security Fields**: `pos_gcash_qr_path`, `pos_maya_qr_path` (workshop e-wallet QR paths on shop owners), `pos_void_pin` (hashed 6-digit personal void authorization PIN), and `pos_void_pin_updated_at` (PIN update timestamp), alongside `orders.order_type` (`'online'` | `'pos_walkin'`), `orders.pos_location_id`, `orders.pos_processed_by_user_id`, `orders.pos_cash_tendered`, `orders.pos_change_amount`, and `orders.pos_payment_reference`.

### Related User Models & Preferences
*   [FollowedShop.php](file:///c:/laragon/www/LikhangKamay/app/Models/FollowedShop.php): Tracks buyer subscriptions and follows to artisan shop profiles.
*   [UserNotificationState.php](file:///c:/laragon/www/LikhangKamay/app/Models/UserNotificationState.php): Manages read/unread notification states per user.
*   [Wishlist.php](file:///c:/laragon/www/LikhangKamay/app/Models/Wishlist.php): Buyer saved product bookmark items.
*   [PostgresCompatibleBoolean.php](file:///c:/laragon/www/LikhangKamay/app/Casts/PostgresCompatibleBoolean.php): Custom Eloquent cast standardizing boolean values across MySQL and PostgreSQL environments.

### User & Auth Controllers
*   [ArtisanSetupController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/ArtisanSetupController.php), [AuthenticatedSessionController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/AuthenticatedSessionController.php), [ConfirmablePasswordController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/ConfirmablePasswordController.php), [EmailVerificationNotificationController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/EmailVerificationNotificationController.php), [EmailVerificationPromptController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/EmailVerificationPromptController.php), [NewPasswordController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/NewPasswordController.php), [PasswordController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/PasswordController.php), [PasswordResetLinkController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/PasswordResetLinkController.php), [RegisteredUserController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/RegisteredUserController.php), [SocialAuthController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/SocialAuthController.php), [VerifyEmailCodeController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/VerifyEmailCodeController.php): Manages complete Laravel Breeze/Fortify authentication scaffolding, social logins, and password recovery.
*   [UserAddressController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/UserAddressController.php): Manages saving address coordinate locations.
*   [BuyerSignalController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/BuyerSignalController.php): Endpoint tracking real-time engagement signals from active buyers.

### User Form Requests, Services & Model Traits
*   [ProfileUpdateRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/ProfileUpdateRequest.php): Validates user setting profile updates.
*   [LoginRequest.php](file:///c:/laragon/www/LikhangKamay/app/Http/Requests/Auth/LoginRequest.php): Validates credentials format.
*   [BuyerSignalService.php](file:///c:/laragon/www/LikhangKamay/app/Services/BuyerSignalService.php): Handles buyer behavior telemetry.
*   [StorageUrl.php](file:///c:/laragon/www/LikhangKamay/app/Services/StorageUrl.php): Storage URL resolver service with `rewriteSupabasePublicUrl()` same-origin `/media/*` Vercel edge proxy normalization.
*   [HasTransformableImages.php](file:///c:/laragon/www/LikhangKamay/app/Traits/HasTransformableImages.php): Eloquent model trait implementing dynamic Supabase URL transformation for user profiles and product models images.
*   [HasArtisanSubscriptions.php](file:///c:/laragon/www/LikhangKamay/app/Models/Traits/HasArtisanSubscriptions.php), [HasStaffCapabilities.php](file:///c:/laragon/www/LikhangKamay/app/Models/Traits/HasStaffCapabilities.php), [HasWorkspaceNotifications.php](file:///c:/laragon/www/LikhangKamay/app/Models/Traits/HasWorkspaceNotifications.php), [ManagesStaffAccountFlags.php](file:///c:/laragon/www/LikhangKamay/app/Models/Traits/ManagesStaffAccountFlags.php), [InteractsWithSellerContext.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Concerns/InteractsWithSellerContext.php): Composable trait utilities separating user membership and staff access responsibilities.

### Auth Mails & Notifications
*   [VerifyEmailNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/VerifyEmailNotification.php): Emits custom branded registration verification loops.
*   [ResetPasswordNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/ResetPasswordNotification.php): Dispatches custom branded password reset loops.

### Biometric KYC, Liveness Gate & Document Forensics
*   **Consumer Face Verification**: [FaceVerificationController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/FaceVerificationController.php) handles `POST /profile/verify-face` (`profile.verify-face`), recording live selfie paths, `kyc_liveness_verified_at`, 128-D normalized embeddings (`face_descriptor`), and clearing `requires_checkout_face_check`.
*   **Face Embeddings & Banned Account Screening**: [FaceDescriptorService.php](file:///c:/laragon/www/LikhangKamay/app/Services/FaceDescriptorService.php) validates 128-dimension embeddings, maps Euclidean distance to a 0–100 similarity percentage, and screens against banned/suspended user accounts (`checkBannedDuplicate`).
*   **Document Forensics Screening**: [DocumentForensicsService.php](file:///c:/laragon/www/LikhangKamay/app/Services/DocumentForensicsService.php) analyzes Valid ID and document images (`getimagesize`, EXIF/PNG/AI generator metadata tags such as C2PA, DALL-E, Midjourney, Photoshop, Canva) to compute non-blocking risk telemetry and warnings for [ArtisanVerificationDrawer.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Admin/Users/ArtisanVerificationDrawer.jsx).
*   **Client-Side Document OCR & Automated Verification**: [ocrWorker.js](file:///c:/laragon/www/LikhangKamay/resources/js/utils/ocrWorker.js) downsamples onboarding images to max 1,400px on offscreen Canvas and invokes lazy `tesseract.js` Web Workers (<2.5s inference, 9s timeout guard, clean unmount termination in [DocumentsStep.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Pages/Auth/Partials/DocumentsStep.jsx)). [documentOcrParser.js](file:///c:/laragon/www/LikhangKamay/resources/js/lib/documentOcrParser.js) normalizes Philippine characters (`Ñ`→`N`) and extracts/validates Mayor's Permits (Cavite LGU jurisdictions & permit numbers), DTI Business Name Registration certificates (number & shop name cross-match), BIR Form 2303/TIN (`XXX-XXX-XXX-XXX`), and Philippine Government ID types (`\bSSS\b`, PhilID, Driver's License, UMID, Passport, PRC). [FileUploadField.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Pages/Auth/Partials/FileUploadField.jsx) displays live verification badges (`Mayor's Permit Verified`, `DTI Matched`, `TIN Detected`, `Gov ID Detected`) and submits telemetry to [ArtisanSetupController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/ArtisanSetupController.php) (`kyc_verification_meta['ocr']` and `document_flags`), which strictly preserves OCR registries across biometric updates and Step 2 wizard saves.
*   **Targeted Revision Locking & Biometrics Persistence**: [ArtisanSetupController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/ArtisanSetupController.php) locks approved KYC documents and face check records during active revision requests, preventing accidental deletion or overwriting while persisting the 128-D `id_face_descriptor` inside `kyc_verification_meta` for zero-CORS 1:1 ID matching.
*   **Artisan Approval Queue & Durable Document Review**: [ArtisanApprovalsTab.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Admin/Users/ArtisanApprovalsTab.jsx) renders the `/admin/users-manager?tab=approvals` queue from an uncached [SuperAdminService.php](file:///c:/laragon/www/LikhangKamay/app/Services/Admin/SuperAdminService.php) query (`role` in `artisan`/`supplier`, `artisan_status = pending`, `setup_completed_at` present). Opening a document calls `POST /admin/pending-artisans/{id}/documents/viewed`, which now persists each key in the [artisan_document_reviews](file:///c:/laragon/www/LikhangKamay/database/migrations/2026_11_18_000001_create_artisan_document_reviews_table.php) table (`user_id` + `document_key` unique, `reviewed_by`, `reviewed_at`) through [ArtisanDocumentReviews.php](file:///c:/laragon/www/LikhangKamay/app/Support/ArtisanDocumentReviews.php), with the session kept only as a mirror — a lost serverless session can no longer block an approval. If the table is missing on an environment that has not migrated yet (or the durable write fails), `mark()` still appends the opened key to the in-request session mirror, so the Verification Progress counter keeps advancing instead of resetting to 0/4. [ApproveArtisan.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Admin/Users/ApproveArtisan.php) requires every submitted document to have a durable review, re-reads the row inside the transaction and throws if `artisan_status` did not become `approved` (rolling back the status log, trial grant, and revision resolution). [SuperAdminController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Admin/SuperAdminController.php) converts that into an `approval` validation error, and the UI only toasts success when the artisan is absent from the returned queue. Rejections use [RejectArtisan.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Admin/Users/RejectArtisan.php) and intentionally have no document gate.
*   **Shared Face Capture Componentry**: [FaceCaptureModal.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Common/FaceCaptureModal.jsx) powers client-side face verification across Buyer Registration ([Register.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Pages/Auth/Register.jsx) via [RegisterFaceCheckCard.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Auth/RegisterFaceCheckCard.jsx)), Seller KYC ([KycFaceAndIdCheckCard.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Pages/Auth/Partials/KycFaceAndIdCheckCard.jsx)), First Order Checkout ([CheckoutFaceCheckModal.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Consumer/Shop/Checkout/CheckoutFaceCheckModal.jsx)), and Buyer Profile ([AccountFaceCheckCard.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Pages/Consumer/Profile/Partials/AccountFaceCheckCard.jsx)).
*   **Existing Buyer & OAuth Backfill**: Migration `2026_11_10_000003_backfill_requires_checkout_face_check_for_existing_buyers` + [SocialAuthController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/SocialAuthController.php) require buyers lacking `kyc_liveness_verified_at` to pass a one-time face check before COD or online checkout via [PlaceOrder.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Consumer/PlaceOrder.php).
*   **Dual-Environment Schema Parity & Defensive Guards**: [SchemaCapabilities.php](file:///c:/laragon/www/LikhangKamay/app/Support/SchemaCapabilities.php) provides request-scoped + single-cache-key (`app_schema_capabilities_v1`) memoization for `Schema::hasTable` / `Schema::hasColumn` checks across [User.php](file:///c:/laragon/www/LikhangKamay/app/Models/User.php), [HasTargetedRevisions.php](file:///c:/laragon/www/LikhangKamay/app/Traits/HasTargetedRevisions.php), [ArtisanDocumentReviews.php](file:///c:/laragon/www/LikhangKamay/app/Support/ArtisanDocumentReviews.php), [HREmployeeLoader.php](file:///c:/laragon/www/LikhangKamay/app/Support/HR/HREmployeeLoader.php), [HRStaffProvisioner.php](file:///c:/laragon/www/LikhangKamay/app/Support/HR/HRStaffProvisioner.php), and [ListSellerOrders.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Orders/ListSellerOrders.php), eliminating per-request `information_schema` round-trips while keeping rolling-deployment safety and `Schema::partialMock()` test compatibility. Biometric registration/setup flows ([RegisteredUserController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/RegisteredUserController.php), [SocialAuthController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/SocialAuthController.php), [ArtisanSetupController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Auth/ArtisanSetupController.php), [FaceVerificationController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/FaceVerificationController.php)) guard biometric column writes defensively across environments.

---

## 4. Payout Management

*   **Model File**: [Payout.php](file:///c:/laragon/www/LikhangKamay/app/Models/Payout.php)
*   **Database Table**: `payouts`

### Key Attributes
*   `user_id` (foreign key pointing to the target artisan user)
*   `amount` (disbursed decimal amount value)
*   `payout_method` (payment transfer provider, e.g. GCash, Maya)
*   `payout_account_name` (registered payee account name)
*   `payout_account_number` (target phone number or bank account number)
*   `reference_number` (transaction ID for payment tracking)
*   `status` (disbursement status, e.g. Completed)

### Payout Controllers & Actions
*   [PayoutController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Admin/PayoutController.php): Manages payouts ledger, aggregates outstanding owed balances, registers manual disbursements, and generates official printable disbursement vouchers ([payout_voucher.blade.php](file:///c:/laragon/www/LikhangKamay/resources/views/pdf/payout_voucher.blade.php)).

---

## 5. Financial Ledger Formulas

Calculations are orchestrated by [AccountingLedgerService.php](file:///c:/laragon/www/LikhangKamay/app/Services/AccountingLedgerService.php):

*   **Base Funds**: Pre-configured startup capital on the User model (`base_funds`).
*   **Total Revenue**: Sum of `seller_net_amount` on `Completed` status orders.
*   **Stock Expenses**: Sum of `total_cost` on approved/completed `StockRequest` items.
*   **Payroll Expenses**: Sum of `total_amount` on `Paid` payroll entries.
*   **Current Balance Equation**:
    $$\text{Balance} = \text{Base Funds} + \text{Total Revenue} - (\text{Stock Expenses} + \text{Payroll Expenses})$$
*   **Artisan Unpaid Balance**: Balance outstanding for disbursements.
    $$\text{Unpaid Balance} = \text{Revenue} - \text{Payouts}$$

---

## 6. Universal Global Search & RBAC Engine

*   **Endpoint**: `GET /api/global-search`
*   **Backend Controller**: [GlobalSearchController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Consumer/GlobalSearchController.php)
*   **Frontend Component**: [GlobalSearch.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Consumer/GlobalSearch.jsx)

### Multi-Tenant Isolation & Role Scoping
1. **Super Admin Scope**:
   * Searches platform-wide entities: Users (including pending artisan applications), Orders, Catalog Products, Disputes, Review Disputes, Payout Records, Sponsorships, Email Studio Templates, Category Taxonomy, Flagged Content Moderation, and Platform Activities.
   * Directly routes to deep tabs (`tab: 'approvals'`, `tab: 'disputes'`, `tab: 'flags'`, `tab: 'taxonomy'`) with automated search queries populated.
2. **Seller Workspace Scope**:
   * Strictly scopes every SQL query to `$sellerId = $user->getEffectiveSellerId()`, completely eliminating cross-tenant leakage.
   * **Module-Gated RBAC for Staff** ([SellerSearchService.php](file:///c:/laragon/www/LikhangKamay/app/Services/Search/SellerSearchService.php)):
     * `products`: Products, 3D Models.
     * `discounts`: Product Markdowns & Shop Vouchers.
     * `vouchers`: Shop Vouchers.
     * `orders`: Orders (searchable by number, recipient, address, tracking number, buyer email).
     * `procurement`: Raw Supplies & Inventory.
     * `stock_requests`: Supply replenishment requests.
     * `reviews`: Product reviews & ratings.
     * `hr`: Employee directory & shift roles.
     * `accounting` / `hr`: Payroll runs and summaries.
     * `messages`: Internal team channels.
   * **Owner-Only Gating**:
     * Workplace locations, subscription plans, activity history logs, and staff access audits are strictly hidden from staff search results.
3. **Frontend Search Optimization**:
   * Uses `AbortController` in `useEffect` to abort outdated in-flight HTTP requests during fast keystrokes.
   * Provides rapid command shortcuts via `>` command palette mode.
   * Groups results with semantic category badges and distinct Lucide icons.

---

## 7. Team Approvals & Workshop Governance Desk

*   **Model File**: [OwnerApproval.php](file:///c:/laragon/www/LikhangKamay/app/Models/OwnerApproval.php)
*   **Database Table**: `owner_approvals` (supports `HasTargetedRevisions`)

### Core Architecture & Maker-Checker Workflow
*   **Service Layer**: [OwnerApprovalService.php](file:///c:/laragon/www/LikhangKamay/app/Services/OwnerApprovalService.php)
    *   Implements maker-checker separation for critical artisan operations: product draft catalog modifications, multi-group staff discounts, HR wage rate changes, order return refund vs. replacement resolutions, and procurement requests.
    *   **Self-Approval Prevention**: `approve()` and `batchApprove()` strictly enforce that the reviewing user cannot be the original requester (`$approval->requester_id === $reviewer->id`), throwing an authorization exception to block self-approval bypasses.
    *   **Product Archival Auto-Cleanup**: Archiving a product via [ArchiveProduct.php](file:///c:/laragon/www/LikhangKamay/app/Actions/Seller/Catalog/ArchiveProduct.php) automatically transitions any associated pending draft approvals to cancelled status.
    *   **Role-Based Domain Scoping**: Workshop owners have full administrative visibility over all approval domains. Delegated staff managers only see domains permitted by their assigned permissions (`manage_products`, `manage_discounts`, `manage_hr`, `manage_orders`), while restricted staff are prevented from accessing sensitive management routes.
*   **Controller**: [ApprovalController.php](file:///c:/laragon/www/LikhangKamay/app/Http/Controllers/Seller/ApprovalController.php)
    *   `GET /seller/approvals` (`seller.approvals.index`): Paginated approval feed with status tabs (`pending`, `approved`, `declined`), domain filtering, and real-time counter badges.
    *   `POST /seller/approvals/{ownerApproval}/approve` (`seller.approvals.approve`): Executes atomic domain action handler upon approval.
    *   `POST /seller/approvals/{ownerApproval}/decline` (`seller.approvals.decline`): Declines request with itemized revision guidance.
    *   `POST /seller/approvals/batch-approve` (`seller.approvals.batch-approve`): Processes batch approvals with transaction safety.
*   **Notifications**: [OwnerApprovalDecisionNotification.php](file:///c:/laragon/www/LikhangKamay/app/Notifications/OwnerApprovalDecisionNotification.php) notifies staff members when their submitted requests are approved or declined.
*   **Seeder**: [TeamApprovalMockSeeder.php](file:///c:/laragon/www/LikhangKamay/database/seeders/TeamApprovalMockSeeder.php) generates realistic mock approval records across all domains for local development and demonstration.

### Frontend Components & Views
*   **Main Page**: [ApprovalManager.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Pages/Seller/Approvals/ApprovalManager.jsx) provides tabbed filtering, batch selection, and real-time polling sync.
*   **Summary Cards**: [ApprovalDiffCard.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Seller/Approvals/ApprovalDiffCard.jsx) renders domain icons, status badges, diff previews, and quick actions.
*   **Inspection Drawer**: [ApprovalDetailsDrawer.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Seller/Approvals/ApprovalDetailsDrawer.jsx) slides open detailed request payloads.
*   **Decline Dialog**: [ApprovalDeclineModal.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Seller/Approvals/ApprovalDeclineModal.jsx) captures required decline reasons and feedback.
*   **Domain Breakdowns**: [ApprovalDomainBreakdown.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Seller/Approvals/ApprovalDomainBreakdown.jsx) and [ApprovalProductDraftBreakdown.jsx](file:///c:/laragon/www/LikhangKamay/resources/js/Components/Seller/Approvals/ApprovalProductDraftBreakdown.jsx) format specialized field-level before/after diffs with media asset previews.

