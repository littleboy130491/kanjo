@php
    $company = $customDoc->company;
    $companyLogo = $company?->logo;
    $pdfMode = (bool) ($pdf ?? false);
    $editUrl = auth()->check()
        ? \App\Filament\Admin\Resources\CustomDocs\CustomDocResource::getUrl('edit', ['record' => $customDoc])
        : null;
    $fallbackLogoPath = 'Logo-Imajiner-Baru-Black-1024x245.png';
    $fallbackLogoUrl = file_exists(storage_path('app/public/' . $fallbackLogoPath))
        ? asset('storage/' . $fallbackLogoPath)
        : null;
    $logoUrl = is_string($companyLogo) && $companyLogo !== ''
        ? (str_starts_with($companyLogo, 'http') ? $companyLogo : asset('storage/' . ltrim($companyLogo, '/')))
        : $fallbackLogoUrl;
    $companyEmails = collect([$company?->email_1, $company?->email_2])
        ->filter(fn ($value) => filled($value))
        ->values()
        ->all();
    $companyPhones = collect([$company?->phone_1, $company?->phone_2])
        ->filter(fn ($value) => filled($value))
        ->values()
        ->all();
    $title = $customDoc->titleText($locale);
    $contentHtml = $customDoc->contentHtml($locale);
    $activateTranslation = (bool) $customDoc->activate_translation;
    $isIndonesian = $locale === 'id';
    $labels = [
        'number' => $isIndonesian ? 'Nomor' : 'Number',
        'date' => $isIndonesian ? 'Tanggal' : 'Date',
        'to' => $isIndonesian ? 'Kepada' : 'To',
    ];
    $issueDate = $customDoc->issue_date?->locale($locale)->translatedFormat('d F Y');
@endphp

<x-layout :locale="$locale" :title="$title !== '' ? $title : $customDoc->document_number" :company="$company" :pdf-mode="$pdfMode" :slug="$slug"
    :edit-url="$editUrl" :activate-translation="$activateTranslation" :is-draft="$customDoc->status->value === 'draft'" lang-route="docs.show" pdf-route="pdf.docs">
    <div class="document-frame document-view document-shell custom-doc-document pt-10 pb-10 md:pt-24 md:pb-24">
        <section class="document-section-pad avoid-page-break">
            <div class="invoice-row invoice-row-logo">
                @if($logoUrl)
                    <img src="{{ $logoUrl }}" alt="{{ $company?->brand_name }}" class="h-8 object-contain">
                @endif
            </div>

            <div class="invoice-row invoice-meta-grid">
                <div class="invoice-company-block invoice-issuer-block">
                    @if(filled($company?->company_name))
                        <p class="mb-2">{{ $company->company_name }}</p>
                    @elseif(filled($customDoc->company_name))
                        <p class="mb-2">{{ $customDoc->company_name }}</p>
                    @endif
                    @if(filled($company?->address))
                        <p class="mb-2">{!! $company->address !!}</p>
                    @elseif(filled($customDoc->company_address))
                        <p class="mb-2">{!! nl2br(e($customDoc->company_address)) !!}</p>
                    @endif
                    @if(count($companyEmails))
                        <div class="invoice-contact-row">
                            <svg class="invoice-contact-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M4 7h16v10H4V7z" stroke="currentColor" stroke-width="1.6" />
                                <path d="M4 8l8 6 8-6" stroke="currentColor" stroke-width="1.6" />
                            </svg>
                            <span class="invoice-contact-list">
                                @foreach($companyEmails as $email)
                                    <a href="mailto:{{ $email }}" class="invoice-contact-link">{{ $email }}</a>@if(!$loop->last) | @endif
                                @endforeach
                            </span>
                        </div>
                    @endif
                    @if(count($companyPhones))
                        <div class="invoice-contact-row">
                            <svg class="invoice-contact-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path
                                    d="M7.5 4h3l1.4 3.6-1.8 1.8a14 14 0 0 0 4.3 4.3l1.8-1.8L20 13.5v3a2 2 0 0 1-2.2 2c-6.4-.7-11.6-5.9-12.3-12.3A2 2 0 0 1 7.5 4z"
                                    stroke="currentColor" stroke-width="1.6" />
                            </svg>
                            <span class="invoice-contact-list">
                                @foreach($companyPhones as $phone)
                                    @php
                                        $phoneHref = preg_replace('/[^0-9+]/', '', (string) $phone);
                                    @endphp
                                    <a href="tel:{{ $phoneHref }}" class="invoice-contact-link">{{ $phone }}</a>@if(!$loop->last) | @endif
                                @endforeach
                            </span>
                        </div>
                    @endif
                </div>
            </div>
        </section>

        <section class="document-section-pad custom-doc-content-section">
            <div class="custom-doc-heading">
                @if($title !== '')
                    <h1 class="custom-doc-title">{{ $title }}</h1>
                @endif
                <p class="custom-doc-meta">
                    {{ $labels['number'] }} {{ $customDoc->document_number }}@if($issueDate) &middot; {{ $labels['date'] }} {{ $issueDate }}@endif
                </p>
            </div>

            <div class="custom-doc-recipient avoid-page-break">
                <p class="custom-doc-recipient-label">{{ $labels['to'] }}</p>
                <p class="custom-doc-recipient-name">{{ $customDoc->client_company }}</p>
                @if(filled($customDoc->client_pic_name))
                    <p>{{ $customDoc->client_pic_name }}@if(filled($customDoc->client_pic_role)), {{ $customDoc->client_pic_role }}@endif</p>
                @endif
                @if(filled($customDoc->client_address))
                    <p>{!! nl2br(e($customDoc->client_address)) !!}</p>
                @endif
                @if(filled($customDoc->client_email) || filled($customDoc->client_phone))
                    <p>{{ collect([$customDoc->client_email, $customDoc->client_phone])->filter()->implode(' | ') }}</p>
                @endif
            </div>

            <div class="document-richtext custom-doc-content">
                {!! $contentHtml !!}
            </div>
        </section>
    </div>
</x-layout>
