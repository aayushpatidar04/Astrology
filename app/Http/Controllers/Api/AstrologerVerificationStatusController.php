<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AstrologerVerificationStatusController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user()->load([
            'astrologer:id,user_id,status',
        ]);

        return response()->json([
            'status' => 'success',
            'user' => $user,
        ]);
    }
}
