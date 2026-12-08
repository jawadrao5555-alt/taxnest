@if($discountedLine)
<div>
    Gross PKR {{ number_format($discountedLine['grossValue'], 2) }} ·
    Trade discount PKR {{ number_format($discountedLine['discount'], 2) }} ·
    Net PKR {{ number_format($discountedLine['valueSalesExcludingST'], 2) }} ·
    GST PKR {{ number_format($discountedLine['salesTaxApplicable'], 2) }}
</div>
@endif
