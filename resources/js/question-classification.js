for (const widget of document.querySelectorAll('[data-audience-tags]')) {
    const select = widget.querySelector('[data-audience-select]');
    const enhanced = widget.querySelector('[data-audience-enhanced]');
    const chips = widget.querySelector('[data-audience-chips]');
    const input = widget.querySelector('[data-audience-input]');
    const add = widget.querySelector('[data-audience-add]');
    const status = widget.querySelector('[data-audience-status]');
    const form = widget.closest('form');
    if (!select || !enhanced || !chips || !input || !add || !status || !form) continue;

    const maxTags = Number(widget.dataset.maxTags);
    const maxLength = Number(widget.dataset.maxTagLength);
    const normalize = (value) => value.replace(/\s+/gu, ' ').trim();
    const key = (value) => normalize(value).toLowerCase();
    const selected = () => [...select.selectedOptions].filter((option) => option.value !== '');
    const originalSelection = selected().map((option) => key(option.value));

    function render() {
        chips.replaceChildren();
        for (const [index, option] of selected().entries()) {
            const chip = document.createElement('li');
            chip.className = 'badge rounded-pill text-bg-secondary d-inline-flex align-items-center gap-2 text-wrap mw-100';
            const label = document.createElement('span');
            label.className = 'text-break';
            label.style.minWidth = '0';
            label.textContent = option.value;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn-close btn-close-white flex-shrink-0';
            remove.setAttribute('aria-label', `Remove ${option.value}`);
            remove.addEventListener('click', () => {
                option.selected = false;
                input.setCustomValidity('');
                render();
                const next = chips.children[index] ?? chips.lastElementChild;
                (next?.querySelector('button') ?? input).focus();
            });
            chip.append(label, remove);
            chips.append(chip);
        }
        const count = selected().length;
        status.classList.remove('text-danger');
        status.textContent = `${count} of ${maxTags} audience tags selected.`;
    }

    function report(message) {
        input.setCustomValidity(message);
        status.textContent = message;
        status.classList.add('text-danger');
        input.reportValidity();

        return false;
    }

    function commitInput() {
        const tags = input.value.split(/[,\r\n]+/u).map(normalize).filter(Boolean);
        const current = new Set(selected().map((option) => key(option.value)));
        const additions = new Map();
        for (const tag of tags) {
            const tagKey = key(tag);
            if (current.has(tagKey) || additions.has(tagKey)) continue;
            if ([...tag].length > maxLength && !originalSelection.includes(tagKey)) {
                return report(`Use at most ${maxLength} characters per audience tag.`);
            }
            additions.set(tagKey, tag);
        }
        const unchanged = additions.size === 0 && JSON.stringify([...current]) === JSON.stringify(originalSelection);
        if (current.size + additions.size > maxTags && !unchanged) {
            return report(`Choose at most ${maxTags} audience tags.`);
        }

        for (const [tagKey, tag] of additions) {
            let option = [...select.options].find((entry) => key(entry.value) === tagKey);
            if (!option) {
                option = document.createElement('option');
                option.value = tag;
                option.textContent = tag;
                select.append(option);
            }
            option.selected = true;
        }
        input.value = '';
        input.setCustomValidity('');
        render();

        return true;
    }

    add.addEventListener('click', () => {
        commitInput();
        input.focus();
    });
    input.addEventListener('keydown', (event) => {
        if (event.isComposing || !['Enter', ','].includes(event.key)) return;
        event.preventDefault();
        commitInput();
    });
    input.addEventListener('input', () => {
        input.setCustomValidity('');
        status.classList.remove('text-danger');
        status.textContent = `${selected().length} of ${maxTags} audience tags selected.`;
    });
    select.addEventListener('change', render);
    form.addEventListener('submit', (event) => {
        if (!commitInput()) event.preventDefault();
    });
    form.addEventListener('reset', () => {
        queueMicrotask(() => {
            input.setCustomValidity('');
            render();
        });
    });

    render();
    select.hidden = true;
    enhanced.hidden = false;
    widget.querySelector('[data-audience-label]').htmlFor = input.id;
    widget.querySelector('[data-audience-help]').textContent = `Choose a suggestion or type a tag, then press Enter, comma or Add tag. Up to ${maxTags} tags, ${maxLength} characters each.`;
}
