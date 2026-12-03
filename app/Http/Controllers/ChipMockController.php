<?php

namespace App\Http\Controllers;

use App\Payments\Chip\MockChipServer;
use App\Payments\Gateways\ChipGateway;
use Illuminate\Http\Request;
use RuntimeException;

/** The CHIP mock's hosted checkout page (used while CHIP_SECRET_KEY is empty). */
class ChipMockController extends Controller
{
    public function show(string $id, MockChipServer $server)
    {
        abort_unless(app(ChipGateway::class)->usesMock(), 404);
        $purchase = $server->find($id) ?? abort(404);

        return view('chip-mock.checkout', ['purchase' => $purchase, 'methods' => MockChipServer::METHODS]);
    }

    public function pay(Request $request, string $id, MockChipServer $server)
    {
        abort_unless(app(ChipGateway::class)->usesMock(), 404);
        $choice = $request->validate([
            'outcome' => ['required', 'in:success,fail,cancel'],
            'method' => ['required', 'in:'.implode(',', array_keys(MockChipServer::METHODS))],
        ]);

        try {
            $result = $server->finish($id, $choice['method'], $choice['outcome'], ! $request->boolean('skip_callback'), $request->boolean('duplicate'));
        } catch (RuntimeException $e) {
            return back()->withErrors(['purchase' => $e->getMessage()]);
        }

        return view('chip-mock.done', [
            'purchase' => $server->find($id),
            'callbacks' => $result['callbacks'],
            'redirect' => $result['redirect'],
            'skipped' => $choice['outcome'] === 'success' && $request->boolean('skip_callback'),
        ]);
    }
}
