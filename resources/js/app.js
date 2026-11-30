import $ from 'jquery';

window.$ = window.jQuery = $;

const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

const quoteWait = (visible, message = 'Loading') => {
    const panel = document.querySelector('[data-quote-wait]');
    const label = document.querySelector('[data-quote-wait-label]');

    if (!(panel instanceof HTMLElement)) {
        return;
    }

    if (label) {
        label.textContent = message;
    }

    panel.hidden = !visible;
};

document.addEventListener('submit', (event) => {
    if (event.defaultPrevented || !(event.target instanceof HTMLFormElement) || !event.target.checkValidity()) {
        return;
    }

    const submitter = event.submitter;

    if (submitter instanceof HTMLButtonElement) {
        submitter.classList.add('is-loading');
        submitter.setAttribute('aria-busy', 'true');
        window.setTimeout(() => {
            submitter.disabled = true;
        }, 0);
    }

    const fragmentSave = event.target.matches('[data-quote-save]') && document.querySelector('[data-quote-workspace]');

    if (!fragmentSave && document.querySelector('[data-quote-wait]') && (event.target.dataset.wait || document.body.classList.contains('quote-body'))) {
        quoteWait(true, event.target.dataset.wait || 'Saving your answers');
    }
});

if (token) {
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': token } });
}

document.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        document.getElementById('global-search')?.focus();
    }
});

document.querySelector('[data-sidebar-toggle]')?.addEventListener('click', () => {
    document.querySelector('.sidebar')?.classList.toggle('open');
});

document.querySelectorAll('[data-menu]').forEach((menu) => {
    menu.querySelector('[data-menu-button]')?.addEventListener('click', () => {
        const open = menu.classList.contains('open');
        document.querySelectorAll('[data-menu].open').forEach((item) => item.classList.remove('open'));
        menu.classList.toggle('open', !open);
    });
});

document.querySelectorAll('[data-brand-switch]').forEach((wrap) => {
    const button = wrap.querySelector('[data-brand-switch-button]');
    const menu = wrap.querySelector('[data-brand-switch-menu]');

    button?.addEventListener('click', () => {
        const open = menu?.hasAttribute('hidden') ?? true;
        menu?.toggleAttribute('hidden', !open);
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
});

const aiDialog = document.querySelector('[data-ai-fab-dialog]');
const aiButton = document.querySelector('[data-ai-fab-toggle]');

const openAiDialog = () => {
    if (aiDialog instanceof HTMLDialogElement && !aiDialog.open) {
        aiDialog.showModal();
    }

    aiButton?.setAttribute('aria-expanded', 'true');
};

aiButton?.addEventListener('click', openAiDialog);

document.querySelector('[data-ai-fab-close]')?.addEventListener('click', () => {
    if (aiDialog instanceof HTMLDialogElement) {
        aiDialog.close();
    }

    aiButton?.setAttribute('aria-expanded', 'false');
});

const assistantSelect = document.querySelector('[data-ai-assistant]');
const assistantForms = { eolas: 'ai-fab-eolas', sales: 'ai-fab-sales' };
const showAssistant = () => {
    const selected = assistantSelect instanceof HTMLSelectElement ? assistantSelect.value : 'eolas';

    document.querySelectorAll('[data-assistant-pane]').forEach((pane) => {
        if (pane instanceof HTMLElement) {
            pane.hidden = pane.dataset.assistantPane !== selected;
        }
    });

    const submit = document.querySelector('[data-ai-fab-submit]');
    const formId = assistantForms[selected] ?? '';

    if (submit instanceof HTMLButtonElement) {
        submit.hidden = formId === '' || document.getElementById(formId) === null;
        if (formId !== '') {
            submit.setAttribute('form', formId);
        }
    }

    const title = document.querySelector('[data-ai-fab-agent-title]');
    const selectedOption = assistantSelect instanceof HTMLSelectElement ? assistantSelect.selectedOptions[0] : null;

    if (title && selectedOption) {
        title.textContent = selectedOption.textContent?.replace(' (unavailable)', '') || 'Ask Eòlas';
    }

    const quoteFind = document.querySelector('[data-ai-quote-find]');

    if (quoteFind instanceof HTMLElement) {
        quoteFind.hidden = selected !== 'sales';
    }

    const messages = document.querySelector('[data-ai-fab-messages]');
    const summary = document.querySelector('[data-ai-fab-agent-summary]');

    if (messages instanceof HTMLElement) {
        messages.hidden = selected === 'script';
    }

    if (summary instanceof HTMLElement) {
        summary.hidden = selected === 'script';
    }
};

document.querySelectorAll('[data-ai-agent-open]').forEach((button) => {
    button.addEventListener('click', () => {
        const key = button.getAttribute('data-ai-agent-open') ?? '';

        if (assistantSelect instanceof HTMLSelectElement && key !== '') {
            assistantSelect.value = key;
        }

        showAssistant();
        openAiDialog();
    });
});

assistantSelect?.addEventListener('change', showAssistant);
showAssistant();

const appendAiMessage = (role, text) => {
    const messages = document.querySelector('[data-ai-fab-messages]');

    if (!messages) {
        return null;
    }

    messages.querySelector('.ai-fab-welcome')?.remove();
    const paragraph = document.createElement('p');
    paragraph.className = role === 'user' ? 'ai-msg ai-msg-user' : 'ai-msg ai-msg-assistant';
    paragraph.textContent = text;
    messages.appendChild(paragraph);
    messages.scrollTop = messages.scrollHeight;

    return paragraph;
};

const showAiWaiting = () => {
    const waiting = appendAiMessage('assistant', '');

    if (!waiting) {
        return null;
    }

    waiting.classList.add('ai-msg-loading');
    waiting.innerHTML = '<span class="ai-typing-dots" aria-label="Waiting for a reply"><span></span><span></span><span></span></span>';

    return waiting;
};

document.querySelectorAll('[data-ai-example-query]').forEach((chip) => {
    chip.addEventListener('click', () => {
        const form = chip.closest('form');
        const field = form?.querySelector('textarea');

        if (field instanceof HTMLTextAreaElement) {
            field.value = chip.dataset.aiExampleQuery ?? '';
            field.focus();
        }
    });
});

document.querySelectorAll('[data-ai-fab-form]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const question = form.querySelector('textarea');
        const asked = question instanceof HTMLTextAreaElement ? question.value.trim() : '';
        const submit = document.querySelector('[data-ai-fab-submit]');

        if (submit instanceof HTMLButtonElement) {
            submit.disabled = true;
        }

        if (asked !== '') {
            appendAiMessage('user', asked);
        }

        const waiting = showAiWaiting();

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
                body: new FormData(form),
            });
            const payload = await response.json().catch(() => null);
            waiting?.remove();

            if (!response.ok) {
                const message = payload?.message
                    || (payload?.errors ? Object.values(payload.errors).flat().join(' ') : '')
                    || 'The question could not be answered.';
                appendAiMessage('assistant', message);

                return;
            }

            const sayable = typeof payload?.sayable === 'string' ? payload.sayable : '';
            const extra = Array.isArray(payload?.facts)
                ? payload.facts.filter((fact) => typeof fact === 'string' && fact !== '' && !sayable.includes(fact))
                : [];
            const reply = typeof payload?.reply === 'string'
                ? payload.reply
                : [sayable, ...extra].filter(Boolean).join('\n\n');
            appendAiMessage('assistant', reply || 'No reply was returned.');

            if (Array.isArray(payload?.actions)) {
                payload.actions.forEach((action) => {
                    if (!action || typeof action.confirm_url !== 'string' || typeof action.label !== 'string') {
                        return;
                    }

                    const confirm = document.createElement('form');
                    confirm.method = 'post';
                    confirm.action = action.confirm_url;
                    const csrf = document.createElement('input');
                    csrf.type = 'hidden';
                    csrf.name = '_token';
                    csrf.value = token ?? '';
                    const button = document.createElement('button');
                    button.type = 'submit';
                    button.className = 'btn';
                    button.textContent = action.label;
                    confirm.append(csrf, button);
                    document.querySelector('[data-ai-fab-messages]')?.append(confirm);
                });
            }

            if (question instanceof HTMLTextAreaElement) {
                question.value = '';
            }
        } catch (error) {
            waiting?.remove();
            appendAiMessage('assistant', 'The question could not be answered. The page was not reloaded.');
        } finally {
            if (submit instanceof HTMLButtonElement) {
                submit.disabled = false;
            }
        }
    });
});

