(() => {
    // Presentation only. This marker never grants authentication or capability.
    const match = /\bTaxNest(POS|FBRPos|DI|Waiter)App\//.exec(navigator.userAgent);
    if (!match) return;

    const [product, title] = {
        POS: ['pra', 'TaxNest PRA POS'],
        FBRPos: ['fbr', 'TaxNest FBR POS'],
        DI: ['di', 'TaxNest Digital Invoices'],
        Waiter: ['waiter', 'TaxNest Waiter'],
    }[match[1]];
    const root = document.documentElement;
    root.classList.add('tn-native-app');
    root.dataset.tnNativeProduct = product;
    document.title = title;
})();
