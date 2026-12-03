<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>iPay88 mock: request rejected</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-6 font-sans">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="bg-red-700 text-white px-6 py-4">
            <div class="text-xs uppercase tracking-wider text-red-200">Local mock · not iPay88</div>
            <div class="text-lg font-semibold">Payment request rejected</div>
        </div>
        <div class="p-6 space-y-3">
            <div class="rounded-lg bg-red-50 text-red-800 px-3 py-2 font-medium">{{ $error }}</div>
            <p class="text-sm text-slate-500">iPay88 shows an error page like this one and doesn't send the buyer back. Check the fields and the signature source string: MerchantKey + MerchantCode + RefNo + Amount (no "." or ",") + Currency.</p>
            @if (! empty($fields['ResponseURL']))
                <a href="{{ $fields['ResponseURL'] }}" class="block text-center rounded-lg bg-slate-800 text-white py-2.5">Back to the merchant</a>
            @endif
        </div>
    </div>
</body>
</html>
