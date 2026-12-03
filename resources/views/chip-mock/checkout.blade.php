<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CHIP mock checkout</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-6 font-sans">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="bg-sky-800 text-white px-6 py-4">
            <div class="text-xs uppercase tracking-wider text-sky-200">Local mock · not CHIP · no real money</div>
            <div class="text-lg font-semibold">CHIP Collect checkout (mock)</div>
        </div>

        <div class="p-6 space-y-4">
            <div>
                <div class="text-sm text-slate-500">Purchase {{ $purchase['id'] }}</div>
                @foreach ($purchase['purchase']['products'] as $product)
                    <div class="font-medium">{{ $product['name'] }}</div>
                @endforeach
                <div class="text-sm text-slate-500">Ref {{ $purchase['reference'] }} · {{ $purchase['client']['email'] }}</div>
            </div>
            <div class="text-3xl font-semibold">RM {{ number_format($purchase['purchase']['total'] / 100, 2) }}</div>

            @error('purchase')
                <div class="rounded-lg bg-red-50 text-red-800 text-sm px-3 py-2">{{ $message }}</div>
            @enderror

            @if (! in_array($purchase['status'], ['created', 'error'], true))
                <div class="rounded-lg bg-slate-100 p-3 text-sm">This purchase is already <strong>{{ $purchase['status'] }}</strong>.</div>
                @if ($purchase['success_redirect'])
                    <a href="{{ $purchase['success_redirect'] }}" class="block text-center rounded-lg bg-slate-800 text-white py-2.5">Back to the merchant</a>
                @endif
            @else
                @if ($purchase['status'] === 'error')
                    <div class="rounded-lg bg-amber-50 text-amber-900 text-sm px-3 py-2">The last attempt was declined. You can try again.</div>
                @endif
                <form method="POST" action="{{ route('chip-mock.pay', ['id' => $purchase['id']]) }}" class="space-y-4">
                    @csrf
                    <fieldset class="space-y-1.5">
                        <legend class="text-sm text-slate-600 mb-1">Payment method</legend>
                        @foreach ($methods as $key => $method)
                            <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-sky-700 has-[:checked]:bg-sky-50">
                                <input type="radio" name="method" value="{{ $key }}" @checked($loop->first)>
                                {{ $method['name'] }}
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

                    <div class="space-y-1 text-sm text-slate-600">
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="duplicate" value="1" class="rounded">
                            Send the success callback twice (CHIP retries)
                        </label>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="skip_callback" value="1" class="rounded">
                            Don't send the callback (the order is settled by a status check)
                        </label>
                    </div>
                </form>
            @endif
        </div>
    </div>
</body>
</html>
