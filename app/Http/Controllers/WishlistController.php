<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class WishlistController extends Controller
{
    public function toggle(Request $request)
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
        ]);

        $product = Product::query()->find($data['product_id']);
        abort_unless($product, 404);

        $buyer = Auth::guard('buyer')->user();
        $existing = DB::table('wishlists')->where('buyer_id', $buyer->id)->where('product_id', $product->id)->first();

        if ($existing) {
            DB::table('wishlists')->where('id', $existing->id)->delete();

            return response()->json(['wished' => false]);
        }

        DB::table('wishlists')->insert([
            'buyer_id' => $buyer->id,
            'product_id' => $product->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['wished' => true]);
    }
}
