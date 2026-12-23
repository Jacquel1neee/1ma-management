//

// 1MA Digital Authentication UI

document.addEventListener('DOMContentLoaded', () => {
    const root = document.documentElement;
    const themeButton = document.getElementById('theme-toggle');
    const languageButton = document.getElementById('language-toggle');
    const password = document.getElementById('password');
    const passwordButton = document.getElementById('password-toggle');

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

    let language = readPreference('1ma-language') === 'zh'
        ? 'zh' : 'en';

    function updateTheme() {
        const dark = root.dataset.theme === 'dark';

        if (themeButton) {
            themeButton.textContent = dark ? '☀' : '☾';
        }

        document.querySelector('meta[name="theme-color"]')
            ?.setAttribute('content', dark ? '#101012' : '#ffffff');
    }

    function updatePasswordButton() {
        if (!passwordButton || !password) return;

        const hidden = password.type === 'password';

        passwordButton.textContent = language === 'zh'
            ? (hidden ? '显示' : '隐藏')
            : (hidden ? 'Show' : 'Hide');

        passwordButton.setAttribute(
            'aria-pressed',
            String(!hidden)
        );
    }

    function updateLanguage() {
        root.lang = language === 'zh' ? 'zh-CN' : 'en';

        document.querySelectorAll('[data-en][data-zh]')
            .forEach(element => {
                element.textContent = element.dataset[language];
            });

        if (languageButton) {
            languageButton.textContent =
                language === 'en' ? '中文' : 'EN';
        }

        updatePasswordButton();
    }

    themeButton?.addEventListener('click', () => {
        root.dataset.theme =
            root.dataset.theme === 'dark' ? 'light' : 'dark';

        savePreference('1ma-theme', root.dataset.theme);

        updateTheme();
    });

    languageButton?.addEventListener('click', () => {
        language = language === 'en' ? 'zh' : 'en';

        savePreference('1ma-language', language);

        updateLanguage();
    });

    passwordButton?.addEventListener('click', () => {
        if (!password) return;

        password.type = password.type === 'password'
            ? 'text' : 'password';

        updatePasswordButton();
    });

    updateTheme();
    updateLanguage();
});
