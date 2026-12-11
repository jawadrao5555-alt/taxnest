<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/** A synthetic browser-only paper check. It never creates a sale or print job. */
class BrowserPrintCheckController extends Controller
{
    public function __invoke(Request $request)
    {
        $paper = $request->query('paper');
        abort_unless(in_array($paper, ['58mm', '80mm', 'a4'], true), 404);

        return response()->view('pos.browser-print-check', compact('paper'))
            ->header('Cache-Control', 'private, no-store');
    }
}
