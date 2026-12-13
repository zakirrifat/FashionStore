{{-- ───────── Enquiry list panel (every page). Opened with $store.enquiryList.show() ───────── --}}
<div x-data x-show="$store.enquiryList.open" x-cloak class="fixed inset-0 z-[90]" role="dialog" aria-modal="true" aria-labelledby="enquiry-list-title"
     @keydown.escape.window="$store.enquiryList.close()"
     x-effect="document.documentElement.style.overflow = $store.enquiryList.open ? 'hidden' : ''">
    <div class="scrim" @click="$store.enquiryList.close()" x-show="$store.enquiryList.open" x-transition.opacity.duration.400ms></div>
    <aside class="drawer" x-show="$store.enquiryList.open"
           x-transition:enter="transition duration-500 ease-[var(--ease-out-quint)]" x-transition:enter-start="translate-x-full"
           x-transition:leave="transition duration-300 ease-in" x-transition:leave-end="translate-x-full">
        <div class="drawer-head">
            <span id="enquiry-list-title" class="label">Enquiry list <span x-show="$store.enquiryList.count" x-text="'(' + $store.enquiryList.count + ')'"></span></span>
            <button type="button" class="w-10 h-10 grid place-items-center rounded-full border border-current transition-colors duration-300 hover:bg-red-600 hover:border-red-600 hover:text-white focus-visible:bg-red-600 focus-visible:border-red-600 focus-visible:text-white" @click="$store.enquiryList.close()" aria-label="Close"><svg class="w-4 h-4" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13"/></svg></button>
        </div>

        <div class="flex-1 overflow-y-auto" data-lenis-prevent>
            {{-- Sent --}}
            <div x-show="$store.enquiryList.sent" class="px-6 py-10" role="status">
                <p class="label mb-2">Request sent</p>
                <p class="text-ink-2" x-text="$store.enquiryList.thanks"></p>
                <button type="button" class="btn-black mt-6" @click="$store.enquiryList.close()">Continue browsing</button>
            </div>

            {{-- Empty --}}
            <div x-show="!$store.enquiryList.sent && !$store.enquiryList.count" class="px-6 py-10">
                <p class="font-serif text-[22px] leading-tight">Your enquiry list is empty</p>
                <p class="text-[13px] text-mute mt-3">Add the products you’re interested in with <strong class="font-medium text-ink">Add to enquiry list</strong> on any product page, then send us one request for all of them.</p>
                {{-- Admin → Store settings → Enquiry list; empty = New arrivals --}}
                <a href="{{ filled($settings['enquiry_list_browse_link'] ?? null) ? $settings['enquiry_list_browse_link'] : route('shop.new') }}"
                   class="btn-line mt-6" @click="$store.enquiryList.close()">Browse products</a>
            </div>

            {{-- List + form --}}
            <form x-show="!$store.enquiryList.sent && $store.enquiryList.count" novalidate @submit.prevent="$store.enquiryList.submit()">
                <ul class="divide-y divide-line border-b border-line">
                    <template x-for="(item, i) in $store.enquiryList.items" :key="item.key">
                        <li class="flex gap-4 px-6 py-4">
                            <a :href="item.url" class="shrink-0 w-16 aspect-[3/4] bg-paper-2 block">
                                <template x-if="item.image"><img :src="item.image" alt="" class="w-full h-full object-cover"></template>
                            </a>
                            <div class="flex-1 min-w-0">
                                <a :href="item.url" class="block text-[14px] leading-snug hover:underline" x-text="item.name"></a>
                                <p class="text-[12px] text-mute mt-1" x-text="[item.colour, item.size ? 'Size ' + item.size : 'Any size'].filter(Boolean).join(' · ')"></p>
                                <div class="flex items-center justify-between gap-3 mt-3">
                                    <label class="flex items-center gap-2 text-[12px]">
                                        <span class="text-mute">Quantity</span>
                                        <input type="number" min="1" step="1" inputmode="numeric" placeholder="pcs"
                                               class="w-24 h-9 px-2 border border-line bg-transparent text-[13px] focus:border-ink outline-none"
                                               :class="$store.enquiryList.errors['items.' + i + '.quantity'] && 'border-sale'"
                                               x-model="item.qty" @change="$store.enquiryList.save()" :aria-label="'Quantity for ' + item.name">
                                    </label>
                                    <button type="button" class="text-[12px] text-mute hover:text-sale underline underline-offset-2" @click="$store.enquiryList.remove(item.key)">Remove</button>
                                </div>
                                <p class="text-[12px] text-sale mt-1" x-show="$store.enquiryList.errors['items.' + i + '.quantity']" x-text="$store.enquiryList.errors['items.' + i + '.quantity']"></p>
                            </div>
                        </li>
                    </template>
                </ul>

                <div class="px-6 pt-6 pb-8 space-y-4">
                    <p class="text-[13px] text-mute">Leave your details and we’ll get back to you with prices for everything in your list. Quantities are optional.</p>

                    {{-- Hidden from people; bots fill it in. --}}
                    <div class="hidden" aria-hidden="true">
                        <input type="text" name="website" tabindex="-1" autocomplete="off" x-model="$store.enquiryList.form.website">
                    </div>

                    <label class="block">
                        <span class="label">Name *</span>
                        <input name="name" required maxlength="100" autocomplete="name" class="field-input mt-1"
                               x-model="$store.enquiryList.form.name" :aria-invalid="!!$store.enquiryList.errors.name">
                        <span class="block text-[12px] text-sale mt-1" x-show="$store.enquiryList.errors.name" x-text="$store.enquiryList.errors.name"></span>
                    </label>

                    <label class="block">
                        <span class="label">Phone *</span>
                        <input type="tel" name="phone" required maxlength="30" autocomplete="tel" inputmode="tel" class="field-input mt-1"
                               x-model="$store.enquiryList.form.phone" :aria-invalid="!!$store.enquiryList.errors.phone">
                        <span class="block text-[12px] text-sale mt-1" x-show="$store.enquiryList.errors.phone" x-text="$store.enquiryList.errors.phone"></span>
                    </label>

                    <label class="block">
                        <span class="label">Email <span class="text-mute normal-case tracking-normal font-normal">(optional)</span></span>
                        <input type="email" name="email" maxlength="150" autocomplete="email" class="field-input mt-1"
                               x-model="$store.enquiryList.form.email" :aria-invalid="!!$store.enquiryList.errors.email">
                        <span class="block text-[12px] text-sale mt-1" x-show="$store.enquiryList.errors.email" x-text="$store.enquiryList.errors.email"></span>
                    </label>

                    <label class="block">
                        <span class="label">Message <span class="text-mute normal-case tracking-normal font-normal">(optional)</span></span>
                        <textarea name="message" rows="3" maxlength="2000" class="field-input mt-1 resize-y"
                                  placeholder="e.g. Delivery to Germany, need samples first"
                                  x-model="$store.enquiryList.form.message"></textarea>
                        <span class="block text-[12px] text-sale mt-1" x-show="$store.enquiryList.errors.message" x-text="$store.enquiryList.errors.message"></span>
                    </label>

                    <p class="text-[12px] text-sale" x-show="$store.enquiryList.errors.form || $store.enquiryList.errors.items"
                       x-text="$store.enquiryList.errors.items || $store.enquiryList.errors.form" role="alert"></p>

                    <button type="submit" class="btn-black" :disabled="$store.enquiryList.sending">
                        <span x-text="$store.enquiryList.sending ? 'Sending…' : 'Send enquiry (' + $store.enquiryList.count + ')'">Send enquiry</span>
                    </button>
                </div>
            </form>
        </div>
    </aside>
</div>
