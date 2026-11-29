document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-deploy-env-rows]').forEach((rows) => {
        const add = rows.closest('form').querySelector('[data-deploy-env-add]');
        rows.querySelectorAll('[data-deploy-env-remove]').forEach((button) => {
            button.hidden = false;
        });

        const emptyRow = rows.firstElementChild.cloneNode(true);
        emptyRow.querySelectorAll('input').forEach((input) => {
            input.removeAttribute('value');
            input.value = '';
        });

        add.hidden = false;
        add.addEventListener('click', () => {
            const row = emptyRow.cloneNode(true);
            rows.append(row);
            row.querySelector('input').focus();
        });
        rows.addEventListener('click', (event) => {
            const remove = event.target.closest('[data-deploy-env-remove]');
            if (remove) {
                remove.parentElement.remove();
                add.focus();
            }
        });
    });
});
