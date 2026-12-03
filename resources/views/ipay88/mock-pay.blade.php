<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>iPay88 mock payment page</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-6 font-sans">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="bg-red-700 text-white px-6 py-4">
            <div class="text-xs uppercase tracking-wider text-red-200">Local mock · not iPay88 · no real money</div>
            <div class="text-lg font-semibold">iPay88 payment page (mock)</div>
        </div>

        <form method="POST" action="{{ route('ipay88-mock.complete') }}" class="p-6 space-y-4">
            @foreach ($fields as $name => $value)
                <input type="hidden" name="request[{{ $name }}]" value="{{ $value }}">
            @endforeach

            <div>
                <div class="text-sm text-slate-500">Merchant {{ $fields['MerchantCode'] }} · Ref {{ $fields['RefNo'] }}</div>
                <div class="font-medium">{{ $fields['ProdDesc'] }}</div>
                <div class="text-sm text-slate-500">{{ $fields['UserName'] }} · {{ $fields['UserEmail'] }}</div>
            </div>
            <div class="text-3xl font-semibold">{{ $fields['Currency'] }} {{ $fields['Amount'] }}</div>
            <div class="rounded-lg bg-emerald-50 text-emerald-800 text-sm px-3 py-2">Request signature verified ({{ $fields['SignatureType'] ?: 'SHA256' }}).</div>

            <fieldset class="space-y-1.5">
                <legend class="text-sm text-slate-600 mb-1">Payment method</legend>
                @foreach ($methods as $id => $method)
                    <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-red-600 has-[:checked]:bg-red-50">
                        <input type="radio" name="payment_id" value="{{ $id }}" @checked($id == $selected)>
                        <span class="flex-1">{{ $method['name'] }}</span>
                        <span class="text-xs text-slate-400">PaymentId {{ $id }}</span>
                    </label>
                @endforeach
            </fieldset>

            <div class="space-y-2">
                <button name="outcome" value="success" class="w-full rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white py-2.5 font-medium">Pay (bank approves)</button>
                <div class="grid grid-cols-2 gap-2">
                    <button name="outcome" value="fail" class="rounded-lg bg-white hover:bg-slate-50 border border-slate-300 py-2.5 font-medium">Bank declines</button>
                    <button name="outcome" value="cancel" class="rounded-lg bg-white hover:bg-slate-50 border border-slate-300 py-2.5 font-medium">Cancel</button>
                </div>
            </div>

            <div class="space-y-1 pt-1 text-sm text-slate-600">
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="duplicate" value="1" class="rounded">
                    Post the backend callback twice (iPay88 retries)
                </label>
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="skip_backend" value="1" class="rounded">
                    Don't post the backend callback (the order is settled by requery)
                </label>
            </div>
        </form>
    </div>
</body>
</html>
