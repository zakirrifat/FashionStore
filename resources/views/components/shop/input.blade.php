@props(['name', 'label', 'type' => 'text', 'value' => null, 'required' => false, 'bag' => 'default'])
@php
    $errorBag = $errors->getBag($bag);
    $id = $attributes->get('id', 'f-'.$name);
    $hasError = $errorBag->has($name);
    $isPassword = $type === 'password';
@endphp
{{-- Floating-label text field. placeholder=" " lets CSS know when the field has text. --}}
<label class="field" for="{{ $id }}" @if ($isPassword) x-data="{ show: false }" @endif>
    <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" placeholder=" "
           @if ($isPassword) :type="show ? 'text' : 'password'" @else value="{{ old($name, $value) }}" @endif
           @required($required)
           @if ($hasError) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
           {{ $attributes->except('id')->merge(['class' => 'field-input'.($isPassword ? ' pr-9' : '')]) }}>
    @if ($isPassword)
        {{-- Show/hide toggle, mirroring the admin panel's revealable password field. --}}
        <button type="button" @click.prevent="show = !show"
                class="absolute right-0 top-[18px] grid h-7 w-7 place-items-center text-mute hover:text-ink focus-visible:text-ink transition-colors"
                :aria-label="show ? 'Hide password' : 'Show password'" aria-label="Show password"
                :aria-pressed="show.toString()" aria-pressed="false">
            <svg x-show="!show" class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z" />
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
            </svg>
            <svg x-show="show" x-cloak class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 0 0 1.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.451 10.451 0 0 1 12 4.5c4.756 0 8.773 3.162 10.065 7.498a10.522 10.522 0 0 1-4.293 5.774M6.228 6.228 3 3m3.228 3.228 3.65 3.65m7.894 7.894L21 21m-3.228-3.228-3.65-3.65m0 0a3 3 0 1 0-4.243-4.243m4.242 4.242L9.88 9.88" />
            </svg>
        </button>
    @endif
    <span class="field-label">{{ $label }}{{ $required ? ' *' : '' }}</span>
    @if ($hasError)
        <span id="{{ $id }}-error" class="field-error">{{ $errorBag->first($name) }}</span>
    @endif
</label>
