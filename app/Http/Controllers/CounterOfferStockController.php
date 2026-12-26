<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;

final class CounterOfferStockController
{
    public function __invoke(Request $request)
    {
        $input = $request->validate(['lease_id'=>'required|integer','delegate_lease_id'=>['sometimes','required','string','regex:/^[1-9][0-9]{0,17}$/D'],'lease_token'=>'required|string|max:200',
            'journal'=>'required|uuid','product_id'=>'required|integer','units'=>'required|integer|between:1,9999',
            'version'=>'required|string|max:255','price'=>'required|numeric|min:0.01','percent'=>'required|numeric|between:0,99.99']);
        \App\Services\CounterOfferStock::allocate(auth('pos')->user(),$input);
        return response()->json(['success'=>true]);
    }
}
