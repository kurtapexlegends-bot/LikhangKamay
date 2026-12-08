<?php

namespace Tests\Feature\Homepage;

use App\Models\Product;
use App\Models\User;
use App\Services\CatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HomepageMerchandisingTest extends TestCase
{
    use RefreshDatabase;

    public function test_homepage_featured_products_exclude_active_sponsored_products(): void
    {
        $seller = User::factory()->artisanApproved()->create();

        $sponsoredProduct = $this->createProduct($seller, [
            'name' => 'Sponsored Vessel',
            'sold' => 99,
            'is_sponsored' => true,
            'sponsored_until' => now()->addDay(),
        ]);

        $featuredProduct = $this->createProduct($seller, [
            'name' => 'Featured Bowl',
            'sold' => 88,
            'is_sponsored' => false,
            'sponsored_until' => null,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Consumer/Welcome')
                ->where('sponsoredProducts', function ($products) use ($sponsoredProduct) {
                    return collect($products)->pluck('id')->contains($sponsoredProduct->id);
                })
                ->where('featuredProducts', function ($products) use ($sponsoredProduct, $featuredProduct) {
                    $productIds = collect($products)->pluck('id');

                    return !$productIds->contains($sponsoredProduct->id)
                        && $productIds->contains($featuredProduct->id);
                })
            );
    }

    public function test_homepage_featured_products_fall_back_when_only_sponsored_products_exist(): void
    {
        $seller = User::factory()->artisanApproved()->create();

        $onlyProduct = $this->createProduct($seller, [
            'name' => 'Only Sponsored Centerpiece',
            'sold' => 52,
            'is_sponsored' => true,
            'sponsored_until' => now()->addDay(),
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Consumer/Welcome')
                ->where('sponsoredProducts', function ($products) use ($onlyProduct) {
                    return collect($products)->pluck('id')->contains($onlyProduct->id);
                })
                ->where('featuredProducts', function ($products) use ($onlyProduct) {
                    return collect($products)->pluck('id')->contains($onlyProduct->id);
                })
            );
    }

    public function test_homepage_merchandising_queries_are_cached_and_evicted(): void
    {
        Cache::clear();

        $seller = User::factory()->artisanApproved()->create([
            'shop_name' => 'Artisan Pottery Inc.',
            'city' => 'Manila',
        ]);

        Product::forceCreate([
            'user_id' => $seller->id,
            'sku' => 'TEST-001',
            'name' => 'Clay Mug',
            'category' => 'Mugs',
            'status' => 'Active',
            'price' => 150.00,
            'stock' => 10,
            'sold' => 15,
            'rating' => 4.50,
            'reviews_count' => 5,
        ]);

        $service = new CatalogService();

        Cache::flush();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $service->getSponsoredProducts();
        $service->getFeaturedProducts();
        $service->getTopSellers();
        $service->getCategories();

        $this->assertGreaterThan(0, count(DB::getQueryLog()), 'Database queries should be run on initial load.');

        DB::flushQueryLog();

        $service->getSponsoredProducts();
        $service->getFeaturedProducts();
        $service->getTopSellers();
        $service->getCategories();

        $secondQueries = collect(DB::getQueryLog())->filter(function ($q) {
            return str_contains($q['query'], 'products') || str_contains($q['query'], 'categories');
        });
        $this->assertEquals(0, $secondQueries->count(), 'Merchandising data must be fetched from cache on secondary loads.');

        DB::flushQueryLog();

        $newProduct = Product::forceCreate([
            'user_id' => $seller->id,
            'sku' => 'TEST-002',
            'name' => 'Porcelain Bowl',
            'category' => 'Bowls',
            'status' => 'Active',
            'price' => 450.00,
            'stock' => 5,
            'sold' => 20,
            'rating' => 4.80,
            'reviews_count' => 10,
        ]);

        $service->getSponsoredProducts();
        $service->getFeaturedProducts();
        $service->getTopSellers();
        $service->getCategories();

        $this->assertGreaterThan(0, count(DB::getQueryLog()), 'Database queries should run again after cache is evicted via model saved.');

        DB::flushQueryLog();

        $service->getSponsoredProducts();
        $service->getFeaturedProducts();
        $service->getTopSellers();
        $service->getCategories();

        $postEvictionCacheQueries = collect(DB::getQueryLog())->filter(function ($q) {
            return str_contains($q['query'], 'products') || str_contains($q['query'], 'categories');
        });
        $this->assertEquals(0, $postEvictionCacheQueries->count(), 'Cache is active again.');

        $newProduct->delete();

        DB::flushQueryLog();
        $service->getSponsoredProducts();
        $service->getFeaturedProducts();
        $service->getTopSellers();
        $service->getCategories();

        $this->assertGreaterThan(0, count(DB::getQueryLog()), 'Database queries should run again after cache is evicted via model deleted.');

        DB::disableQueryLog();
    }

    public function test_multi_layered_tie_breaking_sorting(): void
    {
        $seller = User::factory()->artisanApproved()->create([
            'shop_name' => 'Sorting Studio',
            'city' => 'Cebu',
        ]);

        Product::query()->delete();

        $popA = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'POP-A', 'name' => 'Vase A',
            'category' => 'Vases', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 10, 'rating' => 4.5,
        ]);
        $popA->created_at = now()->subMinutes(10);
        $popA->save();

        $popB = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'POP-B', 'name' => 'Vase B',
            'category' => 'Vases', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 10, 'rating' => 4.8,
        ]);
        $popB->created_at = now()->subMinutes(5);
        $popB->save();

        $popC = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'POP-C', 'name' => 'Vase C',
            'category' => 'Vases', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 10, 'rating' => 4.8,
        ]);
        $popC->created_at = now()->subMinutes(2);
        $popC->save();

        $popD = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'POP-D', 'name' => 'Vase D',
            'category' => 'Vases', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 5, 'rating' => 5.0,
        ]);
        $popD->created_at = now()->subMinutes(1);
        $popD->save();

        $service = new CatalogService();

        $popularResult = $service->buildCatalogQuery(['sort' => 'popular'])->get();
        $this->assertEquals($popC->id, $popularResult[0]->id);
        $this->assertEquals($popB->id, $popularResult[1]->id);
        $this->assertEquals($popA->id, $popularResult[2]->id);
        $this->assertEquals($popD->id, $popularResult[3]->id);

        Product::query()->delete();

        $ratA = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'RAT-A', 'name' => 'Plate A',
            'category' => 'Plates', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 20, 'rating' => 4.5,
        ]);
        $ratA->created_at = now()->subMinutes(10);
        $ratA->save();

        $ratB = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'RAT-B', 'name' => 'Plate B',
            'category' => 'Plates', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 20, 'rating' => 4.5,
        ]);
        $ratB->created_at = now()->subMinutes(5);
        $ratB->save();

        $ratC = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'RAT-C', 'name' => 'Plate C',
            'category' => 'Plates', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 10, 'rating' => 4.5,
        ]);
        $ratC->created_at = now()->subMinutes(2);
        $ratC->save();

        $ratD = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'RAT-D', 'name' => 'Plate D',
            'category' => 'Plates', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 100, 'rating' => 4.0,
        ]);
        $ratD->created_at = now()->subMinutes(1);
        $ratD->save();

        $ratingResult = $service->buildCatalogQuery(['sort' => 'rating'])->get();
        $this->assertEquals($ratB->id, $ratingResult[0]->id);
        $this->assertEquals($ratA->id, $ratingResult[1]->id);
        $this->assertEquals($ratC->id, $ratingResult[2]->id);
        $this->assertEquals($ratD->id, $ratingResult[3]->id);

        Product::query()->delete();

        $now = now();
        $dateA = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'DATE-A', 'name' => 'Bowl A',
            'category' => 'Bowls', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 10, 'rating' => 4.5,
        ]);
        $dateA->created_at = $now;
        $dateA->save();

        $dateB = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'DATE-B', 'name' => 'Bowl B',
            'category' => 'Bowls', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 10, 'rating' => 4.0,
        ]);
        $dateB->created_at = $now;
        $dateB->save();

        $dateC = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'DATE-C', 'name' => 'Bowl C',
            'category' => 'Bowls', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 5, 'rating' => 5.0,
        ]);
        $dateC->created_at = $now;
        $dateC->save();

        $dateD = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'DATE-D', 'name' => 'Bowl D',
            'category' => 'Bowls', 'status' => 'Active', 'price' => 100,
            'stock' => 10, 'sold' => 100, 'rating' => 5.0,
        ]);
        $dateD->created_at = $now->copy()->subHour();
        $dateD->save();

        $newestResult = $service->buildCatalogQuery(['sort' => 'newest'])->get();
        $this->assertEquals($dateA->id, $newestResult[0]->id);
        $this->assertEquals($dateB->id, $newestResult[1]->id);
        $this->assertEquals($dateC->id, $newestResult[2]->id);
        $this->assertEquals($dateD->id, $newestResult[3]->id);

        $defaultResult = $service->buildCatalogQuery([])->get();
        $this->assertEquals($dateD->id, $defaultResult[0]->id, 'Default sort should be popular (highest sold first)');

        Product::query()->delete();

        $inStock = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'STOCK-IN', 'name' => 'In Stock Mug',
            'category' => 'Drinkware', 'status' => 'Active', 'price' => 200,
            'stock' => 5, 'sold' => 2, 'rating' => 4.0,
        ]);

        $outOfStock = Product::forceCreate([
            'user_id' => $seller->id, 'sku' => 'STOCK-OUT', 'name' => 'Sold Out Masterpiece',
            'category' => 'Drinkware', 'status' => 'Active', 'price' => 50,
            'stock' => 0, 'sold' => 500, 'rating' => 5.0,
        ]);

        $popWithStock = $service->buildCatalogQuery(['sort' => 'popular'])->get();
        $this->assertEquals($inStock->id, $popWithStock[0]->id);
        $this->assertEquals($outOfStock->id, $popWithStock[1]->id);

        $priceWithStock = $service->buildCatalogQuery(['sort' => 'price_low'])->get();
        $this->assertEquals($inStock->id, $priceWithStock[0]->id);
        $this->assertEquals($outOfStock->id, $priceWithStock[1]->id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(User $seller, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'user_id' => $seller->id,
            'sku' => 'SKU-' . strtoupper(fake()->bothify('??###')),
            'name' => 'Homepage Product ' . fake()->unique()->word(),
            'description' => 'Homepage merchandising test product.',
            'category' => 'Home Decor',
            'status' => 'Active',
            'price' => 1200,
            'cost_price' => 400,
            'stock' => 8,
            'lead_time' => 3,
            'sold' => 4,
            'track_as_supply' => false,
            'is_sponsored' => false,
            'sponsored_until' => null,
        ], $overrides));
    }
}
