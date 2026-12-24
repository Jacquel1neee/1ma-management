import './force-password.js';

// 1MA Digital — Shared UI Preferences

document.addEventListener('DOMContentLoaded', () => {

    const root = document.documentElement;

    const themeButton =
        document.getElementById('theme-toggle');

    const password =
        document.getElementById('password');

    const passwordButton =
        document.getElementById('password-toggle');

    const selectors = [
        ...document.querySelectorAll('[data-language-selector]')
    ];

    const languages = new Map();

    selectors.forEach(selector => {

        selector.querySelectorAll('[data-language-option]')
            .forEach(option => {

                languages.set(option.dataset.languageOption, {

                    short: option.dataset.languageShort,

                    htmlLang: option.dataset.htmlLang,

                    passwordShow: option.dataset.passwordShow,

                    passwordHide: option.dataset.passwordHide,

                });

            });

    });

    const readPreference = (key) => {

        try {
            return localStorage.getItem(key);
        } catch {
            return null;
        }

    };

    const savePreference = (key, value) => {

        try {
            localStorage.setItem(key, value);
        } catch {}

    };

    const defaultLanguage =
        selectors[0]?.dataset.defaultLanguage || 'en';

    const savedLanguage =
        readPreference('1ma-language');

    let language = languages.has(savedLanguage)
        ? savedLanguage
        : defaultLanguage;

    function updateTheme() {

        const dark = root.dataset.theme === 'dark';

        if (themeButton) {

            themeButton.textContent =
                dark ? '☀' : '☾';

        }

        document.querySelector('meta[name="theme-color"]')
            ?.setAttribute(
                'content',
                dark ? '#101012' : '#ffffff'
            );

    }

    function updatePasswordButton() {

        if (!passwordButton || !password) return;

        const hidden =
            password.type === 'password';

        const locale = languages.get(language);

        passwordButton.textContent = hidden
            ? (locale?.passwordShow || 'Show')
            : (locale?.passwordHide || 'Hide');

        passwordButton.setAttribute(
            'aria-pressed',
            String(!hidden)
        );

    }

    function updateLanguage() {

        const locale = languages.get(language);

        root.lang = locale?.htmlLang || 'en';

        // Translate input placeholders.
        document.querySelectorAll('[data-placeholder-en]')
            .forEach(element => {
                const translation =
                    element.getAttribute(`data-placeholder-${language}`)
                    ?? element.getAttribute('data-placeholder-en');

                if (translation !== null) {
                    element.setAttribute('placeholder', translation);
                }
            });


        document.querySelectorAll('[data-en]')
            .forEach(element => {

                const translation =
                    element.getAttribute(`data-${language}`)
                    ?? element.getAttribute('data-en');

                if (translation !== null) {
                    element.textContent = translation;
                }

            });

        selectors.forEach(selector => {

            const label = selector.querySelector(
                '[data-current-language]'
            );

            if (label) {

                label.textContent =
                    locale?.short || 'EN';

            }

            selector.querySelectorAll('[data-language-option]')
                .forEach(option => {

                    const selected =
                        option.dataset.languageOption === language;

                    option.classList.toggle(
                        'selected',
                        selected
                    );

                    option.setAttribute(
                        'aria-pressed',
                        String(selected)
                    );

                });

        });

        updatePasswordButton();

    }

    selectors.forEach(selector => {

        selector.querySelectorAll('[data-language-option]')
            .forEach(option => {

                option.addEventListener('click', () => {

                    const selected =
                        option.dataset.languageOption;

                    if (!languages.has(selected)) return;

                    language = selected;

                    savePreference(
                        '1ma-language',
                        language
                    );

                    updateLanguage();

                    selector.open = false;

                    selector.querySelector('summary')?.focus();

                });

            });

        selector.addEventListener('keydown', event => {

            if (event.key === 'Escape' && selector.open) {

                selector.open = false;

                selector.querySelector('summary')?.focus();

            }

        });

        selector.addEventListener('toggle', () => {

            if (!selector.open) return;

            selectors.forEach(other => {

                if (other !== selector) {
                    other.open = false;
                }

            });

        });

    });

    document.addEventListener('click', event => {

        selectors.forEach(selector => {

            if (!selector.contains(event.target)) {
                selector.open = false;
            }

        });

    });

    themeButton?.addEventListener('click', () => {

        root.dataset.theme =
            root.dataset.theme === 'dark'
                ? 'light'
                : 'dark';

        savePreference(
            '1ma-theme',
            root.dataset.theme
        );

        updateTheme();

    });

    passwordButton?.addEventListener('click', () => {

        if (!password) return;

        password.type =
            password.type === 'password'
                ? 'text'
                : 'password';

        updatePasswordButton();

    });

    updateTheme();
    updateLanguage();

});
