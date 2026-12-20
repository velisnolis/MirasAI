<?php
/** @var string $lookup */
?>
<style>
.mirasai-access {margin:18px 0;padding:16px;background:var(--body-bg,#fff);border:1px solid #adb5bd;border-radius:6px;overflow-wrap:anywhere}
.mirasai-access summary {cursor:pointer;font-weight:600;padding:8px 0}
.mirasai-access details details {border-top:1px solid #adb5bd;padding:6px 0}
.mirasai-access form {max-width:1120px}
.mirasai-access .access-grid {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:16px;margin:12px 0 20px;align-items:start}
.mirasai-access .access-grid>* {min-width:0}
.mirasai-access .access-grid label:not(fieldset label) {display:grid;gap:4px;font-weight:500;min-width:0}
.mirasai-access .access-grid :is(input:not([type=checkbox]),select) {box-sizing:border-box;width:100%;min-width:0;max-width:100%;margin:0;min-height:36px}
.mirasai-access [data-picker] select {margin-top:4px}
.mirasai-access .access-tools {grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr))}
.mirasai-access h3 {font-size:1.12em;margin:20px 0 8px;padding-top:16px;border-top:1px solid #adb5bd}
.mirasai-access fieldset {margin:0;padding:0;border:none}
.mirasai-access legend {float:none;font-size:1em;font-weight:600;margin:0 0 6px}
.mirasai-access fieldset label {display:flex;align-items:flex-start;gap:8px;padding:5px 0;line-height:1.5}
.mirasai-access fieldset input[type=checkbox] {flex:none;margin:2px 0 0}
.mirasai-access button {scroll-margin-block:8rem;white-space:normal;height:auto}
.mirasai-access .access-selected button.button {box-sizing:border-box;margin:4px 4px 0 0;max-width:calc(100% - 4px);white-space:normal;overflow-wrap:anywhere;height:auto;line-height:1.5;padding-block:6px}
.mirasai-access .access-actions {display:flex;gap:8px;flex-wrap:wrap;margin:20px 0 8px}
.mirasai-access .access-actions button[value=revoke] {margin-inline-start:auto;color:#b32d2e;border-color:currentColor}
</style>
<script>
document.addEventListener('DOMContentLoaded', () => {
    for (const form of document.querySelectorAll('.mirasai-access form')) {
        const role = form.elements['access[role]'];
        const applyProfile = () => {
            for (const box of form.querySelectorAll('[data-level]')) {
                box.disabled = Number(box.dataset.level) > role.selectedIndex;
                if (box.disabled) box.checked = false;
            }
        };
        applyProfile();
        role.addEventListener('change', applyProfile);
        const preset = form.querySelector('[data-preset]');
        form.querySelector('[data-apply]').addEventListener('click', () => {
            if (!preset.value) return;
            const tools = preset.value.split(',');
            role.value = 'viewer';
            applyProfile();
            for (const box of form.querySelectorAll('[data-level]')) {
                box.checked = !box.disabled && tools.includes(box.value);
            }
            preset.value = '';
        });
        form.addEventListener('submit', event => {
            if (event.submitter?.value === 'revoke') return;
            const tools = [...form.querySelectorAll('[data-level]:checked')].map(box => box.value);
            const value = key => form.elements['access[' + key + ']'].value.trim();
            const alert = form.querySelector('[role=alert]');
            let message = '';
            if (!tools.length) message = 'Marca almenys una eina.';
            else if (form.querySelector('[data-scoped]:checked') && !value('ids') && !value('categories'))
                message = 'Selecciona almenys un contingut o una categoria.';
            else if (tools.some(t => t.startsWith('fields/')) && !value('fields'))
                message = 'Tria els camps o desmarca les eines de camps.';
            else if (tools.some(t => t.startsWith('style/')) && !value('style_vars')) {
                form.querySelector('details').open = true;
                message = 'Indica les variables de color o desmarca les eines de colors globals.';
            }
            alert.hidden = !message;
            alert.textContent = message;
            if (message) event.preventDefault();
        });
        for (const picker of form.querySelectorAll('[data-picker]')) {
            const kind = picker.dataset.picker;
            const input = picker.querySelector('input');
            const selected = picker.querySelector('.access-selected');
            const search = picker.querySelector('input[type=search]');
            const results = picker.querySelector('select');
            const single = kind === 'user_id';
            const values = new Map(input.value.split(',').filter(Boolean).map(id => [id, '#' + id]));
            function draw() {
                selected.replaceChildren();
                input.value = [...values.keys()].join(',');
                for (const [id, label] of values) {
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'button btn btn-outline-secondary';
                    remove.textContent = label + ' ×';
                    remove.setAttribute('aria-label', 'Treu ' + label);
                    remove.onclick = () => { values.delete(id); draw(); search.focus(); };
                    selected.append(remove);
                }
                search.required = single && !values.size;
                search.setCustomValidity(single && !values.size ? 'Selecciona un usuari de la llista.' : '');
            }
            draw();
            let timer, sequence = 0;
            function lookup() {
                const request = ++sequence;
                clearTimeout(timer);
                results.replaceChildren(new Option('Cercant…', ''));
                timer = setTimeout(async () => {
                    const body = new FormData();
                    for (const token of form.querySelectorAll('input[type=hidden]:not([name^="access["])')) {
                        body.append(token.name, token.value);
                    }
                    body.append('access_lookup', kind);
                    body.append('q', search.value.trim());
                    try {
                        const response = await fetch(<?= json_encode($lookup, JSON_HEX_TAG) ?>, {method:'POST', body});
                        if (!response.ok) throw Error();
                        const items = Object.entries(await response.json());
                        if (request !== sequence) return;
                        results.replaceChildren(new Option(items.length === 30 ? 'Primers 30 · afina la cerca' : items.length ? 'Selecciona…' : 'Cap coincidència', ''));
                        for (const [id, name] of items.sort((a,b) => a[1].localeCompare(b[1]))) {
                            const label = name + ' · #' + id;
                            results.add(new Option(label, id));
                            if (values.has(id)) values.set(id, label);
                        }
                        draw();
                    } catch {
                        if (request === sequence) results.replaceChildren(new Option('Error de cerca. Torna-ho a provar.', ''));
                    }
                }, 200);
            }
            search.addEventListener('focus', lookup);
            search.addEventListener('input', lookup);
            search.addEventListener('keydown', event => {
                if (event.key === 'Enter') { event.preventDefault(); results.focus(); }
            });
            results.addEventListener('change', () => {
                if (!results.value) return;
                if (single) values.clear();
                values.set(results.value, results.selectedOptions[0].text);
                draw();
                results.selectedIndex = 0;
                search.value = '';
                lookup();
            });
            form.closest('details').addEventListener('toggle', event => {
                if (event.target.open && results.options.length === 1) lookup();
            });
        }
    }
});
</script>
