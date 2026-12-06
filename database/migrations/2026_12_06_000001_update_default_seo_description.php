<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

/**
 * Replace the old placeholder search description ("Shop the official online store.")
 * with one that says what the business does. A description the admin wrote is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $saved = Setting::find('seo_description');

        if ($saved && in_array(trim((string) $saved->value), ['', 'Shop the official online store.'], true)) {
            $saved->update(['value' => config('shop.defaults.seo_description')]);
            Cache::forget('store-settings');
        }
    }

    public function down(): void
    {
        // Nothing to undo: the admin can edit the description in Store settings.
    }
};
