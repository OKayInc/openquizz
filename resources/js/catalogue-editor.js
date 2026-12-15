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