document.querySelectorAll('[data-quotation-search]').forEach((input) => {
    let timer = 0;

    input.addEventListener('input', () => {
        window.clearTimeout(timer);
        const form = document.getElementById('ai-fab-sales');
        const results = document.querySelector('[data-quotation-results]');

        if (!(input instanceof HTMLInputElement) || !(form instanceof HTMLFormElement) || !(results instanceof HTMLElement)) {
            return;
        }

        const query = input.value.trim();
        const reference = /^QTE-/i.test(query);

        if (query === '' || (!reference && query.length < 4)) {
            results.hidden = true;
            results.replaceChildren();

            return;
        }

        timer = window.setTimeout(async () => {
            const response = await fetch(`/sales-coach/quotations?q=${encodeURIComponent(query)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const payload = await response.json().catch(() => null);
            results.replaceChildren();

            (payload?.results ?? []).forEach((row) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'ai-search-result';
                button.textContent = `${row.reference} · ${row.name} · ${row.postcode} · ${row.product} · ${row.status}`;
                button.addEventListener('click', () => {
                    const id = form.querySelector('[name="quotation_id"]');

                    if (id instanceof HTMLInputElement) {
                        id.value = row.id;
                    }

                    const summary = form.querySelector('[data-quotation-summary]');

                    if (summary instanceof HTMLElement) {
                        summary.hidden = false;
                        summary.textContent = `Using ${row.reference} · ${row.name} · ${row.postcode} · ${row.product}.`;
                    }

                    results.hidden = true;
                    input.value = row.reference;
                });
                results.appendChild(button);
            });

            if ((payload?.results ?? []).length === 0) {
                const empty = document.createElement('p');
                empty.textContent = 'No quotation matches for this broker.';
                results.appendChild(empty);
            }

            results.hidden = false;
        }, 300);
    });
});

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-menu]')) {
        document.querySelectorAll('[data-menu].open').forEach((item) => item.classList.remove('open'));
    }

    if (!(event.target instanceof Element) || !event.target.closest('[data-brand-switch]')) {
        document.querySelectorAll('[data-brand-switch-menu]').forEach((menu) => menu.setAttribute('hidden', ''));
        document.querySelectorAll('[data-brand-switch-button]').forEach((button) => button.setAttribute('aria-expanded', 'false'));
    }
});

document.querySelectorAll('.quote-sections').forEach((nav) => {
    nav.querySelector('a.active')?.scrollIntoView({ inline: 'nearest', block: 'nearest' });
});

document.querySelectorAll('[data-tabs]').forEach((tabs) => {
    const buttons = tabs.querySelectorAll('[data-tab]');
    const panels = tabs.parentElement.querySelectorAll('[data-panel]');
    buttons.forEach((button) => {
        button.addEventListener('click', () => {
            buttons.forEach((item) => item.classList.remove('active'));
            panels.forEach((panel) => panel.classList.remove('active'));
            button.classList.add('active');
            tabs.parentElement.querySelector(`[data-panel="${button.dataset.tab}"]`)?.classList.add('active');
        });
    });
});

document.addEventListener('click', (event) => {
    const open = event.target instanceof Element ? event.target.closest('[data-open]') : null;

    if (open instanceof HTMLElement) {
        document.getElementById(open.dataset.open ?? '')?.classList.add('open');
    }

    const close = event.target instanceof Element ? event.target.closest('[data-close]') : null;

    if (close instanceof HTMLElement) {
        close.closest('.modal, .drawer')?.classList.remove('open');
    }

    const tab = event.target instanceof Element ? event.target.closest('[data-shortlist-tab]') : null;

    if (! (tab instanceof HTMLButtonElement)) {
        return;
    }

    const card = tab.closest('.approach-panel');

    if (! (card instanceof HTMLElement)) {
        return;
    }

    const name = tab.dataset.shortlistTab ?? 'send';

    card.querySelectorAll('[data-shortlist-tab]').forEach((button) => {
        button.classList.toggle('is-current', button === tab);
    });
    card.querySelectorAll('[data-shortlist-panel]').forEach((panel) => {
        if (panel instanceof HTMLElement) {
            panel.hidden = panel.dataset.shortlistPanel !== name;
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        document.querySelectorAll('.modal.open, .drawer.open').forEach((item) => item.classList.remove('open'));
    }
});

document.querySelectorAll('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
        const source = document.getElementById(button.dataset.copy ?? '');
        const text = source instanceof HTMLTextAreaElement || source instanceof HTMLInputElement ? source.value : source?.textContent?.trim() ?? '';
        const original = button.textContent;
        let copied = false;

        if (source instanceof HTMLInputElement || source instanceof HTMLTextAreaElement) {
            source.focus();
            source.select();
        }

        try {
            await navigator.clipboard.writeText(text);
            copied = true;
        } catch (error) {
            try {
                copied = document.execCommand('copy');
            } catch (ignored) {
                copied = false;
            }
        }

        button.textContent = copied ? 'Copied' : 'Select the reference';

        window.setTimeout(() => {
            button.textContent = original;
        }, 1500);
    });
});

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) {
        return;
    }

    document.querySelectorAll('details.quote-menu[open]').forEach((menu) => {
        if (!menu.contains(event.target)) {
            menu.removeAttribute('open');
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }

    document.querySelectorAll('details.quote-menu[open]').forEach((menu) => {
        menu.removeAttribute('open');
    });
});

document.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-ionad-code]') : null;

    if (! (button instanceof HTMLButtonElement) || button.disabled) {
        return;
    }

    const label = button.querySelector('[data-ionad-label]');
    const feedback = button.parentElement?.querySelector('[data-ionad-feedback]');

    if (! (label instanceof HTMLElement)) {
        return;
    }

    const original = label.textContent ?? 'Click to copy Ionad code';
    button.disabled = true;

    const showFeedback = (message) => {
        if (feedback instanceof HTMLElement) {
            feedback.hidden = false;
            feedback.textContent = message;
        }
    };

    try {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        const response = await fetch(button.dataset.ionadCode ?? '', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': token,
            },
            body: '{}',
        });
        const json = await response.json();

        if (! response.ok || typeof json.code !== 'string') {
            label.textContent = response.status === 429 ? 'Try again shortly' : 'Unavailable';
            showFeedback(response.status === 429 ? 'Try again shortly.' : 'The Ionad code is unavailable.');

            return;
        }

        try {
            await navigator.clipboard.writeText(json.code);
            label.textContent = 'Ionad code copied';
            showFeedback('Ionad code copied');
        } catch (error) {
            label.textContent = 'Copy unavailable';
            showFeedback('The Ionad code could not be copied. Try the copy action again.');
        }
    } catch (error) {
        label.textContent = 'Unavailable';
        showFeedback('The Ionad code is unavailable.');
    } finally {
        window.setTimeout(() => {
            button.disabled = false;
            label.textContent = original;

            if (feedback instanceof HTMLElement) {
                feedback.hidden = true;
                feedback.textContent = '';
            }
        }, 2000);
    }
});

const typeField = document.querySelector('[data-customer-type]');
const syncCustomerType = () => {
    const type = typeField?.value;
    document.querySelectorAll('[data-for-type]').forEach((field) => {
        field.hidden = field.dataset.forType !== type;
    });
};
typeField?.addEventListener('change', syncCustomerType);
syncCustomerType();

document.querySelectorAll('[data-task-status]').forEach((form) => {
    form.addEventListener('change', async () => {
        const response = await fetch(form.action, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': token,
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
            },
            body: new FormData(form),
        });

        if (response.ok || response.redirected) {
            window.location.reload();
        }
    });
});

const fieldValue = (name) => {
    const checked = document.querySelector(`[name="${CSS.escape(name)}"]:checked, [name="${CSS.escape('risk[' + name + ']')}"]:checked`);
    const control = document.querySelector(`[name="${CSS.escape(name)}"], [name="${CSS.escape('risk[' + name + ']')}"]`);

    if (checked instanceof HTMLInputElement || checked instanceof HTMLSelectElement) {
        return checked.value;
    }

    if (control instanceof HTMLSelectElement || (control instanceof HTMLInputElement && control.type !== 'radio')) {
        return control.value;
    }

    return '';
};

const syncConditionalFields = () => {
    document.querySelectorAll('[data-show-when-field]').forEach((row) => {
        if (!(row instanceof HTMLElement) || row.dataset.showWhenFields) {
            return;
        }

        row.dataset.showWhenFields = row.dataset.showWhenField ?? '';
        row.dataset.showWhenValues = row.dataset.showWhenValue ?? '';
    });
    document.querySelectorAll('[data-show-when-fields], [data-show-unless-values]').forEach((row) => {
        if (!(row instanceof HTMLElement)) {
            return;
        }

        const names = (row.dataset.showWhenFields ?? '').split(',').map((name) => name.trim()).filter(Boolean);
        const expected = (row.dataset.showWhenValues ?? '').split(',').map((value) => value.trim()).filter(Boolean);
        let visible = names.length === 0 || names.some((name) => {
            const chosen = fieldValue(name);

            return expected.includes(chosen) || (expected.includes('yes') && chosen === 'Y');
        });
        const blocked = (row.dataset.showUnlessValues ?? '').split(',').map((value) => value.trim()).filter(Boolean);

        if (visible && blocked.length > 0) {
            const chosen = fieldValue(row.dataset.showUnlessField ?? '');
            visible = chosen !== '' && !blocked.includes(chosen);
        }

        row.hidden = !visible;
        row.querySelectorAll('input, select, textarea').forEach((input) => {
            if (input instanceof HTMLInputElement || input instanceof HTMLSelectElement || input instanceof HTMLTextAreaElement) {
                if (input.type === 'hidden') {
                    return;
                }

                input.disabled = !visible;
            }
        });
    });
};

const answerFilled = (field) => {
    const radios = [...field.querySelectorAll('input[type="radio"]')].filter((input) => !input.disabled && !input.name.startsWith('country_mode_') && !input.name.startsWith('code_mode_'));
    if (radios.length > 0) {
        return radios.some((input) => input.checked && input.value !== '');
    }

    const nativeDate = field.querySelector('input.date-native, input[type="date"]');

    if (nativeDate instanceof HTMLInputElement && nativeDate.dataset.dateReady === '1') {
        return nativeDate.value !== '' && nativeDate.validity.valid;
    }

    const control = field.querySelector('input:not(.combo-input):not(.date-text), select, textarea');

    if (control instanceof HTMLSelectElement) {
        return control.value.trim() !== '';
    }

    if (control instanceof HTMLInputElement && control.type === 'date') {
        return control.value !== '' && !control.validity.badInput;
    }

    if (control instanceof HTMLInputElement || control instanceof HTMLTextAreaElement) {
        return control.value.trim() !== '';
    }

    return false;
};

const paintFieldState = (field) => {
    if (!(field instanceof HTMLElement) || field.hidden) {
        field?.classList.remove('is-complete');

        return;
    }

    const complete = field.dataset.unresolved !== '1' && answerFilled(field);
    field.classList.toggle('is-complete', complete);
    const tick = field.querySelector('[data-field-tick]');

    if (tick instanceof HTMLElement) {
        tick.hidden = !complete;
    }
};

const paintQuoteFields = (scope = document) => {
    scope.querySelectorAll('.field').forEach((field) => paintFieldState(field));
};

const syncCodeShortcuts = (scope = document) => {
    scope.querySelectorAll('[data-code-shortcut]').forEach((choice) => {
        const selected = choice.querySelector('input:checked');
        const field = choice.closest('.field');
        const list = field?.querySelector('[data-code-shortcut-list]');
        const select = list?.querySelector('select');
        const preset = field?.querySelector('[data-code-shortcut-preset]');
        const other = selected instanceof HTMLInputElement && selected.value === 'other';
        const code = choice.dataset.codeShortcutValue ?? '';

        if (list instanceof HTMLElement) {
            list.hidden = !other;
        }

        if (select instanceof HTMLSelectElement) {
            select.disabled = !other;

            if (!other && code !== '') {
                select.value = code;
            }
        }

        if (preset instanceof HTMLInputElement) {
            preset.disabled = other || !(selected instanceof HTMLInputElement);

            if (!preset.disabled) {
                preset.value = code;
            }
        }
    });
};

const syncCountryChoices = (scope = document) => {
    scope.querySelectorAll('[data-country-choice]').forEach((choice) => {
        const selected = choice.querySelector('input:checked');
        const list = choice.parentElement?.querySelector('[data-country-list]');
        const select = list?.querySelector('[data-country-select]');
        const other = selected instanceof HTMLInputElement && selected.value === 'other';

        if (list instanceof HTMLElement) {
            list.hidden = !other;
        }

        if (select instanceof HTMLSelectElement && selected instanceof HTMLInputElement && selected.value === 'uk' && choice.dataset.countryUk) {
            select.value = choice.dataset.countryUk;
        }
    });
};

let mileageEdited = '';

const mileageInput = (name) => document.querySelector(`[data-mileage="${name}"]`);

const mileageText = (name) => {
    const input = mileageInput(name);

    return input instanceof HTMLInputElement ? input.value.trim() : '';
};

const setMileage = (name, value) => {
    const input = mileageInput(name);

    if (!(input instanceof HTMLInputElement) || input.value === value) {
        return;
    }

    input.value = value;
    const field = input.closest('.field');

    if (field instanceof HTMLElement) {
        paintFieldState(field);
    }
};

const usageIsBusiness = () => {
    const usage = document.querySelector('[name="usage"], [name="risk[usage]"]');

    if (!(usage instanceof HTMLSelectElement)) {
        return false;
    }

    return /business/i.test(usage.selectedOptions[0]?.text ?? '');
};

const syncMileage = () => {
    const annualInput = mileageInput('annual_mileage');

    if (!(annualInput instanceof HTMLInputElement)) {
        return;
    }

    const taxi = Boolean(document.querySelector('[data-product="taxi"]'));
    const usage = document.querySelector('[name="usage"], [name="risk[usage]"]');
    const usageCode = usage instanceof HTMLSelectElement || usage instanceof HTMLInputElement ? usage.value.trim().toUpperCase() : '';
    const usageLabel = usage instanceof HTMLSelectElement ? (usage.selectedOptions[0]?.textContent ?? '').trim().toLowerCase() : usageCode.toLowerCase();
    const taxiPleasure = usageCode === '' || usageCode === 'SDP' || usageCode === 'SDPC' || usageLabel.includes('pleasure only') || usageLabel.includes('commuting to a single place of work');
    const split = taxi ? !taxiPleasure : (usageIsBusiness() || ['employer_business', 'personal_business', 'another_business', 'carriage_of_goods', 'extended_use']
        .some((name) => ['yes', 'y'].includes(fieldValue(name).toLowerCase())));
    ['private_mileage', 'business_mileage'].forEach((name) => {
        const field = mileageInput(name)?.closest('.field');

        if (!(field instanceof HTMLElement)) {
            return;
        }

        field.hidden = !split;
        field.querySelectorAll('input').forEach((input) => {
            if (input instanceof HTMLInputElement) {
                input.disabled = !split;
            }
        });
    });

    const annualText = mileageText('annual_mileage');
    const annual = Number(annualText);
    const annualReady = annualText !== '' && Number.isInteger(annual) && annual >= 0;

    if (!split && !taxi && annualReady && mileageEdited !== '') {
        setMileage('private_mileage', String(annual));
        setMileage('business_mileage', '0');
    } else if (split && annualReady && mileageEdited !== '') {
        const privateText = mileageText('private_mileage');
        const businessText = mileageText('business_mileage');
        const privateMiles = Number(privateText);
        const businessMiles = Number(businessText);

        if (mileageEdited === 'private_mileage' && privateText !== '' && Number.isInteger(privateMiles) && privateMiles >= 0 && privateMiles <= annual) {
            setMileage('business_mileage', String(annual - privateMiles));
        } else if (mileageEdited === 'business_mileage' && businessText !== '' && Number.isInteger(businessMiles) && businessMiles >= 0 && businessMiles <= annual) {
            setMileage('private_mileage', String(annual - businessMiles));
        } else if (mileageEdited === 'annual_mileage' && privateText !== '' && Number.isInteger(privateMiles) && privateMiles >= 0 && privateMiles <= annual) {
            setMileage('business_mileage', String(annual - privateMiles));
        }
    }

    const total = document.querySelector('[data-mileage-total]');

    if (total instanceof HTMLElement) {
        const allocated = Number(mileageText('private_mileage') || 0) + Number(mileageText('business_mileage') || 0);
        total.hidden = !split || !annualReady;
        total.textContent = `Total allocated: ${allocated.toLocaleString('en-GB')} of ${annual.toLocaleString('en-GB')} miles`;
    }
};

document.addEventListener('input', (event) => {
    const mileage = event.target instanceof HTMLInputElement ? event.target.dataset.mileage : '';

    if (mileage) {
        mileageEdited = mileage;
        syncMileage();
    }
});

document.addEventListener('change', (event) => {
    syncConditionalFields();
    syncMileage();
    syncCountryChoices();
    syncCodeShortcuts();
    const field = event.target instanceof Element ? event.target.closest('.field') : null;

    if (field instanceof HTMLElement) {
        field.classList.remove('is-invalid');
        paintFieldState(field);
    }
});
syncConditionalFields();
syncMileage();
syncCountryChoices();
syncCodeShortcuts();
paintQuoteFields();

document.addEventListener('submit', (event) => {
    const form = event.target;

    if (!(form instanceof HTMLFormElement) || form.id !== 'quote-section-form') {
        return;
    }

    const intent = event.submitter instanceof HTMLButtonElement ? event.submitter.value : '';

    if (intent !== 'continue') {
        return;
    }

    form.querySelectorAll('[data-client-error]').forEach((error) => error.remove());
    const invalid = [...form.querySelectorAll('.field')].filter((field) => {
        if (!(field instanceof HTMLElement) || field.hidden) {
            return false;
        }

        const needed = field.dataset.required === '1' || field.dataset.requiredWhenShown === '1';

        return needed && !answerFilled(field);
    });

    if (invalid.length === 0) {
        return;
    }

    event.preventDefault();
    invalid.forEach((field) => {
        field.classList.add('is-invalid');
        const message = document.createElement('p');
        message.className = 'field-error';
        message.dataset.clientError = '1';
        message.setAttribute('role', 'alert');
        message.textContent = 'This answer is required.';
        field.append(message);
    });
    const first = invalid[0].querySelector('input, select, textarea');

    if (first instanceof HTMLElement) {
        first.focus();
    }
});

const vehicleFields = ['make', 'model', 'year', 'engine_size', 'seats', 'fuel', 'transmission', 'abi_code', 'colour', 'wheel_plan'];

const vehicleMeta = (name) => document.querySelector(`[data-vehicle-meta="${name}"]`);

const showVehicleDetails = (visible) => {
    const details = document.querySelector('[data-vehicle-details]');

    if (details instanceof HTMLElement) {
        details.hidden = !visible;
    }
};

const vehicleInput = (name) => document.querySelector(`[name="${name}"]`)
    ?? document.querySelector(`[name="risk[${name}]"]`);

const normaliseVehicleValue = (value) => String(value ?? '').trim().toLowerCase().replace(/[^a-z0-9]+/g, '');

const vehicleMatchFields = (option) => [
    option.value,
    option.text,
    option.dataset.vtCode,
    option.dataset.vtDescription,
    option.dataset.abiCode,
    option.dataset.abiDescription,
].map((value) => normaliseVehicleValue(value));

const syncVehicleSelect = (select) => {
    const selected = select.selectedOptions[0];
    const input = select.parentElement?.querySelector('.combo-input');

    if (input instanceof HTMLInputElement) {
        input.value = selected && selected.value !== '' ? selected.text : '';
    }

    select.dispatchEvent(new Event('input', { bubbles: true }));
    select.dispatchEvent(new Event('change', { bubbles: true }));
};

const matchVehicleOption = (select, raw) => {
    const wanted = normaliseVehicleValue(raw);

    if (wanted === '') {
        return false;
    }

    const matches = [...select.options].filter((option) => option.value !== '' && vehicleMatchFields(option).includes(wanted));
    const unique = [...new Map(matches.map((option) => [option.value, option])).values()];

    if (unique.length !== 1) {
        return false;
    }

    if (select.value === unique[0].value) {
        const input = select.parentElement?.querySelector('.combo-input');

        if (input instanceof HTMLInputElement && unique[0].value !== '') {
            input.value = unique[0].text;
        }

        return true;
    }

    select.value = unique[0].value;
    syncVehicleSelect(select);

    return true;
};

const fillVehicle = (vehicle) => {
    const unmatched = [];

    vehicleFields.forEach((name) => {
        const input = vehicleInput(name);
        const raw = vehicle[name] ? String(vehicle[name]) : '';

        if (name === 'abi_code') {
            const code = String(vehicle.abi_code || vehicle.nvt_abi_code || '').trim();
            const usable = /^0+$/.test(code) ? '' : code;

            if (input instanceof HTMLSelectElement) {
                if (usable !== '') {
                    matchVehicleOption(input, usable);
                }

                return;
            }

            if (input instanceof HTMLInputElement && input.value !== usable) {
                input.value = usable;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.dispatchEvent(new Event('change', { bubbles: true }));
            }

            return;
        }

        if (input instanceof HTMLSelectElement) {
            if (raw === '' || !matchVehicleOption(input, raw)) {
                input.value = '';
                syncVehicleSelect(input);

                if (raw !== '') {
                    unmatched.push(name);
                }
            }

            return;
        }

        if (input instanceof HTMLInputElement) {
            if (input.value === raw) {
                return;
            }

            input.value = raw;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
    });

    return unmatched;
};

const reportVehicleMatches = (unmatched) => {
    const status = document.querySelector('[data-vehicle-match-status]');

    if (!(status instanceof HTMLElement)) {
        return;
    }

    if (unmatched.length === 0) {
        status.textContent = '';

        return;
    }

    const labels = { make: 'manufacturer', fuel: 'fuel', model: 'model', year: 'year', engine_size: 'engine size', seats: 'seats' };
    const missing = unmatched.map((name) => labels[name] ?? name).join(' and ');
    status.textContent = `No unique ${missing} matches the lookup, so that field was left unchanged.`;
};

const normalisedRegistration = (value) => String(value ?? '').replace(/\s+/g, '').toUpperCase();

const invalidateVehicleConfirmation = (message) => {
    const snapshot = vehicleMeta('vehicle_lookup_snapshot');
    const source = vehicleMeta('vehicle_details_source');
    const card = document.querySelector('[data-vehicle-card]');
    const status = document.querySelector('[data-vehicle-lookup-status]');

    if (snapshot instanceof HTMLInputElement) {
        snapshot.value = '';
    }

    if (source instanceof HTMLInputElement) {
        source.value = '';
    }

    ['nvt_abi_code', 'abi_code'].forEach((name) => {
        const input = vehicleMeta(name);

        if (input instanceof HTMLInputElement) {
            input.value = '';
        }
    });

    if (card instanceof HTMLElement) {
        card.hidden = true;
        card.dataset.vehicleState = 'empty';
    }

    if (status instanceof HTMLElement && message) {
        status.textContent = message;
    }

    quoteDirty = true;
};

const markVehicleManual = () => {
    const entry = vehicleMeta('vehicle_entry');
    const source = vehicleMeta('vehicle_details_source');

    if (entry instanceof HTMLInputElement && entry.value === '') {
        entry.value = 'manual';
    }

    if (source instanceof HTMLInputElement && source.value === '') {
        source.value = 'manual';
    }
};

document.addEventListener('click', async (event) => {
    const copyButton = event.target instanceof Element ? event.target.closest('[data-copy-xml]') : null;

    if (copyButton instanceof HTMLButtonElement) {
        const source = document.getElementById(copyButton.dataset.copyXml ?? '');

        if (source instanceof HTMLTextAreaElement) {
            try {
                await navigator.clipboard.writeText(source.value);
                copyButton.textContent = 'Copied';
            } catch {
                source.focus();
                source.select();
            }
        }
    }

    const button = event.target instanceof Element ? event.target.closest('[data-vehicle-search]') : null;
    const root = button?.closest('[data-vehicle-lookup-root]') ?? document.querySelector('[data-vehicle-lookup-root]');
    const registration = root?.querySelector('[data-lookup-registration]');
    const status = root?.querySelector('[data-vehicle-lookup-status]');
    const card = root?.querySelector('[data-vehicle-card]');

    if (!(button instanceof HTMLButtonElement) || !(root instanceof HTMLElement) || !(registration instanceof HTMLInputElement) || !status || !(card instanceof HTMLElement)) {
        return;
    }

    button.disabled = true;
    button.classList.add('is-loading');
    button.setAttribute('aria-busy', 'true');
    root.classList.add('is-searching');
    status.textContent = 'Searching the registration.';
    card.hidden = true;
    card.dataset.vehicleState = 'empty';
    const waitTimer = window.setTimeout(() => quoteWait(true, 'Searching the registration'), 200);

    let payload = {};

    try {
        const response = await fetch(root.dataset.lookupUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': token ?? '',
            },
            body: JSON.stringify({ registration: registration.value }),
        });
        payload = await response.json();
    } catch {
        payload = { message: 'The vehicle search did not complete. You can enter the details yourself.' };
    }

    window.clearTimeout(waitTimer);
    quoteWait(false);
    button.disabled = false;
    button.classList.remove('is-loading');
    button.removeAttribute('aria-busy');
    root.classList.remove('is-searching');
    status.textContent = payload.message ?? 'Vehicle lookup finished.';

    if (!payload.vehicle || typeof payload.vehicle !== 'object' || (!payload.vehicle.make && !payload.vehicle.model)) {
        markVehicleManual();

        if (payload.vehicle && !payload.vehicle.make && !payload.vehicle.model) {
            status.textContent = 'We could not identify that registration. Enter the vehicle yourself.';
        }

        return;
    }

    const unmatched = fillVehicle(payload.vehicle);
    const snapshot = vehicleMeta('vehicle_lookup_snapshot');

    if (snapshot instanceof HTMLInputElement) {
        snapshot.value = JSON.stringify(payload.vehicle);
    }

    const title = card.querySelector('[data-vehicle-card-title]');
    const subtitle = card.querySelector('[data-vehicle-card-subtitle]');
    const details = card.querySelector('[data-vehicle-card-details]');

    const plate = card.querySelector('[data-vehicle-card-registration]');
    const plateText = String(payload.vehicle.registration || registration.value || '').trim();
    const makeText = String(payload.vehicle.make || '').trim();
    const modelText = String(payload.vehicle.model || '').trim();
    const yearText = String(payload.vehicle.year || '').trim();

    if (title) {
        title.textContent = makeText || modelText || 'Vehicle found';
    }

    if (subtitle instanceof HTMLElement) {
        subtitle.textContent = makeText === '' ? '' : [modelText, yearText].filter(Boolean).join(' · ');
        subtitle.hidden = subtitle.textContent === '';
    }

    if (plate instanceof HTMLElement) {
        plate.textContent = plateText;
        plate.hidden = plateText === '';
    }

    if (details) {
        const rows = [
            ['Make and model', [makeText, modelText].filter(Boolean).join(' ')],
            ['Year', yearText],
            ['Fuel', payload.vehicle.fuel],
            ['Transmission', payload.vehicle.transmission],
            ['Engine', payload.vehicle.engine_size ? `${payload.vehicle.engine_size} cc` : ''],
            ['Body', payload.vehicle.body],
            ['Doors', payload.vehicle.doors],
            ['Seats', payload.vehicle.seats],
            ['Colour', payload.vehicle.colour],
            ['Imported', card.dataset.vehicleTechnical === '1' ? payload.vehicle.imported : ''],
            ['Left-hand drive', card.dataset.vehicleTechnical === '1' ? payload.vehicle.left_hand_drive : ''],
            ['ABI', card.dataset.vehicleTechnical === '1' ? (payload.vehicle.nvt_abi_code || payload.vehicle.abi_code) : ''],
        ];
        details.replaceChildren();
        rows.forEach(([label, value]) => {
            if (!value) {
                return;
            }

            const row = document.createElement('div');
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = label;
            description.textContent = String(value);
            row.append(term, description);
            details.append(row);
        });
    }

    card.hidden = false;
    card.dataset.vehicleState = 'awaiting';
    card.querySelector('[data-vehicle-change]')?.setAttribute('hidden', '');
    card.querySelector('[data-vehicle-reject]')?.removeAttribute('hidden');
    const confirmButton = card.querySelector('[data-vehicle-confirm]');

    if (confirmButton instanceof HTMLElement) {
        confirmButton.hidden = false;
    }

    reportVehicleMatches(unmatched);
    paintQuoteFields(root);

    if (payload.saved === true && document.querySelector('[data-quote-workspace]')) {
        quoteDirty = false;
        const page = await fetch(window.location.href, {
            headers: {
                Accept: 'text/html',
                'X-Eolas-Fragment': 'quote',
            },
        });

        if (page.ok) {
            replaceQuoteWorkspace(await page.text(), true);
        }
    }

    if (payload.saved !== true && (unmatched.includes('make') || unmatched.includes('fuel'))) {
        const missing = [
            unmatched.includes('make') ? 'manufacturer' : '',
            unmatched.includes('fuel') ? 'fuel' : '',
        ].filter(Boolean).join(' and ');
        status.textContent = `The lookup returned a ${missing} that is not in the Open GI list, so it was not selected.`;
    }

    document.dispatchEvent(new CustomEvent('eolas:vehicle-found'));
});

document.addEventListener('click', (event) => {
    const editAddress = event.target instanceof Element ? event.target.closest('[data-address-edit]') : null;

    if (editAddress instanceof HTMLButtonElement) {
        editAddress.closest('form')?.querySelectorAll('[data-address-field]').forEach((field) => {
            if (field instanceof HTMLElement) {
                field.hidden = false;
            }
        });
    }

    const remove = event.target instanceof Element ? event.target.closest('[data-remove-driver]') : null;

    if (remove instanceof HTMLButtonElement) {
        const slotToClear = remove.closest('[data-driver-slot]');

        if (slotToClear instanceof HTMLElement) {
            slotToClear.querySelectorAll('input').forEach((input) => {
                if (input instanceof HTMLInputElement && input.type !== 'hidden') {
                    input.value = '';
                }
            });
            const slots = [...(slotToClear.parentElement?.querySelectorAll('[data-driver-slot]') ?? [])];

            if (slots.length > 1 && slots[0] !== slotToClear) {
                slotToClear.hidden = true;
            }

            paintQuoteFields(slotToClear);
        }

        return;
    }

    const button = event.target instanceof Element ? event.target.closest('[data-add-driver]') : null;

    if (!(button instanceof HTMLButtonElement)) {
        return;
    }

    const yes = button.closest('form')?.querySelector('[name="additional_driver_choice"][value="yes"]');

    if (yes instanceof HTMLInputElement && !yes.checked) {
        yes.checked = true;
        yes.dispatchEvent(new Event('change', { bubbles: true }));
    }

    const slot = button.closest('form')?.querySelector('[data-driver-slot][hidden]');

    if (slot instanceof HTMLElement) {
        slot.hidden = false;
    }
});

let quoteDirty = false;
let quoteSaving = false;

document.addEventListener('input', (event) => {
    if (event.target instanceof Element && event.target.closest('[data-quote-save]')) {
        quoteDirty = true;
    }

    const name = event.target instanceof Element ? event.target.getAttribute('name') ?? '' : '';

    if (event.target instanceof HTMLInputElement && event.target.matches('[data-lookup-registration]')) {
        const snapshot = vehicleMeta('vehicle_lookup_snapshot');
        let previous = '';

        if (snapshot instanceof HTMLInputElement && snapshot.value !== '') {
            try {
                previous = normalisedRegistration(JSON.parse(snapshot.value).registration);
            } catch {
                previous = '';
            }
        }

        if (previous !== '' && normalisedRegistration(event.target.value) !== previous) {
            invalidateVehicleConfirmation('The registration changed. Search again before the previous vehicle can be used.');
        }
    }

    if (['risk[registration]', 'risk[make]', 'risk[model]', 'risk[year]', 'risk[engine_size]', 'risk[fuel]'].includes(name)) {
        const note = document.querySelector('[data-vehicle-reverify]');

        if (note instanceof HTMLElement && document.querySelector('[data-vehicle-verified]')) {
            note.hidden = false;
        }
    }
});

window.addEventListener('beforeunload', (event) => {
    if (!quoteDirty) {
        return;
    }

    event.preventDefault();
    event.returnValue = '';
});

document.addEventListener('submit', async (event) => {
    const form = event.target;
    const workspace = document.querySelector('[data-quote-workspace]');

    if (!(form instanceof HTMLFormElement) || !form.matches('[data-quote-save]') || !(workspace instanceof HTMLElement) || !form.checkValidity()) {
        return;
    }

    if (quoteSaving) {
        event.preventDefault();

        return;
    }

    event.preventDefault();
    quoteSaving = true;
    quoteDirty = false;
    quoteWait(true, form.dataset.wait || 'Saving the quotation');
    const buttons = [...form.querySelectorAll('button')];
    const body = new FormData(form, event.submitter);

    if (form.id === 'open-gi-vehicle-specification' && !body.has('identifier')) {
        const selected = document.querySelector('[data-vehicle-specifications] input[name="identifier"]:checked');

        if (selected instanceof HTMLInputElement) {
            body.append('identifier', selected.value);
        }
    }

    let response = null;

    try {
        response = await fetch(form.action, {
            method: 'POST',
            body,
            headers: {
                Accept: 'text/html',
                'X-Eolas-Fragment': 'quote',
                'X-CSRF-TOKEN': token ?? '',
            },
        });
    } catch {
        response = null;
    }

    const release = () => {
        quoteSaving = false;
        quoteWait(false);
        buttons.forEach((button) => {
            if (button instanceof HTMLButtonElement) {
                button.disabled = false;
                button.classList.remove('is-loading');
                button.removeAttribute('aria-busy');
            }
        });
    };

    if (!response || !response.ok) {
        release();
        quoteDirty = true;
        workspace.insertAdjacentHTML('afterbegin', '<div class="banner" role="alert">The quotation could not be saved. Check the fields on this page and try again.</div>');

        return;
    }

    const html = await response.text();
    replaceQuoteWorkspace(html, true);
    release();
});

const quoteFragments = new Map();
let quoteNavRequest = 0;

const replaceQuoteWorkspace = (html, clearCache, recordHistory = true) => {
    const current = document.querySelector('[data-quote-workspace]');
    const parsed = new DOMParser().parseFromString(html, 'text/html');
    const incoming = parsed.querySelector('[data-quote-workspace]');

    if (!(current instanceof HTMLElement) || !(incoming instanceof HTMLElement)) {
        window.location.reload();

        return;
    }

    if (clearCache) {
        quoteFragments.clear();
    }

    document.querySelectorAll('.content > .alert').forEach((alert) => alert.remove());
    current.replaceWith(incoming);
    incoming.querySelectorAll('[data-searchable]').forEach((select) => enhanceQuoteSelect(select));
    enhanceQuoteWorkspace(incoming);
    wireAddressLookups(incoming);
    syncConditionalFields();
    syncMileage();
    syncCountryChoices(incoming);
    syncCodeShortcuts(incoming);
    paintQuoteFields(incoming);

    const url = incoming.dataset.quoteUrl;

    if (url) {
        quoteFragments.set(url, incoming.outerHTML);

        if (recordHistory) {
            window.history.pushState({}, '', url);
        }
    }

    const confirmation = incoming.querySelector('[role="status"]');
    confirmation?.focus?.();
    confirmation?.scrollIntoView?.({ block: 'nearest' });
};

document.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('[data-quote-nav]') : null;
    const workspace = document.querySelector('[data-quote-workspace]');

    if (!(link instanceof HTMLAnchorElement) || !(workspace instanceof HTMLElement) || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
        return;
    }

    if (quoteDirty && !window.confirm('Leave this section without saving the latest changes?')) {
        event.preventDefault();

        return;
    }

    event.preventDefault();
    const url = link.href;

    if (quoteFragments.has(url)) {
        replaceQuoteWorkspace(quoteFragments.get(url), false);

        return;
    }

    workspace.setAttribute('aria-busy', 'true');
    const requestId = ++quoteNavRequest;
    fetch(url, { headers: { Accept: 'text/html', 'X-Eolas-Fragment': 'quote' } })
        .then((response) => (response.ok ? response.text() : Promise.reject()))
        .then((html) => {
            if (requestId === quoteNavRequest) {
                replaceQuoteWorkspace(html, false);
            }
        })
        .catch(() => {
            if (requestId === quoteNavRequest) {
                window.location.assign(url);
            }
        });
});

window.addEventListener('popstate', () => {
    if (!document.querySelector('[data-quote-workspace]')) {
        return;
    }

    const url = window.location.href;

    if (quoteFragments.has(url)) {
        replaceQuoteWorkspace(quoteFragments.get(url), false, false);

        return;
    }

    const requestId = ++quoteNavRequest;
    fetch(url, { headers: { Accept: 'text/html', 'X-Eolas-Fragment': 'quote' } })
        .then((response) => (response.ok ? response.text() : Promise.reject()))
        .then((html) => {
            if (requestId === quoteNavRequest) {
                replaceQuoteWorkspace(html, false, false);
            }
        })
        .catch(() => window.location.reload());
});

const initialWorkspace = document.querySelector('[data-quote-workspace]');

if (initialWorkspace instanceof HTMLElement && initialWorkspace.dataset.quoteUrl) {
    quoteFragments.set(initialWorkspace.dataset.quoteUrl, initialWorkspace.outerHTML);
}

document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-vehicle-confirm]') : null;

    if (!(button instanceof HTMLButtonElement)) {
        return;
    }

    const entry = vehicleMeta('vehicle_entry');
    const source = vehicleMeta('vehicle_details_source');
    const snapshot = vehicleMeta('vehicle_lookup_snapshot');
    let vehicle = {};

    if (snapshot instanceof HTMLInputElement && snapshot.value !== '') {
        try {
            vehicle = JSON.parse(snapshot.value);
        } catch {
            vehicle = {};
        }
    }

    const unmatched = fillVehicle(vehicle);
    reportVehicleMatches(unmatched);

    if (entry instanceof HTMLInputElement) {
        entry.value = 'lookup';
    }

    if (source instanceof HTMLInputElement) {
        source.value = 'lookup';
    }

    if (document.querySelector('[data-questionnaire]')) {
        document.dispatchEvent(new CustomEvent('eolas:vehicle-confirmed'));

        return;
    }

    button.hidden = true;
    const card = button.closest('[data-vehicle-card]');

    if (card instanceof HTMLElement) {
        card.dataset.vehicleState = 'confirmed';
    }

    button.parentElement?.querySelector('[data-vehicle-reject]')?.setAttribute('hidden', '');
    button.parentElement?.querySelector('[data-vehicle-change]')?.removeAttribute('hidden');

    showVehicleDetails(true);
    const form = button.closest('form');
    const save = form?.querySelector('button[name="intent"][value="save"]');

    if (form instanceof HTMLFormElement && save instanceof HTMLButtonElement) {
        form.requestSubmit(save);
    }
});

document.addEventListener('click', (event) => {
    const change = event.target instanceof Element ? event.target.closest('[data-vehicle-change]') : null;

    if (!(change instanceof HTMLButtonElement)) {
        return;
    }

    invalidateVehicleConfirmation('Search the registration again before confirming another vehicle.');
    const registration = document.querySelector('[data-lookup-registration]');

    if (registration instanceof HTMLInputElement) {
        registration.focus();
    }
});

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-vehicle-reject]')) {
        return;
    }

    fillVehicle({});
    const card = document.querySelector('[data-vehicle-card]');
    const source = vehicleMeta('vehicle_details_source');
    const entry = vehicleMeta('vehicle_entry');
    const snapshot = vehicleMeta('vehicle_lookup_snapshot');

    if (snapshot instanceof HTMLInputElement) {
        snapshot.value = '';
    }

    if (card instanceof HTMLElement) {
        card.hidden = true;
    }

    if (entry instanceof HTMLInputElement) {
        entry.value = 'manual';
    }

    if (source instanceof HTMLInputElement) {
        source.value = 'manual';
    }

    if (document.querySelector('[data-questionnaire]')) {
        document.dispatchEvent(new CustomEvent('eolas:vehicle-manual'));

        return;
    }

    showVehicleDetails(true);
});

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-vehicle-manual]')) {
        return;
    }

    const registration = document.querySelector('[data-lookup-registration]');
    const card = document.querySelector('[data-vehicle-card]');
    const entry = vehicleMeta('vehicle_entry');
    const source = vehicleMeta('vehicle_details_source');

    if (registration instanceof HTMLInputElement) {
        registration.value = '';
    }

    if (source instanceof HTMLInputElement && (source.value === 'lookup' || source.value === 'corrected')) {
        fillVehicle({});
        const snapshot = vehicleMeta('vehicle_lookup_snapshot');

        if (snapshot instanceof HTMLInputElement) {
            snapshot.value = '';
        }
    }

    if (card instanceof HTMLElement) {
        card.hidden = true;
    }

    if (entry instanceof HTMLInputElement) {
        entry.value = 'manual';
    }

    if (source instanceof HTMLInputElement) {
        source.value = 'manual';
    }

    if (document.querySelector('[data-questionnaire]')) {
        document.dispatchEvent(new CustomEvent('eolas:vehicle-manual'));

        return;
    }

    showVehicleDetails(true);
});

document.querySelector('[data-vehicle-details]')?.addEventListener('input', (event) => {
    const source = vehicleMeta('vehicle_details_source');

    if (!(event.target instanceof HTMLInputElement) || !(source instanceof HTMLInputElement) || source.value !== 'lookup') {
        return;
    }

    const fieldName = event.target.name.replace(/^risk\[(.+)\]$/, '$1');

    if (vehicleFields.includes(fieldName)) {
        source.value = 'corrected';
    }
});

function wireAddressLookups(scope = document) {
scope.querySelectorAll('[data-address-lookup]').forEach((lookup) => {
    if (!(lookup instanceof HTMLElement) || lookup.dataset.addressReady === '1') {
        return;
    }

    lookup.dataset.addressReady = '1';

    const status = lookup.querySelector('[data-address-status]');
    const results = lookup.querySelector('[data-address-results]');
    const select = lookup.querySelector('[data-address-select]');
    const find = lookup.querySelector('[data-address-find]');
    const form = lookup.closest('form');

    const field = (name) => form?.querySelector(`[name="${name}"]`);

    const addressRows = () => form?.querySelectorAll('[data-address-field]') ?? [];

    const setAddressOpen = (open) => {
        addressRows().forEach((row) => {
            if (!(row instanceof HTMLElement)) {
                return;
            }

            row.hidden = !open;
            row.querySelectorAll('input, select, textarea').forEach((input) => {
                if (input instanceof HTMLInputElement || input instanceof HTMLSelectElement || input instanceof HTMLTextAreaElement) {
                    input.disabled = !open;
                }
            });
        });
    };

    const addressStartedOpen = [...addressRows()].some((row) => row instanceof HTMLElement && !row.hidden);
    setAddressOpen(addressStartedOpen);

    lookup.querySelector('[data-address-manual]')?.addEventListener('click', () => {
        setAddressOpen(true);
        if (status) {
            status.textContent = 'Enter the address below.';
        }
    });

    find?.addEventListener('click', async () => {
        const postcode = field(lookup.dataset.postcodeField ?? '');

        if (!(postcode instanceof HTMLInputElement) || !(select instanceof HTMLSelectElement) || !(results instanceof HTMLElement) || !status) {
            return;
        }

        status.textContent = 'Finding addresses.';
        find.setAttribute('aria-busy', 'true');
        find.classList.add('is-loading');
        if (find instanceof HTMLButtonElement) {
            find.disabled = true;
        }
        const waitTimer = window.setTimeout(() => quoteWait(true, 'Finding addresses'), 200);
        let payload = {};

        try {
        const response = await fetch(lookup.dataset.suggestUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': token ?? '',
            },
            body: JSON.stringify({ postcode: postcode.value }),
        });
        payload = await response.json();
        } catch {
            payload = { message: 'Address lookup could not be reached. Enter the address manually.' };
        }

        window.clearTimeout(waitTimer);
        quoteWait(false);
        find.removeAttribute('aria-busy');
        find.classList.remove('is-loading');
        if (find instanceof HTMLButtonElement) {
            find.disabled = false;
        }
        status.textContent = payload.message ?? 'Address lookup finished.';
        select.replaceChildren(new Option('Select an address', ''));
        (payload.suggestions ?? []).forEach((suggestion) => {
            select.add(new Option(suggestion.address, suggestion.id));
        });
        results.hidden = (payload.suggestions ?? []).length === 0;
        enhanceQuoteSelect(select);

        if ((payload.suggestions ?? []).length === 0 && status) {
            status.textContent = payload.message ?? 'No addresses were found. Enter the address manually.';
        }
    });

    select?.addEventListener('change', async () => {
        if (!(select instanceof HTMLSelectElement) || select.value === '' || !status) {
            return;
        }

        status.textContent = 'Retrieving the address.';
        const response = await fetch(lookup.dataset.retrieveUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': token ?? '',
            },
            body: JSON.stringify({ id: select.value }),
        });
        const payload = await response.json();
        status.textContent = payload.message ?? 'Address lookup finished.';

        if (!payload.address) {
            return;
        }

        const values = {
            [lookup.dataset.line1Field ?? '']: payload.address.line_1,
            [lookup.dataset.line2Field ?? '']: payload.address.line_2,
            [lookup.dataset.townField ?? '']: payload.address.town,
            [lookup.dataset.postcodeField ?? '']: payload.address.postcode,
        };

        setAddressOpen(true);

        Object.entries(values).forEach(([name, value]) => {
            const input = field(name);

            if (input instanceof HTMLInputElement && value) {
                input.value = String(value);
            }
        });
    });
});
}

wireAddressLookups();

document.querySelectorAll('[data-payment-frequency]').forEach((input) => {
    input.addEventListener('change', () => {
        const monthly = document.querySelector('[name="frequency"]:checked')?.value === 'monthly';
        document.querySelectorAll('[data-dd-script]').forEach((script) => {
            if (script instanceof HTMLElement) {
                script.hidden = !monthly;
            }
        });
    });
});

document.querySelector('[data-premium-select]')?.addEventListener('change', (event) => {
    const select = event.currentTarget;

    if (!(select instanceof HTMLSelectElement)) {
        return;
    }

    const option = select.selectedOptions[0];
    const write = (selector, value) => {
        const node = document.querySelector(selector);

        if (node) {
            node.textContent = value ?? '';
        }
    };

    write('[data-pay-annual]', option?.dataset.annual);
    write('[data-pay-monthly]', `${option?.dataset.deposit ?? ''} deposit, then ${option?.dataset.count ?? ''} payments of ${option?.dataset.instalment ?? ''}`);
    write('[data-pay-fee]', option?.dataset.fee);
    write('[data-pay-extra]', option?.dataset.extra);
    write('[data-pay-total]', option?.dataset.total);
});

document.querySelectorAll('[data-desk]').forEach((desk) => {
    const buttons = [...desk.querySelectorAll('[data-desk-open]')];
    const panels = [...desk.querySelectorAll('[data-desk-panel]')];
    const form = desk.parentElement;
    const part = form?.querySelector('[data-desk-part]');
    const save = form?.querySelector('[data-desk-save]');
    const note = form?.querySelector('[data-desk-save-note]');
    const storageKey = desk.dataset.deskQuote ? `eolas.desk.checked.${desk.dataset.deskQuote}` : '';

    const show = (key) => {
        buttons.forEach((button) => {
            const current = button.dataset.deskOpen === key;
            button.classList.toggle('is-current', current);
            button.setAttribute('aria-current', current ? 'true' : 'false');
        });
        panels.forEach((panel) => {
            panel.hidden = panel.dataset.deskPanel !== key;
        });

        if (part instanceof HTMLInputElement) {
            part.value = key;
        }
    };

    const setChecked = (key, on) => {
        const button = buttons.find((item) => item.dataset.deskOpen === key);

        if (!(button instanceof HTMLButtonElement) || button.hidden) {
            return;
        }

        button.classList.toggle('is-checked', on);
        const tick = button.querySelector('[data-desk-tick]');

        if (tick instanceof HTMLElement) {
            tick.hidden = !on;
        }

        const confirm = desk.querySelector(`[data-desk-confirm="${CSS.escape(key)}"]`);

        if (confirm instanceof HTMLButtonElement) {
            confirm.classList.toggle('is-done', on);
            confirm.setAttribute('aria-pressed', on ? 'true' : 'false');
            confirm.textContent = on ? 'Checked' : 'All correct';
        }
    };

    const visibleButtons = () => buttons.filter((button) => !button.hidden);

    const ready = () => {
        const required = visibleButtons();

        return required.length > 0 && required.every((button) => button.classList.contains('is-checked'));
    };

    const writeChecked = () => {
        if (storageKey === '') {
            return;
        }

        const keys = visibleButtons()
            .filter((button) => button.classList.contains('is-checked'))
            .map((button) => button.dataset.deskOpen);

        sessionStorage.setItem(storageKey, JSON.stringify(keys));
    };

    const refreshSave = () => {
        const open = ready();

        if (save instanceof HTMLButtonElement) {
            save.hidden = !open;
            save.disabled = !open;
        }

        if (note instanceof HTMLElement) {
            note.hidden = open;
        }

        writeChecked();
    };

    buttons.forEach((button) => {
        button.addEventListener('click', () => {
            if (!button.hidden) {
                show(button.dataset.deskOpen ?? '');
            }
        });
    });

    desk.querySelectorAll('[data-desk-confirm]').forEach((confirm) => {
        confirm.addEventListener('click', () => {
            const key = confirm.dataset.deskConfirm ?? '';
            setChecked(key, true);
            refreshSave();
            const next = visibleButtons().find((button) => !button.classList.contains('is-checked'));

            if (next instanceof HTMLButtonElement) {
                show(next.dataset.deskOpen ?? '');
            }
        });
    });

    panels.forEach((panel) => {
        panel.addEventListener('input', () => {
            setChecked(panel.dataset.deskPanel ?? '', false);
            refreshSave();
        });
    });

    const convictionButton = desk.querySelector('[data-desk-open="convictions"]');
    const syncConvictions = () => {
        const yes = desk.querySelector('[name="answers[convictions]"]:checked')?.value === 'yes';

        if (convictionButton instanceof HTMLButtonElement) {
            convictionButton.hidden = !yes;

            if (!yes) {
                convictionButton.classList.remove('is-checked');
                const tick = convictionButton.querySelector('[data-desk-tick]');

                if (tick instanceof HTMLElement) {
                    tick.hidden = true;
                }
            }
        }

        if (!yes && part instanceof HTMLInputElement && part.value === 'convictions') {
            show('history');
        }

        refreshSave();
    };

    desk.querySelectorAll('[name="answers[convictions]"]').forEach((input) => {
        input.addEventListener('change', syncConvictions);
    });

    if (storageKey !== '') {
        try {
            const stored = JSON.parse(sessionStorage.getItem(storageKey) || '[]');

            if (Array.isArray(stored)) {
                stored.forEach((key) => {
                    if (typeof key === 'string') {
                        setChecked(key, true);
                    }
                });
            }
        } catch {
            sessionStorage.removeItem(storageKey);
        }
    }

    refreshSave();

    form?.addEventListener('submit', (event) => {
        if (!ready()) {
            event.preventDefault();

            return;
        }

        if (storageKey !== '') {
            sessionStorage.removeItem(storageKey);
        }
    });
});

document.querySelectorAll('[data-result-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const reason = document.getElementById(button.getAttribute('aria-controls') ?? '');

        if (!(reason instanceof HTMLElement)) {
            return;
        }

        reason.hidden = !reason.hidden;
        button.setAttribute('aria-expanded', reason.hidden ? 'false' : 'true');
    });
});

const deviceNotice = sessionStorage.getItem('eolas.quote.notice');
const deviceNoticeSlot = document.querySelector('[data-device-notice]');

if (deviceNotice && deviceNoticeSlot) {
    deviceNoticeSlot.hidden = false;
    deviceNoticeSlot.textContent = deviceNotice;
    sessionStorage.removeItem('eolas.quote.notice');
}

document.querySelector('[data-save-exit]')?.addEventListener('click', (event) => {
    const button = event.currentTarget;

    if (!(button instanceof HTMLButtonElement)) {
        return;
    }

    const saved = window.eolasPersistTaxi?.() === true;

    if (saved) {
        sessionStorage.setItem('eolas.quote.notice', 'Your taxi answers are saved on this device. Open Taxi Insurance to continue.');
    }

    window.location.assign(button.dataset.exitUrl ?? '/');
});

document.querySelector('.quote-top .brand-lockup')?.addEventListener('click', () => {
    window.eolasPersistTaxi?.();
});

(() => {
    const form = document.querySelector('[data-questionnaire]');

    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    const identity = ['make', 'model', 'year', 'engine_size', 'fuel', 'transmission'];
    const trailing = ['estimated_value', 'seats', 'imported', 'right_hand_drive'];
    const storageKey = 'eolas.quote.taxi.vehicle';
    let path = 'unknown';
    let ready = false;

    const named = (name) => form.querySelectorAll(`[name="${name}"]`);

    const valueOf = (name) => {
        const checked = form.querySelector(`[name="${name}"]:checked`);

        if (checked instanceof HTMLInputElement) {
            return checked.value.trim();
        }

        const input = form.querySelector(`[name="${name}"]`);

        if (input instanceof HTMLInputElement && input.type !== 'radio' && input.type !== 'hidden') {
            return input.value.trim();
        }

        if (input instanceof HTMLInputElement && input.type === 'hidden') {
            return input.value.trim();
        }

        return '';
    };

    const setValue = (name, value) => {
        const fields = named(name);

        fields.forEach((input) => {
            if (input instanceof HTMLInputElement && input.type === 'radio') {
                input.checked = input.value === value;
            } else if (input instanceof HTMLInputElement) {
                input.value = value;
            }
        });
    };

    const hasError = (name) => form.querySelector(`#error-${name}`) instanceof HTMLElement;

    const applicable = () => {
        if (path === 'unknown') {
            return ['registration'];
        }

        const questions = ['registration'];

        if (path === 'lookup') {
            questions.push('confirm');
            identity.forEach((name) => {
                if (valueOf(name) === '' || hasError(name)) {
                    questions.push(name);
                }
            });
        } else {
            identity.forEach((name) => questions.push(name));
        }

        trailing.forEach((name) => questions.push(name));

        return questions;
    };

    const screens = () => [...form.querySelectorAll('[data-question]')];

    const currentId = () => screens().find((screen) => !screen.hidden)?.dataset.question ?? 'registration';

    const persist = () => {
        if (!ready) {
            return false;
        }

        const values = {};

        form.querySelectorAll('input[name]').forEach((input) => {
            if (!(input instanceof HTMLInputElement) || input.name === 'company_website' || input.name === '_token') {
                return;
            }

            if (input.type === 'radio' && !input.checked) {
                return;
            }

            values[input.name] = input.value;
        });

        sessionStorage.setItem(storageKey, JSON.stringify({ path, question: currentId(), values }));
        const saved = document.querySelector('[data-ask-saved]');

        if (saved instanceof HTMLElement && Object.values(values).some((value) => value !== '')) {
            saved.hidden = false;
        }

        return Object.values(values).some((value) => value !== '');
    };

    const updateSummary = () => {
        const summary = document.querySelector('[data-ask-summary]');
        const list = document.querySelector('[data-ask-summary-list]');

        if (!(summary instanceof HTMLElement) || !(list instanceof HTMLElement)) {
            return;
        }

        const rows = [];
        const registration = valueOf('registration');
        const vehicle = [valueOf('make'), valueOf('model')].filter(Boolean).join(' ');
        const worth = valueOf('estimated_value');

        if (registration !== '') {
            rows.push(['Registration', registration.toUpperCase(), 'registration']);
        }

        if (vehicle !== '') {
            rows.push(['Vehicle', vehicle, 'make']);
        }

        if (worth !== '') {
            rows.push(['Value', `£${worth}`, 'estimated_value']);
        }

        list.replaceChildren();
        const empty = summary.querySelector('[data-ask-summary-empty]');

        if (empty instanceof HTMLElement) {
            empty.hidden = rows.length > 0;
        }

        rows.forEach(([label, value, question]) => {
            const row = document.createElement('div');
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            const edit = document.createElement('button');
            term.textContent = label;
            description.textContent = value;
            edit.type = 'button';
            edit.textContent = 'Edit';
            edit.dataset.askGoto = question;
            description.append(edit);
            row.append(term, description);
            list.append(row);
        });

        summary.hidden = false;

        const details = summary.querySelector('details');

        if (details instanceof HTMLDetailsElement) {
            details.open = window.matchMedia('(min-width: 801px)').matches;
        }
    };

    window.addEventListener('resize', () => {
        const details = document.querySelector('[data-ask-summary] details');

        if (details instanceof HTMLDetailsElement) {
            details.open = window.matchMedia('(min-width: 801px)').matches;
        }
    });

    const show = (id, focus = false) => {
        const questions = applicable();
        const target = questions.includes(id) ? id : questions[0];

        screens().forEach((screen) => {
            screen.hidden = screen.dataset.question !== target;
        });

        const index = Math.max(questions.indexOf(target), 0);
        const known = path !== 'unknown';
        const progress = document.querySelector('[data-ask-progress]');
        const sectionName = progress?.dataset.sectionName ?? 'Your vehicle';
        const position = document.querySelector('[data-ask-position]');

        if (position) {
            position.textContent = known
                ? `${sectionName} — Question ${index + 1} of ${questions.length}`
                : `${sectionName} — Question ${index + 1}`;
        }

        if (progress instanceof HTMLElement) {
            progress.dataset.pathKnown = known ? '1' : '0';
        }

        const fill = document.querySelector('[data-ask-current-fill]');

        if (fill instanceof HTMLElement) {
            fill.style.width = known ? `${Math.round(((index + 1) / questions.length) * 100)}%` : '12%';
        }

        const remaining = document.querySelector('[data-ask-remaining]');

        if (remaining) {
            if (!known) {
                remaining.textContent = '';
            } else {
                const left = questions.length - (index + 1);
                remaining.textContent = left === 0
                    ? 'Last question in this section'
                    : `${left} ${left === 1 ? 'question' : 'questions'} left in this section`;
            }
        }

        const back = form.querySelector('[data-ask-back]');

        if (back instanceof HTMLButtonElement) {
            back.hidden = index <= 0;
        }

        updateSummary();
        persist();

        if (focus) {
            const heading = screens().find((screen) => !screen.hidden)?.querySelector('h1');

            if (heading instanceof HTMLElement) {
                heading.focus();
            }
        }
    };

    const restore = () => {
        const raw = sessionStorage.getItem(storageKey);

        if (!raw || form.dataset.resume === '1') {
            path = valueOf('vehicle_entry') === 'lookup' ? 'lookup' : (valueOf('vehicle_entry') === 'manual' ? 'manual' : 'unknown');

            return valueOf('vehicle_entry') === '' ? 'registration' : currentId();
        }

        try {
            const saved = JSON.parse(raw);

            if (saved && typeof saved.values === 'object' && saved.values) {
                Object.entries(saved.values).forEach(([name, value]) => {
                    if (typeof value === 'string') {
                        setValue(name, value);
                    }
                });
            }

            path = saved?.path === 'lookup' || saved?.path === 'manual' ? saved.path : 'unknown';

            return typeof saved?.question === 'string' ? saved.question : 'registration';
        } catch {
            return 'registration';
        }
    };

    form.querySelector('[data-ask-continue]')?.addEventListener('click', (event) => {
        const id = currentId();
        const questions = applicable();
        const index = questions.indexOf(id);

        if (id === 'registration') {
            event.preventDefault();

            if (valueOf('registration') === '') {
                document.querySelector('[data-vehicle-manual]')?.dispatchEvent(new Event('click', { bubbles: true }));

                return;
            }

            document.querySelector('[data-vehicle-search]')?.dispatchEvent(new Event('click', { bubbles: true }));

            return;
        }

        if (id === 'confirm' && valueOf('vehicle_entry') !== 'lookup') {
            event.preventDefault();
            const status = document.querySelector('[data-vehicle-lookup-status]');

            if (status) {
                status.textContent = 'Choose whether this is your taxi.';
            }

            return;
        }

        if (index > -1 && index < questions.length - 1) {
            event.preventDefault();
            show(questions[index + 1], true);
        }
    });

    form.querySelector('[data-ask-back]')?.addEventListener('click', () => {
        const questions = applicable();
        const index = questions.indexOf(currentId());

        if (index > 0) {
            show(questions[index - 1], true);
        }
    });

    document.querySelector('[data-ask-summary]')?.addEventListener('click', (event) => {
        const target = event.target;

        if (!(target instanceof HTMLElement)) {
            return;
        }

        const question = target.closest('[data-ask-goto]')?.dataset.askGoto;

        if (question) {
            show(question, true);
        }
    });

    form.addEventListener('input', () => {
        updateSummary();
        persist();
    });

    const registration = form.querySelector('[data-lookup-registration]');

    registration?.addEventListener('input', () => {
        const source = form.querySelector('[data-vehicle-meta="vehicle_details_source"]');

        if (!(source instanceof HTMLInputElement) || (source.value !== 'lookup' && source.value !== 'corrected')) {
            return;
        }

        fillVehicle({});
        source.value = '';
        const entry = form.querySelector('[data-vehicle-meta="vehicle_entry"]');
        const snapshot = form.querySelector('[data-vehicle-meta="vehicle_lookup_snapshot"]');

        if (entry instanceof HTMLInputElement) {
            entry.value = '';
        }

        if (snapshot instanceof HTMLInputElement) {
            snapshot.value = '';
        }

        path = 'unknown';
        const card = document.querySelector('[data-vehicle-card]');

        if (card instanceof HTMLElement) {
            card.hidden = true;
        }
    });

    document.addEventListener('eolas:vehicle-found', () => {
        path = 'lookup';
        show('confirm', true);
    });

    document.addEventListener('eolas:vehicle-confirmed', () => {
        path = 'lookup';
        const questions = applicable();
        const next = questions[questions.indexOf('confirm') + 1] ?? questions.at(-1) ?? 'estimated_value';
        show(next, true);
    });

    document.addEventListener('eolas:vehicle-manual', () => {
        path = 'manual';
        show('make', true);
    });

    window.eolasPersistTaxi = persist;

    const error = form.querySelector('.field-error');
    const savedQuestion = restore();
    ready = true;

    if (error) {
        const screen = error.closest('[data-question]');
        const question = screen?.dataset.question;

        if (question && identity.includes(question) && path === 'unknown') {
            path = 'manual';
        }

        show(question || 'registration');

        return;
    }

    if (form.dataset.resume === '1' && valueOf('vehicle_entry') !== '') {
        const gap = applicable().find((question) => question !== 'registration' && question !== 'confirm' && valueOf(question) === '');
        show(gap ?? applicable().at(-1) ?? 'registration');

        return;
    }

    show(savedQuestion);
})();

const enhanceQuoteSelect = (select) => {
    if (!(select instanceof HTMLSelectElement)) {
        return;
    }

    if (select.dataset.combo === '1') {
        const existing = select.parentElement?.querySelector('.combo-input');

        if (existing instanceof HTMLInputElement && select.value === '') {
            existing.value = '';
        }

        return;
    }

    const choices = [...select.options].filter((option) => option.value !== '').length;

    if (choices < 1) {
        return;
    }

    select.dataset.combo = '1';
    select.classList.add('combo-native');
    const wrap = document.createElement('div');
    const input = document.createElement('input');
    const list = document.createElement('ul');
    const label = select.labels?.[0]?.textContent?.trim() || 'options';
    wrap.className = 'combo';
    input.type = 'text';
    input.className = 'combo-input';
    input.autocomplete = 'off';
    input.placeholder = 'Search and select';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-label', `Search ${label}`);
    list.className = 'combo-list';
    list.hidden = true;
    list.setAttribute('role', 'listbox');
    select.before(wrap);
    wrap.append(input, list, select);

    const selectedText = () => {
        const selected = select.selectedOptions[0];

        return selected && selected.value !== '' ? selected.text : '';
    };

    const choose = (value, text) => {
        select.value = value;
        input.value = text;
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        select.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const render = (query) => {
        const needle = query.trim().toLowerCase();
        list.replaceChildren();
        [...select.options].forEach((option) => {
            const haystack = `${option.text} ${option.dataset.search ?? ''}`.toLowerCase();
            const alwaysVisible = option.dataset.always === '1';

            if (option.value === '' || (needle !== '' && !alwaysVisible && !haystack.includes(needle))) {
                return;
            }

            const item = document.createElement('li');
            item.setAttribute('role', 'option');
            item.textContent = option.text;
            item.dataset.value = option.value;

            if (option.value === select.value) {
                item.setAttribute('aria-selected', 'true');
            }

            item.addEventListener('mousedown', (event) => {
                event.preventDefault();
                choose(option.value, option.text);
            });
            list.append(item);
        });
        list.hidden = list.children.length === 0;
        input.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
    };

    input.value = selectedText();
    input.addEventListener('focus', () => render(''));
    input.addEventListener('input', () => {
        select.value = '';
        render(input.value);
    });
    input.addEventListener('keydown', (event) => {
        const items = [...list.querySelectorAll('li')];
        let index = items.findIndex((item) => item.classList.contains('is-active'));

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            index = event.key === 'ArrowDown' ? Math.min(items.length - 1, index + 1) : Math.max(0, index - 1);
            items.forEach((item) => item.classList.remove('is-active'));
            items[index]?.classList.add('is-active');
            items[index]?.scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter' && items[Math.max(index, 0)]) {
            event.preventDefault();
            const item = items[Math.max(index, 0)];
            choose(item.dataset.value ?? '', item.textContent ?? '');
        } else if (event.key === 'Escape') {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
        }
    });
    input.addEventListener('blur', () => {
        window.setTimeout(() => {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            const match = [...select.options].find((option) => option.value !== '' && option.text.toLowerCase() === input.value.trim().toLowerCase());

            if (match) {
                const changed = select.value !== match.value;
                select.value = match.value;
                input.value = match.text;

                if (changed) {
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                }
            } else {
                input.value = selectedText();
            }
        }, 150);
    });
};

const enhanceQuoteDate = (input) => {
    if (!(input instanceof HTMLInputElement) || input.dataset.dateReady === '1' || input.type !== 'date') {
        return;
    }

    input.dataset.dateReady = '1';
    input.tabIndex = -1;
    input.classList.add('date-native');
    input.setAttribute('aria-hidden', 'true');

    const wrap = document.createElement('div');
    const text = document.createElement('input');
    const calendar = document.createElement('button');
    const popover = document.createElement('div');
    const hint = document.createElement('p');
    wrap.className = 'date-field';
    text.type = 'text';
    text.className = 'date-text';
    text.placeholder = 'DD/MM/YYYY';
    text.autocomplete = 'off';
    text.spellcheck = false;
    text.inputMode = 'numeric';
    calendar.type = 'button';
    calendar.className = 'date-calendar';
    calendar.setAttribute('aria-haspopup', 'dialog');
    calendar.setAttribute('aria-label', 'Open calendar');
    calendar.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><rect x="3.5" y="4.5" width="17" height="16" rx="2"/><path d="M3.5 9h17M8 3v3M16 3v3"/></svg>';
    popover.className = 'date-pop';
    popover.hidden = true;
    popover.setAttribute('role', 'dialog');
    popover.setAttribute('aria-label', 'Choose a date');
    hint.className = 'date-hint';
    hint.hidden = true;
    hint.textContent = 'Enter the date as DD/MM/YYYY.';

    const labelledBy = input.labels?.[0] ?? null;

    if (input.id) {
        text.id = `${input.id}-entry`;

        if (labelledBy) {
            labelledBy.htmlFor = text.id;
        }
    }

    const existingLabel = input.getAttribute('aria-label');

    if (existingLabel) {
        text.setAttribute('aria-label', existingLabel);
    } else if (!labelledBy) {
        text.setAttribute('aria-label', 'Date');
    }

    if (input.disabled) {
        text.disabled = true;
        calendar.disabled = true;
    }

    input.before(wrap);
    wrap.append(text, calendar, popover, input);
    wrap.after(hint);
    popover.addEventListener('click', (event) => event.stopPropagation());

    const iso = (date) => {
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');

        return `${date.getFullYear()}-${month}-${day}`;
    };

    const display = (date) => {
        const day = String(date.getDate()).padStart(2, '0');
        const month = String(date.getMonth() + 1).padStart(2, '0');

        return `${day}/${month}/${date.getFullYear()}`;
    };

    const withinRange = (date) => {
        const value = iso(date);

        return (input.min === '' || value >= input.min) && (input.max === '' || value <= input.max);
    };

    const fromParts = (day, month, year) => {
        if (month < 1 || month > 12 || day < 1 || day > 31 || year < 1900 || year > 2100) {
            return null;
        }

        const date = new Date(year, month - 1, day);

        if (date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day || !withinRange(date)) {
            return null;
        }

        return date;
    };

    const expandYear = (year) => {
        if (year >= 100) {
            return year;
        }

        const pivot = new Date().getFullYear() % 100;

        return year + (year > pivot ? 1900 : 2000);
    };

    const parseIso = (value) => {
        const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

        return match ? fromParts(Number(match[3]), Number(match[2]), Number(match[1])) : null;
    };

    const parseTyped = (value) => {
        const trimmed = value.trim();
        const separated = /^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})$/.exec(trimmed);
        const isoValue = /^(\d{4})-(\d{2})-(\d{2})$/.exec(trimmed);

        if (isoValue) {
            return fromParts(Number(isoValue[3]), Number(isoValue[2]), Number(isoValue[1]));
        }

        if (separated) {
            return fromParts(Number(separated[1]), Number(separated[2]), expandYear(Number(separated[3])));
        }

        if (/^\d{8}$/.test(trimmed)) {
            return fromParts(Number(trimmed.slice(0, 2)), Number(trimmed.slice(2, 4)), Number(trimmed.slice(4)));
        }

        if (/^\d{6}$/.test(trimmed)) {
            return fromParts(Number(trimmed.slice(0, 2)), Number(trimmed.slice(2, 4)), expandYear(Number(trimmed.slice(4))));
        }

        return null;
    };

    const write = (date) => {
        const next = date ? iso(date) : '';

        if (input.value === next) {
            return;
        }

        input.value = next;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    };

    let view = parseIso(input.value) ?? new Date();
    view = new Date(view.getFullYear(), view.getMonth(), 1);

    const paint = () => {
        const selected = parseIso(input.value) ?? parseTyped(text.value);
        popover.replaceChildren();
        const head = document.createElement('div');
        const previous = document.createElement('button');
        const next = document.createElement('button');
        const month = document.createElement('select');
        const year = document.createElement('select');
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        head.className = 'date-pop-head';
        previous.type = 'button';
        next.type = 'button';
        previous.textContent = '‹';
        next.textContent = '›';
        previous.setAttribute('aria-label', 'Previous month');
        next.setAttribute('aria-label', 'Next month');
        month.className = 'date-month';
        year.className = 'date-year';
        month.setAttribute('aria-label', 'Month');
        year.setAttribute('aria-label', 'Year');
        months.forEach((name, index) => {
            const option = document.createElement('option');
            option.value = String(index);
            option.textContent = name;
            option.selected = index === view.getMonth();
            month.append(option);
        });
        const firstYear = input.min ? Number(input.min.slice(0, 4)) : 1900;
        const lastYear = input.max ? Number(input.max.slice(0, 4)) : new Date().getFullYear() + 5;

        for (let value = lastYear; value >= firstYear; value -= 1) {
            const option = document.createElement('option');
            option.value = String(value);
            option.textContent = String(value);
            option.selected = value === view.getFullYear();
            year.append(option);
        }

        head.append(previous, month, year, next);
        const grid = document.createElement('div');
        grid.className = 'date-pop-grid';
        ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].forEach((day) => {
            const name = document.createElement('span');
            name.textContent = day;
            grid.append(name);
        });
        const offset = (new Date(view.getFullYear(), view.getMonth(), 1).getDay() + 6) % 7;

        for (let blank = 0; blank < offset; blank += 1) {
            grid.append(document.createElement('span'));
        }

        const days = new Date(view.getFullYear(), view.getMonth() + 1, 0).getDate();

        for (let day = 1; day <= days; day += 1) {
            const choice = document.createElement('button');
            const date = new Date(view.getFullYear(), view.getMonth(), day);
            choice.type = 'button';
            choice.textContent = String(day);

            if (selected && iso(selected) === iso(date)) {
                choice.className = 'is-selected';
            }

            choice.addEventListener('click', () => {
                text.value = display(date);
                text.classList.remove('is-invalid');
                hint.hidden = true;
                write(date);
                popover.hidden = true;
            });
            grid.append(choice);
        }

        previous.addEventListener('click', () => {
            view = new Date(view.getFullYear(), view.getMonth() - 1, 1);
            paint();
        });
        next.addEventListener('click', () => {
            view = new Date(view.getFullYear(), view.getMonth() + 1, 1);
            paint();
        });
        month.addEventListener('change', () => {
            view = new Date(view.getFullYear(), Number(month.value), 1);
            paint();
        });
        year.addEventListener('change', () => {
            view = new Date(Number(year.value), view.getMonth(), 1);
            paint();
        });
        popover.append(head, grid);
    };

    const open = () => {
        const selected = parseTyped(text.value) ?? parseIso(input.value);

        if (selected) {
            view = new Date(selected.getFullYear(), selected.getMonth(), 1);
        }

        popover.hidden = false;
        paint();
    };

    text.addEventListener('input', () => {
        const atEnd = (text.selectionStart ?? 0) === text.value.length;

        if (atEnd && /^\d{1,8}$/.test(text.value)) {
            const digits = text.value;

            if (digits.length > 4) {
                text.value = `${digits.slice(0, 2)}/${digits.slice(2, 4)}/${digits.slice(4)}`;
            } else if (digits.length > 2) {
                text.value = `${digits.slice(0, 2)}/${digits.slice(2)}`;
            }
        }

        text.classList.remove('is-invalid');
        hint.hidden = true;
        const date = parseTyped(text.value);

        if (date) {
            if (input.value !== iso(date)) {
                input.value = iso(date);
            }

            view = new Date(date.getFullYear(), date.getMonth(), 1);

            if (!popover.hidden) {
                paint();
            }
        } else if (text.value.trim() === '') {
            input.value = '';
        }
    });
    text.addEventListener('blur', () => {
        const raw = text.value.trim();

        if (raw === '') {
            text.value = '';
            text.classList.remove('is-invalid');
            hint.hidden = true;
            write(null);

            return;
        }

        const date = parseTyped(raw);

        if (date) {
            text.value = display(date);
            text.classList.remove('is-invalid');
            hint.hidden = true;
            write(date);

            return;
        }

        text.classList.add('is-invalid');
        hint.hidden = false;
        write(null);
    });
    text.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            const date = parseTyped(text.value);

            if (date) {
                text.value = display(date);
                input.value = iso(date);
            }
        } else if (event.key === 'ArrowDown' && event.altKey) {
            event.preventDefault();
            open();
        }
    });
    calendar.addEventListener('click', () => {
        if (popover.hidden) {
            open();
        } else {
            popover.hidden = true;
        }
    });
    input.addEventListener('focus', () => text.focus());
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            popover.hidden = true;
        }
    });
    document.addEventListener('click', (event) => {
        if (!wrap.contains(event.target)) {
            popover.hidden = true;
        }
    });

    const initial = parseIso(input.value);

    if (initial) {
        text.value = display(initial);
    }
};

