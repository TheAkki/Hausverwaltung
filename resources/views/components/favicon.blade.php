{{-- ICO für Programme ohne SVG; "sizes" lässt Browser mit SVG-Unterstützung das SVG wählen. --}}
<link rel="icon" href="{{ asset(\App\Support\Branding::FAVICON_ICO) }}" sizes="32x32">
<link rel="icon" type="image/svg+xml" href="{{ \App\Support\Branding::url(\App\Support\Branding::APP_ICON) }}">
<link rel="apple-touch-icon" href="{{ asset(\App\Support\Branding::TOUCH_ICON) }}">
