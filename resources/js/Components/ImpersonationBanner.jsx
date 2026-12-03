import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';

const hopTone = {
    central: 'bg-slate-900 text-white',
    admin: 'bg-white text-slate-900',
    user: 'bg-amber-100 text-amber-950',
};

export default function ImpersonationBanner() {
    const { impersonation } = usePage().props;
    const [stopping, setStopping] = useState(false);

    if (!impersonation) {
        return null;
    }

    const stop = () =>
        router.post(
            route('writer.impersonation.stop'),
            {},
            { onStart: () => setStopping(true), onFinish: () => setStopping(false) },
        );

    const chain = impersonation.chain ?? [];
    const current = chain.at(-1);

    return (
        <div role="status" className="border-b border-amber-300 bg-amber-50 text-amber-950">
            <div className="mx-auto flex max-w-7xl flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8">
                <div className="min-w-0">
                    <p className="text-xs font-semibold uppercase tracking-wide text-amber-800">
                        Impersonating{impersonation.tenant_name ? ` · ${impersonation.tenant_name}` : ''}
                    </p>
                    <ol className="mt-1 flex flex-wrap items-center gap-1.5 text-sm">
                        {chain.map((hop, index) => (
                            <li key={`${hop.email}-${hop.label}`} className="flex items-center gap-1.5">
                                {index > 0 && <span aria-hidden="true" className="text-amber-700">→</span>}
                                <span className={`rounded-md px-2 py-0.5 font-medium ${hopTone[hop.label] ?? 'bg-white'}`}>
                                    {hop.name}
                                    <span className="font-normal opacity-80"> ({hop.label})</span>
                                </span>
                            </li>
                        ))}
                    </ol>
                    <p className="mt-1 text-xs text-amber-900">
                        Current identity: {current?.name ?? impersonation.writer_name}. Email and password changes are disabled.
                    </p>
                </div>
                <button
                    type="button"
                    onClick={stop}
                    disabled={stopping}
                    className="inline-flex min-h-10 shrink-0 items-center justify-center rounded-lg bg-amber-950 px-3.5 py-2 text-sm font-medium text-white hover:bg-amber-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-950 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {stopping ? 'Stopping…' : 'Stop impersonating'}
                </button>
            </div>
        </div>
    );
}
