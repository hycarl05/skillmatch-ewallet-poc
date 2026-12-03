<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Redirecting to iPay88…</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-6 font-sans">
    {{-- The payment request, signed with the merchant key, posted by the browser to iPay88's entry page. --}}
    <form id="ipay88" method="POST" action="{{ $action }}" class="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-4">
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach

        <div class="font-medium">Taking you to {{ $mock ? 'the iPay88 mock' : 'iPay88' }}…</div>
        <p class="text-sm text-slate-500">If nothing happens, press the button.</p>
        <button class="w-full rounded-lg bg-slate-800 text-white py-2.5 font-medium">Continue to payment</button>

        <details class="text-xs text-slate-500">
            <summary class="cursor-pointer">Fields sent to {{ $action }}</summary>
            <table class="mt-2 w-full">
                @foreach ($fields as $name => $value)
                    <tr class="align-top"><td class="pr-2 font-mono">{{ $name }}</td><td class="font-mono break-all">{{ $value }}</td></tr>
                @endforeach
            </table>
        </details>
    </form>
    <script>document.getElementById('ipay88').submit();</script>
</body>
</html>
