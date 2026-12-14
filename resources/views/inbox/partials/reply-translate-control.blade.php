@php
    $translateEnabled = (bool) ($translateEnabled ?? false);
    $detectedCustomerLanguage = is_array($detectedCustomerLanguage ?? null)
        ? $detectedCustomerLanguage
        : ['code' => 'en', 'label' => 'English'];
    $translateLanguages = is_array($translateLanguages ?? null) ? $translateLanguages : [];
    $detectedCode = (string) ($detectedCustomerLanguage['code'] ?? 'en');
    $detectedLabel = (string) ($detectedCustomerLanguage['label'] ?? 'English');
    $primaryCode = $detectedCode !== 'en' ? $detectedCode : '';
    $primaryLabel = $primaryCode !== '' ? $detectedLabel : 'Translate';
    $translateTitle = $primaryCode !== ''
        ? "Translate draft into {$primaryLabel}"
        : 'Translate draft for customer language';
    $translateAriaLabel = $translateTitle;
@endphp
@if($translateEnabled)
    <div class="inbox-reply-translate"
         data-inbox-reply-translate
         data-translate-url="{{ $translateReplyUrl ?? route('inbox.translate-reply') }}"
         data-detected-code="{{ $detectedCode }}"
         data-detected-label="{{ $detectedLabel }}"
         data-primary-code="{{ $primaryCode }}"
         data-primary-label="{{ $primaryLabel }}">
        <div class="btn-group btn-group-sm">
            @if($primaryCode !== '')
                <button type="button"
                        class="btn btn-outline-secondary wa-icon-btn inbox-reply-translate__primary"
                        data-inbox-translate-primary
                        title="{{ $translateTitle }}"
                        aria-label="{{ $translateAriaLabel }}">
                    <span class="inbox-reply-translate__spinner spinner-border spinner-border-sm d-none" role="status" aria-hidden="true" data-inbox-translate-spinner></span>
                    <span data-inbox-translate-primary-label>
                        @include('inbox.partials.translate-bidirectional-icon', ['size' => 18])
                    </span>
                </button>
                <button type="button"
                        class="btn btn-outline-secondary dropdown-toggle dropdown-toggle-split"
                        data-bs-toggle="dropdown"
                        aria-expanded="false"
                        title="Choose translation language"
                        aria-label="Choose translation language">
                    <span class="visually-hidden">Choose language</span>
                </button>
            @else
                <button type="button"
                        class="btn btn-outline-secondary dropdown-toggle wa-icon-btn inbox-reply-translate__primary"
                        data-bs-toggle="dropdown"
                        aria-expanded="false"
                        title="{{ $translateTitle }}"
                        aria-label="{{ $translateAriaLabel }}">
                    <span class="inbox-reply-translate__spinner spinner-border spinner-border-sm d-none" role="status" aria-hidden="true" data-inbox-translate-spinner></span>
                    <span data-inbox-translate-primary-label>
                        @include('inbox.partials.translate-bidirectional-icon', ['size' => 18])
                    </span>
                </button>
            @endif
            <ul class="dropdown-menu dropdown-menu-sm inbox-reply-translate__menu">
                @if($primaryCode !== '')
                    <li>
                        <button type="button"
                                class="dropdown-item inbox-reply-translate__pick"
                                data-inbox-translate-lang="{{ $primaryCode }}">
                            {{ $primaryLabel }} (Customer)
                        </button>
                    </li>
                    <li>
                        <button type="button"
                                class="dropdown-item inbox-reply-translate__pick"
                                data-inbox-translate-lang="en">
                            English
                        </button>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                @endif
                @foreach($translateLanguages as $language)
                    @if(! is_array($language))
                        @continue
                    @endif
                    @php
                        $langCode = (string) ($language['code'] ?? '');
                    @endphp
                    @if($primaryCode !== '' && ($langCode === $primaryCode || $langCode === 'en'))
                        @continue
                    @endif
                    <li>
                        <button type="button"
                                class="dropdown-item inbox-reply-translate__pick"
                                data-inbox-translate-lang="{{ $langCode }}">
                            {{ $language['label'] ?? $langCode ?: 'Language' }}
                        </button>
                    </li>
                @endforeach
            </ul>
        </div>
        <button type="button"
                class="btn btn-sm btn-link inbox-reply-translate__undo d-none px-1"
                data-inbox-translate-undo>
            Undo
        </button>
    </div>
@endif