const wireQuoteResults = (scope) => {
    const board = scope.querySelector('[data-quote-results]');

    if (!(board instanceof HTMLElement) || board.dataset.resultsReady === 'yes') {
        return;
    }

    board.dataset.resultsReady = 'yes';
    const cards = board.querySelector('[data-results-cards]');
    const table = board.querySelector('[data-results-table]');
    const sort = board.querySelector('[data-results-sort]');
    const filter = board.querySelector('[data-results-filter]');
    const panel = board.querySelector('[data-compare-panel]');
    const grid = board.querySelector('[data-compare-grid]');

    const items = () => [...board.querySelectorAll('[data-result-card], [data-result-row]')];
    const apply = () => {
        const status = filter instanceof HTMLSelectElement ? filter.value : '';
        const cover = board.dataset.coverFilter ?? '';
        const mode = sort instanceof HTMLSelectElement ? sort.value : 'premium';
        items().forEach((item) => {
            const statusHidden = status !== '' && item.dataset.status !== status;
            const coverHidden = cover !== '' && (item.dataset.cover ?? '') !== cover;
            item.hidden = statusHidden || coverHidden;
        });
        const sortValue = (item) => {
            if (mode === 'insurer') {
                return item.dataset.insurer ?? '';
            }
            if (mode === 'status') {
                return item.dataset.status ?? '';
            }
            const raw = mode === 'excess' ? item.dataset.excess : item.dataset.premium;
            const number = Number(raw);
            return Number.isFinite(number) && raw !== '' ? number : Number.MAX_VALUE;
        };
        [cards, table?.querySelector('tbody')].forEach((list) => {
            if (!(list instanceof HTMLElement)) {
                return;
            }
            [...list.children].sort((left, right) => {
                const a = sortValue(left);
                const b = sortValue(right);
                return typeof a === 'number' && typeof b === 'number' ? a - b : String(a).localeCompare(String(b));
            }).forEach((child) => list.append(child));
        });
    };
    sort?.addEventListener('change', apply);
    filter?.addEventListener('change', apply);
    board.querySelectorAll('[data-cover-filter]').forEach((button) => {
        button.addEventListener('click', () => {
            board.dataset.coverFilter = button.dataset.coverFilter ?? '';
            board.querySelectorAll('[data-cover-filter]').forEach((item) => item.classList.toggle('is-active', item === button));
            apply();
        });
    });
    board.querySelectorAll('[data-results-view]').forEach((button) => {
        button.addEventListener('click', () => {
            const view = button.dataset.resultsView;
            if (cards instanceof HTMLElement) {
                cards.hidden = view !== 'cards';
            }
            if (table instanceof HTMLElement) {
                table.hidden = view !== 'table';
            }
            board.querySelectorAll('[data-results-view]').forEach((item) => item.classList.toggle('is-active', item === button));
        });
    });
    const paintCompare = () => {
        if (!(panel instanceof HTMLElement) || !(grid instanceof HTMLElement)) {
            return;
        }
        const chosen = [...board.querySelectorAll('[data-compare]:checked')].slice(0, 3);
        grid.replaceChildren();
        panel.hidden = chosen.length === 0;
        chosen.forEach((input) => {
            const card = input.closest('[data-result-card]');
            if (!(card instanceof HTMLElement)) {
                return;
            }
            const article = document.createElement('article');
            const premium = card.dataset.premium ? `£${Number(card.dataset.premium).toFixed(2)}` : 'Not returned';
            article.innerHTML = `<h3></h3><p></p><p></p><p></p><p></p>`;
            article.children[0].textContent = card.dataset.insurer || 'Insurer';
            article.children[1].textContent = card.dataset.scheme || '';
            article.children[2].textContent = `Annual premium ${premium}`;
            article.children[3].textContent = `Excess ${card.dataset.excess ? `£${Number(card.dataset.excess).toFixed(2)}` : '—'}`;
            article.children[4].textContent = card.dataset.reason || card.dataset.reference || '';
            grid.append(article);
        });
    };
    board.addEventListener('change', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.matches('[data-compare]')) {
            return;
        }
        const checked = [...board.querySelectorAll('[data-compare]:checked')];
        if (checked.length > 3) {
            input.checked = false;
        }
        paintCompare();
    });
};

