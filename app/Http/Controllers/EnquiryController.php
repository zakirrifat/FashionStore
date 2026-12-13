<?php

namespace App\Http\Controllers;

use App\Mail\NewPriceEnquiry;
use App\Models\PriceEnquiry;
use App\Models\Product;
use App\Models\ProductColour;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\AdminNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** "Ask for price" and the enquiry list: a customer leaves their details so the shop can contact them. */
class EnquiryController extends Controller
{
    public const THANKS = 'Thank you! We’ve received your request and will contact you soon with the price.';

    /** Most products one enquiry list can hold. */
    public const MAX_ITEMS = 50;

    private const CONTACT_RULES = [
        'name' => ['required', 'string', 'max:100'],
        'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+()\-\s.]{6,30}$/'],
        'email' => ['nullable', 'email', 'max:150'],
        'message' => ['nullable', 'string', 'max:2000'],
    ];

    private const CONTACT_MESSAGES = [
        'phone.regex' => 'Please enter a valid phone number.',
    ];

    /** "Ask for price" on one product. */
    public function store(Request $request): JsonResponse
    {
        // Simple bot trap: real visitors leave this hidden field empty.
        if (filled($request->input('website'))) {
            return response()->json(['ok' => true, 'message' => self::THANKS]);
        }

        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'colour_id' => ['nullable', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            ...self::CONTACT_RULES,
        ], self::CONTACT_MESSAGES);

        $product = Product::visible()->findOrFail($data['product_id']);
        $line = $this->line($product, $data['colour_id'] ?? null, $data['variant_id'] ?? null);

        $enquiry = PriceEnquiry::create([
            'product_id' => $product->id,
            'product_variant_id' => $line['product_variant_id'],
            'product_name' => $product->name,
            'colour' => $line['colour'],
            'size' => $line['size'],
            'sku' => $line['sku'],
            ...$this->contact($request, $data),
        ]);

        $this->notifyShop($enquiry);

        return response()->json(['ok' => true, 'message' => self::THANKS]);
    }

    /** Enquiry list: one request for several products, each with an optional quantity. */
    public function storeList(Request $request): JsonResponse
    {
        if (filled($request->input('website'))) {
            return response()->json(['ok' => true, 'message' => self::THANKS]);
        }

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.colour_id' => ['nullable', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            ...self::CONTACT_RULES,
        ], self::CONTACT_MESSAGES + [
            'items.required' => 'Your enquiry list is empty.',
            'items.max' => 'Your enquiry list can hold up to '.self::MAX_ITEMS.' products.',
            'items.*.quantity.*' => 'Please enter a whole number of pieces.',
        ]);

        // Products that were removed or hidden since they were added are skipped.
        $products = Product::visible()->whereIn('id', collect($data['items'])->pluck('product_id'))->get()->keyBy('id');
        $lines = collect($data['items'])
            ->filter(fn ($item) => $products->has($item['product_id']))
            ->map(function ($item) use ($products) {
                $product = $products[$item['product_id']];

                return ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => $item['quantity'] ?? null]
                    + $this->line($product, $item['colour_id'] ?? null, $item['variant_id'] ?? null);
            })
            ->values();

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Sorry, the products in your list are no longer available.']);
        }

        $enquiry = DB::transaction(function () use ($request, $data, $lines) {
            $names = $lines->pluck('product_name')->unique()->values();
            $summary = $lines->count() === 1
                ? $names[0]
                : $lines->count().' products: '.$names->take(3)->implode(', ').($names->count() > 3 ? ' and more' : '');

            $enquiry = PriceEnquiry::create([
                'product_name' => Str::limit($summary, 250),
                ...$this->contact($request, $data),
            ]);
            $enquiry->items()->createMany($lines->all());

            return $enquiry;
        });

        $this->notifyShop($enquiry);

        return response()->json(['ok' => true, 'message' => self::THANKS]);
    }

    /** Colour, size and SKU of one product line. Colour and size are optional; ones that don't belong to the product are ignored. */
    private function line(Product $product, ?int $colourId, ?int $variantId): array
    {
        $colour = $colourId ? ProductColour::where('product_id', $product->id)->find($colourId) : null;
        $variant = $variantId
            ? ProductVariant::whereHas('colour', fn ($q) => $q->where('product_id', $product->id))->find($variantId)
            : null;
        $colour ??= $variant?->colour;

        return [
            'product_variant_id' => $variant?->id,
            'colour' => $colour?->name,
            'size' => $variant ? trim($variant->size.' '.$variant->length) : null,
            'sku' => $variant?->sku ?: ($colour ? $product->style_code.'-'.$colour->code : $product->style_code),
        ];
    }

    private function contact(Request $request, array $data): array
    {
        return [
            'name' => trim($data['name']),
            'phone' => trim($data['phone']),
            'email' => $data['email'] ?? null,
            'message' => $data['message'] ?? null,
            'ip' => $request->ip(),
        ];
    }

    private function notifyShop(PriceEnquiry $enquiry): void
    {
        AdminNotifier::priceEnquiry($enquiry);

        // Tell the shop. A mail failure must not lose the request — it's already saved and shown in admin.
        // Sent after the reply reaches the visitor, so they don't wait for the mail server.
        $to = Setting::notificationEmail();
        if (filled($to)) {
            defer(function () use ($to, $enquiry) {
                try {
                    Mail::to($to)->send(new NewPriceEnquiry($enquiry));
                } catch (\Throwable $e) {
                    Log::warning('Price enquiry email failed: '.$e->getMessage());
                }
            });
        }
    }
}
