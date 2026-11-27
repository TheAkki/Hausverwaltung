{{--
    Weitere Bilder einer Vorlage (Konzept.md "#### Template"), im Template als
    $images['name'] verfügbar. $editable: mit Hochladen und Entfernen (Bearbeiten-Seite).
--}}
@php
    $templateImages = $billingTemplate->images()->get();
@endphp

<div id="{{ \App\Support\PageSection::TEMPLATE_IMAGES }}" data-template-images>
    <h3 class="font-semibold text-gray-800">{{ __('Weitere Bilder') }}</h3>
    <p class="text-xs text-gray-500 mt-1">
        {{ __('Im Template unter ihrem Namen einbindbar, z. B.') }}
        <code>&lt;img src="&#123;&#123; $images['unterschrift'] &#125;&#125;"&gt;</code>.
        {{ __('Ein neues Bild mit einem vorhandenen Namen ersetzt das bisherige – das Template bleibt unverändert.') }}
    </p>

    @if (session('image_status'))
        <p class="text-sm text-green-700 mt-2">{{ session('image_status') }}</p>
    @endif

    @if ($templateImages->isEmpty())
        <p class="text-sm text-gray-500 mt-3">{{ __('Noch keine weiteren Bilder.') }}</p>
    @else
        <ul class="mt-3 divide-y border rounded-md">
            @foreach ($templateImages as $image)
                <li class="flex items-center gap-3 px-3 py-2" data-template-image="{{ $image->name }}">
                    <img src="{{ $image->url() }}" alt="" class="h-10 w-16 object-contain bg-gray-50">
                    <div class="flex-1 min-w-0">
                        <code class="text-sm">$images['{{ $image->name }}']</code>
                        <p class="text-xs text-gray-500 truncate">{{ $image->original_name }}</p>
                    </div>
                    @if ($editable)
                        <form method="POST" action="{{ route('billing-templates.images.destroy', [$billingTemplate, $image]) }}" onsubmit="return confirm('{{ __('Bild wirklich entfernen?') }}')">
                            @csrf
                            <x-return-section :name="\App\Support\PageSection::TEMPLATE_IMAGES" />
                            @method('DELETE')
                            <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Entfernen') }}</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($editable)
        <form method="POST" action="{{ route('billing-templates.images.store', $billingTemplate) }}" enctype="multipart/form-data" class="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
            @csrf
            <x-return-section :name="\App\Support\PageSection::TEMPLATE_IMAGES" />
            <div>
                <x-input-label for="template_image" :value="__('Bild')" />
                <input id="template_image" name="image" type="file" accept="image/*" class="mt-1 block w-full text-sm" required>
                <x-input-error :messages="$errors->get('image')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="template_image_name" :value="__('Name (optional, sonst aus dem Dateinamen)')" />
                <x-text-input id="template_image_name" name="name" type="text" class="mt-1 block w-full" :value="old('name')"
                              maxlength="{{ \App\Models\BillingTemplateImage::NAME_MAX_LENGTH }}" pattern="[a-z0-9][a-z0-9_\-]*" placeholder="unterschrift" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>
            <x-primary-button>{{ __('Bild hochladen') }}</x-primary-button>
        </form>
    @endif
</div>