const syncQuoteDock = (scope) => {
    const workspace = scope instanceof Element && scope.matches('[data-quote-workspace]')
        ? scope
        : document.querySelector('[data-quote-workspace]');
    const dock = workspace?.querySelector('.quote-dock');

    if (!(dock instanceof HTMLElement)) {
        document.documentElement.style.removeProperty('--quote-dock-height');

        return;
    }

    document.documentElement.style.setProperty('--quote-dock-height', `${Math.ceil(dock.getBoundingClientRect().height)}px`);
};

const markQuoteJumps = () => {
    const workspace = document.querySelector('[data-quote-workspace]');

    if (!(workspace instanceof HTMLElement)) {
        return;
    }

    const links = [...workspace.querySelectorAll('.quote-jumps a')];
    const sections = links
        .map((link) => document.getElementById((link.getAttribute('href') ?? '').replace('#', '')))
        .filter((section) => section instanceof HTMLElement);
    const offset = (Number.parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--topbar')) || 60) + 24;
    let current = sections[0] ?? null;

    sections.forEach((section) => {
        if (section.getBoundingClientRect().top <= offset) {
            current = section;
        }
    });

    links.forEach((link) => {
        const active = current instanceof HTMLElement && link.getAttribute('href') === `#${current.id}`;
        link.classList.toggle('is-active', active);

        if (active) {
            link.setAttribute('aria-current', 'location');
        } else {
            link.removeAttribute('aria-current');
        }
    });
};

const wirePlacementTabs = (scope) => {
    scope.querySelectorAll('[data-placement-tabs]').forEach((board) => {
        if (!(board instanceof HTMLElement) || board.dataset.placementReady === '1') {
            return;
        }

        board.dataset.placementReady = '1';

        const show = (name) => {
            board.querySelectorAll('[data-placement-panel]').forEach((panel) => {
                if (!(panel instanceof HTMLElement)) {
                    return;
                }

                const open = panel.dataset.placementPanel === name;
                panel.hidden = ! open;

                const target = panel.dataset.placementSrc
                    ? panel
                    : panel.querySelector('[data-placement-src]');

                if (open && target instanceof HTMLElement && target.dataset.placementSrc && target.dataset.loaded !== '1') {
                    target.dataset.loaded = '1';
                    target.setAttribute('aria-busy', 'true');
                    fetch(target.dataset.placementSrc, { headers: { Accept: 'text/html' } })
                        .then((response) => (response.ok ? response.text() : Promise.reject()))
                        .then((html) => {
                            target.innerHTML = html;
                            wireMarketPickers(target);
                            wireQuoteBoards(target);

                            if (board.dataset.scrollTarget === 'insurer-quotations') {
                                revealInsurerQuotations();
                            }
                        })
                        .catch(() => {
                            target.dataset.loaded = '0';
                            target.textContent = 'This section could not be loaded. Try the tab again.';
                        })
                        .finally(() => {
                            target.removeAttribute('aria-busy');
                        });
                }
            });
            board.querySelectorAll('[data-placement-tab]').forEach((tab) => {
                if (tab instanceof HTMLElement) {
                    tab.setAttribute('aria-selected', tab.dataset.placementTab === name ? 'true' : 'false');
                }
            });
        };

        const revealInsurerQuotations = () => {
            const target = board.querySelector('#insurer-quotations');

            if (! (target instanceof HTMLElement)) {
                return false;
            }

            delete board.dataset.scrollTarget;
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            target.classList.add('is-focused');
            window.setTimeout(() => target.classList.remove('is-focused'), 1600);

            return true;
        };

        board.querySelectorAll('[data-placement-tab]').forEach((tab) => {
            tab.addEventListener('click', () => {
                if (tab instanceof HTMLElement && tab.dataset.placementTab) {
                    show(tab.dataset.placementTab);
                }
            });
        });
        scope.querySelectorAll('a[href="#insurer-quotations"]').forEach((link) => {
            if (link.dataset.quoteJumpReady === '1') {
                return;
            }

            link.dataset.quoteJumpReady = '1';
            link.addEventListener('click', (event) => {
                event.preventDefault();
                board.dataset.scrollTarget = 'insurer-quotations';
                show('quotes');
                revealInsurerQuotations();
            });
        });
        scope.querySelectorAll('a[href="#open-gi-transfer"]').forEach((link) => {
            link.addEventListener('click', (event) => {
                event.preventDefault();
                show('opengi');
            });
        });

        if (window.location.hash === '#insurer-quotations') {
            board.dataset.scrollTarget = 'insurer-quotations';
        }

        const selected = board.querySelector('[data-placement-tab][aria-selected="true"]');

        if (selected instanceof HTMLElement && selected.dataset.placementTab) {
            const panel = board.querySelector(`[data-placement-panel="${selected.dataset.placementTab}"]`);

            if (panel instanceof HTMLElement && (panel.dataset.placementSrc || panel.querySelector('[data-placement-src]'))) {
                show(selected.dataset.placementTab);
            }
        }

        if (window.location.hash === '#open-gi-transfer') {
            show('opengi');
        }

        if (window.location.hash === '#insurer-quotations') {
            show('quotes');
            revealInsurerQuotations();
        }
    });
};

const enhanceQuoteWorkspace = (scope) => {
    if (!(scope instanceof Element)) {
        return;
    }

    wirePlacementTabs(scope);
    scope.querySelectorAll('select:not([data-results-sort]):not([data-results-filter]):not([data-plain])').forEach((select) => enhanceQuoteSelect(select));
    scope.querySelectorAll('input[type="date"]:not([data-plain])').forEach((input) => enhanceQuoteDate(input));
    wireQuoteResults(scope);
    syncQuoteDock(scope);
    markQuoteJumps();
};

window.addEventListener('resize', () => syncQuoteDock(document));
document.addEventListener('scroll', () => markQuoteJumps(), { passive: true });

document.querySelectorAll('[data-searchable]').forEach((select) => enhanceQuoteSelect(select));
document.querySelectorAll('[data-quote-workspace]').forEach((workspace) => enhanceQuoteWorkspace(workspace));
document.querySelectorAll('[data-public-quote]').forEach((form) => {
    form.querySelectorAll('[data-searchable]').forEach((select) => enhanceQuoteSelect(select));
    form.querySelectorAll('input[type="date"]').forEach((input) => enhanceQuoteDate(input));
    syncConditionalFields();
    syncMileage();
    paintQuoteFields(form);
});

const productSelect = document.getElementById('product_id');
const productStatus = document.getElementById('product-status');
const showProductStatus = () => {
    if (!(productSelect instanceof HTMLSelectElement) || !productStatus) {
        return;
    }

    const option = productSelect.selectedOptions[0];
    productStatus.textContent = option && option.value !== '' ? (option.dataset.status ?? '') : '';
};

productSelect?.addEventListener('change', showProductStatus);
showProductStatus();

document.querySelector('[data-clear-product]')?.addEventListener('click', () => {
    if (!(productSelect instanceof HTMLSelectElement)) {
        return;
    }

    productSelect.value = '';
    const input = productSelect.parentElement?.querySelector('.combo-input');

    if (input instanceof HTMLInputElement) {
        input.value = '';
    }

    productSelect.dispatchEvent(new Event('change', { bubbles: true }));
});

const customerSearch = document.querySelector('[data-customer-search]');

if (customerSearch instanceof HTMLElement) {
    const input = customerSearch.querySelector('#customer_search');
    const list = customerSearch.querySelector('#customer_search_list');
    const status = customerSearch.querySelector('#customer_search_status');
    const hidden = customerSearch.querySelector('#customer_id');
    let timer = 0;
    let requestId = 0;
    let controller = null;
    let page = 1;

    const renderCustomers = (customers, more, append) => {
        if (!(list instanceof HTMLElement)) {
            return;
        }

        if (!append) {
            list.replaceChildren();
        } else {
            list.querySelector('[data-customer-more]')?.remove();
        }

        customers.forEach((customer) => {
            const item = document.createElement('li');
            item.setAttribute('role', 'option');
            const detail = [customer.reference, customer.email, customer.postcode, customer.city].filter(Boolean).join(' · ');
            item.textContent = detail ? `${customer.name} · ${detail}` : customer.name;
            item.dataset.id = customer.id;
            item.dataset.name = customer.name;
            item.addEventListener('mousedown', (event) => {
                event.preventDefault();
                chooseCustomer(customer);
            });
            list.append(item);
        });

        if (more) {
            const moreItem = document.createElement('li');
            moreItem.dataset.customerMore = '1';
            moreItem.textContent = 'More results';
            moreItem.addEventListener('mousedown', (event) => {
                event.preventDefault();
                page += 1;
                searchCustomers(input instanceof HTMLInputElement ? input.value : '', page, true);
            });
            list.append(moreItem);
        }

        list.hidden = list.children.length === 0;

        if (input instanceof HTMLInputElement) {
            input.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
        }
    };

    const chooseCustomer = (customer) => {
        if (hidden instanceof HTMLInputElement) {
            hidden.value = customer.id;
        }

        if (input instanceof HTMLInputElement) {
            input.value = customer.name;
            input.setAttribute('aria-expanded', 'false');
        }

        if (list instanceof HTMLElement) {
            list.hidden = true;
        }

        if (status) {
            const detail = [customer.reference, customer.email, customer.postcode].filter(Boolean).join(' · ');
            status.textContent = detail ? `Selected: ${customer.name} · ${detail}` : `Selected: ${customer.name}`;
        }
    };

    const searchCustomers = (query, nextPage = 1, append = false) => {
        window.clearTimeout(timer);
        const trimmed = query.trim();

        if (trimmed.length < 4) {
            if (list instanceof HTMLElement) {
                list.hidden = true;
                list.replaceChildren();
            }

            if (input instanceof HTMLInputElement) {
                input.setAttribute('aria-expanded', 'false');
                input.removeAttribute('aria-busy');
            }

            quoteWait(false);

            if (status && document.activeElement === input) {
                status.textContent = trimmed.length === 0
                    ? 'Search by the start of the name, reference, email, or postcode. Leave this blank to create a new customer.'
                    : 'Type at least four characters.';
            }

            return;
        }

        timer = window.setTimeout(async () => {
            controller?.abort();
            controller = new AbortController();
            const current = ++requestId;
            page = nextPage;

            if (status) {
                status.textContent = 'Searching customers…';
            }

            if (input instanceof HTMLInputElement) {
                input.setAttribute('aria-busy', 'true');
            }

            const waitTimer = window.setTimeout(() => quoteWait(true, 'Searching customers'), 200);

            try {
                const url = new URL(customerSearch.dataset.searchUrl ?? '', window.location.origin);
                url.searchParams.set('q', trimmed);
                url.searchParams.set('page', String(nextPage));
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });

                if (!response.ok) {
                    throw new Error('search failed');
                }

                const payload = await response.json();

                if (current !== requestId) {
                    return;
                }

                const customers = Array.isArray(payload.customers) ? payload.customers : [];
                renderCustomers(customers, payload.more === true, append);

                if (status) {
                    status.textContent = customers.length === 0
                        ? 'No customers match that search.'
                        : `${customers.length} customer${customers.length === 1 ? '' : 's'} found.`;
                }
            } catch (error) {
                if (error instanceof DOMException && error.name === 'AbortError') {
                    return;
                }

                if (current !== requestId) {
                    return;
                }

                if (status) {
                    status.textContent = 'Customer search did not complete. Your other answers are still here.';
                }
            } finally {
                if (current === requestId) {
                    window.clearTimeout(waitTimer);
                    quoteWait(false);

                    if (input instanceof HTMLInputElement) {
                        input.removeAttribute('aria-busy');
                    }
                }
            }
        }, 300);
    };

    input?.addEventListener('input', () => {
        if (hidden instanceof HTMLInputElement) {
            hidden.value = '';
        }

        page = 1;
        searchCustomers(input instanceof HTMLInputElement ? input.value : '', 1, false);
    });

    input?.addEventListener('keydown', (event) => {
        if (!(list instanceof HTMLElement) || !(event instanceof KeyboardEvent)) {
            return;
        }

        const items = [...list.querySelectorAll('li')];
        let index = items.findIndex((item) => item.classList.contains('is-active'));

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            index = event.key === 'ArrowDown' ? Math.min(items.length - 1, index + 1) : Math.max(0, index - 1);
            items.forEach((item) => item.classList.remove('is-active'));
            items[index]?.classList.add('is-active');
        } else if (event.key === 'Enter' && !list.hidden && items.length > 0) {
            event.preventDefault();
            const item = items[Math.max(index, 0)];

            if (item?.dataset.customerMore === '1') {
                page += 1;
                searchCustomers(input instanceof HTMLInputElement ? input.value : '', page, true);

                return;
            }

            if (item?.dataset.id) {
                chooseCustomer({ id: item.dataset.id, name: item.dataset.name ?? item.textContent ?? '' });
            }
        } else if (event.key === 'Escape') {
            list.hidden = true;

            if (input instanceof HTMLInputElement) {
                input.setAttribute('aria-expanded', 'false');
            }
        }
    });

    document.querySelector('[data-customer-clear]')?.addEventListener('click', () => {
        if (hidden instanceof HTMLInputElement) {
            hidden.value = '';
        }

        if (input instanceof HTMLInputElement) {
            input.value = '';
            input.focus();
        }

        if (list instanceof HTMLElement) {
            list.hidden = true;
            list.replaceChildren();
        }

        if (status) {
            status.textContent = 'A new customer will be created from the name and email below.';
        }
    });
}

