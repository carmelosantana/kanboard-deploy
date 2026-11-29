document.addEventListener('DOMContentLoaded', () => {
    const activeStatuses = new Set(['queued', 'running']);
    const endedStatuses = new Set(['done', 'error', 'cancelled', 'withdrawn', 'expired', 'refused']);
    const MAX_SECTION_RELOAD_ATTEMPTS = 3;
    const isActive = (panel) => activeStatuses.has(panel.dataset.deployStatus);

    function pollLogs(section) {
        const panels = [...section.querySelectorAll('[data-deploy-log]')].filter(isActive);
        if (panels.length === 0) {
            return;
        }

        let refreshSection = false;
        let sectionReloadAttempts = 0;
        async function poll() {
            if (!section.isConnected) {
                return;
            }

            await Promise.all(panels.filter(isActive).map(async (panel) => {
                try {
                    const response = await fetch(panel.dataset.deployLog, {cache: 'no-store'});
                    const status = response.headers.get('X-Deploy-Status');
                    if (!response.ok || !status) {
                        return;
                    }

                    panel.textContent = await response.text();
                    if (activeStatuses.has(status) || endedStatuses.has(status)) {
                        panel.dataset.deployStatus = status;
                    }
                    refreshSection ||= endedStatuses.has(status);
                } catch {
                    // Keep the current log and retry on the next poll.
                }
            }));

            if (refreshSection) {
                sectionReloadAttempts += 1;
                try {
                    const response = await fetch(window.location.href, {cache: 'no-store'});
                    if (response.ok) {
                        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                        const replacement = page.getElementById('deploy');
                        if (replacement) {
                            section.replaceWith(replacement);
                            pollLogs(replacement);
                            return;
                        }
                    }
                } catch {
                    // Retry reloading the section without polling the ended request.
                }
                if (sectionReloadAttempts >= MAX_SECTION_RELOAD_ATTEMPTS) {
                    window.location.reload();
                    return;
                }
            }
            window.setTimeout(poll, 5000);
        }

        window.setTimeout(poll, 5000);
    }

    const deploySection = document.getElementById('deploy');
    if (deploySection) {
        pollLogs(deploySection);
    }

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
