<?php
namespace App\Http\Controllers;

use App\Models\{Company,PosTransaction,PosTransactionItem,RestaurantOrder,RestaurantOrderItem};
use App\Support\PosReceiptOptions;
use Illuminate\Http\Request;

/** Read-only, synthetic output rendered by the actual print templates. */
final class PosPrintDesignController extends Controller
{
    public function preview(Request $request)
    {
        $data=$request->validate(array_merge(PosReceiptOptions::rules(),[
            'kind'=>'required|in:receipt,kot','stream'=>'required|in:local,pra','paper'=>'nullable|in:58mm,80mm',
            'sample'=>'nullable|in:dine_in,takeaway,delivery',
        ]));
        $source=Company::findOrFail(app('currentCompanyId'));
        \App\Services\HotelSettingsProfile::assertWrite($source,auth('pos')->user());
        abort_unless(auth('pos')->user() && !auth('pos')->user()->posCashierBlocked(),403);
        $company=clone $source;
        $company->invoice_display_prefs=PosReceiptOptions::merge($company->invoice_display_prefs ?? [],$request);
        $this->samplePreferences($company, $request, $data['stream']);
        $paper=$data['paper'] ?? ($company->receipt_printer_size==='58mm'?'58mm':'80mm');
        app()->setLocale('en');
        $bill = new PosTransaction([
            'company_id' => $company->id, 'invoice_number' => 'PREVIEW-ONLY', 'invoice_mode' => 'pra',
            'pra_status' => $data['stream'] === 'pra' ? 'pending' : null,
            'payment_method' => 'cash', 'subtotal' => 500, 'tax_rate' => 16,
            'tax_amount' => 80, 'discount_amount' => 0, 'total_amount' => 580,
            'order_type' => 'delivery', 'customer_name' => 'Sample customer',
            'customer_phone' => '000-000-0000', 'delivery_address' => 'Sample delivery address',
        ]);
        $bill->id=0;$bill->created_at=now();
        $bill->setRelation('company',$company);
        $bill->setRelation('items',collect([new PosTransactionItem(['item_name'=>'Sample full product name with options','item_type'=>'product','quantity'=>2,'unit_price'=>250,'subtotal'=>500,'special_notes'=>'Sample item instruction'])]));
        $bill->setRelation('creator',(object)['name'=>'Sample cashier']);
        $bill->setRelation('terminal',(object)['terminal_name'=>'Sample terminal']);$bill->setRelation('rider',null);$bill->setRelation('payments',collect());
        $bill->setRelation('restaurantOrder',null);
        if ($data['kind']==='receipt') {
            $html=view('pos.receipts.receipt_'.$paper,['company'=>$company,'transaction'=>$bill,'designSample'=>true])->render();
        } else {
            $sample = $data['sample'] ?? ($data['stream'] === 'local' ? 'takeaway' : 'delivery');
            if (($request->input('receipt_options_'.$data['stream'].'.kot_design') ?? '') === 'table_first') {
                $sample = 'dine_in';
            }
            $order=new RestaurantOrder(['company_id'=>$company->id,'order_number'=>'PREVIEW-ONLY','order_type'=>$sample,'customer_name'=>'Sample customer','kot_print_count'=>1]);
            $order->id=0;$order->created_at=now();$order->setRelation('table',$sample === 'dine_in' ? (object)['table_number'=>'T-07'] : null);$order->setRelation('creator',(object)['name'=>'Sample cashier']);
            $item=new RestaurantOrderItem(['item_name'=>'Sample meal with complete long name','item_type'=>'product','quantity'=>2,'special_notes'=>'Sample item instruction']);
            $item->id=1;$order->setRelation('items',collect([$item]));
            $html=view('pos.restaurant.kitchen-ticket',['company'=>$company,'order'=>$order,'ticketItems'=>collect([$item]),'designBill'=>$bill,'grouped'=>collect(['ALL'=>collect([$item])]),'stationLabel'=>null,'delta'=>false,'newItemIds'=>collect()])->render();
        }
        // The real barcode is produced by a print script. A preview must never encode a kitchen job ID.
        if ($data['kind'] === 'kot') {
            $html = str_replace('<svg id="kotBarcode"></svg>', self::sampleBarcode(), $html);
            $html = str_replace(__('pos.kot_scan_to_clear'), 'Sample barcode · DEMO', $html);
        }
        // Sandboxed by the settings UI; no auto_print flag and no print queue writes.
        $html=str_replace('<body>','<body data-sample-order="'.($sample ?? 'delivery').'"><p style="border:2px solid #000;padding:4px;font-weight:bold;text-align:center">DESIGN PREVIEW — NOT A SALE / TAX INVOICE</p>',$html);
        $html=preg_replace('#<script\b[^>]*>.*?</script>#is','',$html);
        // KOT paper here is only a sample viewport. No change to a printer, queue, or kitchen template.
        $narrow = $data['kind'] === 'kot' && ($data['paper'] ?? null) === '58mm';
        $css = '@media screen{html body{margin-inline:auto!important;max-width:100%!important;box-sizing:border-box}}';
        if ($narrow) {
            $css .= '@page{size:58mm auto;margin:0}html body{width:58mm!important;max-width:58mm!important}'
                .'@media print{html body{width:50mm!important;max-width:50mm!important}}';
        }
        $html = str_replace('</head>', '<style>'.$css.'</style></head>', $html);
        return response($html)->header('Cache-Control','no-store, private')
            ->header('Content-Security-Policy', "sandbox; default-src 'self' data:; script-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data:");
    }

