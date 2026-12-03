import { useEffect, useMemo, useState } from 'react';
import { api, GATEWAY_LABEL, rm } from '../lib';
import { Button, Card, ErrorNote } from '../ui';

// What each gateway would charge SkillMatch on a month of sales.
// Rates are per payment method. All amounts are in sen, like the rest of the app.
//   source 'config'   - same default as the gateway's mock_fees in config/skillmatch.php
//   source 'estimate' - published or reported standard rate, not confirmed for SkillMatch
// A null method rate means the gateway doesn't offer it: those sales fall back to its card rate.
const RATES = [
    {
        id: 'chip', source: 'config', setup: 0, annual: 0,
        card: { pct: 2.0, fixed: 0 }, fpx: { pct: 0, fixed: 100, min: 0 }, ewallet: { pct: 1.5 },
        note: 'Card and FPX from CHIP’s pricing page. E-wallet rate is a placeholder.',
    },
    {
        id: 'ipay88', source: 'config', setup: 48800, annual: 50000,
        card: { pct: 2.7, fixed: 0 }, fpx: { pct: 2.6, fixed: 0, min: 60 }, ewallet: { pct: 2.6 },
        note: 'SME-plan rates reported by third parties; iPay88 publishes no rate card.',
    },
    {
        id: 'billplz', source: 'estimate', setup: 0, annual: 0,
        card: { pct: 2.6, fixed: 0 }, fpx: { pct: 0, fixed: 150, min: 0 }, ewallet: { pct: 1.5 },
        note: 'Flat fee per FPX bill on the standard plan.',
    },
    {
        id: 'leanx', source: 'estimate', setup: 0, annual: 0,
        card: { pct: 2.5, fixed: 0 }, fpx: { pct: 0, fixed: 100, min: 0 }, ewallet: { pct: 1.6 },
        note: 'LeanX quotes per merchant. Replace with your quote.',
    },
    {
        id: 'stripe', source: 'estimate', setup: 0, annual: 0,
        card: { pct: 3.0, fixed: 100 }, fpx: { pct: 2.5, fixed: 0, min: 0 }, ewallet: { pct: 3.3 },
        note: 'Malaysian domestic cards; international cards cost more.',
    },
];

const METHODS = [
    ['card', 'Card'],
    ['fpx', 'FPX banking'],
    ['ewallet', 'E-wallet'],
];

const PERIODS = [
    ['month', 'Per month'],
    ['year', 'First year'],
    ['rate', 'Share of sales'],
];

const STORE = 'gatewayCosts.v1';
const clone = (x) => JSON.parse(JSON.stringify(x));
const num = (v) => (Number.isFinite(+v) && +v >= 0 ? +v : 0);
const pct2 = (v) => `${v.toFixed(2)}%`;

const cardFee = (g, a) => (a * g.card.pct) / 100 + g.card.fixed;
const fpxFee = (g, a) => (g.fpx.pct == null ? cardFee(g, a) : Math.max((a * g.fpx.pct) / 100 + g.fpx.fixed, g.fpx.min));
const ewalletFee = (g, a) => (g.ewallet.pct == null ? cardFee(g, a) : (a * g.ewallet.pct) / 100);

function load() {
    try {
        return JSON.parse(localStorage.getItem(STORE)) ?? null;
    } catch {
        return null;
    }
}

