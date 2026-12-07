@isset($dailyEvidence)
@php
    $plain = app(\App\Services\LiveOps\PlainDailyReport::class)->build($report, $dailyEvidence);
@endphp
<section id="plain-daily" class="mb-6 rounded-xl border border-indigo-500 p-4 text-gray-100">
    <div class="flex flex-wrap items-center gap-3">
        <label>Language / زبان
            <select data-language class="rounded bg-gray-950 text-white">
                <option value="en">English</option><option value="ur">اردو</option><option value="roman">Roman Urdu</option>
            </select>
        </label>
        <button type="button" data-copy class="rounded bg-indigo-600 px-4 py-2 text-white">Copy summary</button>
        <span role="status" aria-live="polite"></span>
    </div>
    <p data-note class="my-3 text-sm"></p>
    <label class="block"><span data-label></span>
        <select data-item class="block w-full rounded bg-gray-950 text-white"></select>
    </label>
    <textarea readonly data-preview aria-label="Shareable report" class="mt-3 w-full rounded bg-gray-950 p-3 text-base leading-relaxed text-white" rows="10">{{ $plain['en']['header'] }}{{ "\n\n".implode("\n\n",$plain['en']['items']) }}</textarea>
</section>
<script>
(() => {
    const reports = @json($plain);
    const root = document.getElementById('plain-daily');
    const get = selector => root.querySelector(selector);
    const language = get('[data-language]'), item = get('[data-item]'), preview = get('[data-preview]');
    const status = get('[role=status]'), copy = get('[data-copy]');
    const labels = {
        en: ['Copy summary','Copied','Text selected. Copy manually.','All findings','Choose what to share','Only the text below is copied. Review it before sharing. Technical details follow.'],
        ur: ['خلاصہ کاپی کریں','کاپی ہو گیا','متن منتخب ہے۔ خود کاپی کریں۔','تمام نکات','بھیجنے کے لیے نکتہ منتخب کریں','صرف نیچے والا متن کاپی ہوگا۔ بھیجنے سے پہلے پڑھ لیں۔ تکنیکی تفصیل الگ ہے۔'],
        roman: ['Summary copy karein','Copy ho gaya','Text select hai. Khud copy karein.','Tamam masail','Kya share karna hai','Sirf neeche wala text copy hoga. Bhejne se pehle parh lein. Technical tafseel alag hai.']
    };
    const changed = {
        en: 'The preview changed. Copy the current text again before sharing.',
        ur: 'متن بدل گیا ہے۔ بھیجنے سے پہلے موجودہ متن دوبارہ کاپی کریں۔',
        roman: 'Text badal gaya hai. Bhejne se pehle naya text dobara copy karein.'
    };
    function show() {
        const report = reports[language.value];
        const lines = item.value === 'all' ? report.items : [report.items[Number(item.value)]];
        preview.value = [report.header, ...lines].join('\n\n');
        status.textContent = '';
    }
    function render() {
        const lang = language.value, t = labels[lang], selected = item.value;
        root.dir = lang === 'ur' ? 'rtl' : 'ltr';
        root.lang = lang === 'roman' ? 'ur-Latn' : lang;
        copy.textContent = t[0];
        get('[data-label]').textContent = t[4];
        get('[data-note]').textContent = t[5];
        item.replaceChildren(new Option(t[3], 'all'));
        reports[lang].items.forEach((line,i) => item.add(new Option(line.slice(0,90), String(i))));
        item.value = selected || 'all';
        show();
    }
    try {
        const saved = localStorage.getItem('daily-language');
        if (['en','ur','roman'].includes(saved)) language.value = saved;
    } catch {}
    language.onchange = () => {
        try { localStorage.setItem('daily-language',language.value); } catch {}
        render();
    };
    item.onchange = show;
    copy.onclick = async () => {
        // Clipboard permission can take long enough for the selection to change.
        const text = preview.value;
        copy.disabled = true;
        status.textContent = '';
        try {
            await navigator.clipboard.writeText(text);
            status.textContent = preview.value === text ? labels[language.value][1] : changed[language.value];
        } catch {
            if (preview.value !== text) {
                status.textContent = changed[language.value];
                return;
            }
            preview.focus(); preview.select();
            status.textContent = labels[language.value][2];
        } finally {
            copy.disabled = false;
        }
    };
    render();
})();
</script>
@endisset
