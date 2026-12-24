// Keep the application's original controls and pagination as the source of truth.
(() => {
    const phone = matchMedia('(max-width: 960px)');
    const roots = ['main','sharedModalHost'].map(id => document.getElementById(id)).filter(Boolean);
    const element = (tag, text) => {
        const node = document.createElement(tag);
        node.textContent = text;
        return node;
    };
    const controls = 'button,a[href],input,select,textarea,[contenteditable=true]';
    const clean = node => node?.textContent.trim().replace(/\s+/g,' ') || '';
    function labelText(cell) {
        const label = cell.cloneNode(true);
        label.querySelectorAll('br').forEach(br => br.replaceWith(' / '));
        return clean(label);
    }
    const title = cell => clean(cell.querySelector('.bc-cell-stack > :first-child')) || clean(cell);
    const useful = value => value && !/^[—–-]$/.test(value);
    const join = (...parts) => parts.filter(useful).join(' · ');
    // Preserve the desktop table's merged vendor and asset cells without moving DOM nodes.
    const financeCells = new WeakMap();
    function summary(row, kind, labels, name) {
        const cells = financeCells.get(row) || row.cells;
        const read = i => cells[i] ? title(cells[i]) : '';
        const amount = (i, prefix) => useful(read(i)) ? prefix + ' ' + read(i) : '';
        switch (kind) {
            case 'expenses':
                return [read(1),join(read(2),read(0)),join(amount(4,'Outstanding'),read(6))];
            case 'assets':
                return [read(0),join(read(1),amount(2,'Units')),join(amount(3,'Cost'),amount(4,'Outstanding'))];
            case 'employees':
                return [read(0),amount(2,'Salary'),clean(cells[4].querySelector('.bc-cell-stack > :last-child'))];
            case 'loans':
                return [read(0),join(amount(1,'Outstanding'),amount(3,'Total due')),clean(cells[0].querySelector('.bc-cell-sub'))];
            case 'losses':
                return [read(0),join(read(2),read(1)),read(4)];
            case 'deductions':
                return [read(1),join(read(2),read(0))];
            case 'invoice': {
                // The expanded register separates date and tax type into their own columns.
                const customer = row.querySelector('[data-invoice-customer]');
                const balance = row.querySelector('[data-invoice-balance]');
                return [read(0), customer ? clean(customer) : read(1),
                    balance ? 'Outstanding ' + clean(balance) : amount(4,'Outstanding')];
            }
            case 'passbook':
                return [join(read(3),read(4)),read(7),join(read(0),read(2))];
            case 'daybook':
                return [join(read(3),read(2)),read(4),join(read(0),read(1),amount(5,'Dr'),amount(6,'Cr'))];
        }
        const values = [];
        const key = labels.findIndex(l => /narration|description|note|amount|total|stock|balance/i.test(l));
        for (const i of [name,key,...labels.keys()]) {
            const cell = cells[i];
            if (!cell || cell.querySelector('button') || /^(#|sr\.?|s\.?no\.?|actions?)$/i.test(labels[i])) continue;
            const value = title(cell);
            if (useful(value) && !values.includes(value)) values.push(value);
            if (values.length === 2) break;
        }
        return values;
    }
    let detail;
    function show(row) {
        const dialog = document.createElement('dialog');
        detail = dialog;
        dialog.sourceRow = row;
        dialog.className = 'phone-record';
        dialog.setAttribute('aria-label',row.getAttribute('aria-label'));
        const back = element('button','‹ Back');
        back.className = 'btn';
        back.onclick = () => dialog.close();
        const hero = document.createElement('header');
        const kind = row.closest('table').dataset.record;
        const category = {invoice:'Invoice',passbook:'Passbook',daybook:'Day book', expenses:'Expense', assets:'Fixed asset',
            employees:'Salary & payroll', loans:'Loan', losses:'Loss', deductions:'Deduction'}[kind] || 'Record';
        hero.append(element('small',category),element('h2',row.dataset.primary));
        if (row.dataset.secondary) hero.append(element('p',row.dataset.secondary));
        dialog.append(back,hero);
        const labels = row.closest('table').tHead.rows[0].cells;
        const list = document.createElement('dl');
        const actions = document.createElement('div');
        actions.className = 'phone-actions';
        for (const [index, cell] of Array.from(financeCells.get(row) || row.cells).entries()) {
            const copy = cell.cloneNode(true);
            copy.querySelectorAll('button[role=switch]').forEach(n => n.replaceWith(clean(n)));
            copy.querySelectorAll('button,a[href],script,.hidden,[hidden]').forEach(n => n.remove());
            copy.querySelectorAll('br,div,span').forEach(n => n.after(' '));
            const value = clean(copy);
            const label = labels[index];
            const caption = kind === 'passbook' && index === 7 ? 'Narration' : labelText(label);
            const parts = caption.split(' / ');
            const stack = copy.querySelector('.bc-cell-stack');
            const add = (key, text) => {
                const field = document.createElement('div');
                if (cell.classList.contains('num')) field.className = 'record-number';
                field.append(element('dt',key),element('dd',text));
                list.append(field);
            };
            if (stack && parts.length === 2 && stack.children.length === 2 && clean(stack.children[1]) && !cell.querySelector('button')) {
                add(parts[0],clean(stack.children[0]));
                add(parts[1],clean(stack.children[1]));
            } else if (value) add(stack && stack.children.length === 1 ? parts[0] : caption,value);
            for (const target of cell.querySelectorAll('button,a[href]')) {
                if (target.closest('.hidden,[hidden]') || target.style.display === 'none') continue;
                const button = element('button',clean(target) || target.title || target.getAttribute('aria-label') || clean(label));
                if (target.matches('[role=switch]')) {
                    const action = target.getAttribute('aria-checked') === 'true' ? 'Deactivate' : 'Activate';
                    button.textContent = action + (kind === 'employees' ? ' employee' : ' monthly expense');
                }
                button.className = 'btn ' + (target.classList.contains('danger') ? 'danger' : target.classList.contains('primary') ? 'primary' : '');
                button.disabled = target.disabled || target.getAttribute('aria-disabled') === 'true';
                button.onclick = () => {
                    dialog.close();
                    if (target.isConnected) target.click();
                };
                actions.append(button);
            }
        }
        dialog.append(list);
        if (actions.childElementCount) dialog.append(actions);
        document.body.append(dialog);
        dialog.onclose = () => { dialog.remove(); if (detail === dialog) detail = null; };
        dialog.showModal();
    }

    const financeKinds = new Set(['assets','employees','expenses','loans','losses','deductions']);
    function financeCard(row, values) {
        const card = document.createElement('button');
        card.type = 'button';
        card.className = 'finance-record';
        card.append(element('strong',values[0]));
        for (const value of values.slice(1)) card.append(element('span',value));
        card.onclick = () => show(row);
        return card;
    }

    function prepare(table) {
        const previous = table.previousElementSibling;
        if (previous?.classList.contains('finance-records')) previous.remove();
        const head = table.tHead?.rows;
        if (head?.length !== 1 || table.closest('.invoice-preview-section,.paper,.bc-ai-v-table') ||
            table.querySelector('table, input,select,textarea,[contenteditable=true]')) return;
        const labels = Array.from(head[0].cells,labelText);
        if (labels.length < 3 || [...head[0].cells].some(c => c.colSpan !== 1)) return;
        const name = labels.findIndex(l => /name|customer|supplier|product|employee|particular|description|party/i.test(l));
        const kind = table.dataset.record;
        const cards = financeKinds.has(kind) ? document.createElement('div') : null;
        const groupIndex = kind === 'assets' ? 0 : kind === 'expenses' ? 1 : -1;
        if (groupIndex < 0 && table.querySelector('[rowspan]')) return;
        let shared, remaining = 0;
        for (const body of table.tBodies) for (const row of body.rows) {
            if (groupIndex >= 0) {
                const cells = Array.from(row.cells);
                if (remaining && shared.parentNode.parentNode === body && cells.length === labels.length - 1) {
                    cells.splice(groupIndex,0,shared);
                    remaining--;
                } else {
                    shared = cells[groupIndex];
                    remaining = (shared?.rowSpan || 1) - 1;
                }
                financeCells.set(row,cells);
            }
            if ((financeCells.get(row) || row.cells).length !== labels.length || row.matches('[role]:not([data-summary]),[tabindex]:not([data-summary])') || row.querySelector('th') || row.hasAttribute('onclick')) continue;
            const values = summary(row,kind,labels,name).filter(useful);
            if (!values.length) continue;
            row.dataset.primary = values[0];
            row.dataset.secondary = values.slice(1).join('\n');
            row.dataset.summary = values.join('\n');
            row.tabIndex = 0;
            row.setAttribute('role','button');
            row.setAttribute('aria-label',values.join(', '));
            table.classList.add('phone-list');
            if (cards) cards.append(financeCard(row,values));
        }
        // Keep the original rows for details, actions, printing and desktop.
        if (cards?.childElementCount && cards.childElementCount === table.querySelectorAll('tbody > tr').length) {
            cards.className = 'finance-records';
            table.before(cards);
        }
    }
    function updateStep(section) {
        const launch = document.querySelector('[data-step="'+section.id+'"]');
        if (!launch || section.id === 'invoiceBasics') return;
        const recipient = section.id === 'recipient';
        const value = recipient ? section.querySelector('#place').value && section.querySelector('#customer').value.trim() :
            section.querySelector('#enableTransportToggle').checked && (section.querySelector('#transporter').value.trim() || 'Transport details');
        launch.textContent = value || (recipient ? 'Add customer' : 'Add transport');
    }
    function finish(section) {
        delete section.dataset.autoEnabled;
        section.classList.remove('phone-edit');
        updateStep(section);
        window.closeInvoiceCustomerSuggestions?.();
        document.querySelector('[data-step="'+section.id+'"]')?.focus();
    }
    function activate(event) {
        if (!phone.matches && !event.target.closest('.invoice-editor-section')) return;
        const row = phone.matches && event.target.closest('tr[data-summary]');
        if (row && !event.target.closest(controls)) {
            event.preventDefault();
            show(row);
            return;
        }
        const button = event.target.closest('button');
        if (!button) return;
        if (button.dataset.step) {
            const section = document.getElementById(button.dataset.step);
            section.classList.add('phone-edit');
            section.scrollTop = 0;
            section.querySelector('[data-return]').focus();
            const toggle = section.querySelector('#enableTransportToggle');
            if (toggle && !toggle.checked) {
                section.dataset.autoEnabled = 'true';
                toggle.click();
            }
        } else if (button.matches('[data-apply],[data-return]')) {
            const section = button.closest('.phone-section');
            if (!section) return;
            if (button.hasAttribute('data-apply')) {
                const customer = section.querySelector('#customer');
                if (customer && !customer.value.trim()) {
                    customer.focus();
                    window.msg('Customer name is required.',true);
                    return;
                }
                for (const field of section.querySelectorAll('input,select,textarea')) {
                    if (field.getClientRects().length && !field.reportValidity()) return;
                }
                window.previewInvoicePaper?.();
            }
            if (button.hasAttribute('data-return') && section.dataset.autoEnabled) {
                const toggle = section.querySelector('#enableTransportToggle');
                if (toggle.checked) toggle.click();
            }
            finish(section);
        }
    }

    const observer = new MutationObserver(changes => {
        if (detail && !detail.sourceRow.isConnected) detail.close();
        const tables = new Set();
        for (const change of changes) {
            const parent = change.target.closest('table');
            if (parent) tables.add(parent);
            for (const node of change.addedNodes) {
                if (node.nodeType !== 1) continue;
                if (node.matches('table')) tables.add(node);
                node.querySelectorAll('table').forEach(t => tables.add(t));
                node.querySelectorAll('.phone-section').forEach(updateStep);
            }
        }
        for (const table of tables) if (phone.matches && table.isConnected) prepare(table);
    });
    function resize() {
        observer.disconnect();
        detail?.close();
        for (const root of roots) {
            if (phone.matches) {
                root.querySelectorAll('table').forEach(prepare);
                root.querySelectorAll('.phone-section').forEach(updateStep);
                observer.observe(root,{childList:true,subtree:true});
            } else {
                root.querySelectorAll('.finance-records').forEach(list => list.remove());
                if (root.id === 'sharedModalHost') observer.observe(root,{childList:true});
                root.querySelectorAll('tr[data-summary]').forEach(row => {
                    for (const key of ['data-summary','data-primary','data-secondary','tabindex','role','aria-label']) row.removeAttribute(key);
                });
            }
        }
    }
    for (const root of roots) {
        root.addEventListener('click',activate);
        root.addEventListener('keydown',e => {
            if (e.target.matches('tr[data-summary]') && ['Enter',' '].includes(e.key)) activate(e);
        });
    }
    phone.addEventListener('change',() => {
        resize();
        if (window.currentPage === 'loss' && typeof databaseAuthenticated !== 'undefined' && databaseAuthenticated) window.render();
    });
    resize();
})();
