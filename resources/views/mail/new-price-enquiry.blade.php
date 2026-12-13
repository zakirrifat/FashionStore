<x-mail::message>
# New price request

@if ($items->isNotEmpty())
**{{ $enquiry->name }}** sent an enquiry list with {{ $items->count() }} {{ Str::plural('product', $items->count()) }}:

<x-mail::table>
| Product | Colour / size | Quantity |
|:--------|:--------------|---------:|
@foreach ($items as $item)
| {{ $item->product ? "[{$item->product_name}](".$item->product->url().")" : $item->product_name }}<br>{{ $item->sku }} | {{ collect([$item->colour, $item->size])->filter()->implode(' · ') ?: '—' }} | {{ $item->quantity ? number_format($item->quantity).' pcs' : '—' }} |
@endforeach
</x-mail::table>
@else
**{{ $enquiry->name }}** would like to know the price of:

@if ($productUrl)
**[{{ $enquiry->product_name }}]({{ $productUrl }})**
@else
**{{ $enquiry->product_name }}**
@endif
@if ($enquiry->optionsLabel())
{{ $enquiry->optionsLabel() }}
@endif
@if ($enquiry->sku)
SKU: {{ $enquiry->sku }}
@endif
@endif

<x-mail::panel>
**Phone:** [{{ $enquiry->phone }}](tel:{{ $tel }})<br>
**Email:** {{ $enquiry->email ?: '—' }}
@if ($enquiry->message)

**Message:**<br>
{{ $enquiry->message }}
@endif
</x-mail::panel>

Contact the customer with the price, then mark the request as **Contacted** in the admin.

<x-mail::button :url="$adminUrl">
Open price requests
</x-mail::button>
</x-mail::message>
