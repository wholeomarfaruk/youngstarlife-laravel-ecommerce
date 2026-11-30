<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Phone / browser web-push for the signed-in staff member (layouts.ops registers /sw.js and posts the subscription here). */
class PushSubscriptionController extends Controller
{
    public function __invoke(Request $request)
    {
        $request->validate(['endpoint' => 'required|string|max:1000', 'keys.p256dh' => 'nullable|string', 'keys.auth' => 'nullable|string', 'contentEncoding' => 'nullable|string|max:20']);
        $request->user()->updatePushSubscription($request->endpoint, $request->input('keys.p256dh'), $request->input('keys.auth'), $request->contentEncoding);
        return response()->json(['status' => 'success']);
    }
}
