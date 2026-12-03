<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CHIP mock: returning to merchant</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-6 font-sans">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-4">
        <div class="font-medium">
            @switch($purchase['status'])
                @case('paid') Payment approved @break
                @case('cancelled') Payment cancelled @break
                @default Payment failed
            @endswitch
        </div>

        <div class="text-sm text-slate-600 space-y-1">
            @forelse ($callbacks as $i => $reply)
                <div>Success callback {{ $i + 1 }} (signed with X-Signature): merchant replied <span class="font-mono {{ str_starts_with($reply, '200') ? 'text-emerald-700' : 'text-red-700' }}">{{ $reply }}</span></div>
            @empty
                <div>{{ $skipped ? 'Callback skipped: the order should turn paid through a purchase status check.' : 'No success callback for an unsuccessful payment: a purchase status check reports it.' }}</div>
            @endforelse
        </div>

        @if ($redirect)
            <a id="back" href="{{ $redirect }}" class="block text-center rounded-lg bg-slate-800 text-white py-2.5 font-medium">Back to SkillMatch</a>
            <script>setTimeout(() => { window.location.href = document.getElementById('back').href; }, 2500);</script>
        @endif

        <details class="text-xs text-slate-500">
            <summary class="cursor-pointer">Purchase object</summary>
            <pre class="mt-2 whitespace-pre-wrap break-all">{{ json_encode($purchase, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        </details>
    </div>
</body>
</html>