const navCollapsedKey = 'eolas-nav-collapsed';
const navGroupsKey = 'eolas-nav-collapsed-groups';
const collapseButton = document.querySelector('[data-sidebar-collapse]');

const paintCollapsed = (collapsed) => {
    document.documentElement.classList.toggle('nav-collapsed', collapsed);
    collapseButton?.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
    collapseButton?.setAttribute('aria-label', collapsed ? 'Expand navigation' : 'Collapse navigation');
    collapseButton?.setAttribute('title', collapsed ? 'Expand navigation' : 'Collapse navigation');
};

paintCollapsed(document.documentElement.classList.contains('nav-collapsed'));

collapseButton?.addEventListener('click', () => {
    const collapsed = !document.documentElement.classList.contains('nav-collapsed');
    paintCollapsed(collapsed);

    try {
        localStorage.setItem(navCollapsedKey, collapsed ? '1' : '0');
    } catch {
        /* The preference stays for this page when storage is blocked. */
    }
});

let collapsedGroups = [];

try {
    collapsedGroups = JSON.parse(sessionStorage.getItem(navGroupsKey) || '[]') || [];
} catch {
    collapsedGroups = [];
}

document.querySelectorAll('[data-nav-group]').forEach((section) => {
    const id = section.getAttribute('data-nav-group');

    if (id && collapsedGroups.indexOf(id) !== -1) {
        section.classList.add('is-collapsed');
        section.querySelector('[data-nav-group-toggle]')?.setAttribute('aria-expanded', 'false');
    }
});

