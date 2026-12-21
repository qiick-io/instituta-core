{{-- Laravel markdown mail layout. Header uses a public absolute PNG or JPEG so Gmail, Apple Mail and Outlook show the product mark. --}}
@php
    $settings = app(\App\Services\SettingsRepositoryService::class);
    $mailAppName = $settings->appName();
    $mailLogoUrl = $settings->mailLogoUrl();
@endphp
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
<img src="{{ $mailLogoUrl }}" class="logo" alt="{{ $mailAppName }}" style="width:auto;height:auto;max-height:75px;max-width:180px;">
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $mailAppName }}. {{ __('All rights reserved.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
