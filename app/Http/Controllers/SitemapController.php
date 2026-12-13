<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Product;
use Illuminate\Http\Response;

/**
 * /sitemap.xml — every public page, so search engines find the whole catalogue.
 * Only lists what customers can open (same rules as the storefront controllers).
 */
class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $latestProduct = Product::visible()->max('updated_at');

        $urls = collect([
            ['loc' => route('shop.home'), 'lastmod' => $latestProduct, 'priority' => '1.0'],
            ['loc' => route('shop.new'), 'lastmod' => $latestProduct, 'priority' => '0.8'],
            ['loc' => route('shop.featured'), 'priority' => '0.7'],
            ['loc' => route('shop.contact'), 'priority' => '0.6'],
            ['loc' => route('shop.faq'), 'priority' => '0.5'],
        ]);

        Page::active()->get(['slug', 'updated_at'])->each(fn (Page $p) => $urls->push(
            ['loc' => $p->url(), 'lastmod' => $p->updated_at, 'priority' => '0.6'],
        ));

        Category::where('is_active', true)->orderBy('sort_order')->get(['slug', 'updated_at'])->each(fn (Category $c) => $urls->push(
            ['loc' => route('shop.category', $c->slug), 'lastmod' => $c->updated_at, 'priority' => '0.8'],
        ));

        Collection::where('is_active', true)->orderBy('sort_order')->get(['slug', 'updated_at'])->each(fn (Collection $c) => $urls->push(
            ['loc' => route('shop.collection', $c->slug), 'lastmod' => $c->updated_at, 'priority' => '0.7'],
        ));

        // One entry per product (colour links share the product's canonical URL), with its photos.
        Product::visible()->has('colours')->with('colours.images')->latest('updated_at')->get()
            ->each(fn (Product $p) => $urls->push([
                'loc' => $p->url(),
                'lastmod' => $p->updated_at,
                'priority' => '0.7',
                'images' => $p->colours->flatMap->images->take(10)->map(fn ($i) => $i->url(1200))->values(),
            ]));

        return response()
            ->view('seo.sitemap', ['urls' => $urls])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
