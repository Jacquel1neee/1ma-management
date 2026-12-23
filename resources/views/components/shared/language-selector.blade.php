@props(['variant' => 'toolbar-button'])

<details class="language-selector"
         data-language-selector
         data-default-language="{{ config('localization.default', 'en') }}">

    <summary class="{{ $variant }} language-selector-trigger"
             aria-label="Select language">

        <span data-current-language>EN</span>

        <svg width="12"
             height="12"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <path d="m6 9 6 6 6-6"/>

        </svg>

    </summary>

    <div class="language-selector-menu">

        @foreach(config('localization.supported', []) as $code => $locale)

            <button type="button"
                    class="language-option"
                    data-language-option="{{ $code }}"
                    data-language-short="{{ $locale['short'] }}"
                    data-html-lang="{{ $locale['html_lang'] }}"
                    data-password-show="{{ $locale['password_show'] }}"
                    data-password-hide="{{ $locale['password_hide'] }}"
                    aria-pressed="false">

                <span lang="{{ $locale['html_lang'] }}">
                    {{ $locale['label'] }}
                </span>

                <span class="language-option-check"
                      aria-hidden="true">
                    ✓
                </span>

            </button>

        @endforeach

    </div>

</details>
