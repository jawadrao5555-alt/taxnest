                discountAllowed(item) {
                    return this.document_type === 'Sale Invoice' && !item.selling_packing_id && !item.packing_history
                        && !item.source_invoice_item_id && !window.diSpecialTax.getRule(item);
                },
                discountGross(item) {
                    const quantity = window.diSpecialTax.round(Number(item.quantity || 0), 4);
                    return window.diSpecialTax.round(this.effectivePrice(item) * quantity, 2);
                },
                tradeDiscount(item) {
                    if (!this.discountAllowed(item)) return 0;
                    const input = Number(item.discountInput || 0);
                    return window.diSpecialTax.round(item.discountMode === 'percent' ? this.discountGross(item) * input / 100 : input, 2);
                },
                discountedSubtotal(item, subtotal) {
                    const discount = this.tradeDiscount(item);
                    return discount > 0 ? window.diSpecialTax.round(this.discountGross(item) - discount, 2) : subtotal;
                },
                itemsForChecks() {
                    return this.items.map(item => ({ ...item, discount: this.tradeDiscount(item) }));
                },
                hasTradeDiscount() {
                    return this.items.some(item => this.tradeDiscount(item) > 0);
                },
