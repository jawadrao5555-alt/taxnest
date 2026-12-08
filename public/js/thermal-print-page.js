(() => {
    'use strict';

    const paper = document.querySelector('meta[name="taxnest-print-paper"]')?.content;
    if (paper !== '58mm' && paper !== '80mm') return;

    const page = document.createElement('style');
    document.head.append(page);
    const millimetresPerPixel = 25.4 / 96;

    function measurePrintHeight() {
        const restore = [];
        const layout = document.createElement('style');
        layout.textContent = `html { width: ${paper} !important; height: auto !important; min-height: 0 !important; }`;
        document.head.append(layout);
        try {
            // Chromium fires beforeprint before switching to print media.
            // Apply the document's print rules for the measurement, in place,
            // so their order and precedence against the base rules are retained.
            for (const sheet of document.styleSheets) {
                let rules;
                try { rules = sheet.cssRules; } catch { continue; }
                for (const rule of rules) {
                    if (!(rule instanceof CSSMediaRule)) continue;
                    const media = rule.media.mediaText;
                    if (media !== 'print' && media !== 'screen') continue;
                    rule.media.mediaText = media === 'print' ? 'all' : 'not all';
                    restore.push(() => { rule.media.mediaText = media; });
                }
            }
            const body = document.body;
            const bounds = body.getBoundingClientRect();
            let bottom = Math.max(bounds.bottom, bounds.top + body.scrollHeight);
            for (const element of body.querySelectorAll('*')) {
                const rect = element.getBoundingClientRect();
                if (rect.width && rect.height) bottom = Math.max(bottom, rect.bottom);
            }
            return Math.max(20, Math.ceil((bottom + window.scrollY) * millimetresPerPixel) + 3);
        } finally {
            for (const reset of restore) reset();
            layout.remove();
        }
    }

    window.addEventListener('beforeprint', () => {
        page.textContent = '';
        const height = measurePrintHeight();
        if (height <= 2000) page.textContent = `@page { size: ${paper} ${height}mm; }`;
    });
    window.addEventListener('afterprint', () => { page.textContent = ''; });
})();
