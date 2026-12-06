<div class="mt-3" x-show="discountAllowed(item)" x-cloak>
    <label :for="'trade-discount-' + index" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Trade Discount</label>
    <div class="flex flex-wrap gap-2">
        <input type="number" :id="'trade-discount-' + index" min="0" step="0.01" placeholder="0.00"
            :max="item.discountMode === 'percent' ? 99.99 : Math.max(0, window.diSpecialTax.round(discountGross(item) - 0.01, 2))"
            x-model="item.discountInput" @input="calcTax(index)" :disabled="!discountAllowed(item)"
            x-effect="$el.setCustomValidity(tradeDiscount(item) > 0 && tradeDiscount(item) >= discountGross(item) ? 'Discount must be less than the gross line value.' : '')"
            class="w-32 rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
        <select x-model="item.discountMode" @change="calcTax(index)" :disabled="!discountAllowed(item)" aria-label="Trade discount unit"
            class="rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
            <option value="amount">PKR per line</option>
            <option value="percent">% of line</option>
        </select>
    </div>
    <p x-show="tradeDiscount(item) > 0" class="mt-1 text-xs text-gray-600 dark:text-gray-300">
        Gross PKR <span x-text="discountGross(item).toFixed(2)"></span>
        − discount PKR <span x-text="tradeDiscount(item).toFixed(2)"></span>
    </p>
    <input type="hidden" :name="'items[' + index + '][discount]'" :value="tradeDiscount(item).toFixed(2)" :disabled="!discountAllowed(item)">
</div>
