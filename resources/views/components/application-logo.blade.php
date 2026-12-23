@props(['variant' => \App\Support\Branding::APP_ICON])

<img src="{{ \App\Support\Branding::url($variant) }}" alt="{{ config('app.name') }}" {{ $attributes }}>
