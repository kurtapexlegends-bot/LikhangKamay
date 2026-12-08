<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RefactoredControllersVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unlinked_staff_member_can_use_global_search_without_type_error(): void
    {
        $staff = User::factory()->create([
            'role' => 'staff',
            'seller_owner_id' => null,
            'staff_module_permissions' => [
                'products' => 'view',
                'orders' => 'view',
            ],
        ]);

        $response = $this->actingAs($staff)->getJson(route('api.global-search', ['query' => 'testing']));
        $response->assertOk();
        $response->assertJsonStructure(['results']);
    }

    public function test_shop_settings_update_dispatches_event_and_logs_activity(): void
    {
        $artisan = User::factory()->artisanApproved()->create([
            'bio' => 'Original bio text',
        ]);

        $response = $this->actingAs($artisan)->post(route('shop.settings.update'), [
            'bio' => 'Updated artisan workshop bio',
        ]);

        $response->assertSessionHas('success', 'Shop settings updated successfully.');

        $artisan->refresh();
        $this->assertSame('Updated artisan workshop bio', $artisan->bio);

        $this->assertDatabaseHas('seller_activity_logs', [
            'seller_owner_id' => $artisan->id,
            'actor_user_id' => $artisan->id,
            'module' => 'shop_settings',
            'event_type' => 'settings_updated',
        ]);
    }

    public function test_wholesale_toggle_uses_form_request_and_logs_activity(): void
    {
        $artisan = User::factory()->artisanApproved()->create([
            'premium_tier' => 'super_premium',
        ]);

        $product = Product::create([
            'user_id' => $artisan->id,
            'name' => 'Raw Clay 25kg Sack',
            'sku' => 'RC-25KG-01',
            'category' => 'Raw Materials',
            'price' => 500.00,
            'stock' => 50,
            'status' => 'Active',
            'is_b2b_supply' => false,
        ]);

        $response = $this->actingAs($artisan)->post(route('seller.supply-hub.toggle', $product->slug), [
            'is_b2b_supply' => true,
            'moq' => 5,
            'wholesale_price' => 450.00,
            'wholesale_min_qty' => 10,
            'supply_unit' => 'bag',
        ]);

        $response->assertSessionHas('success');

        $product->refresh();
        $this->assertTrue((bool) $product->is_b2b_supply);
        $this->assertSame(5, (int) $product->moq);
        $this->assertSame('450.00', (string) $product->wholesale_price);

        $this->assertDatabaseHas('seller_activity_logs', [
            'seller_owner_id' => $artisan->id,
            'subject_id' => $product->id,
            'module' => 'supply_hub',
            'event_type' => 'supply_listed',
        ]);
    }

    public function test_super_admin_can_export_insights_report_via_service_orchestrator(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $response = $this->actingAs($admin)->get(route('admin.insights.export'));
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $this->assertStringContainsString('PLATFORM OVERVIEW METRICS', $response->streamedContent());
    }

    public function test_artisan_can_presign_and_upload_shop_media_direct_to_storage(): void
    {
        Storage::fake('public');

        $artisan = User::factory()->artisanApproved()->create();

        $response = $this->actingAs($artisan)->postJson(route('shop.settings.presign'), [
            'filename' => 'banner_photo.webp',
            'contentType' => 'image/webp',
            'type' => 'banner',
        ]);

        $response->assertOk();
        $response->assertJsonStructure(['url', 'key']);
        $key = $response->json('key');
        $this->assertStringStartsWith('shop_banners/', $key);

        $uploadResponse = $this->actingAs($artisan)
            ->call('PUT', route('shop.settings.local-upload') . '?key=' . urlencode($key), [], [], [], [], 'fake-image-bytes');
        $uploadResponse->assertOk();
        Storage::disk('public')->assertExists($key);

        $updateResponse = $this->actingAs($artisan)->post(route('shop.settings.update'), [
            'banner_key' => $key,
        ]);
        $updateResponse->assertSessionHas('success');
        $this->assertSame($key, $artisan->fresh()->banner_image);
    }

    public function test_global_search_service_caches_queries_for_sixty_seconds(): void
    {
        $artisan = User::factory()->artisanApproved()->create([
            'premium_tier' => 'super_premium',
        ]);

        Product::create([
            'user_id' => $artisan->id,
            'name' => 'Cache Test Ceramic Mug',
            'sku' => 'CACHE-MUG-01',
            'category' => 'Pottery',
            'price' => 450.00,
            'stock' => 15,
            'status' => 'Active',
        ]);

        $service = app(\App\Services\Search\GlobalSearchService::class);
        $cacheKey = sprintf('global_search:%d:seller:%s', $artisan->id, md5('cache test'));

        Cache::forget($cacheKey);
        $this->assertFalse(Cache::has($cacheKey));

        $results = $service->search($artisan, 'Cache Test', 'seller');
        $this->assertNotEmpty($results);
        $this->assertTrue(Cache::has($cacheKey));
    }
}
