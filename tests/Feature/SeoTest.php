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

    public function test_home_page_uses_seo_title_and_description_from_settings(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('<title>OMR TEX Fashions – Apparel Sourcing &amp; Supply from Bangladesh</title>', false)
            ->assertSee('Bangladesh-based apparel sourcing partner and wholesale garment supplier', false);

        \App\Models\Setting::saveMany(['seo_home_title' => 'Custom Home Title', 'seo_description' => 'Custom description.']);
        \Illuminate\Support\Once::flush(); // settings are memoised per request; a new request in the same test needs a fresh copy

        $this->get('/')->assertOk()
            ->assertSee('<title>Custom Home Title</title>', false)
            ->assertSee('<meta property="og:title" content="Custom Home Title">', false)
            ->assertSee('<meta name="description" content="Custom description.">', false);

        // Other pages keep "Page – Store name".
        $this->get('/contact')->assertOk()->assertSee('<title>Contact us – '.config('app.name').'</title>', false);
    }

    public function test_empty_home_title_falls_back_to_store_name(): void
    {
        \App\Models\Setting::saveMany(['seo_home_title' => '']);

        $this->get('/')->assertOk()->assertSee('<title>'.e(config('app.name')).'</title>', false);
    }

    public function test_old_placeholder_description_is_replaced_by_migration(): void
    {
        \App\Models\Setting::saveMany(['seo_description' => 'Shop the official online store.']);

        (require database_path('migrations/2026_12_06_000001_update_default_seo_description.php'))->up();

        $this->assertSame(config('shop.defaults.seo_description'), \App\Models\Setting::get('seo_description'));

        \App\Models\Setting::saveMany(['seo_description' => 'Written by the admin.']);
        (require database_path('migrations/2026_12_06_000001_update_default_seo_description.php'))->up();
        $this->assertSame('Written by the admin.', \App\Models\Setting::get('seo_description'));
    }

    /** The JSON-LD block on a page, decoded. */
    private function jsonLd(string $html): array
    {
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $this->assertNotEmpty($m, 'page should have a JSON-LD block');

        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_home_page_describes_the_company_for_search_engines(): void
    {
        \App\Models\Setting::saveMany([
            'contact_email' => 'info@omrtexfashions.com',
            'contact_whatsapp' => '+880 1700 000000',
            'contact_address' => "House 1, Road 2\nDhaka",
            'social_linkedin' => 'https://www.linkedin.com/company/omrtex',
            'social_facebook' => 'https://facebook.com/omrtex',
            'seo_alternate_names' => "OMR TEX, OMRTex Fashions,\nomr tex, OMR TEX Fashions",
        ]);

        $data = $this->jsonLd($this->get('/')->assertOk()->getContent());
        [$org, $site] = $data['@graph'];

        $this->assertSame('Organization', $org['@type']);
        $this->assertSame('OMR TEX Fashions', $org['name']);
        $this->assertSame(['OMR TEX', 'OMRTex Fashions'], $org['alternateName']); // duplicates and the main name dropped
        $this->assertSame('Worldwide', $org['areaServed']);
        $this->assertSame(['@type' => 'PostalAddress', 'streetAddress' => 'House 1, Road 2, Dhaka', 'addressCountry' => 'BD'], $org['address']);
        $this->assertSame(['https://www.linkedin.com/company/omrtex', 'https://facebook.com/omrtex'], $org['sameAs']);
        $this->assertSame('+880 1700 000000', $org['contactPoint'][0]['telephone']);

        $this->assertSame('WebSite', $site['@type']);
        $this->assertSame('OMR TEX Fashions', $site['name']);
        $this->assertSame($org['@id'], $site['publisher']['@id']);
    }

    public function test_company_data_is_only_on_the_home_page_and_cannot_break_out(): void
    {
        \App\Models\Setting::saveMany(['seo_alternate_names' => '</script><script>alert(1)</script>']);

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertSame('</script><script>alert(1)</script>', $this->jsonLd($html)['@graph'][0]['alternateName'][0]);

        $this->get('/contact')->assertOk()->assertDontSee('"@type":"Organization"', false);
    }

    public function test_south_african_placeholder_settings_switch_to_bangladesh(): void
    {
        \App\Models\Setting::saveMany([
            'country_label' => 'South Africa (ZAR)',
            'contact_hours' => 'Monday to Friday, 9am – 5pm SAST',
            'shipping_returns' => 'Our own shipping text.',
            'product_notes' => ['Personal note', 'Delivery across South Africa and internationally'],
        ]);

        (require database_path('migrations/2026_12_06_000002_switch_store_settings_to_bangladesh_usd.php'))->up();

        $this->assertSame('Bangladesh (USD)', \App\Models\Setting::get('country_label'));
        $this->assertSame('', \App\Models\Setting::get('contact_hours'));
        $this->assertSame('Our own shipping text.', \App\Models\Setting::get('shipping_returns')); // admin's own text kept
        $this->assertSame(['Personal note', 'Wholesale and bulk orders shipped worldwide from Bangladesh'], \App\Models\Setting::get('product_notes'));
    }

    public function test_money_is_shown_in_us_dollars(): void
    {
        $this->assertSame('$1,250', \App\Support\Money::format(125000));
        $this->assertSame('$99.50', \App\Support\Money::format(9950));
        $this->assertSame(125050, \App\Services\ProductCsv::cents('$1,250.50'));
    }

    public function test_robots_txt_points_to_sitemap(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));

        $this->assertStringContainsString('Sitemap: https://omrtexfashions.com/sitemap.xml', $robots);
        $this->assertStringContainsString('Disallow: /admin', $robots);
    }
}
