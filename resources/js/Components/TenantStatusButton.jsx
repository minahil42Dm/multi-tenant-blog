import ConfirmDialog from '@/Components/ConfirmDialog';
import { router } from '@inertiajs/react';
import { useState } from 'react';

export default function TenantStatusButton({ tenant, redirectTo = null }) {
    const [processing, setProcessing] = useState(false);
    const [confirming, setConfirming] = useState(false);

    if (!tenant.is_active && !tenant.is_suspended) {
        return null;
    }

    const action = tenant.is_suspended ? 'reactivate' : 'suspend';

    const submit = () => {
        router.post(
            route(`admin.tenants.${action}`, tenant.id),
            redirectTo ? { redirect_to: redirectTo } : {},
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => {
                    setProcessing(false);
                    setConfirming(false);
                },
            },
        );
    };

    return (
        <>
            <button
                type="button"
                onClick={() => (action === 'suspend' ? setConfirming(true) : submit())}
                disabled={processing}
                className={`inline-flex min-h-9 items-center justify-center rounded-lg px-3 py-1.5 text-sm font-medium text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 ${
                    tenant.is_suspended
                        ? 'bg-emerald-700 hover:bg-emerald-800 focus-visible:ring-emerald-700'
                        : 'bg-red-700 hover:bg-red-800 focus-visible:ring-red-700'
                }`}
            >
                {processing ? 'Working…' : tenant.is_suspended ? 'Reactivate' : 'Suspend'}
            </button>
            <ConfirmDialog
                show={confirming}
                title={`Suspend ${tenant.name}?`}
                confirmLabel="Suspend tenant"
                processing={processing}
                onClose={() => setConfirming(false)}
                onConfirm={submit}
            >
                Its site will be unavailable and its writers will be signed out.
            </ConfirmDialog>
        </>
    );
}
