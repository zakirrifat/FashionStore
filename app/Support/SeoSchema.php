<?php

namespace App\Support;

/**
 * Structured data (schema.org JSON-LD) that tells search engines who runs the site:
 * the company name and its other spellings, logo, contact details and social profiles.
 * Shown on the home page, which is where Google reads site names and company details.
 */
class SeoSchema
{
    public const SOCIAL_KEYS = [
        'social_linkedin', 'social_facebook', 'social_instagram', 'social_x',
        'social_youtube', 'social_tiktok', 'social_pinterest',
    ];

    /** @return array<int, array<string, mixed>> */
    public static function home(array $settings): array
    {
        $home = route('shop.home');
        $name = self::brandName($settings);
        $alternates = self::alternateNames($settings, $name);
        $description = trim((string) ($settings['seo_description'] ?? ''));

        $organization = array_filter([
            '@type' => 'Organization',
            '@id' => $home.'#organization',
            'name' => $name,
            'alternateName' => $alternates ?: null,
            'url' => $home,
            'logo' => Brand::url('icon_512') ?? Brand::url('logo_dark'),
            'image' => Brand::url('og'),
            'description' => $description ?: null,
            'email' => filled($settings['contact_email'] ?? null) ? $settings['contact_email'] : null,
            'telephone' => filled($settings['contact_phone'] ?? null) ? $settings['contact_phone'] : null,
            'address' => self::address($settings),
            'areaServed' => 'Worldwide',
            'contactPoint' => self::contactPoints($settings),
            'sameAs' => collect(self::SOCIAL_KEYS)->map(fn ($k) => $settings[$k] ?? null)->filter()->values()->all() ?: null,
        ], fn ($v) => $v !== null && $v !== '');

        $website = array_filter([
            '@type' => 'WebSite',
            '@id' => $home.'#website',
            'name' => $name,
            'alternateName' => $alternates ?: null,
            'url' => $home,
            'publisher' => ['@id' => $home.'#organization'],
        ], fn ($v) => $v !== null);

        return ['@context' => 'https://schema.org', '@graph' => [$organization, $website]];
    }

    /**
     * Breadcrumb trail (Home › Category › … › this page) so search engines and AI answers
     * understand where a page sits in the catalogue.
     *
     * @param  array<int, array{name: string, url: string}>  $crumbs
     * @return array<string, mixed>
     */
    public static function breadcrumbs(array $crumbs): array
    {
        $trail = array_merge([['name' => 'Home', 'url' => route('shop.home')]], array_values($crumbs));

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect($trail)->values()->map(fn ($c, $i) => [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $c['name'],
                'item' => $c['url'],
            ])->all(),
        ];
    }

    /**
     * Questions and answers from the FAQ page as plain text, the form AI assistants quote from.
     *
     * @param  iterable<\App\Models\Faq>  $faqs
     * @return array<string, mixed>|null  null when there are no questions
     */
    public static function faq(iterable $faqs): ?array
    {
        $items = collect($faqs)->map(fn ($faq) => [
            '@type' => 'Question',
            'name' => trim((string) $faq->question),
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text' => self::plainText($faq->answerHtml()),
            ],
        ])->filter(fn ($q) => $q['name'] !== '' && $q['acceptedAnswer']['text'] !== '')->values();

        return $items->isEmpty() ? null : [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => $items->all(),
        ];
    }

    /** HTML to one tidy line of text. */
    public static function plainText(?string $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/li|/h\d)\b[^>]*>#i', ' ', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** Safe to print inside <script type="application/ld+json">: text like "</script>" can't end the block. */
    public static function toJson(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** The name as people write it ("OMR TEX Fashions"), not the all-caps wordmark. */
    private static function brandName(array $settings): string
    {
        return trim((string) ($settings['seo_brand_name'] ?? '')) ?: config('app.name');
    }

    /** @return list<string> */
    private static function alternateNames(array $settings, string $name): array
    {
        return collect(preg_split('/[,\n]/', (string) ($settings['seo_alternate_names'] ?? '')))
            ->merge(self::domainNames())
            ->map(fn ($n) => trim($n))
            ->filter(fn ($n) => $n !== '' && strcasecmp($n, $name) !== 0)
            ->unique(fn ($n) => mb_strtolower($n))
            ->values()->all();
    }

    /**
     * The web address as people type it into Google: "omrtexfashions.com" and the run-together
     * "omrtexfashions". Added automatically so one-word searches for the domain find the site.
     *
     * @return array<int, string>
     */
    public static function domainNames(): array
    {
        $host = preg_replace('/^www\./i', '', (string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)) {
            return [];
        }

        return [$host, strstr($host, '.', true)];
    }

    private static function address(array $settings): array
    {
        $text = trim(preg_replace('/\s*\R\s*/', ', ', (string) ($settings['contact_address'] ?? '')));

        return array_filter([
            '@type' => 'PostalAddress',
            'streetAddress' => $text ?: null,
            'addressCountry' => $settings['seo_country_code'] ?? 'BD',
        ]);
    }

    /** @return list<array<string, mixed>>|null */
    private static function contactPoints(array $settings): ?array
    {
        $phone = ($settings['contact_whatsapp'] ?? null) ?: ($settings['contact_phone'] ?? null);
        $email = $settings['contact_email'] ?? null;
        if (blank($phone) && blank($email)) {
            return null;
        }

        return [array_filter([
            '@type' => 'ContactPoint',
            'contactType' => 'sales',
            'telephone' => $phone ?: null,
            'email' => $email ?: null,
            'areaServed' => 'Worldwide',
            'availableLanguage' => ['English'],
        ])];
    }
}
