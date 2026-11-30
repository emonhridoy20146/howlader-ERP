{{--
    Cross-branch risk hints for the invoice form. Read-only: it never changes
    a form field. It watches the selected customer / guarantor ids and complete
    phone or NID numbers, and shows totals from every branch.
--}}
<script>
(function () {
	const url = @json(route('sales.invoices.customer-insight'));
	const money = (n) => Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
	const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
	const fullPhone = (v) => {
		let d = String(v || '').replace(/\D+/g, '');
		if (d.startsWith('880') && d.length === 13) d = '0' + d.slice(3);
		return /^01\d{9}$/.test(d) ? d : null;
	};
	const fullNid = (v) => {
		const d = String(v || '').replace(/\D+/g, '');
		return [10, 13, 17].includes(d.length) ? d : null;
	};
	const cache = new Map();

	async function fetchInsight(params) {
		const key = new URLSearchParams(params).toString();
		if (cache.has(key)) return cache.get(key);
		const promise = fetch(url + '?' + key, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
			.then((r) => (r.ok ? r.json() : { matches: [] }))
			.catch(() => ({ matches: [] }));
		cache.set(key, promise);
		return promise;
	}

	function render(panel, data, role) {
		const matches = (data && data.matches) || [];
		if (!matches.length) {
			panel.innerHTML = role === 'lookup' ? '<p class="text-[11px] text-slate-500">No existing customer with this number.</p>' : '';
			panel.classList.toggle('hidden', role !== 'lookup');
			return;
		}
		panel.innerHTML = matches.map((m) => block(m, role)).join('');
		panel.classList.remove('hidden');
	}

	function block(m, role) {
		const p = m.purchases, g = m.guarantees;
		const risky = p.overdue > 0 || g.overdue > 0;
		const tone = risky ? 'border-rose-200 bg-rose-50' : (p.due > 0 || g.due > 0 ? 'border-amber-200 bg-amber-50' : 'border-emerald-200 bg-emerald-50');
		let html = `<div class="rounded-md border ${tone} px-2.5 py-2 text-[11px] leading-relaxed text-slate-700">`;
		html += `<div class="flex flex-wrap items-center justify-between gap-1"><span class="font-semibold text-slate-900">${esc(m.customer.name)}${role === 'lookup' ? ' · already a customer' : ''}</span>`;
		html += `<span class="font-medium">${p.invoices} open invoice(s) · Due ${money(p.due)}${p.overdue > 0 ? ` · <span class="text-rose-700">Overdue ${money(p.overdue)}</span>` : ''}</span></div>`;
		if (p.branches.length) {
			html += '<ul class="mt-1 space-y-0.5">' + p.branches.map((b) =>
				`<li>${esc(b.branch)}: ${b.invoices} inv · Due ${money(b.due)}${b.overdue > 0 ? ` · <span class="font-semibold text-rose-700">Overdue ${money(b.overdue)}</span>` : ''}${b.last_purchase ? ` · last ${esc(b.last_purchase)}` : ''}</li>`
			).join('') + '</ul>';
		} else {
			html += '<p class="mt-0.5 text-slate-500">No open invoices in any branch.</p>';
		}
		if (g.count > 0) {
			html += `<div class="mt-1.5 border-t border-slate-200 pt-1"><span class="font-semibold">Guarantor for ${g.count} customer(s)</span> · Due ${money(g.due)}${g.overdue > 0 ? ` · <span class="font-semibold text-rose-700">Overdue ${money(g.overdue)}</span>` : ''}`;
			html += '<ul class="mt-0.5 space-y-0.5">' + g.customers.slice(0, 6).map((c) =>
				`<li>${esc(c.name)} (${esc(c.branches.join(', '))}) · Due ${money(c.due)}${c.overdue > 0 ? ` · <span class="text-rose-700">Overdue ${money(c.overdue)}</span>` : ''}</li>`
			).join('') + (g.customers.length > 6 ? `<li class="text-slate-500">+${g.customers.length - 6} more</li>` : '') + '</ul></div>';
		}
		return html + '</div>';
	}

	function watchValue(getValue, onChange) {
		let last = getValue();
		if (last) onChange(last);
		setInterval(() => {
			const v = getValue();
			if (v !== last) { last = v; onChange(v); }
		}, 700);
	}

	function bindNumberInput(input, panel, kind) {
		if (!input || !panel) return;
		let timer = null;
		const run = () => {
			const v = kind === 'nid' ? fullNid(input.value) : fullPhone(input.value);
			if (!v) { panel.classList.add('hidden'); panel.innerHTML = ''; return; }
			fetchInsight({ [kind]: v }).then((d) => render(panel, d, 'lookup'));
		};
		input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 350); });
		run();
	}

	function makePanel(after, id) {
		if (!after) return null;
		const el = document.createElement('div');
		el.id = id;
		el.className = 'mt-1.5 hidden space-y-1.5';
		after.insertAdjacentElement('afterend', el);
		return el;
	}

	document.addEventListener('DOMContentLoaded', () => {
		// Selected customer on the invoice.
		const customerHidden = document.getElementById('customer-id-hidden');
		const customerPanel = makePanel(document.getElementById('customer-combobox-wrap'), 'customer-insight-panel');
		if (customerHidden && customerPanel) {
			watchValue(() => customerHidden.value.trim(), (id) => {
				if (!id) { customerPanel.classList.add('hidden'); customerPanel.innerHTML = ''; return; }
				fetchInsight({ customer_id: id }).then((d) => render(customerPanel, d, 'customer'));
			});
		}

		// New customer drawer: complete phone number.
		const drawerPhone = document.querySelector('#customer-drawer input[name="phone"]');
		bindNumberInput(drawerPhone, makePanel(drawerPhone, 'customer-drawer-insight'), 'phone');

		// Existing customer picked as guarantor.
		const guarantorHidden = document.querySelector('input[name="guarantor_id"]');
		const guarantorWrap = document.getElementById('guarantor-select-wrap');
		const guarantorPanel = makePanel(guarantorWrap, 'guarantor-insight-panel');
		if (guarantorHidden && guarantorPanel) {
			watchValue(() => guarantorHidden.value.trim(), (id) => {
				if (!id) { guarantorPanel.classList.add('hidden'); guarantorPanel.innerHTML = ''; return; }
				fetchInsight({ customer_id: id }).then((d) => render(guarantorPanel, d, 'guarantor'));
			});
		}

		// New guarantor: complete phone or NID.
		const gPhone = document.getElementById('drawer-guarantor-phone');
		bindNumberInput(gPhone, makePanel(gPhone, 'guarantor-phone-insight'), 'phone');
		const gNid = document.getElementById('drawer-guarantor-nid-new');
		bindNumberInput(gNid, makePanel(gNid, 'guarantor-nid-insight'), 'nid');
	});
})();
</script>
