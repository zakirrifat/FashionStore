<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Setting;
use App\Support\SeoSchema;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * /llms.txt — a short plain-text summary of the company and its main pages (llmstxt.org format),
 * so AI assistants and AI search can tell who the company is and what it offers without
 * reading every page. Built from the same settings and content the storefront shows.
 */
class LlmsTxtController extends Controller
{
    public function __invoke(): Response
    {
        $settings = Setting::allValues();
        $name = trim((string) ($settings['seo_brand_name'] ?? '')) ?: config('app.name');
        $pages = Page::active()->orderBy('sort_order')->get();

        $out = ['# '.$this->line($name)];

        if ($summary = $this->line($settings['seo_description'] ?? '')) {
            $out[] = '';
            $out[] = '> '.$summary;
        }

        // A few sentences from the About page say more than a tagline.
        if ($about = $pages->first(fn (Page $p) => $p->isAbout())) {
            if ($text = Str::limit(SeoSchema::plainText($about->bodyHtml()), 700)) {
                $out[] = '';
                $out[] = $text;
            }
        }

        $contact = array_filter([
            'Email' => $settings['contact_email'] ?? null,
            'Phone' => $settings['contact_phone'] ?? null,
            'WhatsApp' => $settings['contact_whatsapp'] ?? null,
            'Address' => $this->line(preg_replace('/\s*\R\s*/', ', ', (string) ($settings['contact_address'] ?? ''))),
            'Hours' => $settings['contact_hours'] ?? null,
        ], fn ($v) => filled($v));
        if ($contact) {
            $out[] = '';
            $out[] = '## Contact';
            $out[] = '';
            foreach ($contact as $label => $value) {
                $out[] = "- {$label}: ".$this->line($value);
            }
            $out[] = '- Contact form: '.route('shop.contact');
        }

        $out[] = '';
        $out[] = '## Pages';
        $out[] = '';
        $out[] = $this->link('Home', route('shop.home'));
        foreach ($pages as $page) {
            $out[] = $this->link($page->title, $page->url(), $page->seo_description);
        }
        $out[] = $this->link('New arrivals', route('shop.new'), 'The latest products');
        $out[] = $this->link('Featured', route('shop.featured'), 'Selected products');
        $out[] = $this->link('FAQs', route('shop.faq'), 'Answers to common questions');
        $out[] = $this->link('Contact us', route('shop.contact'), 'Enquiries, wholesale prices and bulk orders');

        $categories = Category::where('is_active', true)->with('parent.parent')->orderBy('sort_order')->get()
            ->sortBy(fn (Category $c) => $c->full_name)->values();
        if ($categories->isNotEmpty()) {
            $out[] = '';
            $out[] = '## Product categories';
            $out[] = '';
            foreach ($categories as $category) {
                $out[] = $this->link($category->full_name, route('shop.category', $category->slug), $category->seo_description ?: $category->description);
            }
        }

        $collections = Collection::where('is_active', true)->orderBy('sort_order')->get();
        if ($collections->isNotEmpty()) {
            $out[] = '';
            $out[] = '## Collections';
            $out[] = '';
            foreach ($collections as $collection) {
                $out[] = $this->link($collection->name, route('shop.collection', $collection->slug), $collection->description);
            }
        }

        $out[] = '';
        $out[] = '## Optional';
        $out[] = '';
        $out[] = $this->link('Sitemap', route('sitemap'), 'Every product page, with photos');

        return response(implode("\n", $out)."\n")
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    /** "- [Title](url): note" with the note kept to one short line. */
    private function link(string $title, string $url, ?string $note = null): string
    {
        $note = Str::limit($this->line(SeoSchema::plainText($note)), 160);

        return '- ['.str_replace(['[', ']'], ['(', ')'], $this->line($title)).']('.$url.')'.($note !== '' ? ': '.$note : '');
    }

    private function line(?string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $text));
    }
}