document.querySelectorAll('[data-nav-group-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const id = button.getAttribute('data-nav-group-toggle');
        const section = id ? document.querySelector(`[data-nav-group="${id}"]`) : null;

        if (!section) {
            return;
        }

        const collapsed = section.classList.toggle('is-collapsed');
        button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');

        try {
            let next = JSON.parse(sessionStorage.getItem(navGroupsKey) || '[]') || [];

            if (collapsed && next.indexOf(id) === -1) {
                next.push(id);
            }

            if (!collapsed) {
                next = next.filter((group) => group !== id);
            }

            sessionStorage.setItem(navGroupsKey, JSON.stringify(next));
        } catch {
            /* Group state stays for this page when storage is blocked. */
        }
    });
});

const userModal = document.querySelector('[data-user-modal]');
const userForm = document.querySelector('[data-user-form]');
const describeRole = (select) => {
    if (!(select instanceof HTMLSelectElement)) {
        return;
    }

    const summary = select.closest('.field')?.querySelector('[data-role-summary]');
    const option = select.selectedOptions[0];

    if (summary) {
        summary.textContent = option?.dataset.description || 'Choose the work this person does.';
    }
};

const ensureCurrentRole = (select, user) => {
    if (!(select instanceof HTMLSelectElement) || !user?.role_id) {
        return;
    }

    const value = String(user.role_id);

    if (select.querySelector(`option[value="${CSS.escape(value)}"]`)) {
        return;
    }

    const option = new Option(`${user.role_name || 'Current role'} (current role)`, value);
    option.dataset.description = user.role_description || 'This is the role already on the account.';
    select.add(option);
};

