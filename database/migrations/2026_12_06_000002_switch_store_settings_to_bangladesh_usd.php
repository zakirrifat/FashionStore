<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

/**
 * The store started with South African placeholder settings (ZAR, SAST hours,
 * "Delivery across South Africa"). The business is a Bangladesh-based sourcing company
 * selling worldwide in US dollars, so saved settings that still hold the old placeholders
 * get the new defaults. Anything the admin wrote themselves is kept.
 */
return new class extends Migration
{
    private const OLD = [
        'country_label' => 'South Africa (ZAR)',
        'contact_hours' => 'Monday to Friday, 9am – 5pm SAST',
        'shipping_returns' => 'Delivery in 2–5 working days within South Africa. International shipping available. Free returns within 14 days.',
    ];

    private const OLD_NOTE = 'Delivery across South Africa and internationally';

    public function up(): void
    {
        $changed = false;

        foreach (self::OLD as $key => $old) {
            $saved = Setting::find($key);
            if ($saved && trim((string) $saved->value) === $old) {
                $saved->update(['value' => config("shop.defaults.$key")]);
                $changed = true;
            }
        }

        // "Ask for price" notes: swap only the South Africa line, keep the rest in order.
        $notes = Setting::find('product_notes');
        if ($notes && is_array($notes->value) && in_array(self::OLD_NOTE, $notes->value, true)) {
            $notes->update(['value' => array_values(array_map(
                fn ($n) => $n === self::OLD_NOTE ? 'Wholesale and bulk orders shipped worldwide from Bangladesh' : $n,
                $notes->value,
            ))]);
            $changed = true;
        }

        if ($changed) {
            Cache::forget('store-settings');
        }
    }

    public function down(): void
    {
        // Nothing to undo: these are editable in Admin › Store settings.
    }
};
