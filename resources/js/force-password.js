// 1MA Digital — Force Password Change

document.addEventListener('DOMContentLoaded', () => {

    const form = document.getElementById(
        'force-password-form'
    );

    if (!form) return;

    const current = form.querySelector(
        '#current_password'
    );

    const password = form.querySelector(
        '#password'
    );

    const confirmation = form.querySelector(
        '#password_confirmation'
    );

    const visibility = form.querySelector(
        '#show-all-passwords'
    );

    const submit = form.querySelector(
        '#force-password-submit'
    );

    const fields = [
        current,
        password,
        confirmation
    ];

    const byteLength = value =>
        new TextEncoder().encode(value).length;

    function updateRequirements() {

        const value = password.value;

        const rules = {

            length:
                [...value].length >= 12,

            letters:
                /\p{L}/u.test(value),

            numbers:
                /\p{N}/u.test(value),

            different:
                current.value.length > 0 &&
                value.length > 0 &&
                value !== current.value,

            match:
                value.length > 0 &&
                value === confirmation.value,

            maximum:
                value.length > 0 &&
                byteLength(value) <= 72,

        };

        Object.entries(rules).forEach(
            ([rule, valid]) => {

                const item = form.querySelector(
                    `[data-password-rule="${rule}"]`
                );

                item?.classList.toggle(
                    'is-valid',
                    valid
                );

            }
        );

        submit.disabled = !(
            Object.values(rules).every(Boolean) &&
            byteLength(current.value) <= 72
        );

    }

    fields.forEach(field => {

        field.addEventListener(
            'input',
            updateRequirements
        );

        field.addEventListener(
            'change',
            updateRequirements
        );

    });

    visibility.addEventListener('change', () => {

        fields.forEach(field => {

            field.type = visibility.checked
                ? 'text'
                : 'password';

        });

    });

    window.addEventListener(
        'pageshow',
        updateRequirements
    );

    updateRequirements();

});