    private function samplePreferences(Company $company, Request $request, string $stream): void
    {
        $data = $request->validate([
            'rp_font_family' => 'sometimes|in:legacy,sans,mono',
            'rp_item_text' => 'sometimes|in:legacy,compact,large',
            'rp_left_margin_mm' => 'sometimes|integer|between:0,30',
            'rp_kot_left_margin_mm' => 'sometimes|integer|between:0,30',
            'rp_receipt_theme' => 'sometimes|in:'.implode(',', \App\Support\PosReceiptThemes::keys()),
            'rp_kot_theme' => 'sometimes|in:'.implode(',', \App\Support\PosKotThemes::keys()),
        ]);
        $prefs = $company->invoice_display_prefs ?? [];
        $style = $prefs['pos_style'] ?? [];
        if (isset($data['rp_receipt_theme'])) {
            $style = array_replace($style, \App\Support\PosReceiptThemes::apply($data['rp_receipt_theme'], $company->posReceiptStyle()));
        }
        foreach (['font_family', 'item_text'] as $key) {
            if (isset($data['rp_'.$key])) $style[$key] = $data['rp_'.$key];
        }
        foreach (['wide_names', 'show_logo', 'logo_finals_only', 'show_menu_qr'] as $key) {
            if ($request->has('rp_'.$key)) $style[$key] = $request->boolean('rp_'.$key);
        }
        $prefs['pos_style'] = $style;
        $panel = $company->posReceiptPrefs($stream);
        $prefix = $stream === 'pra' ? 'rp_' : 'lp_';
        foreach (['address','ntn','email','mobile','cashier','business_name','developed_by','verify_line','footer','tax'] as $key) {
            $field = $prefix.'show_'.$key;
            if ($request->has($field)) $panel['show_'.$key] = $request->boolean($field);
        }
        if ($stream === 'pra' && $request->has('rp_show_tax')) $company->pos_receipt_show_tax = $request->boolean('rp_show_tax');
        $prefs[$stream === 'pra' ? 'pos' : 'pos_local'] = $panel;
        $company->invoice_display_prefs = $prefs;
        if (isset($data['rp_kot_theme'])) {
            $pair = \App\Support\PosKotThemes::apply($data['rp_kot_theme'], [
                'compact'=>$company->kot_compact, 'align'=>$company->kot_align_center,
            ]);
            $company->kot_compact = $pair['compact'];
            $company->kot_align_center = $pair['align'];
        }
        foreach (['customer','orderby','barcode','footer','kitchen_notes'] as $key) {
            $field = 'kot_show_'.$key;
            if ($request->has('rp_'.$field)) $company->$field = $request->boolean('rp_'.$field);
        }
        if ($request->has('rp_align_center')) $company->receipt_align_center = $request->boolean('rp_align_center');
        if (isset($data['rp_left_margin_mm'])) $company->receipt_left_margin_mm = (int) $data['rp_left_margin_mm'];
        if (isset($data['rp_kot_left_margin_mm'])) $company->kot_left_margin_mm = (int) $data['rp_kot_left_margin_mm'];
    }

    private static function sampleBarcode(): string
    {
        // Fixed Code 39 *DEMO*. No scanner action, network request or executable markup.
        $bars = '';
        $x = 10;
        foreach (['bSbsBsBsb','bsbsBSbsB','BsbsBSbsb','BsBsbsbSb','BsbsBsbSb','bSbsBsBsb'] as $symbol) {
            foreach (str_split($symbol) as $part) {
                $width = ctype_upper($part) ? 3 : 1;
                if (strtolower($part) === 'b') $bars .= '<rect x="'.$x.'" width="'.$width.'" height="24"/>';
                $x += $width;
            }
            ++$x;
        }
        return '<svg data-sample-barcode="DEMO" role="img" aria-label="Sample barcode" viewBox="0 0 115 24">'.$bars.'</svg>';
    }
}
