<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function product(string $slug, array $attrs = []): Product
    {
        $product = Product::create($attrs + [
            'name' => ucfirst($slug), 'slug' => $slug, 'style_code' => strtoupper($slug),
            'price' => 100000, 'status' => 'active',
        ]);
        $colour = $product->colours()->create(['name' => 'Black', 'code' => '900']);
        $colour->images()->create(['path' => "products/{$slug}.jpg"]);

        return $product;
    }

    public function test_sitemap_lists_public_pages_only(): void
    {
        $this->product('knit-sweater');
        $this->product('draft-coat', ['status' => 'draft']);
        $this->product('future-jeans', ['published_at' => now()->addDay()]);
        Category::create(['name' => 'Knitwear', 'slug' => 'knitwear']);
        Category::create(['name' => 'Hidden', 'slug' => 'hidden-cat', 'is_active' => false]);
        Collection::create(['name' => 'Stock Lots', 'slug' => 'stock-lots', 'is_active' => true]);
        Page::create(['title' => 'About us', 'slug' => 'about-us', 'body' => 'x', 'is_active' => true]);
        Page::create(['title' => 'Draft', 'slug' => 'draft-page', 'body' => 'x', 'is_active' => false]);

        $res = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = $res->getContent();

        $this->assertStringStartsWith('<?xml', $xml);
        $this->assertNotFalse(simplexml_load_string($xml), 'sitemap must be valid XML');

        foreach (['/p/knit-sweater', '/c/knitwear', '/collections/stock-lots', '/pages/about-us', '/contact', '/faq', 'products/knit-sweater.jpg'] as $seen) {
            $this->assertStringContainsString($seen, $xml);
        }
        foreach (['draft-coat', 'future-jeans', 'hidden-cat', 'draft-page'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $xml);
        }
    }

    public function test_private_pages_are_noindex_and_catalogue_is_not(): void
    {
        $this->product('knit-sweater');

        $this->get('/search?q=knit')->assertOk()->assertSee('noindex, follow', false);
        $this->get('/login')->assertOk()->assertSee('noindex, follow', false);
        $this->get('/wishlist')->assertOk()->assertSee('noindex, follow', false);

        $this->get('/p/knit-sweater')->assertOk()->assertDontSee('noindex', false);
        $this->get('/')->assertOk()->assertDontSee('noindex', false);
    }

    public function test_robots_txt_points_to_sitemap(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));

        $this->assertStringContainsString('Sitemap: https://omrtexfashions.com/sitemap.xml', $robots);
        $this->assertStringContainsString('Disallow: /admin', $robots);
    }
}
