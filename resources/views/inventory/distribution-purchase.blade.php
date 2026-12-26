<x-app-layout>
    <x-slot name="header">
        <a href="{{ route('suppliers.index') }}" class="underline">Suppliers</a>
        <h1 class="text-xl font-bold">Distribution rehearsal · {{ $vendor->name }}</h1>
    </x-slot>
    <main class="max-w-5xl mx-auto p-4 space-y-5">
        <p>Local test records only. Enter all prices and totals in minor units. A receipt changes stock and supplier liability together.</p>
        @if(session('success')) <p role="status">{{ session('success') }}</p> @endif
        @if($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
        <form method="get" class="flex flex-wrap items-center gap-3">
            <label>Currency <input name="currency" required pattern="[A-Z]{3}" maxlength="3" value="{{ $currency }}" class="w-24"></label>
            <button class="underline">View ledger</button>
            <strong>Payable {{ $balance }} {{ $currency }} minor units</strong>
        </form>
        @if($warehouses->isEmpty() || $units->isEmpty())
            <p>A warehouse and item unit are required for a purchase order.</p>
        @endif
        @foreach(collect([null])->concat($history->items()) as $doc)
            <article class="bg-white text-gray-900 rounded-lg border p-4 space-y-3">
                @if($doc)
                    <h2 class="font-bold">{{ ucfirst($doc->kind) }} {{ $doc->reference }} · #{{ $doc->id }}</h2>
                    <p>Warehouse #{{ $doc->warehouse_id }} · Item #{{ $doc->item_id }} · {{ $doc->base_units }} base units · {{ $doc->damaged_units }} damaged · {{ $doc->unit_minor }} per base unit</p>
                    <p>Liability change {{ $doc->payable_minor }} {{ $currency }} minor units
                        @if($doc->parent_id) · Original #{{ $doc->parent_id }} · Movement #{{ $doc->movement_id }} @endif
                        @if($doc->expiry) · Expires {{ $doc->expiry }} @endif
                    </p>
                @endif
                @if($vendor->is_active && $doc?->kind !== 'credit' && ($doc || ($warehouses->isNotEmpty() && $units->isNotEmpty())))
                @php($kind = !$doc ? 'order' : ($doc->kind === 'order' ? 'receipt' : 'credit'))
                <details>
                    <summary class="cursor-pointer font-semibold text-emerald-800">{{ ['order'=>'Create purchase order','receipt'=>'Receive against this order','credit'=>'Return against this receipt'][$kind] }}</summary>
                    <form method="post" action="{{ route('distribution.purchase', $vendor->id) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                        @csrf
                        <input type="hidden" name="currency" value="{{ $currency }}">
                        <input type="hidden" name="key" value="{{ Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="kind" value="{{ $kind }}">
                        @if(!$doc)
                            <label>Warehouse <select class="block w-full" name="warehouse" required>
                                @foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach
                            </select></label>
                            <label>Item and unit <select class="block w-full" name="unit" required>
                                @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->sku }} · {{ $unit->name }} · {{ $unit->code }} × {{ $unit->base_units_per_unit }}</option>@endforeach
                            </select></label>
                        @else
                            <input type="hidden" name="parent" value="{{ $doc->id }}">
                        @endif
                        <label>{{ ['order'=>'Order number','receipt'=>'Invoice number','credit'=>'Credit note number'][$kind] }} <input class="block w-full" name="reference" required maxlength="64"></label>
                        <label>{{ ['order'=>'Ordered quantity','receipt'=>'Received including damage (× '.($doc?->factor).' base units)','credit'=>'Returned base units'][$kind] }} <input class="block w-full" name="quantity" required inputmode="decimal"></label>
                        @if($kind === 'receipt')
                            <label>Damaged quantity in order units <input class="block w-full" name="damaged" required value="0"></label>
                            <label>Expiry (optional) <input class="block w-full" type="date" name="expiry"></label>
                        @endif
                        <label>{{ ['order'=>'Price per base unit','receipt'=>'Invoice total for accepted units','credit'=>'Credit total'][$kind] }} ({{ $currency }} minor units) <input class="block w-full" name="amount" required inputmode="numeric" pattern="[0-9]+"></label>
                        <button class="bg-emerald-700 rounded-lg text-white p-2">Post {{ $kind }}</button>
                    </form>
                </details>
                @endif
            </article>
        @endforeach
        {{ $history->links() }}
    </main>
</x-app-layout>
