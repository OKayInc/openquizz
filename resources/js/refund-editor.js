const editor = document.querySelector('[data-refund-editor]');

if (editor) {
    const fee = document.getElementById('payment_required');
    const policy = document.getElementById('refund_policy');
    const rows = editor.querySelector('[data-refund-rows]');
    const template = editor.querySelector('[data-refund-template]');
    const add = editor.querySelector('[data-add-refund-tier]');
    const limit = Number(editor.dataset.maxTiers);
    let nextIndex = rows.children.length;

    function update() {
        editor.hidden = fee.value !== '1' || policy.value !== 'custom';
        editor.disabled = editor.hidden;
        add.disabled = rows.children.length >= limit;
    }

    fee.addEventListener('change', update);
    policy.addEventListener('change', update);
    add.addEventListener('click', () => {
        if (rows.children.length >= limit) return;
        const row = template.content.firstElementChild.cloneNode(true);
        for (const field of row.querySelectorAll('[name]')) {
            field.name = field.name.replace('__INDEX__', String(nextIndex));
        }
        nextIndex++;
        rows.append(row);
        row.querySelector('input').focus();
        update();
    });
    rows.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-remove-refund-tier]');
        if (!remove) return;
        remove.closest('[data-refund-tier]').remove();
        update();
        add.focus();
    });
    update();
}
