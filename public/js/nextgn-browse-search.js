(() => {
    const input = document.getElementById('browse-query');
    const form = input?.form;
    const status = document.getElementById('browse-search-status');
    if (!form || !status) {
        return;
    }

    const filterPanel = document.getElementById('browse-filter-panel');
    if (filterPanel) {
        const compact = window.matchMedia('(max-width: 1023px)');
        const applyLayout = () => { filterPanel.open = !compact.matches; };
        applyLayout();
        compact.addEventListener('change', applyLayout);
    }

    const subtitleValue = document.getElementById('browse-subtitle-value');
    const subtitlePanel = document.getElementById('browse-subtitle-choices');
    const subtitleSummary = document.getElementById('browse-subtitle-summary');
    const subtitleSearch = document.getElementById('browse-subtitle-search');
    const subtitleStatus = document.getElementById('browse-subtitle-status');
    const subtitleClear = document.getElementById('browse-subtitle-clear');
    const subtitleDone = document.getElementById('browse-subtitle-done');
    const subtitleManual = document.getElementById('browse-subtitle-manual');

    if (subtitleValue && subtitlePanel && subtitleSummary && subtitleSearch && subtitleStatus && subtitleClear && subtitleDone && subtitleManual) {
        const choices = [...subtitlePanel.querySelectorAll('[data-subtitle-choice]')];
        const selected = () => choices.filter(choice => choice.checked);
        let extraValues = [];
        const serialize = () => [...selected().map(choice => choice.value), ...extraValues].join(',');
        const updateSummary = () => {
            const labels = [...selected().map(choice => choice.dataset.label), ...extraValues];
            subtitleSummary.textContent = labels.length ? labels.join(', ') : 'All subtitle languages';
        };
        const commit = () => {
            subtitleValue.value = serialize();
            updateSummary();
            subtitleStatus.textContent = '';
            subtitleValue.dispatchEvent(new Event('change', { bubbles: true }));
        };

        for (const choice of choices) {
            choice.addEventListener('change', event => {
                event.stopPropagation();
                const next = serialize();
                if (choice.checked && Array.from(next).length > subtitleValue.maxLength) {
                    choice.checked = false;
                    subtitleStatus.textContent = 'Too many languages selected. Remove a language first.';
                    return;
                }
                commit();
            });
        }

        subtitleSearch.addEventListener('input', () => {
            const query = subtitleSearch.value.trim().toLowerCase();
            for (const choice of choices) {
                const text = choice.dataset.label + ',' + choice.value + ',' + choice.dataset.aliases;
                choice.closest('[data-subtitle-option]').hidden = !text.toLowerCase().includes(query);
            }
        });
        subtitleSearch.addEventListener('change', event => event.stopPropagation());
        subtitleSearch.addEventListener('keydown', event => {
            if (event.key === 'Enter') event.preventDefault();
        });
        subtitleClear.addEventListener('click', () => {
            for (const choice of choices) choice.checked = false;
            extraValues = [];
            commit();
        });
        subtitleDone.addEventListener('click', () => {
            subtitlePanel.open = false;
            subtitleSummary.focus();
        });

        const syncManual = () => {
            const tokens = subtitleValue.value
                .toLowerCase().replace(/\bn\s*\/\s*a\b/g, 'n-a')
                .split(/[,;|/]+/).map(token => token.trim().replace(/\s+/g, ' '))
                .filter(Boolean).map(token => token === 'n-a' ? 'n/a' : token);
            const known = new Set();
            for (const choice of choices) {
                const aliases = [choice.value, choice.dataset.label.toLowerCase(), ...choice.dataset.aliases.split(',')];
                const matches = tokens.filter(token => aliases.includes(token) || aliases.includes(token.replace(/[-_]/g, ' ')));
                choice.checked = matches.length > 0;
                for (const token of matches) known.add(token);
            }
            extraValues = [...new Set(tokens.filter(token => !known.has(token)))];
            updateSummary();
            subtitleStatus.textContent = '';
        };
        subtitleValue.addEventListener('change', syncManual);
        subtitleManual.append(subtitleValue);
        syncManual();
        subtitlePanel.hidden = false;
    }

    let timer;
    let pending;
    let retryUntil = 0;

    const showCooldown = () => {
        const seconds = Math.max(1, Math.ceil((retryUntil - Date.now()) / 1000));
        status.textContent = `Too many search requests. Try again in ${seconds} seconds. Previous results are still shown.`;
        status.classList.remove('sr-only');
    };

    const retryDelay = (header) => {
        const seconds = header && /^\d+$/.test(header) ? Number(header) : NaN;
        const date = header ? Date.parse(header) : NaN;
        return Math.max(1000, Number.isFinite(seconds) ? seconds * 1000 : Number.isFinite(date) ? date - Date.now() : 60000);
    };

    const cancel = () => {
        window.clearTimeout(timer);
        pending?.abort();
    };

    const refresh = async () => {
        if (Date.now() < retryUntil) {
            showCooldown();
            return;
        }

        const current = new AbortController();
        pending = current;
        const url = new URL(form.action, window.location.href);
        url.search = window.location.search;
        url.searchParams.delete('page');
        url.searchParams.delete('category');

        for (const [name, value] of new FormData(form)) {
            if (value === '') {
                url.searchParams.delete(name);
            } else {
                url.searchParams.set(name, value);
            }
        }

        try {
            const response = await fetch(url, {
                headers: { Accept: 'text/html' },
                signal: current.signal,
            });
            if (current.signal.aborted) {
                return;
            }
            if (response.status === 429) {
                retryUntil = Date.now() + retryDelay(response.headers.get('Retry-After'));
                showCooldown();
                return;
            }
            if (!response.ok || response.redirected) {
                throw new Error('Browse search failed');
            }

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (current.signal.aborted) {
                return;
            }

            const results = page.getElementById('browse-results');
            if (!results) {
                throw new Error('Browse results missing');
            }

            for (const selector of ['#browse-results', '[data-browse-saved-filters]']) {
                const replacement = page.querySelector(selector);
                if (replacement) {
                    document.querySelector(selector)?.replaceWith(replacement);
                }
            }

            retryUntil = 0;
            window.history.replaceState(window.history.state, '', url);
            status.textContent = results.querySelector('[data-browse-result-count]')?.textContent.trim() ?? '';
            status.classList.add('sr-only');
        } catch (error) {
            if (!current.signal.aborted) {
                status.textContent = 'Live search could not update. Use Search to try again.';
                status.classList.remove('sr-only');
            }
        }
    };

    const schedule = (event) => {
        cancel();
        const length = Array.from(input.value.trim()).length;
        if (!event.isComposing && length !== 1) {
            const remaining = retryUntil - Date.now();
            if (remaining > 0) showCooldown();
            timer = window.setTimeout(refresh, Math.max(400, remaining));
        }
    };

    input.addEventListener('input', schedule);
    input.addEventListener('compositionend', schedule);
    form.addEventListener('change', (event) => {
        if (event.target !== input) {
            // Changing subtitle/category/metadata filters must update the
            // visible results and RSS action, not leave stale rows on screen.
            schedule({ isComposing: false });
        }
    });
    form.addEventListener('submit', (event) => {
        cancel();
        if (Date.now() < retryUntil) {
            event.preventDefault();
            showCooldown();
            timer = window.setTimeout(refresh, Math.max(400, retryUntil - Date.now()));
        }
    });
})();