const fillUserForm = (user) => {
    if (!(userForm instanceof HTMLFormElement) || !user || typeof user !== 'object') {
        return;
    }

    userForm.action = user.update_url || userForm.action;
    userForm.dataset.ready = '1';
    const reset = document.querySelector('[data-user-reset]');

    if (reset instanceof HTMLFormElement) {
        reset.action = user.reset_url || reset.action;
        reset.dataset.ready = '1';
    }

    const write = (name, value) => {
        const field = userForm.elements.namedItem(name);

        if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement) {
            field.value = value ?? '';
        }
    };

    write('name', user.name);
    write('email', user.email);
    write('job_title', user.job_title);
    write('status', user.status);
    const roleSelect = userForm.querySelector('[data-user-role]');
    ensureCurrentRole(roleSelect, user);
    write('role_id', user.role_id);
    describeRole(roleSelect);

    const chosen = (values) => (Array.isArray(values) ? values.map(String) : []);
    const brands = chosen(user.brand_ids);
    const teams = chosen(user.team_ids);

    userForm.querySelectorAll('[name="brand_ids[]"]').forEach((field) => {
        if (field instanceof HTMLInputElement) {
            field.checked = brands.includes(String(field.value));
        }
    });
    userForm.querySelectorAll('[name="team_ids[]"]').forEach((field) => {
        if (field instanceof HTMLInputElement) {
            field.checked = teams.includes(String(field.value));
        }
    });

    const location = userForm.querySelector('[data-user-location]');

    if (location instanceof HTMLInputElement) {
        location.checked = user.requires_approved_location !== true;
    }

};

document.querySelectorAll('[data-user-role], [data-create-roles]').forEach((select) => {
    select.addEventListener('change', () => describeRole(select));
    describeRole(select);
});

document.querySelectorAll('[data-open-user]').forEach((button) => {
    button.addEventListener('click', () => {
        const source = document.getElementById(button.getAttribute('data-open-user') || '');

        if (!(source instanceof HTMLScriptElement) || !(userModal instanceof HTMLDialogElement)) {
            return;
        }

        try {
            fillUserForm(JSON.parse(source.textContent || '{}'));
        } catch {
            return;
        }

        if (!userModal.open) {
            userModal.showModal();
        }
    });
});

document.querySelectorAll('[data-close-user]').forEach((button) => {
    button.addEventListener('click', () => {
        if (userModal instanceof HTMLDialogElement) {
            userModal.close();
        }
    });
});

userForm?.addEventListener('submit', (event) => {
    if (userForm instanceof HTMLFormElement && userForm.dataset.ready !== '1') {
        event.preventDefault();
    }
});

document.querySelector('[data-user-reset]')?.addEventListener('submit', (event) => {
    const reset = event.target;

    if (reset instanceof HTMLFormElement && reset.dataset.ready !== '1') {
        event.preventDefault();
    }
});

if (userModal instanceof HTMLDialogElement && userModal.dataset.open === '1' && !userModal.open) {
    const role = userForm instanceof HTMLFormElement ? userForm.elements.namedItem('role_id') : null;

    if (role instanceof HTMLSelectElement) {
        describeRole(role);
    }

    userModal.showModal();
}

const createModal = document.querySelector('[data-create-user]');

document.querySelector('[data-open-create]')?.addEventListener('click', () => {
    if (createModal instanceof HTMLDialogElement && !createModal.open) {
        createModal.showModal();
    }
});

document.querySelectorAll('[data-close-create]').forEach((button) => {
    button.addEventListener('click', () => {
        if (createModal instanceof HTMLDialogElement) {
            createModal.close();
        }
    });
});

if (createModal instanceof HTMLDialogElement && createModal.dataset.open === '1' && !createModal.open) {
    createModal.showModal();
}

const locationModal = document.querySelector('[data-location-modal]');
const locationForm = document.querySelector('[data-location-form]');

const openLocation = (details) => {
    if (!(locationModal instanceof HTMLDialogElement) || !(locationForm instanceof HTMLFormElement)) {
        return;
    }

    const title = locationModal.querySelector('[data-location-title]');
    const name = locationForm.elements.namedItem('location_name');
    const ip = locationForm.elements.namedItem('public_ip');
    const status = locationForm.elements.namedItem('status');
    const method = locationForm.querySelector('[name="_method"]');

    if (title) {
        title.textContent = details.url ? 'Edit approved location' : 'Add approved location';
    }

    if (name instanceof HTMLInputElement) {
        name.value = details.name || '';
    }

    if (ip instanceof HTMLInputElement) {
        ip.value = details.ip || '';
    }

    if (status instanceof HTMLSelectElement) {
        status.value = details.status || 'active';
    }

    if (details.url) {
        locationForm.action = details.url;

        if (!(method instanceof HTMLInputElement)) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = '_method';
            input.value = 'PUT';
            locationForm.append(input);
        }
    } else {
        locationForm.action = locationForm.dataset.store || locationForm.action;

        if (method instanceof HTMLInputElement) {
            method.remove();
        }
    }

    if (!locationModal.open) {
        locationModal.showModal();
    }
};

document.querySelector('[data-open-location]')?.addEventListener('click', () => {
    openLocation({});
});

document.querySelector('[data-use-current-ip]')?.addEventListener('click', (event) => {
    const button = event.currentTarget;

    if (button instanceof HTMLButtonElement) {
        openLocation({ name: 'Current location', ip: button.dataset.ip || '', status: 'active' });
    }
});

const publicIp = document.querySelector('[data-public-ip-value]');

if (publicIp && window.location.hostname === '127.0.0.1') {
    fetch('https://api.ipify.org')
        .then((response) => response.text())
        .then((ip) => {
            const address = ip.trim();

            if (!/^(?:\d{1,3}\.){3}\d{1,3}$/.test(address) && !address.includes(':')) {
                return;
            }

            publicIp.textContent = address;
            const button = document.querySelector('[data-use-current-ip]');

            if (button instanceof HTMLButtonElement) {
                button.dataset.ip = address;
            }
        })
        .catch(() => {});
}

document.querySelectorAll('[data-edit-location]').forEach((button) => {
    button.addEventListener('click', () => {
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }

        openLocation({
            url: button.dataset.url,
            name: button.dataset.name,
            ip: button.dataset.ip,
            status: button.dataset.status,
        });
    });
});

document.querySelectorAll('[data-close-location]').forEach((button) => {
    button.addEventListener('click', () => {
        if (locationModal instanceof HTMLDialogElement) {
            locationModal.close();
        }
    });
});

if (locationModal instanceof HTMLDialogElement && locationModal.dataset.open === '1' && !locationModal.open) {
    locationModal.showModal();
}

document.querySelectorAll('[data-aggregator-form]').forEach((form) => {
    const compulsory = form.querySelector('[data-excess="compulsory"]');
    const voluntary = form.querySelector('[data-excess="voluntary"]');
    const total = form.querySelector('[data-excess="total"]');
    const money = (value) => {
        const text = String(value ?? '').trim();

        if (text === '') {
            return 0;
        }

        return /^\d+(\.\d{1,2})?$/.test(text) ? Number(text) : null;
    };
    const recalculate = () => {
        if (!(total instanceof HTMLInputElement)) {
            return;
        }

        const left = money(compulsory instanceof HTMLInputElement ? compulsory.value : '');
        const right = money(voluntary instanceof HTMLInputElement ? voluntary.value : '');

        const amount = (left + right).toFixed(2);
        total.value = left === null || right === null ? '' : (total.name ? amount : `£${amount}`);
    };

    compulsory?.addEventListener('input', recalculate);
    voluntary?.addEventListener('input', recalculate);
    recalculate();

    const insurer = form.querySelector('[data-agg-insurer]');
    const notes = form.querySelector('[data-agg-notes]');
    const notice = form.querySelector('.agg-not-listed');
    const applyNotListed = (focusNotes) => {
        const notListed = insurer instanceof HTMLSelectElement && insurer.value.toLowerCase() === 'not listed';

        if (notice instanceof HTMLElement) {
            notice.hidden = !notListed;
        }

        if (notes instanceof HTMLTextAreaElement) {
            notes.required = notListed;

            if (notListed && focusNotes) {
                notes.focus();
            }
        }
    };

    insurer?.addEventListener('change', () => applyNotListed(true));
    applyNotListed(false);
});

document.querySelectorAll('[data-response-form]').forEach((form) => {
    const toggle = form.querySelector('[data-quote-received]');
    const panel = form.querySelector('[data-response-panel]');
    const status = form.querySelector('[data-response-status]');
    const priced = form.querySelector('[data-response-priced]');
    const premium = form.querySelector('[data-response-premium]');
    const sync = () => {
        const open = ! (toggle instanceof HTMLInputElement) || toggle.checked;
        const quoted = status instanceof HTMLSelectElement && status.value === 'quoted';

        if (panel instanceof HTMLElement) {
            panel.hidden = !open;
        }

        if (priced instanceof HTMLElement) {
            priced.hidden = !quoted;
            priced.querySelectorAll('input, textarea').forEach((field) => {
                if (field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement) {
                    field.disabled = !(open && quoted);
                }
            });
        }

        if (status instanceof HTMLSelectElement) {
            status.required = open;
        }

        if (premium instanceof HTMLInputElement) {
            premium.required = open && quoted;
        }
    };

    toggle?.addEventListener('change', sync);
    status?.addEventListener('change', sync);
    sync();
});

document.querySelectorAll('[data-esign-form]').forEach((form) => {
    const preview = form.querySelector('.esign-preview');
    const subject = form.querySelector('[name="email_subject"]');
    const body = form.querySelector('[name="email_body"]');
    const subjectOut = form.querySelector('[data-esign-preview-subject]');
    const bodyOut = form.querySelector('[data-esign-preview-body]');
    const refresh = () => {
        if (subjectOut) {
            subjectOut.textContent = subject instanceof HTMLInputElement ? subject.value : '';
        }

        if (bodyOut) {
            bodyOut.textContent = body instanceof HTMLTextAreaElement ? body.value : '';
        }
    };

    subject?.addEventListener('input', refresh);
    body?.addEventListener('input', refresh);
    preview?.addEventListener('toggle', refresh);
});

document.querySelectorAll('[data-edit-price]').forEach((button) => {
    button.addEventListener('click', () => {
        const editor = document.getElementById(button.getAttribute('aria-controls') || '');

        if (! (editor instanceof HTMLElement)) {
            return;
        }

        editor.hidden = ! editor.hidden;

        if (! editor.hidden) {
            editor.querySelector('input[name="premium"]')?.focus();
        }
    });
});

document.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-open-all-drafts]') : null;

    if (! (button instanceof HTMLButtonElement) || button.disabled) {
        return;
    }

    const urls = [...document.querySelectorAll('[data-enquiry-draft]')].map((row) => enquiryDraftUrl(row)).filter((url) => url !== '');

    if (urls.length === 0) {
        return;
    }

    const label = button.textContent;
    const endpoint = button.dataset.openAllUrl ?? '';
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    button.disabled = true;
    button.textContent = 'Opening…';

    try {
        const response = await fetch(endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': token,
            },
            body: JSON.stringify({ urls }),
        });
        const payload = response.ok ? await response.json() : null;

        if (payload && payload.opened === urls.length) {
            return;
        }
    } catch (error) {
        // The mail app on this computer could not be reached. Fall back to the browser links.
    } finally {
        button.disabled = false;
        button.textContent = label;
    }

    urls.forEach((url) => {
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.target = '_blank';
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
    });
});

function enquiryDraftUrl(row) {
    const recipient = row.getAttribute('data-recipient') ?? '';
    const subject = row.querySelector('input[name="subject"]');
    const body = row.querySelector('textarea[name="body"]');

    if (recipient !== '' && subject instanceof HTMLInputElement && body instanceof HTMLTextAreaElement) {
        return `mailto:${encodeURIComponent(recipient)}?subject=${encodeURIComponent(subject.value)}&body=${encodeURIComponent(body.value)}`;
    }

    const link = row.querySelector('a[href^="mailto:"]');

    return link instanceof HTMLAnchorElement ? link.href : '';
}

document.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-copy]') : null;

    if (! (button instanceof HTMLButtonElement)) {
        return;
    }

    const value = button.getAttribute('data-copy') ?? '';

    if (value === '') {
        return;
    }

    const icon = button.hasAttribute('data-copy-icon');
    const original = icon ? button.getAttribute('aria-label') : button.textContent;

    try {
        await navigator.clipboard.writeText(value);

        if (icon) {
            button.classList.add('is-copied');
            button.setAttribute('aria-label', 'Copied');
        } else {
            button.textContent = 'Copied';
        }
    } catch (error) {
        if (! icon) {
            button.textContent = 'Copy unavailable';
        }
    }

    window.setTimeout(() => {
        if (icon) {
            button.classList.remove('is-copied');
            button.setAttribute('aria-label', original ?? '');
        } else {
            button.textContent = original;
        }
    }, 1500);
});

