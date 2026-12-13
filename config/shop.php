<?php

return [
    'currency' => 'USD',
    'currency_symbol' => '$',

    /*
     * Catalogue mode: the shop shows no prices and customers use "Ask for price".
     * false = bag, checkout, customer orders/addresses and the admin Sales pages are switched off.
     * Setting it to true turns those back on (prices would also need to be shown again in the shop pages).
     */
    'checkout_enabled' => (bool) env('SHOP_CHECKOUT_ENABLED', false),

    /*
     * Default values for Admin › Settings › Store settings.
     * Once saved in the admin, the database values are used instead.
     * Placeholder text — replace with your real details and policies.
     */
    'defaults' => [
        'contact_email' => 'hello@example.com',
        'notification_email' => '',   // where contact/enquiry/order alerts are emailed; empty = contact_email
        'contact_phone' => '',
        'contact_whatsapp' => '',     // international format, e.g. +880 1712 345678 — shown on the Contact page
        'contact_hours' => '',         // e.g. "Saturday to Thursday, 10am – 7pm (GMT+6)"; empty = hidden
        'contact_address' => '',
        'contact_background' => null,          // Contact page box background (storage path), see Admin › Store settings
        'contact_background_tint' => 'medium', // light | medium | strong

        'announcement_enabled' => false,
        'announcement_text' => '',
        'announcement_link' => '',

        'enquiry_list_browse_link' => '',   // empty enquiry list: "Browse products" button; empty = New arrivals

        'brand_remove_bg' => true,    // logo upload: make white background transparent
        'country_label' => 'Bangladesh (USD)',
        'low_stock_threshold' => 3,

        // Checkout
        'order_prefix' => 'OMR',
        'vat_rate' => 15,
        'vat_free_exports' => true,   // orders shipped outside South Africa pay prices without VAT
        'gift_wrap_price' => 0,       // cents; 0 = free
        'payment_instructions' => '', // shown after ordering and in the confirmation email (e.g. bank details)
        // Search engines: home page title (the whole title, store name included) and the default description.
        'seo_home_title' => 'OMR TEX Fashions – Apparel Sourcing & Supply from Bangladesh',
        'seo_brand_name' => 'OMR TEX Fashions',            // how the name is written in Google (the logo/wordmark stays APP_NAME)
        'seo_alternate_names' => 'OMR TEX, OMR Tex Fashions, OMRTex Fashions, OMR Textile Fashions', // other spellings people search for
        'seo_country_code' => 'BD',                         // where the company is based (ISO code)
        'seo_description' => 'Bangladesh-based apparel sourcing partner and wholesale garment supplier for international buyers: sweaters, knitwear, denim, ready stock and stock lots.',

        // Short lines under the "Ask for price" button.
        'product_notes' => [
            'We reply to every request personally, usually within one working day',
            'Wholesale and bulk orders shipped worldwide from Bangladesh',
        ],
        'shipping_returns' => 'We ship worldwide from Bangladesh. Delivery time, shipping terms and minimum order quantity are agreed with each order — ask us for details.',

        'social_linkedin' => '',
        'social_instagram' => '',
        'social_facebook' => '',
        'social_tiktok' => '',
        'social_x' => '',
        'social_youtube' => '',
        'social_pinterest' => '',
    ],
];
