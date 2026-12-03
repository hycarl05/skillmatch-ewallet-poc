<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>iPay88 mock: returning to merchant</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-6 font-sans">
    {{-- iPay88 sends the browser back to ResponseURL with a POST carrying the signed result. --}}
    <form id="return" method="POST" action="{{ $action }}" class="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 p-6 space-y-4">
        @foreach ($response as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach

        <div class="font-medium">{{ $response['Status'] === '1' ? 'Payment approved' : ($response['ErrDesc'] ?: 'Payment failed') }}</div>

        <div class="text-sm text-slate-600 space-y-1">
            @forelse ($backend as $i => $reply)
                <div>Backend callback {{ $i + 1 }}: merchant replied <span class="font-mono {{ $reply === 'RECEIVEOK' ? 'text-emerald-700' : 'text-red-700' }}">{{ $reply }}</span></div>
            @empty
                <div>{{ $skipped ? 'Backend callback skipped: the order should turn paid through requery.' : 'No backend callback for an unsuccessful payment: requery reports it.' }}</div>
            @endforelse
        </div>

        <button class="w-full rounded-lg bg-slate-800 text-white py-2.5 font-medium">Back to SkillMatch</button>

        <details class="text-xs text-slate-500">
            <summary class="cursor-pointer">Response fields</summary>
            <table class="mt-2 w-full">
                @foreach ($response as $name => $value)
                    <tr class="align-top"><td class="pr-2 font-mono">{{ $name }}</td><td class="font-mono break-all">{{ $value }}</td></tr>
                @endforeach
            </table>
        </details>
    </form>
    <script>setTimeout(() => document.getElementById('return').submit(), 2500);</script>
</body>
</html>