export default function GatewayCosts() {
    const saved = load();
    const [rates, setRates] = useState(saved?.rates?.length === RATES.length ? saved.rates : clone(RATES));
    const [volume, setVolume] = useState(saved?.volume ?? null); // { count, avg } in orders / sen
    const [mix, setMix] = useState(saved?.mix ?? { card: 30, fpx: 50, ewallet: 20 });
    const [period, setPeriod] = useState('month');
    const [actual, setActual] = useState(null);
    const [error, setError] = useState(null);

    // Start from the last 30 days of real paid orders.
    useEffect(() => {
        api('/platform/dashboard?days=30')
            .then((d) => {
                const paid = d.orders.filter((o) => o.paid);
                const collected = paid.reduce((t, o) => t + o.amount_sen, 0);
                const fees = paid.reduce((t, o) => t + (o.gateway_fee_sen ?? 0), 0);
                setActual({ count: paid.length, collected, fees });
                if (!saved?.volume) {
                    setVolume(paid.length ? { count: paid.length, avg: Math.round(collected / paid.length) } : { count: 1000, avg: 8000 });
                }
            })
            .catch((e) => {
                setError(e.message);
                if (!saved?.volume) setVolume({ count: 1000, avg: 8000 });
            });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (!volume) return;
        try {
            localStorage.setItem(STORE, JSON.stringify({ rates, volume, mix }));
        } catch {
            // Private mode or full storage: the page still works, it just won't remember.
        }
    }, [rates, volume, mix]);

    const mixTotal = mix.card + mix.fpx + mix.ewallet;

    const rows = useMemo(() => {
        if (!volume) return [];
        const share = (m) => (mixTotal ? mix[m] / mixTotal : 0);
        const a = volume.avg;
        const sales = volume.count * a;
        return rates
            .map((g) => {
                const perSale = share('card') * cardFee(g, a) + share('fpx') * fpxFee(g, a) + share('ewallet') * ewalletFee(g, a);
                const month = volume.count * perSale + g.annual / 12;
                return { g, month, year: month * 12 + g.setup, rate: sales ? (month / sales) * 100 : 0 };
            })
            .sort((x, y) => x[period] - y[period]);
    }, [rates, volume, mix, mixTotal, period]);

    if (!volume) return <div className="text-slate-500">Loading last month’s sales…</div>;

    const sales = volume.count * volume.avg;
    const best = rows[0];
    const worst = rows.at(-1);
    const max = Math.max(...rows.map((r) => r[period]), 1e-9);
    const show = (r) => (period === 'rate' ? pct2(r.rate) : rm(Math.round(r[period])));

    const setRate = (i, path, value) =>
        setRates((rs) => {
            const next = clone(rs);
            const [k, sub] = path.split('.');
            const v = value === '' && sub === 'pct' && k !== 'card' ? null : num(value);
            if (sub) next[i][k][sub] = sub === 'pct' || v === null ? v : Math.round(v * 100);
            else next[i][k] = Math.round(v * 100);
            return next;
        });

    // Inputs show ringgit; state keeps sen.
    const ringgit = (sen) => (sen == null ? '' : +(sen / 100).toFixed(2));

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-semibold text-slate-900">Gateway costs</h1>
                <p className="mt-1 max-w-2xl text-sm text-slate-600">
                    What each gateway would charge SkillMatch on the same sales. Change the volume, payment mix or any rate to compare quotes.
                </p>
            </div>

            <ErrorNote error={error && `Couldn’t load last month’s orders (${error}), so the sample volume below is made up.`} />

            <section className="grid gap-6 rounded-xl border border-slate-200 bg-white p-5 lg:grid-cols-5">
                <div className="space-y-4 lg:col-span-2 lg:border-r lg:border-slate-100 lg:pr-6">
                    <div className="grid grid-cols-2 gap-3">
                        <Field label="Paid orders a month" value={volume.count} step="1" onChange={(v) => setVolume({ ...volume, count: Math.round(num(v)) })} />
                        <Field label="Average order (RM)" value={ringgit(volume.avg)} step="0.01" onChange={(v) => setVolume({ ...volume, avg: Math.round(num(v) * 100) })} />
                    </div>
                    {actual && actual.count > 0 && (
                        <p className="text-xs text-slate-500">
                            Last 30 days: {actual.count} paid orders, {rm(actual.collected)} collected, {rm(actual.fees)} in gateway fees recorded.{' '}
                            <button
                                type="button"
                                className="font-medium text-indigo-700 underline-offset-2 hover:underline"
                                onClick={() => setVolume({ count: actual.count, avg: Math.round(actual.collected / actual.count) })}
                            >
                                Use these numbers
                            </button>
                        </p>
                    )}
                    <fieldset>
                        <legend className="text-sm font-medium text-slate-700">How buyers pay (%)</legend>
                        <div className="mt-1 grid grid-cols-3 gap-3">
                            {METHODS.map(([m, label]) => (
                                <Field key={m} label={label} small value={mix[m]} step="1" onChange={(v) => setMix({ ...mix, [m]: num(v) })} />
                            ))}
                        </div>
                        <p className="mt-1 min-h-4 text-xs text-amber-700" role="status">
                            {mixTotal && Math.round(mixTotal) !== 100 ? `These add up to ${Math.round(mixTotal)}%, so they’re scaled to 100%.` : ''}
                        </p>
                    </fieldset>
                </div>

                <div className="lg:col-span-3">
                    <p className="text-sm text-slate-600">
                        {volume.count.toLocaleString('en-MY')} orders × {rm(volume.avg)} = {rm(sales)} in sales a month
                    </p>
                    <p className="mt-1 text-lg font-semibold text-slate-900">
                        {GATEWAY_LABEL[best.g.id]} is cheapest at {rm(Math.round(best.month))} a month,{' '}
                        {rm(Math.round(worst.month - best.month))} less than {GATEWAY_LABEL[worst.g.id]}.
                    </p>

                    <div className="mt-3 flex flex-wrap gap-1" role="group" aria-label="Compare by">
                        {PERIODS.map(([p, label]) => (
                            <button
                                key={p}
                                type="button"
                                aria-pressed={period === p}
                                onClick={() => setPeriod(p)}
                                className={`rounded-lg px-3 py-1.5 text-sm ${period === p ? 'bg-indigo-50 font-medium text-indigo-700' : 'text-slate-600 hover:bg-slate-100'}`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    <ol className="mt-3 divide-y divide-slate-100">
                        {rows.map((r, i) => (
                            <li key={r.g.id} className="grid grid-cols-[7.5rem_minmax(0,1fr)_6.5rem] items-center gap-3 py-2.5 sm:grid-cols-[9rem_minmax(0,1fr)_8rem]">
                                <div>
                                    <div className="font-medium text-slate-800">{GATEWAY_LABEL[r.g.id]}</div>
                                    <div className="text-xs text-slate-500">{r.g.source === 'config' ? 'Rate from app config' : 'Estimated rate'}</div>
                                </div>
                                <div className="h-5 overflow-hidden rounded bg-slate-100">
                                    <div
                                        className={`h-full rounded transition-[width] duration-300 motion-reduce:transition-none ${i === 0 ? 'bg-indigo-700' : 'bg-indigo-300'}`}
                                        style={{ width: `${(r[period] / max) * 100}%` }}
                                    />
                                </div>
                                <div className="text-right tabular-nums">
                                    <div className="font-semibold whitespace-nowrap text-slate-900">{show(r)}</div>
                                    <div className="text-xs whitespace-nowrap text-slate-500">
                                        {period === 'month' ? `${pct2(r.rate)} of sales` : period === 'year' ? (r.g.setup ? 'incl. setup' : 'no setup fee') : `${rm(Math.round(r.month))}/mo`}
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ol>
                </div>
            </section>

            <Card
                title="Rates used"
                action={
                    <Button variant="secondary" onClick={() => setRates(clone(RATES))}>
                        Reset rates
                    </Button>
                }
            >
                <p className="mb-3 max-w-3xl text-sm text-slate-600">
                    Type in the rates from your own quote. Leave an FPX or e-wallet % empty if a gateway doesn’t offer it; those payments are then charged at its card rate.
                </p>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-slate-200 text-left text-xs text-slate-500">
                                <th className="py-2 pr-3 font-medium">Gateway</th>
                                <th className="px-2 py-2 text-right font-medium">Card %</th>
                                <th className="px-2 py-2 text-right font-medium">Card + RM</th>
                                <th className="px-2 py-2 text-right font-medium">FPX %</th>
                                <th className="px-2 py-2 text-right font-medium">FPX + RM</th>
                                <th className="px-2 py-2 text-right font-medium">FPX min RM</th>
                                <th className="px-2 py-2 text-right font-medium">E-wallet %</th>
                                <th className="px-2 py-2 text-right font-medium">Setup RM</th>
                                <th className="px-2 py-2 text-right font-medium">Yearly RM</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {rates.map((g, i) => (
                                <tr key={g.id}>
                                    <td className="min-w-48 py-2 pr-3 align-top">
                                        <div className="font-medium text-slate-800">{GATEWAY_LABEL[g.id]}</div>
                                        <div className="max-w-56 text-xs text-slate-500">{g.note}</div>
                                    </td>
                                    <RateCell name={`${g.id} card %`} value={g.card.pct} onChange={(v) => setRate(i, 'card.pct', v)} />
                                    <RateCell name={`${g.id} card fixed`} value={ringgit(g.card.fixed)} onChange={(v) => setRate(i, 'card.fixed', v)} />
                                    <RateCell name={`${g.id} FPX %`} value={g.fpx.pct ?? ''} onChange={(v) => setRate(i, 'fpx.pct', v)} />
                                    <RateCell name={`${g.id} FPX fixed`} value={ringgit(g.fpx.fixed)} onChange={(v) => setRate(i, 'fpx.fixed', v)} />
                                    <RateCell name={`${g.id} FPX minimum`} value={ringgit(g.fpx.min)} onChange={(v) => setRate(i, 'fpx.min', v)} />
                                    <RateCell name={`${g.id} e-wallet %`} value={g.ewallet.pct ?? ''} onChange={(v) => setRate(i, 'ewallet.pct', v)} />
                                    <RateCell name={`${g.id} setup fee`} value={ringgit(g.setup)} onChange={(v) => setRate(i, 'setup', v)} />
                                    <RateCell name={`${g.id} yearly fee`} value={ringgit(g.annual)} onChange={(v) => setRate(i, 'annual', v)} />
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="mt-3 text-xs text-slate-500">
                    Standard rates for Malaysian merchants, checked December 2026. They change often and leave out SST, international cards and negotiated
                    discounts. Confirm with each provider before choosing.
                </p>
            </Card>

            <div className="grid gap-6 text-sm text-slate-600 md:grid-cols-3">
                <p>
                    <span className="font-medium text-slate-800">Flat FPX fees win on bigger orders.</span> CHIP, Billplz and LeanX charge the same for a
                    RM 50 and a RM 2,000 training, so they pull ahead as the average order grows.
                </p>
                <p>
                    <span className="font-medium text-slate-800">Fixed card fees hurt small orders.</span> Stripe’s RM 1 per card payment matters most below
                    about RM 30. Lower the average order to see the ranking change.
                </p>
                <p>
                    <span className="font-medium text-slate-800">Payouts count too.</span> Billplz splits at collection (instant payout); the others hold the
                    money until SkillMatch pays trainers, which affects refunds and cash flow.
                </p>
            </div>
        </div>
    );
}

function Field({ label, value, onChange, step, small }) {
    return (
        <label className="block">
            <span className={small ? 'block truncate text-xs text-slate-500' : 'text-sm font-medium text-slate-700'}>{label}</span>
            <input
                type="number"
                min="0"
                step={step}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-base tabular-nums focus:border-indigo-500 focus:ring-2 focus:ring-indigo-200 focus:outline-none sm:text-sm"
            />
        </label>
    );
}

function RateCell({ name, value, onChange }) {
    return (
        <td className="px-2 py-2 text-right align-top">
            <input
                type="number"
                min="0"
                step="0.01"
                aria-label={name}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className="w-20 rounded-md border border-slate-200 px-2 py-1.5 text-right tabular-nums focus:border-indigo-500 focus:ring-2 focus:ring-indigo-200 focus:outline-none"
            />
        </td>
    );
}
