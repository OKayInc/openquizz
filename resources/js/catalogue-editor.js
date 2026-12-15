for (const form of document.querySelectorAll('[data-catalogue-editor]')) {
    const optionList = form.querySelector('[data-option-list]');
    const addOption = form.querySelector('[data-add-option]');
    let visibleOptions = 4;
    for (const [index, row] of [...optionList.children].entries()) {
        if (row.querySelector('[data-option-text]').value || row.querySelector('[data-option-media]').value
            || row.querySelector('[data-option-correct]').checked) {
            visibleOptions = Math.max(visibleOptions, index + 1);
        }
    }

    function updateOptions() {
        for (const [index, row] of [...optionList.children].entries()) {
            row.hidden = index >= visibleOptions;
            const letter = String.fromCharCode(65 + index);
            row.querySelector('[data-option-caption]').textContent = `Option ${letter}`;
            const fields = {
                text: [row.querySelector('[data-option-text]'), 'options[]', `option-${index}`],
                correct: [row.querySelector('[data-option-correct]'), 'correct_option', `correct-${index}`],
                upload: [row.querySelector('[data-option-upload]'), `option_images[${index}]`, `option-image-${index}`],
                remove: [row.querySelector('[data-option-remove-image]'), `remove_option_images[${index}]`, `remove-option-${index}`],
            };
            for (const [label, [field, name, id]] of Object.entries(fields)) {
                if (!field) continue;
                field.name = name;
                field.id = id;
                row.querySelector(`[data-label-for="${label}"]`).htmlFor = id;
            }
            fields.correct[0].value = index;
            row.querySelector('[data-option-media]').name = `option_media_ids[${index}]`;
            const image = row.querySelector('[data-option-image-preview]');
            if (image) image.alt = `Image for option ${letter}`;
            for (const button of row.querySelectorAll('[data-option-move]')) {
                const up = button.dataset.optionMove === 'up';
                button.hidden = false;
                button.disabled = up ? index === 0 : index === visibleOptions - 1;
                button.setAttribute('aria-label', `Move option ${letter} ${up ? 'earlier' : 'later'}`);
            }
        }
        addOption.hidden = visibleOptions === optionList.children.length;
    }

    addOption.addEventListener('click', () => {
        if (visibleOptions >= optionList.children.length) return;
        visibleOptions++;
        updateOptions();
        optionList.children[visibleOptions - 1].querySelector('[data-option-text]').focus();
    });
    optionList.addEventListener('click', (event) => {
        const button = event.target.closest('[data-option-move]');
        if (!button || button.disabled) return;
        const row = button.closest('[data-option-row]');
        if (button.dataset.optionMove === 'up' && row.previousElementSibling) {
            optionList.insertBefore(row, row.previousElementSibling);
        } else if (button.dataset.optionMove === 'down' && row.nextElementSibling && !row.nextElementSibling.hidden) {
            optionList.insertBefore(row.nextElementSibling, row);
        }
        updateOptions();
        row.querySelector('[data-option-text]').focus();
    });
    updateOptions();

    const images = form.querySelector('[data-prompt-image-list]');
    function updateImages() {
        for (const [index, row] of [...images.children].entries()) {
            row.querySelector('[data-image-number]').textContent = index + 1;
            row.querySelector('img').alt = `Question image ${index + 1}`;
            for (const button of row.querySelectorAll('[data-image-move]')) {
                const up = button.dataset.imageMove === 'up';
                button.hidden = false;
                button.disabled = up ? index === 0 : index === images.children.length - 1;
                button.setAttribute('aria-label', `Move question image ${index + 1} ${up ? 'earlier' : 'later'}`);
            }
        }
    }
    images.addEventListener('click', (event) => {
        const button = event.target.closest('[data-image-move]');
        if (!button || button.disabled) return;
        const row = button.closest('[data-prompt-image]');
        if (button.dataset.imageMove === 'up' && row.previousElementSibling) {
            images.insertBefore(row, row.previousElementSibling);
        } else if (button.dataset.imageMove === 'down' && row.nextElementSibling) {
            images.insertBefore(row.nextElementSibling, row);
        }
        updateImages();
        row.querySelector('input').focus();
    });
    updateImages();
}

for (const picker of document.querySelectorAll('[data-translation-picker]')) {
    const id = picker.querySelector('[data-translation-id]');
    const label = picker.querySelector('[data-translation-label]');
    const query = picker.querySelector('[data-translation-query]');
    const search = picker.querySelector('[data-translation-search]');
    const more = picker.querySelector('[data-translation-more]');
    const clear = picker.querySelector('[data-translation-clear]');
    const status = picker.querySelector('[data-translation-status]');
    const results = picker.querySelector('[data-translation-results]');
    let request;
    let nextPage = null;
    let searchedTerm = '';
    picker.querySelector('[data-translation-search-controls]').hidden = false;
    clear.hidden = !id.value;

    async function find(page = 1) {
        if (request) request.abort();
        request = new AbortController();
        const currentRequest = request;
        if (page === 1) {
            searchedTerm = query.value.trim();
            results.replaceChildren();
        }
        more.hidden = true;
        status.textContent = 'Searching your catalogue…';
        const url = new URL(picker.dataset.searchUrl, window.location.origin);
        url.searchParams.set('q', searchedTerm);
        url.searchParams.set('page', page);
        if (picker.dataset.excludeItem) url.searchParams.set('exclude_item_id', picker.dataset.excludeItem);
        try {
            const response = await fetch(url, {
                credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: currentRequest.signal,
            });
            if (!response.ok) throw new Error('Could not search your catalogue. Try again.');
            const data = await response.json();
            if (currentRequest !== request) return;
            for (const entry of data.results) {
                const item = document.createElement('li');
                item.className = 'list-group-item';
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-link text-start text-break p-0';
                button.textContent = entry.label;
                button.addEventListener('click', () => {
                    id.value = entry.id;
                    label.textContent = entry.label;
                    clear.hidden = false;
                    results.replaceChildren();
                    more.hidden = true;
                    status.textContent = 'Translation selected. Save the question to keep this link.';
                    clear.focus();
                });
                item.append(button);
                results.append(item);
            }
            nextPage = data.next_page;
            more.hidden = !nextPage;
            status.textContent = results.children.length ? 'Choose a related translation from these questions.' : 'No questions matched. Try another search.';
        } catch (error) {
            if (error.name !== 'AbortError') status.textContent = error.message;
        }
    }
    search.addEventListener('click', () => find());
    query.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        find();
    });
    more.addEventListener('click', () => { if (nextPage) find(nextPage); });
    clear.addEventListener('click', () => {
        id.value = '';
        label.textContent = 'No related translation selected.';
        clear.hidden = true;
        query.focus();
    });
    window.addEventListener('pagehide', () => request?.abort());
}

for (const form of document.querySelectorAll('[data-catalogue-bulk]')) {
    const all = form.querySelector('[data-select-page]');
    const boxes = [...form.querySelectorAll('[name="version_ids[]"]')];
    const count = form.querySelector('[data-selected-count]');
    if (!all || !count) continue;
    form.querySelector('[data-select-page-control]').hidden = false;
    function update() {
        const selected = boxes.filter((box) => box.checked).length;
        count.textContent = `${selected} selected`;
        all.checked = selected > 0 && selected === boxes.length;
        all.indeterminate = selected > 0 && selected < boxes.length;
    }
    all.addEventListener('change', () => {
        for (const box of boxes) box.checked = all.checked;
        update();
    });
    for (const box of boxes) box.addEventListener('change', update);
    update();
}