const dpaDialog = document.querySelector('[data-dpa-check]');

if (dpaDialog instanceof HTMLDialogElement) {
    const dpaKey = `eolas-dpa-${dpaDialog.dataset.dpaCheck ?? ''}`;

    if (window.sessionStorage.getItem(dpaKey) !== 'done') {
        dpaDialog.showModal();
    }

    dpaDialog.querySelector('[data-dpa-yes]')?.addEventListener('click', () => {
        window.sessionStorage.setItem(dpaKey, 'done');
        dpaDialog.close();
    });
    dpaDialog.querySelector('[data-dpa-no]')?.addEventListener('click', () => {
        dpaDialog.querySelector('[data-dpa-ask]')?.setAttribute('hidden', '');
        const values = dpaDialog.querySelector('[data-dpa-values]');

        if (values instanceof HTMLElement) {
            values.hidden = false;
        }
    });
    dpaDialog.querySelector('[data-dpa-done]')?.addEventListener('click', () => {
        window.sessionStorage.setItem(dpaKey, 'done');
        dpaDialog.close();
    });
}

const premiumDialog = document.getElementById('premium-delivery');

if (premiumDialog instanceof HTMLDialogElement) {
    if (premiumDialog.hasAttribute('data-open')) {
        premiumDialog.showModal();
    }

    premiumDialog.querySelector('[data-premium-close]')?.addEventListener('click', () => {
        premiumDialog.close();
    });
    premiumDialog.querySelector('[data-premium-send]')?.addEventListener('click', () => {
        premiumDialog.close();
        const send = document.querySelector('[data-open-gi-dialog], [data-open-gi-panel]');

        if (send instanceof HTMLElement) {
            send.click();
        }
    });
    premiumDialog.addEventListener('click', (event) => {
        if (event.target === premiumDialog) {
            premiumDialog.close();
        }
    });
}

let scriptField = null;

document.addEventListener('focusin', (event) => {
    if (event.target instanceof HTMLTextAreaElement && event.target.matches('[data-script-field]')) {
        scriptField = event.target;
    }
});
document.querySelectorAll('[data-script-token]').forEach((button) => {
    button.addEventListener('mousedown', (event) => {
        event.preventDefault();
    });
    button.addEventListener('click', () => {
        const active = document.activeElement;
        const field = active instanceof HTMLTextAreaElement && active.matches('[data-script-field]')
            ? active
            : scriptField;
        const tokenName = button.getAttribute('data-script-token');

        if (!(field instanceof HTMLTextAreaElement) || tokenName === null || tokenName === '') {
            return;
        }

        const token = `{{${tokenName}}}`;
        const start = field.selectionStart ?? field.value.length;
        field.setRangeText(token, start, field.selectionEnd ?? start, 'end');
        field.focus();
    });
});

const openGiDialog = document.getElementById('open-gi-send-dialog');

if (openGiDialog instanceof HTMLDialogElement && openGiDialog.hasAttribute('data-open-gi-reopen')) {
    openGiDialog.showModal();
}

document.addEventListener('click', (event) => {
    const opener = event.target instanceof Element ? event.target.closest('[data-open-gi-dialog]') : null;

    if (opener instanceof HTMLButtonElement) {
        document.getElementById('open-gi-send-dialog')?.showModal();

        return;
    }

    const panel = event.target instanceof Element ? event.target.closest('[data-open-gi-panel]') : null;

    if (panel instanceof HTMLButtonElement) {
        const tab = document.querySelector('[data-placement-tab="opengi"]');

        if (tab instanceof HTMLButtonElement) {
            tab.click();
        }

        document.getElementById('open-gi-transfer')?.scrollIntoView({ block: 'nearest' });

        return;
    }

    if (event.target instanceof Element && event.target.closest('[data-open-gi-close]')) {
        document.getElementById('open-gi-send-dialog')?.close();
    }
});

document.addEventListener('submit', (event) => {
    const form = event.target;

    if (! (form instanceof HTMLFormElement)) {
        return;
    }

    if (form.id === 'open-gi-send-form') {
        form.querySelectorAll('button[type="submit"]').forEach((button) => {
            button.disabled = true;
        });

        return;
    }

    if (form.closest('#open-gi-transfer') && ! form.hasAttribute('data-open-gi-uat') && form.querySelector('input[name="kind"]') && document.getElementById('open-gi-send-dialog') instanceof HTMLDialogElement) {
        event.preventDefault();
        document.getElementById('open-gi-send-dialog')?.showModal();
    }
});

document.addEventListener('input', (event) => {
    const input = event.target;

    if (! (input instanceof HTMLInputElement) || ! input.matches('[data-underwriter-filter]')) {
        return;
    }

    const term = input.value.trim().toLowerCase();
    const list = input.parentElement?.querySelector('[data-underwriter-list]');

    list?.querySelectorAll('[data-underwriter-option]').forEach((option) => {
        if (option instanceof HTMLElement) {
            const haystack = (option.getAttribute('data-search') ?? '').toLowerCase();
            option.hidden = term !== '' && ! haystack.includes(term);
        }
    });
});

const wireMarketPickers = (scope) => {
    scope.querySelectorAll('[data-market-picker]').forEach((form) => {
        if (! (form instanceof HTMLFormElement) || form.dataset.marketReady === '1') {
            return;
        }

        form.dataset.marketReady = '1';
        const search = form.querySelector('[data-market-search]');
        const menu = form.querySelector('[data-market-menu]');

        search?.addEventListener('input', () => {
            if (! (search instanceof HTMLInputElement)) {
                return;
            }

            const term = search.value.trim().toLowerCase();

            menu?.querySelectorAll('[data-market-option]').forEach((option) => {
                if (option instanceof HTMLElement) {
                    const haystack = (option.getAttribute('data-search') ?? '').toLowerCase();
                    option.hidden = term !== '' && ! haystack.includes(term);
                }
            });
        });

        form.querySelectorAll('[data-market-choice]').forEach((choice) => {
            choice.addEventListener('change', () => {
                if (! (choice instanceof HTMLInputElement)) {
                    return;
                }

                const row = form.querySelector(`[data-market-row="${CSS.escape(choice.value)}"]`);

                if (! (row instanceof HTMLElement)) {
                    return;
                }

                row.hidden = ! choice.checked;
                row.querySelectorAll('input').forEach((input) => {
                    if (input instanceof HTMLInputElement) {
                        input.disabled = ! choice.checked;
                    }
                });
            });
        });
    });
};

wireMarketPickers(document);

document.querySelectorAll('[data-radar]').forEach((panel) => {
    panel.querySelectorAll('[data-radar-tab]').forEach((tab) => {
        tab.addEventListener('click', () => {
            const name = tab.getAttribute('data-radar-tab');

            panel.querySelectorAll('[data-radar-tab]').forEach((button) => {
                button.classList.toggle('is-selected', button === tab);
            });
            panel.querySelectorAll('[data-radar-panel]').forEach((pane) => {
                if (pane instanceof HTMLElement) {
                    pane.hidden = pane.getAttribute('data-radar-panel') !== name;
                }
            });
        });
    });
});

document.querySelectorAll('[data-home-expand]').forEach((button) => {
    button.addEventListener('click', () => {
        const folds = [...document.querySelectorAll('.home details')].filter((fold) => fold instanceof HTMLDetailsElement);
        const open = folds.some((fold) => ! fold.open);

        folds.forEach((fold) => {
            fold.open = open;
        });

        const label = button.querySelector('[data-home-expand-label]');

        if (label) {
            label.textContent = open ? 'Collapse all' : 'Expand all';
        }
    });
});

const wirePerformance = (scope) => {
    scope.querySelectorAll('[data-perf]').forEach((panel) => {
        if (panel.dataset.perfReady === '1') {
            return;
        }

        panel.dataset.perfReady = '1';
        panel.querySelectorAll('[data-perf-tab]').forEach((tab) => {
            tab.addEventListener('click', () => {
                const name = tab.getAttribute('data-perf-tab');

                panel.querySelectorAll('[data-perf-tab]').forEach((button) => {
                    button.classList.toggle('is-selected', button === tab);
                });
                panel.querySelectorAll('[data-perf-panel]').forEach((pane) => {
                    if (pane instanceof HTMLElement) {
                        pane.hidden = pane.getAttribute('data-perf-panel') !== name;
                    }
                });
            });
        });
    });
};

wirePerformance(document);

document.querySelectorAll('[data-home-src]').forEach((node) => {
    if (! (node instanceof HTMLElement) || node.dataset.loaded === '1') {
        return;
    }

    node.dataset.loaded = '1';
    fetch(node.dataset.homeSrc, { headers: { Accept: 'text/html', 'X-Eolas-Fragment': 'quote' } })
        .then((response) => (response.ok ? response.text() : Promise.reject()))
        .then((html) => {
            node.innerHTML = html;
            wirePerformance(node);
        })
        .catch(() => {
            node.dataset.loaded = '0';
            node.textContent = 'This list could not be loaded. Refresh the page to try again.';
        });
});

const sortQuoteBoard = (select) => {
    const table = select.closest('.quote-board')?.querySelector('tbody');

    if (! (table instanceof HTMLElement) || ! (select instanceof HTMLSelectElement)) {
        return;
    }

    const rows = [...table.querySelectorAll('tr')];
    const amount = (row, name) => {
        const value = row.dataset[name] ?? '';

        return value === '' ? Number.POSITIVE_INFINITY : Number(value);
    };

    rows.sort((left, right) => {
        if (select.value === 'insurer') {
            return (left.dataset.insurer ?? '').localeCompare(right.dataset.insurer ?? '');
        }

        if (select.value === 'excess') {
            return amount(left, 'excess') - amount(right, 'excess');
        }

        return amount(left, 'premium') - amount(right, 'premium');
    });
    rows.forEach((row) => table.appendChild(row));

    const board = select.closest('.quote-board');

    if (board instanceof HTMLElement) {
        showQuotePage(board, 1);
    }
};

const showQuotePage = (board, page) => {
    const rows = [...board.querySelectorAll('tbody tr')];
    const pages = Math.max(1, Math.ceil(rows.length / 5));
    const current = Math.min(Math.max(page, 1), pages);

    rows.forEach((row, index) => {
        row.hidden = index < (current - 1) * 5 || index >= current * 5;
    });

    const status = board.querySelector('[data-quote-page-status]');

    if (status) {
        status.textContent = `${current} of ${pages}`;
    }

    board.dataset.quotePage = String(current);
    const previous = board.querySelector('[data-quote-page="previous"]');
    const next = board.querySelector('[data-quote-page="next"]');

    if (previous instanceof HTMLButtonElement) {
        previous.disabled = current <= 1;
    }

    if (next instanceof HTMLButtonElement) {
        next.disabled = current >= pages;
    }
};

const wireQuoteBoards = (scope) => {
    if (! (scope instanceof Element)) {
        return;
    }

    scope.querySelectorAll('[data-quote-sort]').forEach((select) => {
        if (select.dataset.quoteSortReady === '1') {
            return;
        }

        select.dataset.quoteSortReady = '1';
        select.addEventListener('change', () => sortQuoteBoard(select));
    });

    scope.querySelectorAll('.quote-board').forEach((board) => {
        if (! (board instanceof HTMLElement) || board.dataset.quoteBoardReady === '1') {
            return;
        }

        board.dataset.quoteBoardReady = '1';
        showQuotePage(board, 1);
        board.addEventListener('click', (event) => {
            const button = event.target instanceof Element ? event.target.closest('[data-quote-page]') : null;

            if (! (button instanceof HTMLButtonElement) || button.disabled) {
                return;
            }

            const current = Number(board.dataset.quotePage || 1);
            showQuotePage(board, button.dataset.quotePage === 'next' ? current + 1 : current - 1);
        });
    });
};

wireQuoteBoards(document);

const insightDrawer = () => document.querySelector('[data-insight-drawer]');
const insightBackdrop = () => document.querySelector('[data-insight-backdrop]');

const setInsight = (open) => {
    const drawer = insightDrawer();
    const backdrop = insightBackdrop();

    if (! (drawer instanceof HTMLElement) || ! (backdrop instanceof HTMLElement)) {
        return;
    }

    drawer.classList.toggle('is-open', open);
    backdrop.classList.toggle('is-open', open);
    drawer.toggleAttribute('inert', ! open);
    drawer.toggleAttribute('aria-modal', open);
    document.documentElement.classList.toggle('insight-open', open);

    if (open) {
        drawer.querySelector('[data-insight-close]')?.focus();
    }
};

document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;

    if (! target) {
        return;
    }

    if (target.closest('[data-insight-open]')) {
        setInsight(true);

        return;
    }

    if (target.closest('[data-insight-close]') || target.closest('[data-insight-backdrop]')) {
        setInsight(false);

        return;
    }

    const tab = target.closest('[data-insight-tab]');

    if (! (tab instanceof HTMLElement)) {
        return;
    }

    const name = tab.getAttribute('data-insight-tab');

    document.querySelectorAll('[data-insight-tab]').forEach((item) => {
        const selected = item === tab;
        item.classList.toggle('is-selected', selected);
        item.setAttribute('aria-selected', selected ? 'true' : 'false');
    });

    document.querySelectorAll('[data-insight-panel]').forEach((panel) => {
        if (panel instanceof HTMLElement) {
            panel.hidden = panel.getAttribute('data-insight-panel') !== name;
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && insightDrawer()?.classList.contains('is-open')) {
        setInsight(false);
    }
});

const themeToggle = document.querySelector('[data-theme-toggle]');

if (themeToggle instanceof HTMLInputElement) {
    themeToggle.checked = ! document.documentElement.classList.contains('theme-dark');
    themeToggle.addEventListener('change', () => {
        const dark = ! themeToggle.checked;
        document.documentElement.classList.toggle('theme-dark', dark);

        try {
            localStorage.setItem('eolas-theme', dark ? 'dark' : 'light');
        } catch (error) {}
    });
}

document.addEventListener('change', (event) => {
    const input = event.target;

    if (! (input instanceof HTMLInputElement) || ! input.matches('[data-file-label]')) {
        return;
    }

    const name = input.closest('label')?.querySelector('[data-file-name]');

    if (name) {
        name.textContent = input.files?.[0]?.name || 'Choose file';
    }
});

const openGiTransfer = document.getElementById('open-gi-transfer');

if (openGiTransfer instanceof HTMLDetailsElement && location.hash === '#open-gi-transfer') {
    openGiTransfer.open = true;
}

document.querySelectorAll('.quote-more').forEach((menu) => {
    menu.addEventListener('toggle', () => {
        if (! menu.open) {
            return;
        }

        const panel = menu.querySelector(':scope > div');
        const summary = menu.querySelector('summary');

        if (! (panel instanceof HTMLElement) || ! (summary instanceof HTMLElement)) {
            return;
        }

        const rect = summary.getBoundingClientRect();
        panel.style.position = 'fixed';
        panel.style.right = 'auto';
        panel.style.top = `${Math.round(rect.bottom + 6)}px`;
        const width = panel.offsetWidth;
        const left = Math.min(Math.max(8, rect.right - width), window.innerWidth - width - 8);
        panel.style.left = `${Math.round(left)}px`;
        panel.querySelector('a')?.focus();
    });
});

document.addEventListener('click', (event) => {
    document.querySelectorAll('.quote-more[open]').forEach((menu) => {
        if (event.target instanceof Node && ! menu.contains(event.target)) {
            menu.removeAttribute('open');
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }

    document.querySelectorAll('.quote-more[open]').forEach((menu) => {
        menu.removeAttribute('open');
        menu.querySelector('summary')?.focus();
    });
});

const openBrand = (id) => {
    const dialog = document.getElementById(id);

    if (dialog instanceof HTMLDialogElement && ! dialog.open) {
        dialog.showModal();
    }
};

document.querySelectorAll('[data-brand-row]').forEach((row) => {
    row.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('button, a, input, select, textarea')) {
            return;
        }

        openBrand(row.getAttribute('data-brand-row') || '');
    });
});

document.querySelectorAll('[data-open-brand]').forEach((button) => {
    button.addEventListener('click', () => {
        openBrand(button.getAttribute('data-open-brand') || '');
    });
});

document.querySelectorAll('dialog.brand-modal').forEach((dialog) => {
    if (!(dialog instanceof HTMLDialogElement)) {
        return;
    }

    dialog.querySelectorAll('[data-close-brand]').forEach((button) => {
        button.addEventListener('click', () => dialog.close());
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    if (dialog.dataset.open === '1' && ! dialog.open) {
        dialog.showModal();
    }
});
